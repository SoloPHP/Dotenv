<?php

declare(strict_types=1);

namespace Solo\Dotenv\Internal;

use InvalidArgumentException;
use RuntimeException;
use Solo\Dotenv\EnvParser;

/** @internal */
final class EnvFileReader
{
    /**
     * @param list<string> $filenames
     * @return array<string, string>
     */
    public static function read(string $baseDir, array $filenames): array
    {
        $prefix = rtrim($baseDir, '/') . '/';
        // Looking up "." also checks permission to traverse the directory.
        if ($baseDir === '' || !is_dir($prefix . '.')) {
            throw new RuntimeException("Cannot access dotenv directory: $baseDir");
        }

        $values = [];
        foreach ($filenames as $filename) {
            if ($filename === '' || str_contains($filename, "\0")) {
                throw new InvalidArgumentException('Expected a non-empty dotenv filename without null bytes.');
            }

            foreach (self::readFile($prefix . $filename) as $key => $value) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /** @return array<string, string> */
    private static function readFile(string $path): array
    {
        $message = "Cannot read dotenv file: $path";
        if (rtrim($path, '/' . DIRECTORY_SEPARATOR) !== $path) {
            throw new RuntimeException($message);
        }

        self::refreshPath($path);

        // PHP can return false for a denied lookup or partial text after a read error.
        set_error_handler(static fn () => throw new RuntimeException($message), E_WARNING | E_NOTICE);
        try {
            $contents = false;
            if (is_file($path)) {
                $contents = file_get_contents($path);
            } elseif (!file_exists($path) && !is_link($path) && is_dir(dirname($path) . '/.')) {
                // Only an absent file in an accessible directory is optional.
                return [];
            }
        } finally {
            restore_error_handler();
        }

        if ($contents === false) {
            throw new RuntimeException($message);
        }

        return EnvParser::parse($contents, $path);
    }

    /** PHP caches symlink targets by absolute path, even for relative filenames. */
    private static function refreshPath(string $path): void
    {
        // The local file wrapper caches the filesystem path without its URI prefix.
        if (preg_match('~^file://(?:localhost)?(?=/)~i', $path, $prefix) === 1) {
            $path = substr($path, strlen($prefix[0]));
            if (DIRECTORY_SEPARATOR === '\\' && ($path[2] ?? '') === ':') {
                $path = substr($path, 1);
            }
        }

        $hasDrive = DIRECTORY_SEPARATOR === '\\' && $path[1] === ':';
        if (!$hasDrive && $path[0] !== DIRECTORY_SEPARATOR && $path[0] !== '/') {
            $path = rtrim((string) getcwd(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        }

        // PHP normalizes the drive prefix but keeps the remaining separators in the cache key.
        if (DIRECTORY_SEPARATOR === '\\' && $path[1] === ':') {
            $offset = $path[2] === '/' || $path[2] === '\\' ? 3 : 2;
            $path = strtoupper($path[0]) . ':\\' . substr($path, $offset);
        }

        // A cached ancestor can still resolve nested files through a previous release.
        while (($parent = dirname($path)) !== $path) {
            clearstatcache(true, $path);
            $path = $parent;
        }
    }
}
