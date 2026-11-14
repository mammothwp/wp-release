<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Free;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Process\CommandRunner;

/**
 * Turns a staged plugin tree into the wordpress.org free tree ("ours" build): no Pro code, no Freemius SDK.
 */
final class FreeStager
{
    /**
     * @param CommandRunner    $runner   Process wrapper (composer).
     * @param Reporter         $reporter Logger.
     * @param ProSideDetector  $detector Detects the SDK requirement.
     * @param PremiumStripper  $stripper Strips premium-only code.
     */
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly Reporter $reporter,
        private readonly ProSideDetector $detector = new ProSideDetector(),
        private readonly PremiumStripper $stripper = new PremiumStripper()
    ) {
    }

    /**
     * Install the free dependencies and strip the staged tree in place.
     *
     * With freemius/wordpress-sdk in composer.json, `composer remove` drops it from composer.json, the lock and Composer's
     * autoload files and installs the remaining packages at their locked versions; otherwise a normal production install runs.
     *
     * @param string     $stage  Staged tree (composer.json / composer.lock already copied in).
     * @param FreeConfig $config Plugin-specific settings.
     * @return void
     */
    public function prepare(string $stage, FreeConfig $config): void
    {
        $this->installDependencies($stage);
        foreach ($this->stripper->strip($stage) as $line) {
            $this->reporter->debug($line);
        }
        foreach ($this->stripper->stripSdk($stage, $config->sdkReplace, $config->sdkDelete) as $line) {
            $this->reporter->debug($line);
        }
        foreach ([FreeConfig::DEFAULT_CONFIG_FILE, $config->fsConfigFile, FreeConfig::FILE] as $file) {
            if (is_file($stage . '/' . $file)) {
                unlink($stage . '/' . $file);
            }
        }
    }

    /**
     * Production install, without the Freemius SDK.
     *
     * @param string $stage Staged tree.
     * @return void
     */
    private function installDependencies(string $stage): void
    {
        if (!is_file($stage . '/composer.json')) {
            return;
        }
        $this->runner->requireTool('composer');
        $flags = ['--no-interaction', '--no-progress', '--optimize-autoloader'];
        $command = $this->detector->requiresSdk($stage)
            ? ['composer', 'remove', 'freemius/wordpress-sdk', '--update-no-dev', ...$flags]
            : ['composer', 'install', '--no-dev', '--prefer-dist', ...$flags];
        $this->runner->mustRun($command, ExitCode::BUILD, $stage);
    }
}
