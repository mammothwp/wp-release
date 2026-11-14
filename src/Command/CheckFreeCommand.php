<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Command;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Free\FreeConfig;
use MammothWP\WPRelease\Free\FreeZipChecker;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Process\Runner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * mmwp-release check-free <zip|dir>: leak check of a wordpress.org free build (no Freemius SDK, no Pro code).
 *
 * The plugin's own rules (mmwp-free.json or composer.json `extra.mmwp-release.free`) are read from --path
 * (default: the current directory), not from the zip.
 */
final class CheckFreeCommand extends Command
{
    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('check-free')
            ->setDescription('Fail when a free zip (or plugin folder) contains the Freemius SDK or Pro code')
            ->addArgument('target', InputArgument::REQUIRED, 'Free zip or plugin folder to check')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Plugin repository holding mmwp-free.json (default: current directory)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: table|json', 'table');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $reporter = new Reporter($output, $err, false, (string) $input->getOption('format'));
        try {
            $target = (string) $input->getArgument('target');
            $path = (string) ($input->getOption('path') ?? '');
            $config = FreeConfig::load($path === '' ? (string) getcwd() : $path);
            $findings = (new FreeZipChecker())->check(new Runner($reporter), $target, $config);
            if ($findings !== []) {
                $reporter->info("The free zip is not clean: {$target}\n - " . implode("\n - ", $findings));
                return ExitCode::VALIDATION;
            }
            $reporter->result('check-free', ['target' => $target, 'status' => 'clean', 'findings' => 0]);
            return ExitCode::SUCCESS;
        } catch (ReleaseException $e) {
            $reporter->info('Error: ' . $e->getMessage());
            return $e->getExitCode();
        } catch (Throwable $e) {
            $reporter->info('Unexpected error: ' . $e->getMessage());
            return ExitCode::GENERAL;
        }
    }
}
