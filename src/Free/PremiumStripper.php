<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Free;

use FilesystemIterator;
use MammothWP\WPRelease\Exception\ExitCode;
use MammothWP\WPRelease\Exception\ReleaseException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Approximates the Freemius free-zip preprocessor on a plugin tree and, for the "ours" build, removes the SDK bootstrap.
 *
 * Removes what Freemius removes from the free zip:
 *  - paths listed in the main file's `@fs_premium_only` header, and files named `*__premium_only.php`;
 *  - functions/methods whose name ends in `__premium_only` (with their docblock);
 *  - `if ( ... __premium_only() ... ) { ... }` blocks (no else branch is supported, as in Freemius);
 *  - `<fs_premium_only>...</fs_premium_only>` blocks in readme.txt (and the `<fs_free_only>` tags are unwrapped).
 *
 * The SDK step replaces the region between `// @mmwp-sdk-begin` and `// @mmwp-sdk-end` in root PHP files and deletes the
 * configured wrapper files.
 */
final class PremiumStripper
{
    private const SUFFIX = ProSideDetector::SUFFIX;

    /**
     * Strip a tree in place (premium paths, premium-only code, readme tags).
     *
     * @param string $dir Plugin root.
     * @return list<string> Human-readable report lines.
     */
    public function strip(string $dir): array
    {
        $report = [];
        foreach (self::premiumPaths($dir) as $path) {
            $this->remove($dir . $path);
            $report[] = 'removed ' . $path;
        }
        foreach ($this->files($dir, '/__premium_only\.php$/') as $file) {
            unlink($file);
            $report[] = 'removed ' . substr($file, strlen($dir));
        }
        foreach ($this->files($dir, '/\.php$/') as $file) {
            $source = (string) file_get_contents($file);
            $stripped = self::stripPhp($source);
            if ($stripped !== $source) {
                file_put_contents($file, $stripped);
                $report[] = 'stripped premium code in ' . substr($file, strlen($dir) + 1);
            }
        }
        $readme = $dir . '/readme.txt';
        if (is_file($readme)) {
            file_put_contents($readme, self::stripReadme((string) file_get_contents($readme)));
        }
        return $report;
    }

    /**
     * Remove the licensing SDK bootstrap from a tree (the "ours" free build only).
     *
     * @param string       $dir         Plugin root.
     * @param string       $replacement Code that replaces the marked region in root PHP files.
     * @param list<string> $delete      Files (relative to the root) deleted with the SDK; empty parent dirs go too.
     * @return list<string> Human-readable report lines.
     */
    public function stripSdk(string $dir, string $replacement = '', array $delete = []): array
    {
        $report = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $stripped = self::stripSdkRegion($source, $replacement);
            if ($stripped !== $source) {
                file_put_contents($file, $stripped);
                $report[] = 'removed the SDK bootstrap from ' . basename($file);
            }
        }
        foreach ($delete as $relative) {
            $path = $dir . '/' . ltrim($relative, '/');
            if (!is_file($path)) {
                continue;
            }
            unlink($path);
            $report[] = 'removed /' . ltrim($relative, '/');
            $this->removeEmptyParents(dirname($path), $dir);
        }
        return $report;
    }

    /**
     * Replace the region between the SDK markers by $replacement (unchanged source when it has no markers).
     *
     * @param string $source      PHP source.
     * @param string $replacement Replacement code (may be empty; a trailing newline is added when missing).
     * @return string
     */
    public static function stripSdkRegion(string $source, string $replacement = ''): string
    {
        if ($replacement !== '' && !str_ends_with($replacement, "\n")) {
            $replacement .= "\n";
        }
        return preg_replace_callback(
            '#^// @mmwp-sdk-begin\n.*?^// @mmwp-sdk-end\n#ms',
            static fn (): string => $replacement,
            $source
        ) ?? $source;
    }

    /**
     * Paths from the `@fs_premium_only` header of the main plugin file(s).
     *
     * @param string $dir Plugin root.
     * @return list<string> Paths with a leading slash and no trailing slash.
     */
    public static function premiumPaths(string $dir): array
    {
        $paths = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $head = (string) file_get_contents($file, false, null, 0, 8192);
            if (!str_contains($head, 'Plugin Name:') || preg_match('/@fs_premium_only\s+([^\n*]+)/', $head, $m) !== 1) {
                continue;
            }
            foreach (explode(',', $m[1]) as $path) {
                $path = '/' . ltrim(trim($path), '/');
                if ($path !== '/') {
                    $paths[] = rtrim($path, '/');
                }
            }
        }
        return $paths;
    }

    /**
     * Remove premium-only functions and if-blocks from PHP source.
     *
     * @param string $source PHP source.
     * @return string Source without premium-only code.
     */
    public static function stripPhp(string $source): string
    {
        if (!str_contains($source, self::SUFFIX)) {
            return $source;
        }

        $tokens = token_get_all($source);
        $drop   = [];
        $count  = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (isset($drop[$i])) {
                continue;
            }
            $range = null;
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_FUNCTION) {
                $range = self::functionRange($tokens, $i);
            } elseif (is_array($tokens[$i]) && $tokens[$i][0] === T_IF) {
                $range = self::ifRange($tokens, $i);
            }
            if ($range !== null) {
                for ($j = $range[0]; $j <= $range[1]; $j++) {
                    $drop[$j] = true;
                }
                $i = $range[1];
            }
        }

        $out = '';
        foreach ($tokens as $i => $token) {
            if (!isset($drop[$i])) {
                $out .= is_array($token) ? $token[1] : $token;
            }
        }

        return preg_replace("/\n[ \t]*\n([ \t]*\n)+/", "\n\n", $out) ?? $out;
    }

    /**
     * Token range of a `function name__premium_only(...) {...}` declaration with modifiers and docblock.
     *
     * @param array<int, mixed> $tokens Tokens.
     * @param int   $at     Index of T_FUNCTION.
     * @return int[]|null [first, last] or null when the function is not premium-only.
     */
    private static function functionRange(array $tokens, int $at): ?array
    {
        $name = self::nextSignificant($tokens, $at + 1);
        if ($name === null || !is_array($tokens[$name]) || $tokens[$name][0] !== T_STRING || !str_ends_with($tokens[$name][1], self::SUFFIX)) {
            return null;
        }

        $open = self::findChar($tokens, $name, '{');
        if ($open === null) {
            return null;
        }
        $close = self::matchingBrace($tokens, $open);

        $first = $at;
        for ($k = $at - 1; $k >= 0; $k--) {
            $t = $tokens[$k];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_FINAL, T_ABSTRACT], true)) {
                $first = $k;
                continue;
            }
            if (is_array($t) && $t[0] === T_DOC_COMMENT) {
                $first = $k;
            }
            break;
        }
        // Keep the whitespace that indents whatever precedes: start at the first non-whitespace token.
        while ($first < $at && is_array($tokens[$first]) && $tokens[$first][0] === T_WHITESPACE) {
            $first++;
        }

        return [$first, $close];
    }

    /**
     * Token range of an `if ( ...__premium_only... ) { ... }` block.
     *
     * @param array<int, mixed> $tokens Tokens.
     * @param int   $at     Index of T_IF.
     * @return int[]|null [first, last] or null when the condition has no premium-only call.
     */
    private static function ifRange(array $tokens, int $at): ?array
    {
        $openParen = self::findChar($tokens, $at, '(');
        if ($openParen === null) {
            return null;
        }
        $depth = 0;
        $closeParen = null;
        $premium = false;
        for ($k = $openParen; $k < count($tokens); $k++) {
            $t = $tokens[$k];
            if ($t === '(') {
                $depth++;
            } elseif ($t === ')') {
                $depth--;
                if ($depth === 0) {
                    $closeParen = $k;
                    break;
                }
            } elseif (is_array($t) && $t[0] === T_STRING && str_ends_with($t[1], self::SUFFIX)) {
                $premium = true;
            }
        }
        if (!$premium || $closeParen === null) {
            return null;
        }

        $open = self::nextSignificant($tokens, $closeParen + 1);
        if ($open === null || $tokens[$open] !== '{') {
            return null; // single-statement ifs are not supported by Freemius either
        }

        return [$at, self::matchingBrace($tokens, $open)];
    }

    /**
     * Index of the next token that is not whitespace or a comment.
     *
     * @param array<int, mixed> $tokens Tokens.
     * @param int   $from   Start index.
     * @return int|null
     */
    private static function nextSignificant(array $tokens, int $from): ?int
    {
        for ($k = $from; $k < count($tokens); $k++) {
            if (!is_array($tokens[$k]) || !in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $k;
            }
        }

        return null;
    }

    /**
     * Index of the next single-character token.
     *
     * @param array<int, mixed> $tokens Tokens.
     * @param int    $from   Start index.
     * @param string $char   Character.
     * @return int|null
     */
    private static function findChar(array $tokens, int $from, string $char): ?int
    {
        for ($k = $from; $k < count($tokens); $k++) {
            if ($tokens[$k] === $char) {
                return $k;
            }
        }

        return null;
    }

    /**
     * Index of the brace that closes the one at $open.
     *
     * @param array<int, mixed> $tokens Tokens.
     * @param int   $open   Index of the opening brace.
     * @return int
     */
    private static function matchingBrace(array $tokens, int $open): int
    {
        $depth = 0;
        for ($k = $open; $k < count($tokens); $k++) {
            $t = $tokens[$k];
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($t === '}') {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }

        throw new ReleaseException('Unbalanced braces in a premium-only block.', ExitCode::BUILD);
    }

    /**
     * readme.txt as the free zip gets it: premium-only blocks removed, free-only tags unwrapped.
     *
     * @param string $readme readme.txt contents.
     * @return string
     */
    public static function stripReadme(string $readme): string
    {
        $readme = preg_replace('#<fs_premium_only>.*?</fs_premium_only>\s*#s', '', $readme) ?? $readme;

        return str_replace(['<fs_free_only>', '</fs_free_only>'], '', $readme);
    }

    /**
     * Files under a directory matching a pattern, vendor/ excluded.
     *
     * @param string $dir     Root.
     * @param string $pattern PCRE for the full path.
     * @return list<string>
     */
    private function files(string $dir, string $pattern): array
    {
        $found = [];
        if (!is_dir($dir)) {
            return $found;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && preg_match($pattern, $file->getPathname()) === 1 && !str_contains($file->getPathname(), '/vendor/')) {
                $found[] = $file->getPathname();
            }
        }
        sort($found);
        return $found;
    }

    /**
     * Delete a file or directory tree.
     *
     * @param string $path Path.
     * @return void
     */
    private function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }

    /**
     * Remove $dir and its parents while they are empty, never going above $root.
     *
     * @param string $dir  Directory to start from.
     * @param string $root Plugin root (kept).
     * @return void
     */
    private function removeEmptyParents(string $dir, string $root): void
    {
        while ($dir !== $root && str_starts_with($dir, $root . '/') && is_dir($dir) && count(scandir($dir) ?: []) <= 2) {
            rmdir($dir);
            $dir = dirname($dir);
        }
    }
}
