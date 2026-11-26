<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Plugin\PluginReader;
use MammothWP\WPRelease\Plugin\PluginValidator;
use PHPUnit\Framework\TestCase;

final class PluginValidatorTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures';

    /**
     * Verifies: valid fixture passes.
     * @return void
     */
    public function testValidFixturePasses(): void
    {
        $info = (new PluginReader())->read(self::FIXTURES . '/mmwp-fixture-plugin', 'mmwp-fixture-plugin');
        self::assertSame([], (new PluginValidator())->validate($info));
    }

    /**
     * Verifies: broken fixture reports mismatch and text domain.
     * @return void
     */
    public function testBrokenFixtureReportsMismatchAndTextDomain(): void
    {
        $info = (new PluginReader())->read(self::FIXTURES . '/mmwp-fixture-broken', 'mmwp-fixture-broken');
        $problems = implode("\n", (new PluginValidator())->validate($info));
        self::assertStringContainsString('Text Domain', $problems);
        self::assertStringContainsString('Version mismatch: header Version 2.0.0 != readme Stable tag 1.9.0', $problems);
    }

    /**
     * Verifies: missing main file and readme.
     * @return void
     */
    public function testMissingMainFileAndReadme(): void
    {
        $info = (new PluginReader())->read(self::FIXTURES, 'nothing');
        $problems = (new PluginValidator())->validate($info);
        self::assertContains('Main plugin file nothing.php does not exist.', $problems);
        self::assertContains('readme.txt is missing.', $problems);
    }

    /**
     * Verifies: php minimum and license.
     * @return void
     */
    public function testPhpMinimumAndLicense(): void
    {
        $info = (new PluginReader())->read(self::FIXTURES . '/mmwp-fixture-plugin', 'mmwp-fixture-plugin');
        $problems = implode("\n", (new PluginValidator())->validate($info, '8.1'));
        self::assertStringContainsString('below the configured minimum 8.1', $problems);
    }

    /**
     * Validate an inline main file + readme.
     *
     * @param string $headers Extra header lines for the main file.
     * @param string $stable  Readme stable tag.
     * @return string Joined problems.
     */
    private function problemsFor(string $headers, string $stable = '1.0.0'): string
    {
        $dir = sys_get_temp_dir() . '/mmwp-val-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/p.php', "<?php\n/**\n * Plugin Name: P\n * Version: 1.0.0\n * Requires at least: 6.0\n * Requires PHP: 7.4\n"
            . " * License: GPL-2.0-or-later\n * Text Domain: p\n" . $headers . " */\n");
        file_put_contents($dir . '/readme.txt', "=== P ===\nStable tag: $stable\nTested up to: 6.8\n");
        $problems = implode("\n", (new PluginValidator())->validate((new PluginReader())->read($dir, 'p')));
        unlink($dir . '/p.php');
        unlink($dir . '/readme.txt');
        rmdir($dir);
        return $problems;
    }

    /**
     * Verifies: Plugin URI equal to Author URI fails, normalised.
     * @return void
     */
    public function testEqualPluginAndAuthorUriFail(): void
    {
        self::assertStringContainsString('must not be the same URL', $this->problemsFor(" * Plugin URI: https://example.com/\n * Author URI: http://www.example.com\n"));
    }

    /**
     * Verifies: different URIs pass.
     * @return void
     */
    public function testDifferentUrisPass(): void
    {
        self::assertSame('', $this->problemsFor(" * Plugin URI: https://example.com/plugin\n * Author URI: https://example.com\n"));
        self::assertSame('', $this->problemsFor(" * Plugin URI: https://example.com\n"));
    }

    /**
     * Verifies: core Tested up to is rejected in the main file, WC tested up to is allowed.
     * @return void
     */
    public function testTestedUpToHeader(): void
    {
        self::assertStringContainsString('"Tested up to" is not allowed', $this->problemsFor(" * Tested up to: 6.8\n"));
        self::assertSame('', $this->problemsFor(" * WC tested up to: 9.0\n"));
    }

    /**
     * Verifies: Version must equal readme Stable tag.
     * @return void
     */
    public function testVersionMustEqualStableTag(): void
    {
        self::assertStringContainsString('Version mismatch', $this->problemsFor('', '1.0.1'));
        self::assertSame('', $this->problemsFor(''));
    }
}
