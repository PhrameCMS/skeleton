<?php

declare(strict_types=1);

namespace App\Mcp;

use InvalidArgumentException;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Mcp\Transport\StdioTransport;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Exception\AuthenticationException;
use SensitiveParameter;

/**
 * Deny-by-default authenticated Stdio MCP session runner.
 *
 * Resolves an AI Agent Token from `--token` CLI flags or `PHRAME_MCP_TOKEN`,
 * authenticates strictly via TokenAuthenticatorInterface, and refuses to start
 * StdioTransport when authentication fails (never writing to stdout on error).
 */
final readonly class StdioRunner
{
    public const string ENV_TOKEN_KEY = 'PHRAME_MCP_TOKEN';

    public function __construct(
        private TokenAuthenticatorInterface $authenticator,
        private McpServerInterface $server,
        private ?LoggerChannelFactoryInterface $loggerFactory = null,
        private ?LogContextStoreInterface $logContext = null,
    ) {}

    /**
     * @param list<string> $argv Command-line arguments (program name at index 0)
     * @param array<string, string> $env Environment map
     * @param resource|null $input Optional stdin stream resource
     * @param resource|null $output Optional stdout stream resource
     * @param resource|null $error Optional stderr stream resource
     */
    public function run(
        #[SensitiveParameter]
        array $argv,
        #[SensitiveParameter]
        array $env = [],
        mixed $input = null,
        mixed $output = null,
        mixed $error = null,
    ): ExitCode {
        self::assertOptionalStream($error, 'error');

        $token = self::resolveToken($argv, $env);
        if ($token === null) {
            self::writeError(
                $error,
                'Authentication required: pass --token=<token> or set PHRAME_MCP_TOKEN.',
            );

            return ExitCode::AuthorizationDenied;
        }

        try {
            $actor = $this->authenticator->authenticate($token);
        } catch (AuthenticationException $e) {
            self::writeError($error, sprintf('Authentication failed: %s', $e->getMessage()));

            return ExitCode::AuthorizationDenied;
        }

        $transport = new StdioTransport(
            server: $this->server,
            input: $input,
            output: $output,
            error: $error,
            loggerFactory: $this->loggerFactory,
            logContext: $this->logContext,
        );
        $transport->run($actor);

        return ExitCode::Ok;
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    private static function resolveToken(
        #[SensitiveParameter]
        array $argv,
        #[SensitiveParameter]
        array $env,
    ): ?string {
        $argCount = count($argv);
        for ($i = 1; $i < $argCount; $i++) {
            $arg = $argv[$i];
            if ($arg === '--') {
                break;
            }

            if (str_starts_with($arg, '--token=')) {
                $candidate = trim(substr($arg, 8));

                return $candidate !== '' ? $candidate : null;
            }

            if ($arg === '--token') {
                if ($i + 1 < $argCount) {
                    $candidate = trim($argv[$i + 1]);

                    return $candidate !== '' ? $candidate : null;
                }

                return null;
            }
        }

        if (isset($env[self::ENV_TOKEN_KEY])) {
            $candidate = trim($env[self::ENV_TOKEN_KEY]);

            return $candidate !== '' ? $candidate : null;
        }

        return null;
    }

    private static function assertOptionalStream(mixed $stream, string $name): void
    {
        if ($stream !== null && (!is_resource($stream) || get_resource_type($stream) !== 'stream')) {
            throw new InvalidArgumentException(sprintf(
                'StdioRunner %s must be a valid stream resource or null, got %s.',
                $name,
                get_debug_type($stream),
            ));
        }
    }

    /**
     * @param resource|null $errorStream
     */
    private static function writeError(mixed $errorStream, string $message): void
    {
        $line = sprintf("[phrame-mcp] %s\n", $message);

        if ($errorStream !== null) {
            fwrite($errorStream, $line);
            fflush($errorStream);
        } else {
            $stderr = fopen('php://stderr', 'wb');
            if ($stderr !== false) {
                fwrite($stderr, $line);
                fflush($stderr);
                fclose($stderr);
            }
        }
    }
}
