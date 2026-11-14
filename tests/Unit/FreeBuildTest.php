<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Build\Builder;
use MammothWP\WPRelease\Config\Config;
use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Free\FreeBuildMode;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Process\Runner;
use MammothWP\WPRelease\Tests\Support\ProPluginFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Real Builder runs: the stripped wordpress.org free zip (MMWP_FREE_BUILD=ours), the full build, and plugins without a Pro side.
 */
final class FreeBuildTest extends TestCase
{
    /** Files of the plain fixture build, as produced before the free build existed. */
    private const NO_PRO_FILES = [
        'composer.json', 'composer.lock', 'inc/A.php', 'mmwp-fixture-plugin.php', 'readme.txt', 'vendor/autoload.php',
        'vendor/composer/ClassLoader.php', 'vendor/composer/InstalledVersions.php', 'vendor/composer/LICENSE',
        'vendor/composer/autoload_classmap.php', 'vendor/composer/autoload_namespaces.php', 'vendor/composer/autoload_psr4.php',
        'vendor/composer/autoload_real.php', 'vendor/composer/autoload_static.php', 'vendor/composer/installed.json', 'vendor/composer/installed.php',
    ];

    private string $work = '';

    /**
     * Set up.
     * @return void
     */
    protected function setUp(): void
    {
        if (!ProPluginFixture::toolsAvailable()) {
            self::markTestSkipped('rsync, zip, unzip and composer are required.');
        }
        $this->work = sys_get_temp_dir() . '/mmwp-fb-' . bin2hex(random_bytes(4));
        mkdir($this->work);
    }

    /**
     * Tear down.
     * @return void
     */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->work);
    }

    /**
     * Verifies: a Pro plugin built with MMWP_FREE_BUILD=ours (default) yields a clean <slug>.zip without Pro code or the SDK.
     * @return void
     */
    public function testOursBuildStripsProCodeAndSdk(): void
    {
        ProPluginFixture::create($this->work);
        $result = $this->build(new Config($this->work, ProPluginFixture::SLUG));
        $entries = $this->entries();
        $prefix = ProPluginFixture::SLUG . '/';
        self::assertSame($this->work . '/' . ProPluginFixture::SLUG . '.zip', $result->zipPath);
        self::assertSame('ours', $result->toArray()['free_build']);
        foreach (['src/Core.php', 'src/Database.php', 'readme.txt', 'composer.json', 'vendor/autoload.php', 'vendor/acme/lib/Lib.php'] as $kept) {
            self::assertContains($prefix . $kept, $entries);
        }
        $removed = ['src/Pro/Module.php', 'src/pro-only.php', 'src/helpers__premium_only.php', 'src/Licensing/Freemius.php'];
        foreach ([...$removed, 'vendor/freemius/wordpress-sdk/start.php', 'freemius-config.php', 'mmwp-free.json', 'composer.lock'] as $gone) {
            self::assertNotContains($prefix . $gone, $entries);
        }
        $main = $this->read('mmwp-pro-fixture.php');
        self::assertStringContainsString('Mmwp\ProFixture\Uninstaller::register(__FILE__, null);', $main);
        self::assertStringNotContainsString('mmwp-sdk', $main);
        self::assertStringNotContainsString('Freemius', $main);
        $core = $this->read('src/Core.php');
        self::assertStringNotContainsString('__premium_only', $core);
        self::assertStringContainsString("return 'free';", $core);
        self::assertStringNotContainsString('Pro-only text', $this->read('readme.txt'));
        self::assertStringContainsString('Free-only text.', $this->read('readme.txt'));
        self::assertStringNotContainsString('freemius', $this->read('composer.json'));
        self::assertStringNotContainsString('freemius', $this->read('vendor/composer/installed.json'));
        self::assertStringContainsString('acme/lib', $this->read('vendor/composer/installed.json'));
        self::assertFileDoesNotExist($this->work . '/dist/' . ProPluginFixture::SLUG . '/vendor/composer/autoload_files.php', 'no file autoload is left once the SDK is removed');
        self::assertFileExists($this->work . '/composer.lock', 'the source tree is untouched');
    }

    /**
     * Verifies: MMWP_FREE_BUILD=freemius and --full build the full tree, exactly like a build without a Pro side detection.
     * @return void
     */
    public function testFreemiusModeAndFullFlagKeepTheFullTree(): void
    {
        ProPluginFixture::create($this->work);
        foreach ([new Config($this->work, ProPluginFixture::SLUG, freeBuild: FreeBuildMode::Freemius), new Config($this->work, ProPluginFixture::SLUG, fullBuild: true)] as $config) {
            $result = $this->build($config);
            $entries = $this->entries();
            $prefix = ProPluginFixture::SLUG . '/';
            self::assertArrayNotHasKey('free_build', $result->toArray());
            self::assertContains($prefix . 'src/Pro/Module.php', $entries);
            self::assertContains($prefix . 'src/Licensing/Freemius.php', $entries);
            self::assertContains($prefix . 'vendor/freemius/wordpress-sdk/start.php', $entries);
            self::assertStringContainsString('@mmwp-sdk-begin', $this->read('mmwp-pro-fixture.php'));
        }
    }

    /**
     * Verifies: the build fails with exit 11 and names the file when the free tree still mentions Freemius.
     * @return void
     */
    public function testOursBuildFailsOnALeak(): void
    {
        ProPluginFixture::create($this->work);
        file_put_contents($this->work . '/src/Leak.php', "<?php\n// uses mmwp_pro_enabled and Freemius\n");
        try {
            $this->build(new Config($this->work, ProPluginFixture::SLUG));
            self::fail('Expected a ReleaseException.');
        } catch (ReleaseException $e) {
            self::assertSame(ExitCode::VALIDATION, $e->getExitCode());
            self::assertStringContainsString('Freemius identifier in src/Leak.php', $e->getMessage());
            self::assertStringContainsString('mmwp_pro_enabled in src/Leak.php', $e->getMessage());
        }
    }

    /**
     * Verifies: a plugin without a Pro side is built identically in every mode (same files, same bytes, same result keys).
     * @return void
     */
    public function testPluginWithoutProSideIsUnchangedInEveryMode(): void
    {
        (new Filesystem())->mirror(__DIR__ . '/../fixtures/mmwp-fixture-plugin', $this->work);
        file_put_contents($this->work . '/composer.json', '{"name":"x/y","autoload":{"classmap":["inc"]}}');
        mkdir($this->work . '/inc');
        file_put_contents($this->work . '/inc/A.php', "<?php\nclass A {}\n");
        $slug = 'mmwp-fixture-plugin';
        $snapshots = [];
        foreach ([[], ['freeBuild' => FreeBuildMode::Freemius], ['fullBuild' => true]] as $options) {
            $result = $this->build(new Config($this->work, $slug, ...$options));
            self::assertSame(['zip', 'version', 'zip_size', 'zip_bytes', 'file_count'], array_keys($result->toArray()));
            $snapshots[] = $this->snapshot($slug);
        }
        self::assertSame($snapshots[0], $snapshots[1]);
        self::assertSame($snapshots[0], $snapshots[2]);
        self::assertSame(self::NO_PRO_FILES, array_keys($snapshots[0]));
    }

    /**
     * Run the builder.
     *
     * @param Config $config Config.
     * @return \MammothWP\WPRelease\Build\BuildResult
     */
    private function build(Config $config): \MammothWP\WPRelease\Build\BuildResult
    {
        $reporter = new Reporter(new BufferedOutput(), new BufferedOutput());
        return (new Builder(new Runner($reporter), $reporter))->build($config);
    }

    /**
     * Zip entries (files only).
     *
     * @return list<string>
     */
    private function entries(): array
    {
        $zip = $this->work . '/' . $this->slugOfZip();
        $out = new Process(['unzip', '-Z1', $zip]);
        $out->mustRun();
        return array_values(array_filter(explode("\n", $out->getOutput()), static fn (string $l): bool => $l !== '' && !str_ends_with($l, '/')));
    }

    /**
     * File name of the single zip in the work dir.
     *
     * @return string
     */
    private function slugOfZip(): string
    {
        return basename((glob($this->work . '/*.zip') ?: [''])[0]);
    }

    /**
     * Contents of a file in the built dist tree.
     *
     * @param string $relative Path inside the plugin folder.
     * @return string
     */
    private function read(string $relative): string
    {
        return (string) file_get_contents($this->work . '/dist/' . basename($this->slugOfZip(), '.zip') . '/' . $relative);
    }

    /**
     * Path => md5 of every file in the built dist tree.
     *
     * @param string $slug Slug.
     * @return array<string, string>
     */
    private function snapshot(string $slug): array
    {
        $base = $this->work . '/dist/' . $slug;
        $map = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $map[substr($file->getPathname(), strlen($base) + 1)] = md5((string) file_get_contents($file->getPathname()));
            }
        }
        ksort($map);
        return $map;
    }
}
