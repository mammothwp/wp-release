<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Config;

use MammothWP\WPRelease\Free\FreeBuildMode;

/**
 * Fully resolved configuration for one run.
 */
final class Config
{
    /**
     * @param string       $path             Plugin repository root.
     * @param string       $slug             Plugin slug.
     * @param bool         $dryRun           Do not publish anything.
     * @param bool         $debug            Verbose output.
     * @param bool         $force            Bypass the passing-check gate.
     * @param string       $format           table|json.
     * @param bool         $strict           Treat Plugin Check warnings as failures.
     * @param string|null  $phpMin           Minimum acceptable "Requires PHP" header.
     * @param string       $wpVersion        WordPress version for the check site (or "latest").
     * @param list<string> $excludes         Extra forbidden-file patterns.
     * @param string       $db               sqlite|mysql.
     * @param array<string, string> $dbEnv   host/user/pass/name for MySQL.
     * @param bool         $selfTest         Run wp mmwp self-test during check.
     * @param bool         $keep             Keep the temp site.
     * @param bool         $failIfUnapproved Exit 32 when the plugin is not on wordpress.org yet.
     * @param string       $githubOwner      GitHub organisation/user.
     * @param string       $githubRepo       GitHub repository name.
     * @param list<string> $allow            Plugin Check allow-list regexes (WARNINGs only).
     * @param list<string> $deps             wordpress.org slugs installed and activated before the plugin under test.
     * @param FreeBuildMode $freeBuild       MMWP_FREE_BUILD: source of the wordpress.org free zip for plugins with a Pro side.
     * @param bool         $fullBuild        `build --full`: always build the full tree.
     * @param string|null  $zip              `deploy-wporg --zip`: deploy this zip instead of dist/<slug>/.
     * @param bool         $uploadOnly       `deploy-freemius --upload-only`: stop after the upload.
     * @param string|null  $outputDir        Directory that receives dist/ and <slug>.zip (default: the plugin root).
     */
    public function __construct(
        public readonly string $path,
        public readonly string $slug,
        public readonly bool $dryRun = false,
        public readonly bool $debug = false,
        public readonly bool $force = false,
        public readonly string $format = 'table',
        public readonly bool $strict = false,
        public readonly ?string $phpMin = null,
        public readonly string $wpVersion = 'latest',
        public readonly array $excludes = [],
        public readonly string $db = 'sqlite',
        public readonly array $dbEnv = [],
        public readonly bool $selfTest = false,
        public readonly bool $keep = false,
        public readonly bool $failIfUnapproved = false,
        public readonly string $githubOwner = 'mammothwp',
        public readonly string $githubRepo = '',
        public readonly array $allow = [],
        public readonly array $deps = [],
        public readonly FreeBuildMode $freeBuild = FreeBuildMode::Ours,
        public readonly bool $fullBuild = false,
        public readonly ?string $zip = null,
        public readonly bool $uploadOnly = false,
        public readonly ?string $outputDir = null
    ) {
    }

    /**
     * Copy of this configuration for the full build, writing its output below another directory.
     *
     * @param string $outputDir Directory that receives dist/ and <slug>.zip.
     * @return self
     */
    public function forFullBuildIn(string $outputDir): self
    {
        return new self(
            $this->path,
            $this->slug,
            $this->dryRun,
            $this->debug,
            $this->force,
            $this->format,
            $this->strict,
            $this->phpMin,
            $this->wpVersion,
            $this->excludes,
            $this->db,
            $this->dbEnv,
            $this->selfTest,
            $this->keep,
            $this->failIfUnapproved,
            $this->githubOwner,
            $this->githubRepo,
            $this->allow,
            $this->deps,
            $this->freeBuild,
            true,
            $this->zip,
            $this->uploadOnly,
            $outputDir
        );
    }

    /**
     * Absolute path of the built zip.
     *
     * @return string
     */
    public function zipPath(): string
    {
        return ($this->outputDir ?? $this->path) . '/' . $this->slug . '.zip';
    }

    /**
     * Absolute path of the dist directory holding the built plugin.
     *
     * @return string
     */
    public function distDir(): string
    {
        return ($this->outputDir ?? $this->path) . '/dist/' . $this->slug;
    }

    /**
     * Absolute path of the Plugin Check JSON report.
     *
     * @return string
     */
    public function checkJsonPath(): string
    {
        return $this->path . '/plugin-check.json';
    }

    /**
     * GitHub repository name (defaults to the slug).
     *
     * @return string
     */
    public function repoName(): string
    {
        return $this->githubRepo !== '' ? $this->githubRepo : $this->slug;
    }
}
