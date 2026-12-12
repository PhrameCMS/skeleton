<?php

declare(strict_types=1);

namespace App;

use RuntimeException;
use SensitiveParameter;

/**
 * Minimal, zero-dependency `.env` file parser.
 *
 * Parses `KEY=value` pairs (including single/double-quoted values and `#` comments)
 * without ever overwriting already-set process environment variables.
 */
final class EnvLoader
{
    /**
     * Loads environment variables from a `.env` file and merges them with existing
     * environment variables without overriding already-set keys.
     *
     * Missing `.env` files are tolerated cleanly.
     *
     * @param array<string, string>|null $existingEnv Existing environment variables; defaults to the current process environment via `getenv()`.
     *
     * @return array<string, string>
     */
    public static function load(
        string $envFile,
        #[SensitiveParameter]
        ?array $existingEnv = null,
    ): array {
        $existing = $existingEnv ?? self::processEnvironment();

        if (!is_file($envFile)) {
            return $existing;
        }

        $contents = file_get_contents($envFile);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Failed to read environment file "%s".', $envFile));
        }

        $parsed = self::parse($contents);

        foreach ($parsed as $key => $value) {
            if (!array_key_exists($key, $existing)) {
                $existing[$key] = $value;
            }
        }

        return $existing;
    }

    /**
     * Populates non-empty environment values into `$_ENV` and `$_SERVER` without
     * overriding keys already defined in the process environment.
     *
     * @param array<string, string> $env
     */
    public static function populate(#[SensitiveParameter] array $env): void
    {
        foreach ($env as $key => $value) {
            if ($value === '') {
                continue;
            }

            if (!array_key_exists($key, $_ENV) || $_ENV[$key] === '') {
                $_ENV[$key] = $value;
            }

            if (!array_key_exists($key, $_SERVER) || $_SERVER[$key] === '') {
                $_SERVER[$key] = $value;
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function processEnvironment(): array
    {
        $env = getenv();
        $result = [];

        foreach ($env as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private static function parse(string $contents): array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        $result = [];
        $lines = preg_split('/\r\n|\n|\r/', $contents);
        if ($lines === false) {
            return [];
        }

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            $separatorPos = strpos($line, '=');
            if ($separatorPos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $separatorPos));
            if ($key === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
                continue;
            }

            $rawValue = substr($line, $separatorPos + 1);
            $result[$key] = self::parseValue($rawValue);
        }

        return $result;
    }

    private static function parseValue(string $rawValue): string
    {
        $trimmed = ltrim($rawValue);
        if ($trimmed === '') {
            return '';
        }

        $firstChar = $trimmed[0];

        if ($firstChar === '"') {
            return self::parseDoubleQuoted($trimmed);
        }

        if ($firstChar === "'") {
            return self::parseSingleQuoted($trimmed);
        }

        $length = strlen($rawValue);
        for ($i = 0; $i < $length; $i++) {
            if ($rawValue[$i] === '#' && $i > 0 && ($rawValue[$i - 1] === ' ' || $rawValue[$i - 1] === "\t")) {
                return trim(substr($rawValue, 0, $i));
            }
        }

        return $trimmed;
    }

    private static function parseDoubleQuoted(string $rawValue): string
    {
        $length = strlen($rawValue);
        $result = '';

        for ($i = 1; $i < $length; $i++) {
            $char = $rawValue[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $next = $rawValue[$i + 1];
                $result .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '"' => '"',
                    '\\' => '\\',
                    default => '\\' . $next,
                };
                $i++;

                continue;
            }

            if ($char === '"') {
                return $result;
            }

            $result .= $char;
        }

        return $result;
    }

    private static function parseSingleQuoted(string $rawValue): string
    {
        $closingPos = strpos($rawValue, "'", 1);
        if ($closingPos === false) {
            return substr($rawValue, 1);
        }

        return substr($rawValue, 1, $closingPos - 1);
    }
}
