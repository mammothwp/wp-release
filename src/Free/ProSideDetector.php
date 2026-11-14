<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Free;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Decides whether a plugin has a Pro/Freemius side (and therefore a separate wordpress.org free build).
 */
final class ProSideDetector
{
    public const SUFFIX = '__premium_only';

    private const SKIP_DIRS = ['vendor', 'node_modules', 'dist', '.git', '.scratch', '.cache', 'tests'];

    /**
     * Whether the plugin in $dir has a Pro side: an `@fs_premium_only` header in the main file, a `*__premium_only.php`
     * file or `__premium_only` symbol, or a composer.json requiring freemius/wordpress-sdk.
     *
     * @param string $dir Plugin root.
     * @return bool
     */
    public function hasProSide(string $dir): bool
    {
        return $this->hasPremiumHeader($dir) || $this->requiresSdk($dir) || $this->hasPremiumSymbols($dir);
    }

    /**
     * Whether composer.json requires freemius/wordpress-sdk (runtime require only).
     *
     * @param string $dir Plugin root.
     * @return bool
     */
    public function requiresSdk(string $dir): bool
    {
        $file = $dir . '/composer.json';
        if (!is_file($file)) {
            return false;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) && is_array($data['require'] ?? null) && array_key_exists('freemius/wordpress-sdk', $data['require']);
    }

    /**
     * Whether a root PHP file with a "Plugin Name:" header carries `@fs_premium_only`.
     *
     * @param string $dir Plugin root.
     * @return bool
     */
    public function hasPremiumHeader(string $dir): bool
    {
        return PremiumStripper::premiumPaths($dir) !== [] || $this->hasEmptyPremiumHeader($dir);
    }

    /**
     * Whether any PHP file outside vendor/ is named `*__premium_only.php` or mentions a `__premium_only` symbol.
     *
     * @param string $dir Plugin root.
     * @return bool
     */
    private function hasPremiumSymbols(string $dir): bool
    {
        foreach ($this->phpFiles($dir) as $file) {
            if (str_ends_with($file->getFilename(), self::SUFFIX . '.php')) {
                return true;
            }
            if (str_contains((string) file_get_contents($file->getPathname()), self::SUFFIX)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Header present but listing no path.
     *
     * @param string $dir Plugin root.
     * @return bool
     */
    private function hasEmptyPremiumHeader(string $dir): bool
    {
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $head = (string) file_get_contents($file, false, null, 0, 8192);
            if (str_contains($head, 'Plugin Name:') && str_contains($head, '@fs_premium_only')) {
                return true;
            }
        }
        return false;
    }

    /**
     * PHP files below $dir, skipping dependency, tooling and test directories.
     *
     * @param string $dir Plugin root.
     * @return iterable<SplFileInfo>
     */
    private function phpFiles(string $dir): iterable
    {
        $filter = static fn (SplFileInfo $f): bool => !($f->isDir() && in_array($f->getFilename(), self::SKIP_DIRS, true));
        $it = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), $filter)
        );
        foreach ($it as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                yield $file;
            }
        }
    }
}
