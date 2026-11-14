<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Freemius;

/**
 * Guard for the Freemius upload zip: it may hold only the release build. Pure function of the zip entries.
 *
 * Forbidden anywhere: hidden files/dirs below the top folder, browser-report/, .cache/, tests/, node_modules/, .scratch/.
 * Allowed beyond the expected list: everything below vendor/ (built after the list is made) and the generated config file.
 */
final class UploadZipGuard
{
    /**
     * Problems found in a list of zip entries.
     *
     * @param list<string>      $entries    Entries relative to the plugin folder (directories excluded).
     * @param list<string>|null $expected   Release build file list; null skips the "not in the list" rule (no git).
     * @param string            $configFile Generated Freemius config file name.
     * @return list<string> One line per offending path with the reason.
     */
    public function problems(array $entries, ?array $expected, string $configFile): array
    {
        $bad = [];
        foreach ($entries as $path) {
            $reason = $this->reason($path, $expected, $configFile);
            if ($reason !== null) {
                $bad[] = $path . '  (' . $reason . ')';
            }
        }
        return $bad;
    }

    /**
     * Why a path must not ship, or null when it may.
     *
     * @param string            $path       Path.
     * @param list<string>|null $expected   Expected list.
     * @param string            $configFile Generated config file.
     * @return string|null
     */
    private function reason(string $path, ?array $expected, string $configFile): ?string
    {
        if (preg_match('#(^|/)\.[^/]#', $path) === 1) {
            return 'hidden file or directory';
        }
        if (preg_match('#^(browser-report|\.cache|tests|node_modules|\.scratch)/#', $path) === 1) {
            return 'CI/dev directory';
        }
        if ($path === $configFile || str_starts_with($path, 'vendor/')) {
            return null;
        }
        return $expected !== null && !in_array($path, $expected, true) ? 'not in the release build file list' : null;
    }
}
