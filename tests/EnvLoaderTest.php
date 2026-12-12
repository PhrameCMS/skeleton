<?php

declare(strict_types=1);

namespace App\Tests;

use App\EnvLoader;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;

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
            'EMPTY_WITH_SPACE_COMMENT= # comment',
            'EMPTY_WITH_SPACES_TRAILING=   # trailing',
            "EMPTY_WITH_TAB_COMMENT=\t# tab comment",
            'WITH_INLINE_COMMENT=hello world # trailing comment',
            "WITH_TAB_COMMENT=hello tab\t# trailing tab comment",
            'LEADING_SPACE_WITH_COMMENT=  foo  # comment',
            'UNQUOTED_WITH_COMMENT=foo # comment',
            'HASH_AT_START=#ff00aa',
            'HASH_AT_START_WITH_COMMENT=#ff00aa # accent',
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
            'EMPTY_WITH_SPACE_COMMENT' => '',
            'EMPTY_WITH_SPACES_TRAILING' => '',
            'EMPTY_WITH_TAB_COMMENT' => '',
            'WITH_INLINE_COMMENT' => 'hello world',
            'WITH_TAB_COMMENT' => 'hello tab',
            'LEADING_SPACE_WITH_COMMENT' => 'foo',
            'UNQUOTED_WITH_COMMENT' => 'foo',
            'HASH_AT_START' => '#ff00aa',
            'HASH_AT_START_WITH_COMMENT' => '#ff00aa',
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
            'DOUBLE_LEADING_SPACE_HASH=" # keep"',
            'DOUBLE_WITH_PRE_SPACE= " # keep"',
            'DOUBLE_UNKNOWN_ESCAPE="keep \x literal"',
            'DOUBLE_UNCLOSED="still parsed',
            "SINGLE_QUOTED='literal \\n # value' # trailing comment",
            "SINGLE_EMPTY=''",
            "SINGLE_LEADING_SPACE_HASH=' # keep'",
            "SINGLE_WITH_PRE_SPACE= ' # keep'",
            "SINGLE_UNCLOSED='still parsed",
        ]));

        $loaded = EnvLoader::load($envFile, []);

        self::assertSame("hello \"world\"\r\nline2\t\\end", $loaded['DOUBLE_QUOTED']);
        self::assertSame('', $loaded['DOUBLE_EMPTY']);
        self::assertSame('value # not a comment', $loaded['DOUBLE_HASH']);
        self::assertSame(' # keep', $loaded['DOUBLE_LEADING_SPACE_HASH']);
        self::assertSame(' # keep', $loaded['DOUBLE_WITH_PRE_SPACE']);
        self::assertSame('keep \x literal', $loaded['DOUBLE_UNKNOWN_ESCAPE']);
        self::assertSame('still parsed', $loaded['DOUBLE_UNCLOSED']);
        self::assertSame('literal \n # value', $loaded['SINGLE_QUOTED']);
        self::assertSame('', $loaded['SINGLE_EMPTY']);
        self::assertSame(' # keep', $loaded['SINGLE_LEADING_SPACE_HASH']);
        self::assertSame(' # keep', $loaded['SINGLE_WITH_PRE_SPACE']);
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
            self::assertArrayNotHasKey($fileOnlyKey, $_ENV);
            self::assertArrayNotHasKey($fileOnlyKey, $_SERVER);
        } finally {
            putenv($key);
        }
    }

    public function testPopulateCopiesNonEmptyValuesWithoutClobberingExistingProcessEnv(): void
    {
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $newKey = 'PHRAME_POPULATE_NEW_' . $suffix;
        $emptyValueKey = 'PHRAME_POPULATE_EMPTY_' . $suffix;
        $existingKey = 'PHRAME_POPULATE_EXISTING_' . $suffix;
        $emptyExistingKey = 'PHRAME_POPULATE_EMPTY_EXISTING_' . $suffix;

        $_ENV[$existingKey] = 'existing_env';
        $_SERVER[$existingKey] = 'existing_server';
        $_ENV[$emptyExistingKey] = '';
        $_SERVER[$emptyExistingKey] = '';

        try {
            EnvLoader::populate([
                $newKey => 'loaded_value',
                $emptyValueKey => '',
                $existingKey => 'from_dotenv',
                $emptyExistingKey => 'filled_value',
            ]);

            self::assertSame('loaded_value', $_ENV[$newKey] ?? null);
            self::assertSame('loaded_value', $_SERVER[$newKey] ?? null);
            self::assertArrayNotHasKey($emptyValueKey, $_ENV);
            self::assertArrayNotHasKey($emptyValueKey, $_SERVER);
            self::assertSame('existing_env', $_ENV[$existingKey] ?? null);
            self::assertSame('existing_server', $_SERVER[$existingKey] ?? null);
            self::assertSame('filled_value', $_ENV[$emptyExistingKey] ?? null);
            self::assertSame('filled_value', $_SERVER[$emptyExistingKey] ?? null);
        } finally {
            foreach ([$newKey, $emptyValueKey, $existingKey, $emptyExistingKey] as $key) {
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    }

    public function testPopulateSkipsEmptyEntryWithoutShadowingExistingValue(): void
    {
        $key = 'PHRAME_POPULATE_SHADOW_' . strtoupper(bin2hex(random_bytes(4)));
        $_ENV[$key] = 'keep_me';
        $_SERVER[$key] = 'keep_me';

        try {
            EnvLoader::populate([$key => '']);

            self::assertSame('keep_me', $_ENV[$key] ?? null);
            self::assertSame('keep_me', $_SERVER[$key] ?? null);
        } finally {
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    public function testStripsLeadingUtf8BomBeforeParsingFirstLine(): void
    {
        $envFile = $this->tempDir . '/.env';
        file_put_contents($envFile, "\xEF\xBB\xBFFIRST_KEY=first_value\nSECOND_KEY=second_value\n");

        $loaded = EnvLoader::load($envFile, []);

        self::assertSame([
            'FIRST_KEY' => 'first_value',
            'SECOND_KEY' => 'second_value',
        ], $loaded);
    }

    public function testLoadMarksExistingEnvAsSensitiveParameterAndRedactsStackTrace(): void
    {
        $method = new ReflectionMethod(EnvLoader::class, 'load');
        $params = $method->getParameters();
        self::assertCount(2, $params);
        self::assertSame('existingEnv', $params[1]->getName());
        self::assertNotEmpty($params[1]->getAttributes(SensitiveParameter::class));

        $scheme = 'phrameenvfail' . bin2hex(random_bytes(4));
        $wrapperClass = new class {
            /** @var resource|null */
            public mixed $context = null;

            /**
             * @return array<int|string, int>
             */
            public function url_stat(string $path, int $flags): array
            {
                return [
                    'mode' => 0o100644,
                    2 => 0o100644,
                ];
            }

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                return false;
            }
        };

        self::assertTrue(stream_wrapper_register($scheme, $wrapperClass::class));

        try {
            $previousHandler = set_error_handler(static fn(): bool => true);
            try {
                EnvLoader::load($scheme . '://unreadable.env', ['PHRAME_MCP_TOKEN' => 'super-secret-env-token']);
                self::fail('Expected RuntimeException when reading unreadable environment file.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Failed to read environment file', $e->getMessage());

                if (!filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOL)) {
                    $trace = $e->getTrace();
                    self::assertNotEmpty($trace);
                    self::assertSame('load', $trace[0]['function']);
                    self::assertIsArray($trace[0]['args'] ?? null);
                    self::assertInstanceOf(SensitiveParameterValue::class, $trace[0]['args'][1] ?? null);
                }
            } finally {
                restore_error_handler();
                unset($previousHandler);
            }
        } finally {
            stream_wrapper_unregister($scheme);
        }
    }
}
