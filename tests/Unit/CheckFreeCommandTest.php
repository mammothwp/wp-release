<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Application;
use MammothWP\WPRelease\Exception\ExitCode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `mmwp-release check-free <dir>` reads the plugin rules from --path and sets the exit code.
 */
final class CheckFreeCommandTest extends TestCase
{
    private string $dir = '';

    /**
     * Set up.
     * @return void
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mmwp-cf-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/repo', 0777, true);
        mkdir($this->dir . '/tree/src', 0777, true);
        file_put_contents($this->dir . '/repo/mmwp-free.json', '{"forbid":["/revenue/i"],"allow":{"/revenue/i":["src/Ok.php"]}}');
        file_put_contents($this->dir . '/tree/src/Ok.php', "<?php\n// revenue\n");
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
     * Verifies: a clean tree exits 0; a leak exits 11 and names the file; the plugin rules come from --path.
     * @return void
     */
    public function testExitCodesAndConfigSource(): void
    {
        $tester = new CommandTester((new Application())->find('check-free'));
        self::assertSame(ExitCode::SUCCESS, $tester->execute(['target' => $this->dir . '/tree', '--path' => $this->dir . '/repo']));

        file_put_contents($this->dir . '/tree/src/Bad.php', "<?php\n// Revenue\n");
        self::assertSame(ExitCode::VALIDATION, $tester->execute(['target' => $this->dir . '/tree', '--path' => $this->dir . '/repo'], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('/revenue/i in src/Bad.php', $tester->getErrorOutput());

        self::assertSame(ExitCode::CONFIG, $tester->execute(['target' => $this->dir . '/missing', '--path' => $this->dir . '/repo']));
    }

    /**
     * Verifies: the new options are registered.
     * @return void
     */
    public function testBuildAndDeployOptionsExist(): void
    {
        $app = new Application();
        self::assertTrue($app->find('build')->getDefinition()->hasOption('full'));
        self::assertTrue($app->find('deploy-wporg')->getDefinition()->hasOption('zip'));
    }
}
