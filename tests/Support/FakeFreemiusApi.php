<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Support;

use MammothWP\WPRelease\Freemius\FreemiusApi;
use MammothWP\WPRelease\Http\HttpResponse;

/**
 * Scripted FreemiusApi: records calls; the free-zip download copies a prepared zip.
 */
final class FakeFreemiusApi implements FreemiusApi
{
    /** @var list<string> */
    public array $calls = [];

    /**
     * @param HttpResponse $uploadResponse Answer to upload().
     * @param string|null  $freeZip        Zip copied to the destination on download.
     * @param HttpResponse $downloadStatus Answer to downloadFreeZip().
     */
    public function __construct(
        private readonly HttpResponse $uploadResponse,
        private readonly ?string $freeZip = null,
        private readonly HttpResponse $downloadStatus = new HttpResponse(200)
    ) {
    }

    /**
     * @inheritDoc
     */
    public function upload(string $zip): HttpResponse
    {
        $this->calls[] = 'upload ' . $zip;
        return $this->uploadResponse;
    }

    /**
     * @inheritDoc
     */
    public function downloadFreeZip(int $tagId, string $dest): HttpResponse
    {
        $this->calls[] = 'download ' . $tagId;
        if ($this->freeZip !== null) {
            copy($this->freeZip, $dest);
        }
        return $this->downloadStatus;
    }
}
