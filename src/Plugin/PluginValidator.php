<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Plugin;

/**
 * Pure validation of plugin headers and readme against wordpress.org requirements.
 */
final class PluginValidator
{
    /**
     * Return a list of human readable problems (empty when valid).
     *
     * @param PluginInfo  $info   Plugin data.
     * @param string|null $phpMin Minimum acceptable "Requires PHP" header, if configured.
     * @return list<string>
     */
    public function validate(PluginInfo $info, ?string $phpMin = null): array
    {
        $problems = $this->validateHeaders($info, $phpMin);
        $readme = $info->readme;
        if ($readme === null) {
            return [...$problems, 'readme.txt is missing.'];
        }
        return [...$problems, ...$this->validateReadme($info, $readme)];
    }

    /**
     * Validate main file headers.
     *
     * @param PluginInfo  $info   Plugin data.
     * @param string|null $phpMin Minimum "Requires PHP".
     * @return list<string>
     */
    private function validateHeaders(PluginInfo $info, ?string $phpMin): array
    {
        if (!$info->mainFileExists) {
            return [sprintf('Main plugin file %s.php does not exist.', $info->slug)];
        }
        $problems = [];
        $h = $info->headers;
        foreach (['version' => 'Version', 'requires php' => 'Requires PHP', 'requires at least' => 'Requires at least'] as $key => $label) {
            if (!isset($h[$key])) {
                $problems[] = sprintf('Header "%s" is missing in %s.php.', $label, $info->slug);
            }
        }
        if (($h['text domain'] ?? null) !== $info->slug) {
            $problems[] = sprintf('Header "Text Domain" must equal the slug "%s" (found "%s").', $info->slug, $h['text domain'] ?? '');
        }
        if (stripos($h['license'] ?? '', 'gpl') === false) {
            $problems[] = 'Header "License" must be GPL compatible (found "' . ($h['license'] ?? '') . '").';
        }
        if ($phpMin !== null && isset($h['requires php']) && version_compare($h['requires php'], $phpMin, '<')) {
            $problems[] = sprintf('Header "Requires PHP" (%s) is below the configured minimum %s.', $h['requires php'], $phpMin);
        }
        return [...$problems, ...$this->validateUris($h), ...$this->validateTestedUpTo($h, $info->slug)];
    }

    /**
     * Plugin URI and Author URI must differ (wordpress.org rejects the upload otherwise).
     *
     * @param array<string, string> $h Main file headers.
     * @return list<string>
     */
    private function validateUris(array $h): array
    {
        if (!isset($h['plugin uri'], $h['author uri']) || self::normaliseUri($h['plugin uri']) !== self::normaliseUri($h['author uri'])) {
            return [];
        }
        return [sprintf('Headers "Plugin URI" and "Author URI" must not be the same URL (found "%s"); wordpress.org rejects the upload.', $h['plugin uri'])];
    }

    /**
     * The core "Tested up to" header is not allowed in the main file (Plugin Check plugin_header_tested_up_to_not_allowed).
     *
     * @param array<string, string> $h    Main file headers.
     * @param string                $slug Plugin slug.
     * @return list<string>
     */
    private function validateTestedUpTo(array $h, string $slug): array
    {
        if (!isset($h['tested up to'])) {
            return [];
        }
        return [sprintf('Header "Tested up to" is not allowed in %s.php (keep it in readme.txt; "WC tested up to" is fine).', $slug)];
    }

    /**
     * Normalise a URL for comparison: scheme, "www." prefix, trailing slash and case are ignored.
     *
     * @param string $uri URL.
     * @return string
     */
    public static function normaliseUri(string $uri): string
    {
        $uri = strtolower(trim($uri));
        $uri = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $uri);
        $uri = (string) preg_replace('#^www\.#', '', $uri);
        return rtrim($uri, '/');
    }

    /**
     * Validate readme.txt fields and consistency with the header.
     *
     * @param PluginInfo $info   Plugin data.
     * @param ReadmeData $readme Readme data.
     * @return list<string>
     */
    private function validateReadme(PluginInfo $info, ReadmeData $readme): array
    {
        $problems = [];
        if ($readme->stableTag() === null) {
            $problems[] = 'readme.txt has no "Stable tag".';
        }
        if ($readme->testedUpTo() === null) {
            $problems[] = 'readme.txt has no "Tested up to".';
        }
        $version = $info->version();
        if ($readme->stableTag() !== null && $version !== null && $readme->stableTag() !== $version) {
            $problems[] = sprintf('Version mismatch: header Version %s != readme Stable tag %s.', $version, $readme->stableTag());
        }
        return $problems;
    }
}
