<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Command;

use MammothWP\WPRelease\Config\Config;
use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Plugin\PluginReader;
use MammothWP\WPRelease\Plugin\PluginValidator;
use MammothWP\WPRelease\Services;

/**
 * mmwp-release lint-headers: validate the source tree's main file headers and readme.txt without building (for lint:headers).
 */
final class LintHeadersCommand extends AbstractCommand
{
    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        parent::configure();
        $this->setName('lint-headers')->setDescription('Validate plugin headers and readme (Version == Stable tag, Plugin URI != Author URI, no core "Tested up to") without building');
    }

    /**
     * @inheritDoc
     */
    protected function perform(Config $config, Services $services, Reporter $reporter): array
    {
        $info = (new PluginReader())->read($config->path, $config->slug);
        $problems = (new PluginValidator())->validate($info, $config->phpMin);
        if ($problems !== []) {
            throw new ReleaseException("Header lint failed:\n - " . implode("\n - ", $problems), ExitCode::VALIDATION);
        }
        return ['slug' => $config->slug, 'version' => $info->version(), 'status' => 'ok'];
    }
}
