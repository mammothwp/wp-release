<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Command;

use MammothWP\WPRelease\Config\Config;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Services;
use Symfony\Component\Console\Input\InputOption;

/**
 * mmwp-release deploy-freemius.
 */
final class DeployFreemiusCommand extends AbstractCommand
{
    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        parent::configure();
        $this->setName('deploy-freemius')
            ->setDescription('Upload the full release build to Freemius as a pending version, then check the free zip Freemius generates')
            ->addOption('upload-only', null, InputOption::VALUE_NONE, 'Stop after the upload: no free-zip download, no Plugin Check (MMWP_FREEMIUS_UPLOAD_ONLY=true)');
    }

    /**
     * @inheritDoc
     */
    protected function perform(Config $config, Services $services, Reporter $reporter): array
    {
        return $services->freemiusDeployer()->deploy($config);
    }
}
