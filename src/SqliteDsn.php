<?php

declare(strict_types=1);

namespace App;

use SensitiveParameter;

/**
 * Shared SQLite DSN parsing and relative-path resolution helper.
 */
final class SqliteDsn
{
    /**
     * Resolves a relative SQLite DSN path against a normalized project root.
     *
     * Leaves non-SQLite DSNs, `:memory:` SQLite DSNs, and absolute SQLite paths
     * unchanged while preserving scheme, authority prefix, percent-encoding, and
     * query strings.
     */
    public static function resolveRelativePath(
        #[SensitiveParameter]
        string $dsn,
        string $normalizedRoot,
    ): string {
        $parsed = self::parse($dsn);
        if ($parsed === null) {
            return $dsn;
        }

        $decodedPath = rawurldecode($parsed['rawPath']);
        if ($decodedPath === '' || $decodedPath === ':memory:' || self::isAbsolutePath($decodedPath)) {
            return $dsn;
        }

        $resolvedPath = self::joinRelativePath($normalizedRoot, $parsed['rawPath']);

        return $parsed['scheme'] . ':' . $parsed['authority'] . $resolvedPath . $parsed['query'];
    }

    /**
     * Extracts the decoded filesystem path from a SQLite DSN, or null for non-SQLite / `:memory:`.
     */
    public static function extractFilePath(#[SensitiveParameter] string $dsn): ?string
    {
        $parsed = self::parse($dsn);
        if ($parsed === null) {
            return null;
        }

        $decodedPath = rawurldecode($parsed['rawPath']);
        if ($decodedPath === '' || $decodedPath === ':memory:') {
            return null;
        }

        return $decodedPath;
    }

    public static function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if ($path[0] === '/' || $path[0] === '\\') {
            return true;
        }

        return preg_match('/^[a-zA-Z]:[\/\\\\]/', $path) === 1;
    }

    public static function joinRelativePath(string $normalizedRoot, string $relativePath): string
    {
        $relative = $relativePath;
        while (str_starts_with($relative, './')) {
            $relative = substr($relative, 2);
        }

        if ($relative === '' || $relative === '.') {
            return $normalizedRoot;
        }

        $prefix = $normalizedRoot === '/' ? '' : $normalizedRoot;

        return $prefix . '/' . $relative;
    }

    /**
     * @return array{scheme: string, authority: string, rawPath: string, query: string}|null
     */
    private static function parse(#[SensitiveParameter] string $dsn): ?array
    {
        if (preg_match('/^((?:pdo[-_])?sqlite3?):(.*)$/i', trim($dsn), $matches) !== 1) {
            return null;
        }

        $scheme = $matches[1];
        $remainder = $matches[2];
        $query = '';
        $queryPos = strpos($remainder, '?');
        if ($queryPos !== false) {
            $query = substr($remainder, $queryPos);
            $remainder = substr($remainder, 0, $queryPos);
        }

        $authority = '';
        if (str_starts_with($remainder, '///')) {
            $authority = '///';
            $rawPath = substr($remainder, 3);
        } elseif (preg_match('#^(//localhost/)(.*)$#i', $remainder, $hostMatches) === 1) {
            $authority = $hostMatches[1];
            $rawPath = $hostMatches[2];
        } else {
            $rawPath = $remainder;
        }

        return [
            'scheme' => $scheme,
            'authority' => $authority,
            'rawPath' => $rawPath,
            'query' => $query,
        ];
    }
}
