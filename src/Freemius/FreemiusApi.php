<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Freemius;

use MammothWP\WPRelease\Http\HttpResponse;

/**
 * The two Freemius API calls `deploy-freemius` needs. Never releases a version.
 */
interface FreemiusApi
{
    /**
     * Upload a zip: creates a pending version.
     *
     * @param string $zip Zip path.
     * @return HttpResponse Answer (body = tag JSON).
     */
    public function upload(string $zip): HttpResponse;

    /**
     * Download the free zip Freemius generated for a version (is_premium=false).
     *
     * @param int    $tagId Tag id.
     * @param string $dest  Destination file.
     * @return HttpResponse Status and, on failure, the error body (the zip body is in $dest).
     */
    public function downloadFreeZip(int $tagId, string $dest): HttpResponse;
}
