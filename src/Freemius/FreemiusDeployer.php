<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Freemius;

use Closure;
use MammothWP\WPRelease\Build\Builder;
use MammothWP\WPRelease\Build\StageFiles;
use MammothWP\WPRelease\Config\Config;
use MammothWP\WPRelease\Config\DependencyList;
use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use MammothWP\WPRelease\Free\FreeConfig;
use MammothWP\WPRelease\Http\HttpResponse;
use MammothWP\WPRelease\Output\Reporter;
use MammothWP\WPRelease\Process\CommandRunner;
use Symfony\Component\Filesystem\Filesystem;

/**
 * deploy-freemius: build the FULL release tree (as `build --full`) in a clean temp dir, add the generated Freemius config
 * file, guard the zip, upload it (creating a PENDING version only; the release endpoint is never called), write the dotenv
 * file, and unless upload-only download Freemius's free zip and run the strict check on it.
 *
 * Environment: MMWP_FREEMIUS_PRODUCT_ID, MMWP_FREEMIUS_PUBLIC_KEY, MMWP_FREEMIUS_SECRET_KEY (not needed for --dry-run, never
 * printed), optional MMWP_FREEMIUS_API, MMWP_FREEMIUS_UPLOAD_VERSION, MMWP_BROWSER_DEPS, CI_PROJECT_DIR.
 */
class FreemiusDeployer
{
    public const DEFAULT_API = 'https://api.freemius.com/v1';

    /**
     * @param Builder                                       $builder    Builder (full build).
     * @param CommandRunner                                 $runner     Process wrapper (zip, unzip).
     * @param Reporter                                      $reporter   Logger.
     * @param array<string, string>                         $env        Environment.
     * @param Closure(string, string, string): FreemiusApi  $apiFactory Creates the API client from base URL, product id, secret.
     * @param Closure(Config): void                         $checker    Strict Plugin Check on a config pointing at the free zip.
     * @param UploadZipGuard                                $guard      Upload zip guard.
     * @param StageFiles                                    $stageFiles Tracked-file lister (the guard's expected list).
     * @param Filesystem                                    $fs         Filesystem helper.
     * @param FreemiusEnvWriter                             $envWriter  Dotenv writer.
     */
    public function __construct(
        private readonly Builder $builder,
        private readonly CommandRunner $runner,
        private readonly Reporter $reporter,
        private readonly array $env,
        private readonly Closure $apiFactory,
        private readonly Closure $checker,
        private readonly UploadZipGuard $guard = new UploadZipGuard(),
        private readonly StageFiles $stageFiles = new StageFiles(),
        private readonly Filesystem $fs = new Filesystem(),
        private readonly FreemiusEnvWriter $envWriter = new FreemiusEnvWriter()
    ) {
    }

    /**
     * Run the deploy.
     *
     * @param Config $config Run configuration.
     * @return array<string, mixed> Result data.
     */
    public function deploy(Config $config): array
    {
        $secret = $this->env['MMWP_FREEMIUS_SECRET_KEY'] ?? '';
        $this->reporter->addSecret($secret);
        $free = FreeConfig::load($config->path);
        $inputs = $this->inputs($config, $free);
        $work = $config->path . '/.scratch/freemius';
        $this->fs->remove($work);
        $this->fs->mkdir($work);
        $zip = $this->buildUploadZip($config, $free, $inputs, $work);
        $base = ['slug' => $config->slug, 'upload_zip' => $zip];
        if ($config->dryRun) {
            $this->reporter->info('Dry run: not uploading.');
            return [...$base, 'status' => 'dry-run'];
        }
        $api = ($this->apiFactory)($inputs['api'], $inputs['product_id'], $secret);
        $tag = $this->upload($config, $api, $zip, $secret);
        $result = [...$base, 'status' => 'uploaded', 'tag_id' => $tag->id, 'tag_version' => $tag->version, 'release_mode' => $tag->releaseMode];
        if ($config->uploadOnly) {
            $this->reporter->info('Upload only: left as a non-released version. Release it manually in the Freemius dashboard when ready.');
            return $result;
        }
        return [...$result, 'free_zip' => $this->checkFreeZip($config, $api, $tag, $work), 'status' => 'checked'];
    }

    /**
     * Validate the environment and the plugin config.
     *
     * @param Config     $config Config.
     * @param FreeConfig $free   Plugin settings.
     * @return array{product_id: string, public_key: string, api: string, version: string}
     */
    private function inputs(Config $config, FreeConfig $free): array
    {
        foreach (['MMWP_FREEMIUS_PRODUCT_ID', 'MMWP_FREEMIUS_PUBLIC_KEY'] as $name) {
            if (($this->env[$name] ?? '') === '') {
                throw new ReleaseException($name . ' is not set.', ExitCode::CONFIG);
            }
        }
        if (!$config->dryRun && ($this->env['MMWP_FREEMIUS_SECRET_KEY'] ?? '') === '') {
            throw new ReleaseException('MMWP_FREEMIUS_SECRET_KEY is not set.', ExitCode::CONFIG);
        }
        if (!isset($free->fsConstants['id'], $free->fsConstants['public_key'])) {
            throw new ReleaseException(
                sprintf('%s (or composer.json extra.mmwp-release.free) must define freemius.constants.id and freemius.constants.public_key.', FreeConfig::FILE),
                ExitCode::CONFIG
            );
        }
        $id = $this->env['MMWP_FREEMIUS_PRODUCT_ID'];
        $key = $this->env['MMWP_FREEMIUS_PUBLIC_KEY'];
        $version = $this->env['MMWP_FREEMIUS_UPLOAD_VERSION'] ?? '';
        // They end up in PHP source: accept only the shapes Freemius issues.
        $this->assertShape(preg_match('/^[0-9]+$/', $id) === 1, 'MMWP_FREEMIUS_PRODUCT_ID must be numeric.');
        $this->assertShape(preg_match('/^[A-Za-z0-9_]+$/', $key) === 1, 'MMWP_FREEMIUS_PUBLIC_KEY has unexpected characters.');
        $this->assertShape(
            $version === '' || preg_match('/^[0-9]+\.[0-9]+(\.[0-9]+)?(-(alpha|beta|rc)(\.[0-9]+)?)?$/', $version) === 1,
            'MMWP_FREEMIUS_UPLOAD_VERSION must look like 2.0.0, 2.0.0-beta or 2.0.0-rc.1.'
        );
        $api = rtrim($this->env['MMWP_FREEMIUS_API'] ?? '', '/');
        $api = $api === '' ? self::DEFAULT_API : $api;
        $this->assertShape(preg_match('#^https?://[^\s]+$#', $api) === 1, 'MMWP_FREEMIUS_API must be an http(s) URL.');
        return ['product_id' => $id, 'public_key' => $key, 'api' => $api, 'version' => $version];
    }

    /**
     * Throw a config error unless the condition holds.
     *
     * @param bool   $ok      Condition.
     * @param string $message Message.
     * @return void
     */
    private function assertShape(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new ReleaseException($message, ExitCode::CONFIG);
        }
    }

    /**
     * Full build in a clean dir + generated config + optional version override, zipped and guarded.
     *
     * @param Config                $config Config.
     * @param FreeConfig            $free   Plugin settings.
     * @param array<string, string> $inputs Validated inputs.
     * @param string                $work   Work dir.
     * @return string Upload zip path.
     */
    private function buildUploadZip(Config $config, FreeConfig $free, array $inputs, string $work): string
    {
        $this->reporter->info('== stage the release build (full tree: tracked files, .distignore, production vendor/)');
        $built = $this->builder->build($config->forFullBuildIn($work . '/build'));
        $root = $work . '/stage';
        $stage = $root . '/' . $config->slug;
        $this->fs->mirror($built->distDir, $stage);
        $this->writeConfigFile($stage, $free, $inputs);
        if ($inputs['version'] !== '') {
            $this->overrideVersion($stage, $config->slug, $inputs['version']);
        }
        $zip = $work . '/' . $config->slug . '-upload.zip';
        $this->runner->mustRun(['zip', '-qr', $zip, $config->slug], ExitCode::BUILD, $root);
        $this->guardZip($config, $free, $zip);
        $this->reporter->info('Upload zip: ' . $zip);
        return $zip;
    }

    /**
     * Write the generated config file (zip only, never committed).
     *
     * @param string                $stage  Staged plugin folder.
     * @param FreeConfig            $free   Plugin settings.
     * @param array<string, string> $inputs Validated inputs.
     * @return void
     */
    private function writeConfigFile(string $stage, FreeConfig $free, array $inputs): void
    {
        $idName = $free->fsConstants['id'] ?? '';
        $keyName = $free->fsConstants['public_key'] ?? '';
        $php = "<?php\n// Generated by mmwp-release deploy-freemius for the Freemius upload. Not part of the repository.\n"
            . "defined( 'ABSPATH' ) || exit;\n"
            . sprintf("defined( '%s' ) || define( '%s', '%s' );\n", $idName, $idName, $inputs['product_id'])
            . sprintf("defined( '%s' ) || define( '%s', '%s' );\n", $keyName, $keyName, $inputs['public_key']);
        file_put_contents($stage . '/' . $free->fsConfigFile, $php);
    }

    /**
     * Set Version / Stable tag inside the upload zip only.
     *
     * @param string $stage   Staged plugin folder.
     * @param string $slug    Slug.
     * @param string $version New version.
     * @return void
     */
    private function overrideVersion(string $stage, string $slug, string $version): void
    {
        $this->replaceLine($stage . '/' . $slug . '.php', '/^([ \t]*\*[ \t]*Version:[ \t]*).*$/m', $version, 'Version in the plugin header');
        $this->replaceLine($stage . '/readme.txt', '/^(Stable tag:[ \t]*).*$/mi', $version, 'Stable tag in readme.txt');
    }

    /**
     * Replace the value of one header line; fail when the line is missing.
     *
     * @param string $file    File.
     * @param string $pattern Pattern with the label in group 1.
     * @param string $version Value.
     * @param string $what    Description for the error.
     * @return void
     */
    private function replaceLine(string $file, string $pattern, string $version, string $what): void
    {
        $count = 0;
        $out = preg_replace_callback($pattern, static fn (array $m): string => $m[1] . $version, (string) @file_get_contents($file), 1, $count);
        if ($out === null || $count !== 1) {
            throw new ReleaseException('Could not set ' . $what . '.', ExitCode::BUILD);
        }
        file_put_contents($file, $out);
    }

    /**
     * Fail when the upload zip holds anything but the release build.
     *
     * @param Config     $config Config.
     * @param FreeConfig $free   Plugin settings.
     * @param string     $zip    Upload zip.
     * @return void
     */
    private function guardZip(Config $config, FreeConfig $free, string $zip): void
    {
        $listing = $this->runner->mustRun(['unzip', '-Z1', $zip], ExitCode::BUILD)->stdout;
        $entries = [];
        foreach (explode("\n", $listing) as $line) {
            $path = preg_replace('#^[^/]*/#', '', $line) ?? '';
            if ($path !== '' && !str_ends_with($line, '/')) {
                $entries[] = $path;
            }
        }
        $problems = $this->guard->problems($entries, $this->stageFiles->tracked($this->runner, $config->path), $free->fsConfigFile);
        if ($problems !== []) {
            throw new ReleaseException("Upload zip contains files that must not ship:\n  " . implode("\n  ", $problems), ExitCode::VALIDATION);
        }
        $this->reporter->info(sprintf('Upload zip guard: %d files, all in the release build.', count($entries)));
    }

    /**
     * Upload the zip and return the pending tag; the dotenv file is written only after a successful upload.
     *
     * @param Config       $config Config.
     * @param FreemiusApi  $api    API client.
     * @param string       $zip    Upload zip.
     * @param string       $secret Token (masked from messages).
     * @return FreemiusTag
     */
    private function upload(Config $config, FreemiusApi $api, string $zip, string $secret): FreemiusTag
    {
        $envFile = (($this->env['CI_PROJECT_DIR'] ?? '') !== '' ? $this->env['CI_PROJECT_DIR'] : $config->path) . '/freemius.env';
        $this->fs->remove($envFile); // never leave a stale tag id from an earlier run
        $this->reporter->info('== upload to Freemius (creates a pending version)');
        $response = $api->upload($zip);
        if (!$response->isSuccess()) {
            throw new ReleaseException(
                $this->describeFailure($response, $secret)
                . ' If Freemius rejected a version that already exists, delete the unreleased version in the Freemius dashboard or bump MMWP_FREEMIUS_UPLOAD_VERSION.',
                ExitCode::FREEMIUS
            );
        }
        $tag = FreemiusTag::fromJson($response->body);
        if (!$tag->isValid()) {
            throw new ReleaseException('Freemius did not return a version id.', ExitCode::FREEMIUS);
        }
        $this->envWriter->write($tag, $envFile);
        $this->reporter->info(sprintf('Uploaded version %s (tag %d), release_mode: %s. Wrote %s.', $tag->version, $tag->id, $tag->releaseMode, $envFile));
        if (!$tag->isPending()) {
            throw new ReleaseException(sprintf("Unexpected release_mode '%s': check the Freemius dashboard now.", $tag->releaseMode), ExitCode::FREEMIUS);
        }
        return $tag;
    }

    /**
     * Download Freemius's free zip, test it and run the strict check on it.
     *
     * @param Config      $config Config.
     * @param FreemiusApi $api    API client.
     * @param FreemiusTag $tag    Uploaded tag.
     * @param string      $work   Work dir.
     * @return string Free zip path.
     */
    private function checkFreeZip(Config $config, FreemiusApi $api, FreemiusTag $tag, string $work): string
    {
        $this->reporter->info('== download the generated FREE zip');
        $dir = $work . '/free';
        $this->fs->mkdir($dir);
        $zip = $dir . '/' . $config->slug . '.zip';
        $response = $api->downloadFreeZip($tag->id, $zip);
        if ($response->status !== 200) {
            throw new ReleaseException($this->describeFailure($response, $this->env['MMWP_FREEMIUS_SECRET_KEY'] ?? ''), ExitCode::FREEMIUS);
        }
        $this->runner->mustRun(['unzip', '-tq', $zip], ExitCode::FREEMIUS);
        $this->reporter->info('== Plugin Check (strict) on the Freemius free zip');
        $deps = DependencyList::parse($this->env['MMWP_BROWSER_DEPS'] ?? null);
        $strict = new Config(
            $dir,
            $config->slug,
            debug: $config->debug,
            format: $config->format,
            strict: true,
            wpVersion: $config->wpVersion,
            db: $config->db,
            dbEnv: $config->dbEnv,
            allow: $config->allow,
            deps: $deps
        );
        ($this->checker)($strict);
        return $zip;
    }

    /**
     * Error text for a failed API call: status and the (truncated, masked) answer; never request headers.
     *
     * @param HttpResponse $response Response.
     * @param string       $secret   Token.
     * @return string
     */
    private function describeFailure(HttpResponse $response, string $secret): string
    {
        $body = substr($response->body, 0, 4000);
        $body = $secret === '' ? $body : str_replace($secret, '***', $body);
        return $response->status === 0
            ? 'curl failed before an HTTP answer arrived.'
            : sprintf('Freemius answered HTTP %d. Response body: %s', $response->status, $body);
    }
}
