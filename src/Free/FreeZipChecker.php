<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Free;

use FilesystemIterator;
use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Process\CommandRunner;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Leak check of a wordpress.org free build ("ours"): nothing of Freemius, the SDK or Pro code may be in it.
 *
 * Built-in rules (every finding names the file):
 *  - `vendor/freemius/`, `freemius-config.php`;
 *  - a reference to freemius/wordpress-sdk (or its start.php) in vendor/ or composer.json;
 *  - a path listed in the main file's `@fs_premium_only` header, or a `*__premium_only.php` file, still in the tree;
 *  - in plugin PHP files outside vendor/: `__premium_only`, `fs_dynamic_init`, `wordpress-sdk`, "freemius" (any case);
 * plus the plugin's own `forbid` patterns (see FreeConfig), minus their `allow` paths.
 */
final class FreeZipChecker
{
    private const SKIP_DIRS = ['vendor'];

    /**
     * Check a plugin directory.
     *
     * @param string     $tree   Plugin root (the folder that holds the main file).
     * @param FreeConfig $config Plugin-specific rules.
     * @return list<string> Findings (empty when clean), each naming the file.
     */
    public function checkDir(string $tree, FreeConfig $config): array
    {
        $tree = rtrim($tree, '/');
        $findings = [...$this->sdkFiles($tree, $config->fsConfigFile), ...$this->sdkReferences($tree), ...$this->premiumFiles($tree)];
        foreach ($this->phpFiles($tree) as $file) {
            $relative = substr($file, strlen($tree) + 1);
            $source = (string) file_get_contents($file);
            $findings = [...$findings, ...$this->builtInFindings($relative, $source), ...$this->configuredFindings($relative, $source, $config)];
        }
        return $findings;
    }

    /**
     * Check a zip (extracted to a temp dir) or a directory; a directory may be the plugin folder itself.
     *
     * @param CommandRunner $runner Process wrapper (unzip).
     * @param string        $target Zip file or directory.
     * @param FreeConfig    $config Plugin-specific rules.
     * @return list<string> Findings.
     */
    public function check(CommandRunner $runner, string $target, FreeConfig $config): array
    {
        if (is_dir($target)) {
            return $this->checkDir($target, $config);
        }
        if (!is_file($target)) {
            throw new ReleaseException(sprintf('"%s" is neither a zip nor a directory.', $target), ExitCode::CONFIG);
        }
        $fs = new Filesystem();
        $work = sys_get_temp_dir() . '/mmwp-free-' . bin2hex(random_bytes(6));
        $fs->mkdir($work);
        try {
            $runner->requireTool('unzip');
            $runner->mustRun(['unzip', '-q', $target, '-d', $work], ExitCode::VALIDATION);
            $folders = glob($work . '/*', GLOB_ONLYDIR) ?: [];
            if (count($folders) !== 1) {
                throw new ReleaseException('The zip must hold exactly one top folder (the plugin slug).', ExitCode::VALIDATION);
            }
            return $this->checkDir($folders[0], $config);
        } finally {
            $fs->remove($work);
        }
    }

    /**
     * Freemius SDK files that must not exist.
     *
     * @param string $tree       Plugin root.
     * @param string $configFile Generated Freemius config file name.
     * @return list<string>
     */
    private function sdkFiles(string $tree, string $configFile): array
    {
        $findings = [];
        foreach (array_unique(['vendor/freemius', FreeConfig::DEFAULT_CONFIG_FILE, $configFile]) as $path) {
            if (file_exists($tree . '/' . $path)) {
                $findings[] = 'Freemius SDK file in the zip: ' . $path;
            }
        }
        return $findings;
    }

    /**
     * Files in vendor/ or composer.json that still reference the SDK.
     *
     * @param string $tree Plugin root.
     * @return list<string>
     */
    private function sdkReferences(string $tree): array
    {
        $findings = [];
        $files = is_dir($tree . '/vendor') ? $this->allFiles($tree . '/vendor') : [];
        if (is_file($tree . '/composer.json')) {
            $files[] = $tree . '/composer.json';
        }
        foreach ($files as $file) {
            if (preg_match('#freemius/wordpress-sdk|wordpress-sdk/start\.php#', (string) file_get_contents($file)) === 1) {
                $findings[] = 'Freemius SDK reference in ' . substr($file, strlen($tree) + 1);
            }
        }
        return $findings;
    }

    /**
     * Premium-only paths and files that survived the strip.
     *
     * @param string $tree Plugin root.
     * @return list<string>
     */
    private function premiumFiles(string $tree): array
    {
        $findings = [];
        foreach (PremiumStripper::premiumPaths($tree) as $path) {
            if (file_exists($tree . $path)) {
                $findings[] = 'Pro file in the free zip: ' . ltrim($path, '/');
            }
        }
        foreach ($this->phpFiles($tree) as $file) {
            if (str_ends_with($file, ProSideDetector::SUFFIX . '.php')) {
                $findings[] = 'Pro file in the free zip: ' . substr($file, strlen($tree) + 1);
            }
        }
        return $findings;
    }

    /**
     * Generic Freemius / premium identifiers in one PHP file.
     *
     * @param string $relative Path relative to the plugin root.
     * @param string $source   Contents.
     * @return list<string>
     */
    private function builtInFindings(string $relative, string $source): array
    {
        $findings = [];
        if (preg_match('/freemius|fs_dynamic_init|wordpress-sdk/i', $source) === 1) {
            $findings[] = 'Freemius identifier in ' . $relative;
        }
        if (str_contains($source, ProSideDetector::SUFFIX)) {
            $findings[] = ProSideDetector::SUFFIX . ' in ' . $relative;
        }
        return $findings;
    }

    /**
     * The plugin's own forbid patterns in one PHP file.
     *
     * @param string     $relative Path relative to the plugin root.
     * @param string     $source   Contents.
     * @param FreeConfig $config   Rules.
     * @return list<string>
     */
    private function configuredFindings(string $relative, string $source, FreeConfig $config): array
    {
        $findings = [];
        foreach ($config->forbid as $pattern) {
            if (FreeConfig::matches($pattern, $source) && !$config->isAllowed($pattern, $relative)) {
                $findings[] = sprintf('%s in %s', $pattern, $relative);
            }
        }
        return $findings;
    }

    /**
     * Plugin PHP files outside vendor/.
     *
     * @param string $tree Plugin root.
     * @return list<string>
     */
    private function phpFiles(string $tree): array
    {
        return array_values(array_filter($this->allFiles($tree, self::SKIP_DIRS), static fn (string $f): bool => str_ends_with($f, '.php')));
    }

    /**
     * All files below a directory, sorted.
     *
     * @param string       $dir  Root.
     * @param list<string> $skip Directory names skipped at the top level of $dir.
     * @return list<string>
     */
    private function allFiles(string $dir, array $skip = []): array
    {
        $filter = static fn (SplFileInfo $f): bool => !($f->isDir() && $f->getPath() === rtrim($dir, '/') && in_array($f->getFilename(), $skip, true));
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), $filter));
        $files = [];
        foreach ($it as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        return $files;
    }
}
