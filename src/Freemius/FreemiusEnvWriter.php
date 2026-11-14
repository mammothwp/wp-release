<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Freemius;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;

/**
 * Writes the dotenv artifact that hands the uploaded Freemius tag to later jobs. Freemius does not list pending versions,
 * so a later job cannot discover the tag itself. No secrets are written.
 */
final class FreemiusEnvWriter
{
    /**
     * Exact file contents for a tag.
     *
     * @param FreemiusTag $tag Uploaded tag.
     * @return string
     */
    public function contents(FreemiusTag $tag): string
    {
        return sprintf("MMWP_FREEMIUS_TAG_ID=%d\nMMWP_FREEMIUS_TAG_VERSION=%s\n", $tag->id, $tag->version);
    }

    /**
     * Write the file; nothing is written when the tag has no positive id.
     *
     * @param FreemiusTag $tag  Uploaded tag.
     * @param string      $file Output file.
     * @return void
     */
    public function write(FreemiusTag $tag, string $file): void
    {
        if (!$tag->isValid()) {
            throw new ReleaseException(sprintf('No numeric Freemius tag id: not writing %s.', $file), ExitCode::FREEMIUS);
        }
        file_put_contents($file, $this->contents($tag));
    }
}
