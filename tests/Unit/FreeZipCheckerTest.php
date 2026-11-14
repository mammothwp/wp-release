<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Free\FreeConfig;
use MammothWP\WPRelease\Free\FreeZipChecker;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Process\Runner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * The free-zip leak check (`mmwp-release check-free`): built-in rules, plugin rules, allow-list and config formats.
 */
final class FreeZipCheckerTest extends TestCase
{
    private const SLUG = 'my-plugin';

    private string $dir = '';

    /**
     * Set up.
     * @return void
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mmwp-fz-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    /**
     * Tear down.
     * @return void
     */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * Verifies: a clean tree passes, also with the built-in rules only.
     * @return void
     */
    public function testCleanTreePasses(): void
    {
        self::assertSame([], $this->check([]));
    }

    /**
     * Leaks the built-in rules catch.
     *
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function leaks(): array
    {
        return [
            'sdk folder' => [['vendor/freemius/wordpress-sdk/start.php' => '<?php'], 'vendor/freemius'],
            'sdk in autoload' => [['vendor/composer/autoload_files.php' => "<?php\n'/freemius/wordpress-sdk/start.php'"], 'Freemius SDK reference in vendor/composer/autoload_files.php'],
            'sdk in composer.json' => [['composer.json' => '{"require":{"freemius/wordpress-sdk":"^2"}}'], 'Freemius SDK reference in composer.json'],
            'freemius config' => [['freemius-config.php' => '<?php'], 'freemius-config.php'],
            'premium path left' => [['src/Pro/Module.php' => '<?php'], 'Pro file in the free zip: src/Pro'],
            'premium file left' => [['src/x__premium_only.php' => '<?php'], 'Pro file in the free zip: src/x__premium_only.php'],
            'premium symbol' => [['src/Plugin.php' => "<?php\nfoo__premium_only();"], '__premium_only in src/Plugin.php'],
            'fs_dynamic_init' => [['src/Boot.php' => "<?php\nfs_dynamic_init([]);"], 'Freemius identifier in src/Boot.php'],
            'freemius any case' => [['my-plugin.php' => "<?php\n// FreeMius\n"], 'Freemius identifier in my-plugin.php'],
            'wordpress-sdk path' => [['src/Boot.php' => "<?php\nrequire 'vendor/x/wordpress-sdk/start.php';"], 'Freemius identifier in src/Boot.php'],
            'plugin forbid literal' => [['src/Api.php' => "<?php\napply_filters('mp_pro_enabled', false);"], 'mp_pro_enabled in src/Api.php'],
            'plugin forbid regex' => [['src/Api/Rest.php' => "<?php\n\$d['Revenue'] = 1;"], '/revenue/i in src/Api/Rest.php'],
        ];
    }

    /**
     * Verifies: every rule fails the check and names the offending file.
     *
     * @param array<string, string> $files    Extra files.
     * @param string                $expected Text a finding must contain.
     * @return void
     */
    #[DataProvider('leaks')]
    public function testLeakIsReportedWithItsFile(array $files, string $expected): void
    {
        $findings = $this->check($files, new FreeConfig(['mp_pro_enabled', '/revenue/i'], ['/revenue/i' => ['src/Database/']]));
        $matching = array_filter($findings, static fn (string $f): bool => str_contains($f, $expected));
        self::assertNotSame([], $matching, 'Findings: ' . implode(' | ', $findings));
    }

    /**
     * Verifies: allow paths (exact, directory prefix, glob) tolerate only their own pattern; built-in rules are never allowed.
     * @return void
     */
    public function testAllowListIsPerPatternAndNeverCoversBuiltInRules(): void
    {
        $config = new FreeConfig(['/revenue/i', 'secret_flag'], ['/revenue/i' => ['src/Database/', 'src/Repo.php', 'src/Tracker*.php']]);
        $files = [
            'src/Database/Schema.php' => "<?php\n// revenue\n",
            'src/Repo.php' => "<?php\n// REVENUE\n",
            'src/TrackerA.php' => "<?php\n// revenue\n",
            'src/Rest.php' => "<?php\n// revenue and secret_flag\n",
            'src/Database/Leak.php' => "<?php\n// secret_flag and Freemius\n",
        ];
        $findings = $this->check($files, $config);
        sort($findings);
        self::assertSame([
            '/revenue/i in src/Rest.php',
            'Freemius identifier in src/Database/Leak.php',
            'secret_flag in src/Database/Leak.php',
            'secret_flag in src/Rest.php',
        ], $findings);
    }

    /**
     * Verifies: vendor/ PHP and non-PHP files are not scanned for plugin patterns.
     * @return void
     */
    public function testVendorAndNonPhpAreNotScanned(): void
    {
        $config = new FreeConfig(['/revenue/i']);
        $findings = $this->check(['vendor/acme/lib/Lib.php' => "<?php\n// revenue freemius\n", 'readme.txt' => 'revenue Freemius'], $config);
        self::assertSame([], $findings);
    }

    /**
     * Verifies: mmwp-free.json and composer.json extra are read; the file wins; bad input is a config error.
     * @return void
     */
    public function testConfigFormats(): void
    {
        self::assertSame([], FreeConfig::load($this->dir)->forbid);

        $free = ['forbid' => ['a'], 'sdk' => ['replacement' => 'X();', 'delete' => ['f.php']]];
        file_put_contents($this->dir . '/composer.json', (string) json_encode(['extra' => ['mmwp-release' => ['free' => $free]]]));
        $fromComposer = FreeConfig::load($this->dir);
        self::assertSame(['a'], $fromComposer->forbid);
        self::assertSame('X();', $fromComposer->sdkReplace);
        self::assertSame(['f.php'], $fromComposer->sdkDelete);

        file_put_contents($this->dir . '/' . FreeConfig::FILE, '{"forbid":["b","/c/i"],"allow":{"b":["src/"]}}');
        $fromFile = FreeConfig::load($this->dir);
        self::assertSame(['b', '/c/i'], $fromFile->forbid);
        self::assertTrue($fromFile->isAllowed('b', 'src/x.php'));
        self::assertFalse($fromFile->isAllowed('b', 'lib/x.php'));
        self::assertFalse($fromFile->isAllowed('/c/i', 'src/x.php'));
    }

    /**
     * Verifies: invalid config is rejected with the config exit code.
     * @return void
     */
    public function testInvalidConfigIsRejected(): void
    {
        foreach ([['/(/i'], ['']] as $forbid) {
            try {
                new FreeConfig($forbid);
                self::fail('Expected a ReleaseException.');
            } catch (ReleaseException $e) {
                self::assertSame(ExitCode::CONFIG, $e->getExitCode());
            }
        }
        $this->expectException(ReleaseException::class);
        new FreeConfig(['a'], ['unknown' => ['x']]);
    }

    /**
     * Verifies: a zip is extracted and checked; a zip with several top folders is refused.
     * @return void
     */
    public function testZipTarget(): void
    {
        $tree = $this->dir . '/zip/' . self::SLUG;
        mkdir($tree . '/src', 0777, true);
        file_put_contents($tree . '/src/A.php', "<?php\n// Freemius\n");
        (new Process(['zip', '-qr', $this->dir . '/a.zip', self::SLUG], $this->dir . '/zip'))->mustRun();
        $runner = new Runner(new Reporter(new BufferedOutput(), new BufferedOutput()));
        self::assertSame(['Freemius identifier in src/A.php'], (new FreeZipChecker())->check($runner, $this->dir . '/a.zip', new FreeConfig()));

        mkdir($this->dir . '/zip/other');
        (new Process(['zip', '-qr', $this->dir . '/b.zip', self::SLUG, 'other'], $this->dir . '/zip'))->mustRun();
        $this->expectException(ReleaseException::class);
        (new FreeZipChecker())->check($runner, $this->dir . '/b.zip', new FreeConfig());
    }

    /**
     * Check a plugin tree made of a clean base plus extra files.
     *
     * @param array<string, string> $files  Extra files.
     * @param FreeConfig|null       $config Rules.
     * @return list<string>
     */
    private function check(array $files, ?FreeConfig $config = null): array
    {
        $files += [
            'my-plugin.php' => "<?php\n/**\n * Plugin Name: x\n * @fs_premium_only /src/Pro/\n */\n",
            'composer.json' => '{"require":{"acme/lib":"^1"}}',
            'vendor/composer/autoload_files.php' => "<?php\nreturn [];\n",
        ];
        foreach ($files as $path => $contents) {
            @mkdir(dirname($this->dir . '/tree/' . $path), 0777, true);
            file_put_contents($this->dir . '/tree/' . $path, $contents);
        }
        return (new FreeZipChecker())->checkDir($this->dir . '/tree', $config ?? new FreeConfig());
    }
}
