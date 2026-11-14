<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Free;

use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;

/**
 * Value of MMWP_FREE_BUILD: where the wordpress.org free zip of a plugin with a Pro side comes from.
 */
enum FreeBuildMode: string
{
    /** Our pipeline strips the Pro code and the Freemius SDK (default). */
    case Ours = 'ours';

    /** Freemius generates the free zip from the full upload; `build` stays the full build. */
    case Freemius = 'freemius';

    /**
     * Parse the environment value; unset or empty means "ours".
     *
     * @param string|null $value Raw MMWP_FREE_BUILD value.
     * @return self
     */
    public static function fromEnv(?string $value): self
    {
        $value = strtolower(trim((string) $value));
        if ($value === '') {
            return self::Ours;
        }
        return self::tryFrom($value) ?? throw new ReleaseException(
            sprintf('MMWP_FREE_BUILD must be "ours" or "freemius" (got "%s").', $value),
            ExitCode::CONFIG
        );
    }
}
