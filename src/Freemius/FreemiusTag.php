<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Freemius;

/**
 * The tag (version) Freemius answers an upload with: numeric id, version and release mode, reduced to safe characters.
 */
final class FreemiusTag
{
    /**
     * @param int    $id          Tag id (0 when missing).
     * @param string $version     Sanitised version ("-" when missing).
     * @param string $releaseMode Sanitised release mode ("-" when missing).
     */
    public function __construct(public readonly int $id, public readonly string $version, public readonly string $releaseMode)
    {
    }

    /**
     * Parse a Freemius tag.json body; missing values become 0 / "-", bad JSON gives an empty tag.
     *
     * @param string $json Response body.
     * @return self
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];
        $id = $data['id'] ?? 0;
        return new self(is_numeric($id) ? max(0, (int) $id) : 0, self::token($data['version'] ?? ''), self::token($data['release_mode'] ?? ''));
    }

    /**
     * Whether the answer holds a usable tag id.
     *
     * @return bool
     */
    public function isValid(): bool
    {
        return $this->id > 0;
    }

    /**
     * Whether the release mode is the safe default (`pending` or not reported).
     *
     * @return bool
     */
    public function isPending(): bool
    {
        return $this->releaseMode === 'pending' || $this->releaseMode === '-';
    }

    /**
     * `<id> <version> <release_mode>` followed by a newline.
     *
     * @return string
     */
    public function toLine(): string
    {
        return $this->id . ' ' . $this->version . ' ' . $this->releaseMode . "\n";
    }

    /**
     * Reduce a value to [0-9A-Za-z.+-], or "-" when nothing is left.
     *
     * @param mixed $value Raw JSON value.
     * @return string
     */
    private static function token(mixed $value): string
    {
        $clean = preg_replace('/[^0-9A-Za-z.+-]/', '', is_scalar($value) ? (string) $value : '');
        return ($clean === null || $clean === '') ? '-' : $clean;
    }
}
