<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Free;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;

/**
 * Plugin-specific settings of the free build: extra leak patterns, where they may appear, and the SDK bootstrap swap.
 *
 * Read from `mmwp-free.json` in the plugin root (never shipped), or from `extra.mmwp-release.free` in composer.json.
 * Format:
 *
 *     {
 *       "forbid": ["mypl_pro_enabled", "/revenue/i"],
 *       "allow": { "/revenue/i": ["src/Database/", "src/Repository/ShareRepository.php"] },
 *       "sdk": { "replacement": "My\\Uninstaller::register(__FILE__, null);", "delete": ["src/Licensing/Freemius.php"] }
 *     }
 *
 * `forbid` entries are literal strings, or PCRE patterns when written as `/.../flags`. `allow` maps a forbid entry to the
 * paths (exact file, `dir/` prefix or fnmatch glob, relative to the plugin root) where it is tolerated. Built-in rules
 * (Freemius SDK, `__premium_only`, `@fs_premium_only` paths) cannot be allowed.
 *
 * `deploy-freemius` also reads the plugin's Freemius constants and the generated config file name:
 *
 *     "freemius": { "constants": { "id": "MYPL_FS_ID", "public_key": "MYPL_FS_PUBLIC_KEY" }, "config_file": "freemius-config.php" }
 */
final class FreeConfig
{
    public const FILE = 'mmwp-free.json';

    public const DEFAULT_CONFIG_FILE = 'freemius-config.php';

    /**
     * @param list<string>                $forbid      Extra forbidden patterns.
     * @param array<string, list<string>> $allow       Forbid pattern => paths where it is tolerated.
     * @param string                      $sdkReplace  Code that replaces the region between the SDK markers.
     * @param list<string>                $sdkDelete   Files deleted from the free tree together with the SDK bootstrap.
     * @param array{id?: string, public_key?: string} $fsConstants Constant names `deploy-freemius` defines (product id, public key).
     * @param string                      $fsConfigFile Generated Freemius config file written into the upload zip.
     */
    public function __construct(
        public readonly array $forbid = [],
        public readonly array $allow = [],
        public readonly string $sdkReplace = '',
        public readonly array $sdkDelete = [],
        public readonly array $fsConstants = [],
        public readonly string $fsConfigFile = self::DEFAULT_CONFIG_FILE
    ) {
        foreach ($fsConstants as $name) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new ReleaseException(sprintf('Free build config: "%s" is not a valid PHP constant name.', $name), ExitCode::CONFIG);
            }
        }
        if (preg_match('/^[A-Za-z0-9._-]+\.php$/', $fsConfigFile) !== 1 || str_starts_with($fsConfigFile, '.')) {
            throw new ReleaseException(sprintf('Free build config: freemius.config_file "%s" must be a plain *.php file name.', $fsConfigFile), ExitCode::CONFIG);
        }
        foreach ($forbid as $pattern) {
            self::assertPattern($pattern);
        }
        foreach (array_keys($allow) as $pattern) {
            if (!in_array((string) $pattern, $forbid, true)) {
                throw new ReleaseException(sprintf('Free build config: "allow" key "%s" is not listed in "forbid".', $pattern), ExitCode::CONFIG);
            }
        }
    }

    /**
     * Load the settings of a plugin; defaults (built-in rules only) when it has none.
     *
     * @param string $dir Plugin root.
     * @return self
     */
    public static function load(string $dir): self
    {
        $data = self::read($dir);
        $sdk = is_array($data['sdk'] ?? null) ? $data['sdk'] : [];
        $allow = [];
        foreach (is_array($data['allow'] ?? null) ? $data['allow'] : [] as $pattern => $paths) {
            $allow[(string) $pattern] = self::strings($paths);
        }
        $fs = is_array($data['freemius'] ?? null) ? $data['freemius'] : [];
        $constants = is_array($fs['constants'] ?? null) ? $fs['constants'] : [];
        $names = [];
        foreach (['id', 'public_key'] as $key) {
            if (is_string($constants[$key] ?? null) && $constants[$key] !== '') {
                $names[$key] = $constants[$key];
            }
        }
        return new self(
            self::strings($data['forbid'] ?? []),
            $allow,
            is_string($sdk['replacement'] ?? null) ? $sdk['replacement'] : '',
            self::strings($sdk['delete'] ?? []),
            $names,
            is_string($fs['config_file'] ?? null) && $fs['config_file'] !== '' ? $fs['config_file'] : self::DEFAULT_CONFIG_FILE
        );
    }

    /**
     * Whether a forbid pattern matches a text.
     *
     * @param string $pattern Literal or `/regex/flags`.
     * @param string $text    Text.
     * @return bool
     */
    public static function matches(string $pattern, string $text): bool
    {
        return self::isRegex($pattern) ? preg_match($pattern, $text) === 1 : str_contains($text, $pattern);
    }

    /**
     * Whether a forbid pattern is tolerated in a file.
     *
     * @param string $pattern  Forbid entry.
     * @param string $relative Path relative to the plugin root.
     * @return bool
     */
    public function isAllowed(string $pattern, string $relative): bool
    {
        foreach ($this->allow[$pattern] ?? [] as $path) {
            $path = ltrim($path, '/');
            if ($path === $relative || (str_ends_with($path, '/') && str_starts_with($relative, $path)) || fnmatch($path, $relative)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Decoded settings from mmwp-free.json or composer.json `extra.mmwp-release.free`.
     *
     * @param string $dir Plugin root.
     * @return array<string, mixed>
     */
    private static function read(string $dir): array
    {
        $file = $dir . '/' . self::FILE;
        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                throw new ReleaseException(self::FILE . ' is not valid JSON.', ExitCode::CONFIG);
            }
            return $data;
        }
        $composer = is_file($dir . '/composer.json') ? json_decode((string) file_get_contents($dir . '/composer.json'), true) : null;
        $free = is_array($composer) && is_array($composer['extra'] ?? null) && is_array($composer['extra']['mmwp-release'] ?? null)
            ? ($composer['extra']['mmwp-release']['free'] ?? null)
            : null;
        return is_array($free) ? $free : [];
    }

    /**
     * Fail on a regex that does not compile.
     *
     * @param string $pattern Forbid entry.
     * @return void
     */
    private static function assertPattern(string $pattern): void
    {
        if ($pattern === '') {
            throw new ReleaseException('Free build config: empty "forbid" entry.', ExitCode::CONFIG);
        }
        if (self::isRegex($pattern) && @preg_match($pattern, '') === false) {
            throw new ReleaseException(sprintf('Free build config: invalid regex "%s".', $pattern), ExitCode::CONFIG);
        }
    }

    /**
     * Whether an entry is written as `/regex/flags`.
     *
     * @param string $pattern Entry.
     * @return bool
     */
    private static function isRegex(string $pattern): bool
    {
        return preg_match('#^/.+/[imsuxADSUXJ]*$#s', $pattern) === 1;
    }

    /**
     * Normalise a JSON value to a list of non-empty strings.
     *
     * @param mixed $value Raw value.
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, static fn ($v): bool => is_string($v) && $v !== '')) : [];
    }
}
