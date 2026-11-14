<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Check\CheckResult;
use MammothWP\WPRelease\Config\Config;
use MammothWP\WPRelease\Config\ConfigLoader;
use MammothWP\WPRelease\Deploy\SvnDeployer;
use MammothWP\WPRelease\Deploy\WporgDeployer;
use MammothWP\WPRelease\Deploy\WporgStatusFetcher;
use MammothWP\WPRelease\Deploy\ZipSource;
use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Http\HttpResponse;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Process\Runner;
use MammothWP\WPRelease\Tests\Support\FakeHttp;
use MammothWP\WPRelease\Tests\Support\FakeRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * deploy-wporg --zip: the zip is validated and extracted, and published instead of dist/<slug>/ (SVN is faked).
 */
final class DeployZipTest extends TestCase
{
    private const SLUG = 'mmwp-fixture-plugin';
    private const BASE = 'https://plugins.svn.wordpress.org/' . self::SLUG . '/';

    private string $root = '';

    /**
     * Set up.
     * @return void
     */
    protected function setUp(): void
    {
        foreach (['zip', 'unzip'] as $tool) {
            if ((new ExecutableFinder())->find($tool) === null) {
                self::markTestSkipped($tool . ' is not available.');
            }
        }
        $this->root = sys_get_temp_dir() . '/mmwp-dz-' . bin2hex(random_bytes(4));
        (new Filesystem())->mirror(__DIR__ . '/../fixtures/mmwp-fixture-plugin', $this->root);
        mkdir($this->root . '/dist/' . self::SLUG, 0777, true);
    }

    /**
     * Tear down.
     * @return void
     */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * Verifies: the zip (not dist/) is what gets rsynced to trunk, tagged with the zip's version; the temp copy is removed.
     * @return void
     */
    public function testZipIsPublishedInsteadOfDist(): void
    {
        $zip = $this->zip(self::SLUG, '3.0.0', '3.0.0');
        [$deployer, $runner] = $this->deployer(200, '2.9.0');
        $result = $deployer->deploy($this->config($zip, dryRun: true), $this->passingCheck('3.0.0'));
        self::assertSame('dry-run', $result['status']);
        self::assertSame('3.0.0', $result['version']);
        $lines = implode("\n", $runner->lines());
        self::assertMatchesRegularExpression('#rsync -a --delete --exclude=\.svn \S*mmwp-zip-\w+/' . self::SLUG . '/ #', $lines);
        self::assertStringNotContainsString($this->root . '/dist/', $lines);
        self::assertStringContainsString('svn cp trunk tags/3.0.0', $lines);
        self::assertSame([], glob(sys_get_temp_dir() . '/mmwp-zip-*') ?: []);
    }

    /**
     * Verifies: idempotency holds for a zip: a version that is already on wordpress.org is a no-op without svn calls.
     * @return void
     */
    public function testAlreadyReleasedZipIsANoOp(): void
    {
        $zip = $this->zip(self::SLUG, '3.0.0', '3.0.0');
        [$deployer, $runner] = $this->deployer(200, '3.0.0');
        $result = $deployer->deploy($this->config($zip), $this->passingCheck('3.0.0'));
        self::assertSame('already-released', $result['status']);
        self::assertSame([], $runner->commands);
    }

    /**
     * Verifies: a zip whose top folder is not the slug is refused before any network or svn call.
     * @return void
     */
    public function testWrongTopFolderIsRefused(): void
    {
        $zip = $this->zip('other-plugin', '3.0.0', '3.0.0');
        [$deployer, $runner] = $this->deployer(200);
        try {
            $deployer->deploy($this->config($zip), $this->passingCheck('3.0.0'));
            self::fail('Expected a ReleaseException.');
        } catch (ReleaseException $e) {
            self::assertSame(ExitCode::VALIDATION, $e->getExitCode());
            self::assertStringContainsString('exactly one top folder "' . self::SLUG . '/"', $e->getMessage());
        }
        self::assertSame([], $runner->commands);
        self::assertSame([], glob(sys_get_temp_dir() . '/mmwp-zip-*') ?: []);
    }

    /**
     * Verifies: header Version and readme Stable tag must match inside the zip.
     * @return void
     */
    public function testVersionMismatchIsRefused(): void
    {
        $zip = $this->zip(self::SLUG, '3.0.0', '2.9.0');
        [$deployer] = $this->deployer(200);
        $this->expectException(ReleaseException::class);
        $this->expectExceptionMessage('header Version 3.0.0 != readme Stable tag 2.9.0');
        $deployer->deploy($this->config($zip), $this->passingCheck('3.0.0'));
    }

    /**
     * Verifies: the passing-check gate still compares against the zip's version.
     * @return void
     */
    public function testGateUsesTheZipVersion(): void
    {
        $zip = $this->zip(self::SLUG, '3.0.0', '3.0.0');
        [$deployer] = $this->deployer(200, '2.0.0');
        $this->expectException(ReleaseException::class);
        $this->expectExceptionCode(ExitCode::DEPLOY_REFUSED);
        $deployer->deploy($this->config($zip), $this->passingCheck('1.2.0'));
    }

    /**
     * Verifies: without --zip the deployer behaves as before (dist/<slug>/ is the source).
     * @return void
     */
    public function testDefaultStillDeploysDist(): void
    {
        [$deployer, $runner] = $this->deployer(200, '1.1.0');
        $deployer->deploy($this->config(null, dryRun: true), $this->passingCheck('1.2.0'));
        self::assertStringContainsString('rsync -a --delete --exclude=.svn ' . $this->root . '/dist/' . self::SLUG . '/', implode("\n", $runner->lines()));
    }

    /**
     * Verifies: --zip is resolved to an absolute path and must exist; MMWP_FREE_BUILD and --full are read.
     * @return void
     */
    public function testConfigLoaderReadsZipFullAndFreeBuild(): void
    {
        $zip = $this->zip(self::SLUG, '3.0.0', '3.0.0');
        $config = (new ConfigLoader())->load(['path' => $this->root, 'zip' => $zip, 'full' => true], ['MMWP_FREE_BUILD' => 'freemius']);
        self::assertSame(realpath($zip), $config->zip);
        self::assertTrue($config->fullBuild);
        self::assertSame('freemius', $config->freeBuild->value);

        $default = (new ConfigLoader())->load(['path' => $this->root], []);
        self::assertNull($default->zip);
        self::assertFalse($default->fullBuild);
        self::assertSame('ours', $default->freeBuild->value);

        $this->expectException(ReleaseException::class);
        $this->expectExceptionCode(ExitCode::CONFIG);
        (new ConfigLoader())->load(['path' => $this->root, 'zip' => $this->root . '/missing.zip'], []);
    }

    /**
     * Verifies: an invalid MMWP_FREE_BUILD fails with the config exit code.
     * @return void
     */
    public function testInvalidFreeBuildValueIsAConfigError(): void
    {
        $this->expectException(ReleaseException::class);
        $this->expectExceptionCode(ExitCode::CONFIG);
        (new ConfigLoader())->load(['path' => $this->root], ['MMWP_FREE_BUILD' => 'nope']);
    }

    /**
     * Build a zip of the fixture plugin under a top folder.
     *
     * @param string $folder  Top folder name.
     * @param string $version Header Version.
     * @param string $stable  readme Stable tag.
     * @return string Zip path.
     */
    private function zip(string $folder, string $version, string $stable): string
    {
        $tree = $this->root . '/zipsrc/' . $folder;
        (new Filesystem())->mirror(__DIR__ . '/../fixtures/mmwp-fixture-plugin', $tree);
        $main = $tree . '/' . self::SLUG . '.php';
        file_put_contents($main, str_replace('Version:           1.2.0', 'Version:           ' . $version, (string) file_get_contents($main)));
        $readme = $tree . '/readme.txt';
        file_put_contents($readme, str_replace('Stable tag: 1.2.0', 'Stable tag: ' . $stable, (string) file_get_contents($readme)));
        $zip = $this->root . '/' . $folder . '.zip';
        (new Process(['zip', '-qr', $zip, $folder], $this->root . '/zipsrc'))->mustRun();
        return $zip;
    }

    /**
     * Deployer with a faked SVN layer and a real unzip.
     *
     * @param int    $baseStatus HTTP status of the SVN base URL.
     * @param string ...$tags    Published tags.
     * @return array{0: WporgDeployer, 1: FakeRunner}
     */
    private function deployer(int $baseStatus, string ...$tags): array
    {
        $listing = '<ul>';
        foreach ($tags as $tag) {
            $listing .= '<li><a href="' . $tag . '/">' . $tag . '/</a></li>';
        }
        $http = new FakeHttp([
            'GET ' . self::BASE => new HttpResponse($baseStatus, '<html></html>'),
            'GET ' . self::BASE . 'tags/' => new HttpResponse(200, $listing . '</ul>'),
        ]);
        $runner = new FakeRunner();
        $reporter = new Reporter(new BufferedOutput(), new BufferedOutput());
        $env = ['WPORG_USERNAME' => 'user', 'WPORG_PASSWORD' => 'pass-word'];
        $zips = new ZipSource(new Runner($reporter));
        return [new WporgDeployer(new WporgStatusFetcher($http), new SvnDeployer($runner, $reporter), $reporter, $env, zips: $zips), $runner];
    }

    /**
     * Passing check for a version.
     *
     * @param string $version Version.
     * @return CheckResult
     */
    private function passingCheck(string $version): CheckResult
    {
        return new CheckResult(self::SLUG, $version, false, []);
    }

    /**
     * Config for the fixture.
     *
     * @param string|null $zip    Zip path.
     * @param bool        $dryRun Dry run.
     * @return Config
     */
    private function config(?string $zip, bool $dryRun = false): Config
    {
        return new Config($this->root, self::SLUG, dryRun: $dryRun, zip: $zip);
    }
}
