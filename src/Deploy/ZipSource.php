<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Deploy;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Plugin\PluginReader;
use MammothWP\WPRelease\Process\CommandRunner;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Unpacks and validates a plugin zip given to `deploy-wporg --zip`.
 */
class ZipSource
{
    /**
     * @param CommandRunner $runner Process wrapper (unzip).
     * @param PluginReader  $reader Plugin reader.
     */
    public function __construct(private readonly CommandRunner $runner, private readonly PluginReader $reader = new PluginReader())
    {
    }

    /**
     * Extract a zip into a fresh temp dir and validate it.
     *
     * The zip must hold exactly one top-level folder named like the slug, whose main file header Version equals the
     * readme.txt Stable tag.
     *
     * @param string $zip  Zip path.
     * @param string $slug Plugin slug.
     * @return array{root: string, dir: string, version: string} Temp root (remove it when done), plugin folder, header Version.
     */
    public function extract(string $zip, string $slug): array
    {
        $this->runner->requireTool('unzip');
        $root = sys_get_temp_dir() . '/mmwp-zip-' . bin2hex(random_bytes(6));
        mkdir($root, 0700, true);
        try {
            $this->runner->mustRun(['unzip', '-q', $zip, '-d', $root], ExitCode::VALIDATION);
            $dir = $this->topFolder($root, $slug);
            return ['root' => $root, 'dir' => $dir, 'version' => $this->version($dir, $slug)];
        } catch (Throwable $e) {
            $this->remove($root);
            throw $e;
        }
    }

    /**
     * Delete an extraction root.
     *
     * @param string $root Root returned by extract().
     * @return void
     */
    public function remove(string $root): void
    {
        (new Filesystem())->remove($root);
    }

    /**
     * The single top-level folder, which must be the slug.
     *
     * @param string $root Extraction root.
     * @param string $slug Plugin slug.
     * @return string
     */
    private function topFolder(string $root, string $slug): string
    {
        $entries = array_values(array_diff(scandir($root) ?: [], ['.', '..']));
        if ($entries !== [$slug] || !is_dir($root . '/' . $slug)) {
            throw new ReleaseException(
                sprintf('The zip must contain exactly one top folder "%s/" (found: %s).', $slug, $entries === [] ? 'nothing' : implode(', ', $entries)),
                ExitCode::VALIDATION
            );
        }
        return $root . '/' . $slug;
    }

    /**
     * Header Version, checked against the readme Stable tag.
     *
     * @param string $dir  Plugin folder.
     * @param string $slug Plugin slug.
     * @return string
     */
    private function version(string $dir, string $slug): string
    {
        $info = $this->reader->read($dir, $slug);
        if (!$info->mainFileExists) {
            throw new ReleaseException(sprintf('The zip has no main file %s/%s.php.', $slug, $slug), ExitCode::VALIDATION);
        }
        $version = $info->version();
        if ($version === null) {
            throw new ReleaseException(sprintf('Header Version not found in %s/%s.php.', $slug, $slug), ExitCode::VALIDATION);
        }
        $stable = $info->readme?->stableTag();
        if ($stable !== $version) {
            throw new ReleaseException(
                sprintf('Version mismatch in the zip: header Version %s != readme Stable tag %s.', $version, $stable ?? '(none)'),
                ExitCode::VALIDATION
            );
        }
        return $version;
    }
}
