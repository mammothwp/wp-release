<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Freemius;

use MammothWP\WPRelease\Http\HttpResponse;
use MammothWP\WPRelease\Process\CommandRunner;
use Symfony\Component\Filesystem\Filesystem;

/**
 * FreemiusApi over curl. The bearer token is written to a 0600 header file that curl reads with `-H @file`, so it never
 * appears on a command line or in the logged commands; the file is removed right after each call. Redirects are followed
 * with `-L --max-redirs` but never `--location-trusted`, so curl drops the Authorization header when the host changes.
 */
final class CurlFreemiusApi implements FreemiusApi
{
    /** Redirect limit for every call (Freemius answers zip downloads with a 302 to signed storage). */
    public const MAX_REDIRS = 5;

    /**
     * @param CommandRunner $runner    Process wrapper.
     * @param string        $baseUrl   API base URL without trailing slash.
     * @param string        $productId Numeric product id.
     * @param string        $secret    API bearer token.
     * @param Filesystem    $fs        Filesystem helper.
     */
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly string $baseUrl,
        private readonly string $productId,
        private readonly string $secret,
        private readonly Filesystem $fs = new Filesystem()
    ) {
    }

    /**
     * @inheritDoc
     */
    public function upload(string $zip): HttpResponse
    {
        $url = sprintf('%s/products/%s/tags.json', $this->baseUrl, $this->productId);
        return $this->call(['-X', 'POST', '-F', 'file=@' . $zip . ';type=application/zip'], $url, null);
    }

    /**
     * @inheritDoc
     */
    public function downloadFreeZip(int $tagId, string $dest): HttpResponse
    {
        $url = sprintf('%s/products/%s/tags/%d.zip?is_premium=false', $this->baseUrl, $this->productId, $tagId);
        return $this->call([], $url, $dest);
    }

    /**
     * Run curl with the auth header file.
     *
     * @param list<string> $args Extra curl arguments.
     * @param string       $url  URL.
     * @param string|null  $dest File that receives the body; a temp file when null (its content is returned).
     * @return HttpResponse
     */
    private function call(array $args, string $url, ?string $dest): HttpResponse
    {
        $this->runner->requireTool('curl');
        $headers = $this->fs->tempnam(sys_get_temp_dir(), 'mmwp-fsh-');
        $out = $dest ?? $this->fs->tempnam(sys_get_temp_dir(), 'mmwp-fso-');
        try {
            chmod($headers, 0600);
            file_put_contents($headers, 'Authorization: Bearer ' . $this->secret . "\n");
            $result = $this->runner->run(['curl', '-sS', '-L', '--max-redirs', (string) self::MAX_REDIRS, '-o', $out, '-w', '%{http_code}', '-H', '@' . $headers, ...$args, $url]);
            $body = $dest === null || !is_file($out) ? (string) @file_get_contents($out) : (string) file_get_contents($out, false, null, 0, 4000);
            return new HttpResponse($result->isSuccessful() ? (int) $result->stdout : 0, $body);
        } finally {
            $this->fs->remove($dest === null ? [$headers, $out] : [$headers]);
        }
    }
}
