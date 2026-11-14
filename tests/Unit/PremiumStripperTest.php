<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Free\FreeBuildMode;
use MammothWP\WPRelease\Free\PremiumStripper;
use MammothWP\WPRelease\Free\ProSideDetector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Pro-side detection and the Freemius-style premium-only stripping.
 */
final class PremiumStripperTest extends TestCase
{
    private string $dir = '';

    /**
     * Set up.
     * @return void
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mmwp-ps-' . bin2hex(random_bytes(4));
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
     * Verifies: a plain plugin has no Pro side.
     * @return void
     */
    public function testPlainPluginHasNoProSide(): void
    {
        $this->write('p.php', "<?php\n/**\n * Plugin Name: P\n */\n");
        $this->write('vendor/x/y.php', "<?php\nfunction a__premium_only() {}\n");
        $this->write('tests/T.php', "<?php\n// a__premium_only\n");
        $this->write('composer.json', '{"require":{"acme/lib":"*"},"require-dev":{"freemius/wordpress-sdk":"*"}}');
        self::assertFalse((new ProSideDetector())->hasProSide($this->dir));
    }

    /**
     * Verifies: each Pro signal alone is detected.
     * @return void
     */
    public function testEachProSignalIsDetected(): void
    {
        $detector = new ProSideDetector();
        $this->write('p.php', "<?php\n/**\n * Plugin Name: P\n * @fs_premium_only /src/Pro/\n */\n");
        self::assertTrue($detector->hasProSide($this->dir), 'header');
        unlink($this->dir . '/p.php');

        $this->write('src/x__premium_only.php', "<?php\n");
        self::assertTrue($detector->hasProSide($this->dir), 'file name');
        unlink($this->dir . '/src/x__premium_only.php');

        $this->write('src/c.php', "<?php\nclass C { function f__premium_only() {} }\n");
        self::assertTrue($detector->hasProSide($this->dir), 'symbol');
        unlink($this->dir . '/src/c.php');

        $this->write('composer.json', '{"require":{"freemius/wordpress-sdk":"^2"}}');
        self::assertTrue($detector->hasProSide($this->dir), 'composer require');
    }

    /**
     * Verifies: MMWP_FREE_BUILD parsing, default ours, invalid value rejected.
     * @return void
     */
    public function testFreeBuildModeParsing(): void
    {
        self::assertSame(FreeBuildMode::Ours, FreeBuildMode::fromEnv(null));
        self::assertSame(FreeBuildMode::Ours, FreeBuildMode::fromEnv(''));
        self::assertSame(FreeBuildMode::Ours, FreeBuildMode::fromEnv('OURS'));
        self::assertSame(FreeBuildMode::Freemius, FreeBuildMode::fromEnv(' freemius '));
        $this->expectException(ReleaseException::class);
        FreeBuildMode::fromEnv('both');
    }

    /**
     * Verifies: the header lists the premium paths, tolerating spaces and missing slashes.
     * @return void
     */
    public function testPremiumPathsFromHeader(): void
    {
        $this->write('p.php', "<?php\n/**\n * Plugin Name: P\n * @fs_premium_only /src/Pro/, templates , /build/a.js\n * @package P\n */\n");
        $this->write('other.php', "<?php\n// @fs_premium_only /ignored/\n");
        self::assertSame(['/src/Pro', '/templates', '/build/a.js'], PremiumStripper::premiumPaths($this->dir));
    }

    /**
     * Verifies: strip removes paths, *__premium_only files, functions, methods with docblocks and if-blocks.
     * @return void
     */
    public function testStripRemovesPremiumCode(): void
    {
        $this->write('p.php', "<?php\n/**\n * Plugin Name: P\n * @fs_premium_only /src/Pro/, /pro.php\n */\n");
        $this->write('src/Pro/A.php', "<?php\n");
        $this->write('pro.php', "<?php\n");
        $this->write('src/b__premium_only.php', "<?php\n");
        $this->write('vendor/v/b__premium_only.php', "<?php\n");
        $this->write('src/C.php', <<<'PHP'
<?php
class C
{
    /**
     * Pro method.
     */
    public static function go__premium_only( $a ) { if ($a) { return '}'; } return 1; }

    public function keep() {
        if ( $this->is_pro__premium_only() && true ) {
            echo "{$x}";
        }
        return 'free';
    }
}
function top__premium_only() {}
PHP);
        $this->write('readme.txt', "A\n<fs_premium_only>\nB\n</fs_premium_only>\n<fs_free_only>C</fs_free_only>\n");
        $report = (new PremiumStripper())->strip($this->dir);
        self::assertFileDoesNotExist($this->dir . '/src/Pro');
        self::assertFileDoesNotExist($this->dir . '/pro.php');
        self::assertFileDoesNotExist($this->dir . '/src/b__premium_only.php');
        self::assertFileExists($this->dir . '/vendor/v/b__premium_only.php', 'vendor/ is never touched');
        $c = (string) file_get_contents($this->dir . '/src/C.php');
        self::assertStringNotContainsString('premium_only', $c);
        self::assertStringNotContainsString('Pro method', $c);
        self::assertStringContainsString("return 'free';", $c);
        self::assertStringContainsString('public function keep()', $c);
        self::assertSame(0, $this->lint($this->dir . '/src/C.php'));
        self::assertSame("A\nC\n", (string) file_get_contents($this->dir . '/readme.txt'));
        self::assertContains('removed /src/Pro', $report);
        self::assertContains('stripped premium code in src/C.php', $report);
    }

    /**
     * Verifies: the SDK region is replaced (or dropped) and the listed wrapper files and their empty folders go.
     * @return void
     */
    public function testStripSdkReplacesRegionAndDeletesFiles(): void
    {
        $source = "<?php\nboot();\n// @mmwp-sdk-begin\nFreemius::init();\n// @mmwp-sdk-end\nafter();\n";
        self::assertSame("<?php\nboot();\nUn::register('a\\b', \$x);\nafter();\n", PremiumStripper::stripSdkRegion($source, "Un::register('a\\b', \$x);"));
        self::assertSame("<?php\nboot();\nafter();\n", PremiumStripper::stripSdkRegion($source));
        self::assertSame("<?php\nno markers\n", PremiumStripper::stripSdkRegion("<?php\nno markers\n", 'x();'));

        $this->write('p.php', $source);
        $this->write('src/Licensing/F.php', '<?php');
        $this->write('src/Licensing/Keep.php', '<?php');
        $this->write('src/Sdk/Only.php', '<?php');
        $report = (new PremiumStripper())->stripSdk($this->dir, 'x();', ['src/Licensing/F.php', 'src/Sdk/Only.php', 'src/missing.php']);
        self::assertFileDoesNotExist($this->dir . '/src/Licensing/F.php');
        self::assertFileExists($this->dir . '/src/Licensing/Keep.php');
        self::assertFileDoesNotExist($this->dir . '/src/Sdk', 'empty folder removed');
        self::assertDirectoryExists($this->dir . '/src');
        self::assertContains('removed the SDK bootstrap from p.php', $report);
    }

    /**
     * Write a file below the temp dir.
     *
     * @param string $path     Relative path.
     * @param string $contents Contents.
     * @return void
     */
    private function write(string $path, string $contents): void
    {
        @mkdir(dirname($this->dir . '/' . $path), 0777, true);
        file_put_contents($this->dir . '/' . $path, $contents);
    }

    /**
     * Exit code of `php -l`.
     *
     * @param string $file File.
     * @return int
     */
    private function lint(string $file): int
    {
        exec('php -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        return $code;
    }
}
