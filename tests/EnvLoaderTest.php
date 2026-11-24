<?php

declare(strict_types=1);

namespace App\Tests;

use App\EnvLoader;
use PHPUnit\Framework\TestCase;

final class EnvLoaderTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-env-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir . '/{,.}[!.,..]*', GLOB_BRACE);
            if ($files !== false) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            rmdir($this->tempDir);
        }
    }

    public function testToleratesMissingEnvFileAndPreservesExistingEnv(): void
    {
        $missing = $this->tempDir . '/.env.missing';

        self::assertSame([], EnvLoader::load($missing, []));
        self::assertSame(['EXISTING' => 'keep'], EnvLoader::load($missing, ['EXISTING' => 'keep']));
    }

    public function testParsesCommentsBlankLinesEmptyAndUnquotedValues(): void
    {
        $envFile = $this->tempDir . '/.env';
        file_put_contents($envFile, implode("\n", [
            '# Full-line comment',
            '   # Indented comment',
            '',
            '   ',
            'PHRAME_DSN=sqlite:var/phrame.sqlite',
            'EMPTY_VALUE=',
            'WHITESPACE_ONLY=   ',
            'WITH_INLINE_COMMENT=hello world # trailing comment',
            "WITH_TAB_COMMENT=hello tab\t# trailing tab comment",
            'HASH_AT_START=#ff00aa',
            'KEEP_HASH_WITHOUT_SPACE=foo#bar',
            'DUPLICATE_KEY=first',
            'DUPLICATE_KEY=second',
            'export EXPORTED_KEY=exported_value',
            'MALFORMED_LINE_WITHOUT_EQUALS',
            '123INVALID=ignored',
            '=missing_key',
        ]) . "\r\n");

        $loaded = EnvLoader::load($envFile, []);

        self::assertSame([
            'PHRAME_DSN' => 'sqlite:var/phrame.sqlite',
            'EMPTY_VALUE' => '',
            'WHITESPACE_ONLY' => '',
            'WITH_INLINE_COMMENT' => 'hello world',
            'WITH_TAB_COMMENT' => 'hello tab',
            'HASH_AT_START' => '#ff00aa',
            'KEEP_HASH_WITHOUT_SPACE' => 'foo#bar',
            'DUPLICATE_KEY' => 'second',
            'EXPORTED_KEY' => 'exported_value',
        ], $loaded);
    }

    public function testParsesSingleAndDoubleQuotedValues(): void
    {
        $envFile = $this->tempDir . '/.env';
        file_put_contents($envFile, implode("\n", [
            'DOUBLE_QUOTED="hello \"world\"\r\nline2\t\\end" # comment after quote',
            'DOUBLE_EMPTY=""',
            'DOUBLE_HASH="value # not a comment"',
            'DOUBLE_UNKNOWN_ESCAPE="keep \x literal"',
            'DOUBLE_UNCLOSED="still parsed',
            "SINGLE_QUOTED='literal \\n # value' # trailing comment",
            "SINGLE_EMPTY=''",
            "SINGLE_UNCLOSED='still parsed",
        ]));

        $loaded = EnvLoader::load($envFile, []);

        self::assertSame("hello \"world\"\r\nline2\t\\end", $loaded['DOUBLE_QUOTED']);
        self::assertSame('', $loaded['DOUBLE_EMPTY']);
        self::assertSame('value # not a comment', $loaded['DOUBLE_HASH']);
        self::assertSame('keep \x literal', $loaded['DOUBLE_UNKNOWN_ESCAPE']);
        self::assertSame('still parsed', $loaded['DOUBLE_UNCLOSED']);
        self::assertSame('literal \n # value', $loaded['SINGLE_QUOTED']);
        self::assertSame('', $loaded['SINGLE_EMPTY']);
        self::assertSame('still parsed', $loaded['SINGLE_UNCLOSED']);
    }

    public function testExistingEnvironmentVariablesTakePrecedence(): void
    {
        $envFile = $this->tempDir . '/.env';
        file_put_contents($envFile, implode("\n", [
            'OVERRIDE_ME=from_file',
            'EMPTY_EXISTING=from_file',
            'ONLY_IN_FILE=loaded',
        ]));

        $loaded = EnvLoader::load($envFile, [
            'OVERRIDE_ME' => 'from_existing',
            'EMPTY_EXISTING' => '',
        ]);

        self::assertSame('from_existing', $loaded['OVERRIDE_ME']);
        self::assertSame('', $loaded['EMPTY_EXISTING']);
        self::assertSame('loaded', $loaded['ONLY_IN_FILE']);
    }

    public function testProcessEnvironmentTakesPrecedenceWhenUsingDefaultEnv(): void
    {
        $key = 'PHRAME_SKELETON_TEST_' . strtoupper(bin2hex(random_bytes(4)));
        $fileOnlyKey = 'PHRAME_SKELETON_FILE_' . strtoupper(bin2hex(random_bytes(4)));
        $envFile = $this->tempDir . '/.env';
        file_put_contents($envFile, "{$key}=from_file\n{$fileOnlyKey}=from_file\n");

        putenv("{$key}=from_process");

        try {
            $loaded = EnvLoader::load($envFile);

            self::assertSame('from_process', $loaded[$key]);
            self::assertSame('from_file', $loaded[$fileOnlyKey]);
            self::assertSame('from_process', getenv($key));
        } finally {
            putenv($key);
        }
    }
}
