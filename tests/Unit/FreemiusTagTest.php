<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Freemius\FreemiusEnvWriter;
use MammothWP\WPRelease\Freemius\FreemiusTag;
use MammothWP\WPRelease\Freemius\UploadZipGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Ported from the Share Checkout scripts: tag parsing, the dotenv writer and the upload zip guard.
 */
final class FreemiusTagTest extends TestCase
{
    private string $dir = '';

    /**
     * Set up.
     * @return void
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mmwp-fst-' . bin2hex(random_bytes(4));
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
     * Verifies: id, version and mode parse, the line is newline-terminated, and a body without trailing newline parses the same.
     * @return void
     */
    public function testParsesIdVersionAndModeWithTrailingNewline(): void
    {
        self::assertSame("169447 2.0.0 pending\n", FreemiusTag::fromJson('{"id":"169447","version":"2.0.0","release_mode":"pending"}' . "\n")->toLine());
        self::assertSame("169447 2.0.0 pending\n", FreemiusTag::fromJson('{"id":169447,"version":"2.0.0","release_mode":"pending"}')->toLine());
    }

    /**
     * Verifies: missing fields and bad JSON fall back to 0 / "-".
     * @return void
     */
    public function testMissingFieldsAndBadJsonFallBack(): void
    {
        self::assertSame("0 - -\n", FreemiusTag::fromJson('{"error":{"code":"x"}}')->toLine());
        self::assertSame("0 - -\n", FreemiusTag::fromJson('not json')->toLine());
        self::assertFalse(FreemiusTag::fromJson('{"id":"abc"}')->isValid());
        self::assertFalse(FreemiusTag::fromJson('{"id":-4}')->isValid());
    }

    /**
     * Verifies: unsafe characters are stripped from version and mode.
     * @return void
     */
    public function testUnsafeCharactersAreStripped(): void
    {
        self::assertSame("5 2.0.0rm-rf pending\n", FreemiusTag::fromJson('{"id":5,"version":"2.0.0; rm -rf","release_mode":"pend ing"}')->toLine());
    }

    /**
     * Verifies: only pending (or unreported) is a safe release mode.
     * @return void
     */
    public function testPendingDetection(): void
    {
        self::assertTrue(FreemiusTag::fromJson('{"id":1,"release_mode":"pending"}')->isPending());
        self::assertTrue(FreemiusTag::fromJson('{"id":1}')->isPending());
        self::assertFalse(FreemiusTag::fromJson('{"id":1,"release_mode":"released"}')->isPending());
    }

    /**
     * Verifies: the env file holds exactly the id and the sanitised version, never other fields.
     * @return void
     */
    public function testEnvWriterWritesExactlyIdAndVersion(): void
    {
        $file = $this->dir . '/freemius.env';
        (new FreemiusEnvWriter())->write(FreemiusTag::fromJson('{"id":"170653","version":"2.0.0","release_mode":"pending","secret_key":"sk_x"}'), $file);
        self::assertSame("MMWP_FREEMIUS_TAG_ID=170653\nMMWP_FREEMIUS_TAG_VERSION=2.0.0\n", file_get_contents($file));
        (new FreemiusEnvWriter())->write(FreemiusTag::fromJson('{"id":5,"version":"2.0.0; rm -rf $(x)"}'), $file);
        self::assertSame("MMWP_FREEMIUS_TAG_ID=5\nMMWP_FREEMIUS_TAG_VERSION=2.0.0rm-rfx\n", file_get_contents($file));
    }

    /**
     * Verifies: no file is written without a numeric id.
     * @return void
     */
    public function testNoFileWithoutANumericId(): void
    {
        $file = $this->dir . '/freemius.env';
        foreach (['{"error":{"code":"duplicate"}}', 'not json', '{"id":"abc"}', '{"id":0}'] as $json) {
            try {
                (new FreemiusEnvWriter())->write(FreemiusTag::fromJson($json), $file);
                self::fail('Expected a ReleaseException.');
            } catch (ReleaseException $e) {
                self::assertSame(ExitCode::FREEMIUS, $e->getExitCode());
            }
            self::assertFileDoesNotExist($file);
        }
    }

    /**
     * Verifies: a clean release tree passes the guard.
     * @return void
     */
    public function testGuardPassesACleanReleaseTree(): void
    {
        $entries = ['plugin.php', 'src/Plugin.php', 'composer.json', 'vendor/autoload.php', 'freemius-config.php'];
        self::assertSame([], (new UploadZipGuard())->problems($entries, ['plugin.php', 'src/Plugin.php', 'composer.json'], 'freemius-config.php'));
    }

    /**
     * Verifies: CI leftovers fail and are named (Plugin Check job 458503).
     * @return void
     */
    public function testGuardNamesCiLeftovers(): void
    {
        $problems = implode("\n", (new UploadZipGuard())->problems(['plugin.php', '.cache/composer/.htaccess', 'browser-report/router.php'], ['plugin.php'], 'freemius-config.php'));
        self::assertStringContainsString('.cache/composer/.htaccess', $problems);
        self::assertStringContainsString('browser-report/router.php', $problems);
    }

    /**
     * Verifies: dev dirs, hidden files (also in vendor/) and unlisted files fail; the config file name is the configured one.
     * @return void
     */
    public function testGuardRejectsDevDirsHiddenAndUnlistedFiles(): void
    {
        $entries = ['plugin.php', 'tests/a.php', 'node_modules/x.js', '.scratch/a', 'vendor/pkg/.gitattributes', 'extra.php', 'freemius-config.php', 'my-fs.php'];
        $problems = implode("\n", (new UploadZipGuard())->problems($entries, ['plugin.php'], 'my-fs.php'));
        foreach (['tests/a.php', 'node_modules/x.js', '.scratch/a', 'vendor/pkg/.gitattributes', 'extra.php', 'freemius-config.php'] as $path) {
            self::assertStringContainsString($path, $problems);
        }
        self::assertStringNotContainsString('my-fs.php', $problems);
        self::assertSame([], (new UploadZipGuard())->problems(['anything.php'], null, 'x.php'), 'no list (no git) skips only the list rule');
    }
}
