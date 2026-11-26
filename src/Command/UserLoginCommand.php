<?php

declare(strict_types=1);

namespace App\Command;

use DateTimeInterface;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\User\Contract\OneTimeLoginManagerInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Model\OneTimeLoginPurpose;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\OneTimeLoginManager;

/**
 * Generates a short-lived, single-use Admin UI login URL for a target user
 * (similar to Drupal's `drush uli`).
 */
final readonly class UserLoginCommand implements CommandInterface
{
    public const string COMMAND_NAME = 'user:login';
    public const string DEFAULT_USER = 'admin';
    public const int DEFAULT_TTL_SECONDS = OneTimeLoginManager::DEFAULT_TTL_SECONDS;
    public const string DEFAULT_REDIRECT_PATH = '/admin';
    public const string ONE_TIME_LOGIN_PATH_PREFIX = '/admin/login/one-time/';

    private const int EMAIL_SCAN_BATCH_SIZE = 200;

    public function __construct(
        private UserRepositoryInterface $users,
        private OneTimeLoginManagerInterface $oneTimeLoginManager,
        private string $defaultBaseUrl = 'http://127.0.0.1:8080',
    ) {}

    public function name(): string
    {
        return self::COMMAND_NAME;
    }

    public function description(): string
    {
        return 'Generate a short-lived, single-use Admin UI login URL for a user';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [
            new ArgumentDefinition(
                name: 'user',
                description: 'Target username, email address, or user ID (defaults to "admin")',
                required: false,
                default: self::DEFAULT_USER,
            ),
        ];
    }

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array
    {
        return [
            new OptionDefinition(
                name: 'uri',
                description: 'Base URL for the generated login link (defaults to PHRAME_BASE_URL or http://127.0.0.1:<PHRAME_HTTP_PORT>)',
                acceptsValue: true,
            ),
            new OptionDefinition(
                name: 'ttl',
                description: 'Token lifetime in seconds (default: 900)',
                acceptsValue: true,
                default: (string) self::DEFAULT_TTL_SECONDS,
            ),
            new OptionDefinition(
                name: 'redirect',
                description: 'Safe post-login redirect path (default: /admin)',
                acceptsValue: true,
                default: self::DEFAULT_REDIRECT_PATH,
            ),
        ];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $rawUser = $input->argument('user');
        $identifier = is_string($rawUser) && trim($rawUser) !== ''
            ? trim($rawUser)
            : self::DEFAULT_USER;

        $rawUri = $input->option('uri');
        if ($rawUri !== null) {
            if (!is_string($rawUri)) {
                return self::fail($output, ExitCode::ValidationError, 'validation_error', 'Option --uri must be a URL string.');
            }
            $baseUrl = self::validateBaseUrl($rawUri);
            if ($baseUrl === null) {
                return self::fail(
                    $output,
                    ExitCode::ValidationError,
                    'validation_error',
                    sprintf('Invalid --uri value "%s"; expected an http:// or https:// URL with a host.', trim($rawUri)),
                );
            }
        } else {
            $baseUrl = self::validateBaseUrl($this->defaultBaseUrl);
            if ($baseUrl === null) {
                return self::fail(
                    $output,
                    ExitCode::ValidationError,
                    'validation_error',
                    sprintf('Invalid base URL "%s"; expected an http:// or https:// URL with a host.', $this->defaultBaseUrl),
                );
            }
        }

        $rawTtl = $input->option('ttl');
        $ttl = self::DEFAULT_TTL_SECONDS;
        if ($rawTtl !== null) {
            if (!is_string($rawTtl)) {
                return self::fail($output, ExitCode::ValidationError, 'validation_error', 'Option --ttl must be a positive integer.');
            }
            $parsedTtl = filter_var(trim($rawTtl), FILTER_VALIDATE_INT);
            if ($parsedTtl === false || $parsedTtl <= 0 || $parsedTtl > OneTimeLoginManager::MAX_TTL_SECONDS) {
                return self::fail(
                    $output,
                    ExitCode::ValidationError,
                    'validation_error',
                    sprintf('Option --ttl must be an integer between 1 and %d seconds.', OneTimeLoginManager::MAX_TTL_SECONDS),
                );
            }
            $ttl = $parsedTtl;
        }

        $rawRedirect = $input->option('redirect');
        $redirectPath = self::DEFAULT_REDIRECT_PATH;
        if ($rawRedirect !== null) {
            if (!is_string($rawRedirect) || trim($rawRedirect) === '') {
                return self::fail($output, ExitCode::ValidationError, 'validation_error', 'Option --redirect must be a non-empty relative path starting with "/".');
            }
            $redirectPath = trim($rawRedirect);
        }

        $user = $this->resolveUser($identifier);
        if ($user === null) {
            return self::fail(
                $output,
                ExitCode::NotFound,
                'not_found',
                sprintf('User "%s" was not found.', $identifier),
            );
        }

        if (!$user->active) {
            return self::fail(
                $output,
                ExitCode::ValidationError,
                'validation_error',
                sprintf('Cannot generate a one-time login link for inactive user "%s".', $user->username),
            );
        }

        try {
            $issued = $this->oneTimeLoginManager->issue(
                userId: $user->id,
                purpose: OneTimeLoginPurpose::Login,
                ttlSeconds: $ttl,
                redirectPath: $redirectPath,
            );
        } catch (UserException $e) {
            return self::fail($output, ExitCode::ValidationError, 'validation_error', $e->getMessage());
        }

        $path = self::ONE_TIME_LOGIN_PATH_PREFIX . $issued->plaintextToken;
        $url = $baseUrl . $path;
        $expiresAt = $issued->token->expiresAt->format(DateTimeInterface::ATOM);

        if ($output->isJsonMode()) {
            $output->json([
                'ok' => true,
                'user_id' => $user->id,
                'username' => $user->username,
                'url' => $url,
                'path' => $path,
                'expires_at' => $expiresAt,
                'ttl_seconds' => $ttl,
            ]);

            return ExitCode::Ok;
        }

        $output->writeln($url);
        $output->table(
            ['Item', 'Value'],
            [
                ['User', sprintf('%s (%s)', $user->username, $user->id)],
                ['Expires at', $expiresAt],
                ['Single-use TTL', sprintf('%d seconds', $ttl)],
            ],
        );

        return ExitCode::Ok;
    }

    private function resolveUser(string $identifier): ?User
    {
        $byUsername = $this->users->findByUsername($identifier);
        if ($byUsername !== null) {
            return $byUsername;
        }

        $byId = $this->users->findById($identifier);
        if ($byId !== null) {
            return $byId;
        }

        if (!str_contains($identifier, '@')) {
            return null;
        }

        $offset = 0;
        while (true) {
            $batch = $this->users->list(self::EMAIL_SCAN_BATCH_SIZE, $offset);
            if ($batch === []) {
                return null;
            }

            foreach ($batch as $candidate) {
                if (strcasecmp($candidate->email, $identifier) === 0) {
                    return $candidate;
                }
            }

            if (count($batch) < self::EMAIL_SCAN_BATCH_SIZE) {
                return null;
            }

            $offset += self::EMAIL_SCAN_BATCH_SIZE;
        }
    }

    private static function validateBaseUrl(string $rawUrl): ?string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return null;
        }

        $parts = parse_url($trimmed);
        $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = is_array($parts) && isset($parts['host']) ? $parts['host'] : '';

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return rtrim($trimmed, '/');
    }

    private static function fail(
        CliOutputInterface $output,
        ExitCode $exitCode,
        string $code,
        string $message,
    ): ExitCode {
        if ($output->isJsonMode()) {
            $output->json([
                'ok' => false,
                'exitCode' => $exitCode->value,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                ],
            ]);
        } else {
            $output->error(sprintf('Error [%d]: %s', $exitCode->value, $message));
        }

        return $exitCode;
    }
}
