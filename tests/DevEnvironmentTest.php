<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

final class DevEnvironmentTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = dirname(__DIR__);
    }

    public function testBinDevIsExecutableAndPassesBashSyntaxCheck(): void
    {
        $binDev = $this->projectRoot . '/bin/dev';
        self::assertFileExists($binDev);
        self::assertTrue(is_executable($binDev));

        $perms = fileperms($binDev);
        self::assertIsInt($perms);
        self::assertSame(0o111, $perms & 0o111);

        $syntax = new Process(['bash', '-n', $binDev], $this->projectRoot);
        $syntax->run();
        self::assertSame(0, $syntax->getExitCode(), $syntax->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function validBinDevProvider(): iterable
    {
        yield 'default sqlite with --dry-run' => [
            ['--dry-run', 'up', '-d'],
            'docker compose -f compose.yaml up -d',
        ];
        yield 'explicit sqlite with --print-cmd' => [
            ['up', '--db-backend=sqlite', '-d', '--print-cmd'],
            'docker compose -f compose.yaml up -d',
        ];
        yield 'postgres equals syntax' => [
            ['up', '--db-backend=postgres', '-d', '--dry-run'],
            'docker compose -f compose.yaml -f docker/compose.postgres.yaml up -d',
        ];
        yield 'postgres space syntax' => [
            ['--db-backend', 'postgres', '--print-cmd', 'down'],
            'docker compose -f compose.yaml -f docker/compose.postgres.yaml down',
        ];
        yield 'mariadb overlay' => [
            ['up', '--db-backend=mariadb', '-d', '--dry-run'],
            'docker compose -f compose.yaml -f docker/compose.mariadb.yaml up -d',
        ];
        yield 'exec preserves inner --dry-run flag' => [
            ['--dry-run', '--db-backend=postgres', 'exec', 'php', './bin/phrame', 'op:run', 'config.import', '--dry-run'],
            'docker compose -f compose.yaml -f docker/compose.postgres.yaml exec php ./bin/phrame op:run config.import --dry-run',
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('validBinDevProvider')]
    public function testBinDevDryRunPrintsExpectedDockerComposeCommand(array $args, string $expectedCommand): void
    {
        $process = new Process([$this->projectRoot . '/bin/dev', ...$args], $this->projectRoot);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());
        self::assertSame($expectedCommand, trim($process->getOutput()));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function invalidBinDevProvider(): iterable
    {
        yield 'unknown backend oracle' => [
            ['up', '--db-backend=oracle', '--dry-run'],
            "Unsupported --db-backend value 'oracle'",
        ];
        yield 'empty backend' => [
            ['up', '--db-backend=', '--dry-run'],
            "Unsupported --db-backend value ''",
        ];
        yield 'missing backend value' => [
            ['--db-backend'],
            '--db-backend requires a value',
        ];
        yield 'missing subcommand' => [
            ['--dry-run', '--db-backend=sqlite'],
            'Missing docker compose subcommand',
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('invalidBinDevProvider')]
    public function testBinDevRejectsInvalidUsage(array $args, string $expectedErrorFragment): void
    {
        $process = new Process([$this->projectRoot . '/bin/dev', ...$args], $this->projectRoot);
        $process->run();

        self::assertNotSame(0, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertStringContainsString($expectedErrorFragment, $process->getErrorOutput());
    }

    public function testComposeFilesHaveValidYamlAndNoProfilesKeyword(): void
    {
        $files = [
            'compose.yaml',
            'docker/compose.postgres.yaml',
            'docker/compose.mariadb.yaml',
        ];

        $parsed = [];
        foreach ($files as $relativePath) {
            $fullPath = $this->projectRoot . '/' . $relativePath;
            self::assertFileExists($fullPath);

            $raw = file_get_contents($fullPath);
            self::assertIsString($raw);
            self::assertDoesNotMatchRegularExpression('/^\s*profiles\s*:/m', $raw, sprintf('Found forbidden profiles key in %s.', $relativePath));

            $data = Yaml::parseFile($fullPath);
            self::assertIsArray($data);
            self::assertArrayHasKey('services', $data);
            self::assertIsArray($data['services']);
            $parsed[$relativePath] = $data;
        }

        // Default compose.yaml MUST contain only php and nginx (zero DB containers).
        $defaultServices = $parsed['compose.yaml']['services'];
        self::assertIsArray($defaultServices);
        $defaultServiceNames = array_keys($defaultServices);
        sort($defaultServiceNames);
        self::assertSame(['nginx', 'php'], $defaultServiceNames);

        // Postgres overlay MUST define postgres service with healthcheck and wire php depends_on + PHRAME_DSN.
        $postgresServices = $parsed['docker/compose.postgres.yaml']['services'];
        self::assertIsArray($postgresServices);
        self::assertArrayHasKey('postgres', $postgresServices);
        self::assertArrayHasKey('php', $postgresServices);
        self::assertIsArray($postgresServices['postgres']);
        self::assertArrayHasKey('healthcheck', $postgresServices['postgres']);
        self::assertIsArray($postgresServices['php']);
        self::assertIsArray($postgresServices['php']['depends_on'] ?? null);
        self::assertIsArray($postgresServices['php']['depends_on']['postgres'] ?? null);
        self::assertSame('service_healthy', $postgresServices['php']['depends_on']['postgres']['condition'] ?? null);
        self::assertIsArray($postgresServices['php']['environment'] ?? null);
        self::assertIsString($postgresServices['php']['environment']['PHRAME_DSN'] ?? null);
        self::assertStringStartsWith('pgsql://', $postgresServices['php']['environment']['PHRAME_DSN']);

        // MariaDB overlay MUST define mariadb service with healthcheck and wire php depends_on + PHRAME_DSN.
        $mariadbServices = $parsed['docker/compose.mariadb.yaml']['services'];
        self::assertIsArray($mariadbServices);
        self::assertArrayHasKey('mariadb', $mariadbServices);
        self::assertArrayHasKey('php', $mariadbServices);
        self::assertIsArray($mariadbServices['mariadb']);
        self::assertArrayHasKey('healthcheck', $mariadbServices['mariadb']);
        self::assertIsArray($mariadbServices['php']);
        self::assertIsArray($mariadbServices['php']['depends_on'] ?? null);
        self::assertIsArray($mariadbServices['php']['depends_on']['mariadb'] ?? null);
        self::assertSame('service_healthy', $mariadbServices['php']['depends_on']['mariadb']['condition'] ?? null);
        self::assertIsArray($mariadbServices['php']['environment'] ?? null);
        self::assertIsString($mariadbServices['php']['environment']['PHRAME_DSN'] ?? null);
        self::assertStringStartsWith('mysql://', $mariadbServices['php']['environment']['PHRAME_DSN']);
    }

    public function testNginxAndDockerfileMeetSecurityAndExtensionContracts(): void
    {
        $nginxConf = file_get_contents($this->projectRoot . '/docker/nginx/default.conf');
        self::assertIsString($nginxConf);
        self::assertStringContainsString('root /app/public;', $nginxConf);
        self::assertStringContainsString('try_files $uri /index.php$is_args$args;', $nginxConf);
        self::assertStringContainsString('fastcgi_pass php:9000;', $nginxConf);
        self::assertStringContainsString('fastcgi_param HTTP_AUTHORIZATION $http_authorization if_not_empty;', $nginxConf);
        self::assertStringContainsString('location ~ /\. {', $nginxConf);
        self::assertStringContainsString('deny all;', $nginxConf);

        $dockerfile = file_get_contents($this->projectRoot . '/docker/php/Dockerfile');
        self::assertIsString($dockerfile);
        self::assertStringContainsString('FROM php:8.5-fpm-alpine', $dockerfile);
        self::assertStringContainsString('pdo_sqlite', $dockerfile);
        self::assertStringContainsString('pdo_pgsql', $dockerfile);
        self::assertStringContainsString('pdo_mysql', $dockerfile);
        self::assertStringContainsString('composer:2', $dockerfile);
    }

    public function testDockerComposeConfigValidatesWhenDockerCliIsAvailable(): void
    {
        $versionCheck = new Process(['docker', 'compose', 'version'], $this->projectRoot);
        $versionCheck->run();
        if ($versionCheck->getExitCode() !== 0) {
            self::markTestSkipped('docker compose CLI is not available in this environment.');
        }

        foreach ([
            ['docker', 'compose', '-f', 'compose.yaml', 'config', '-q'],
            ['docker', 'compose', '-f', 'compose.yaml', '-f', 'docker/compose.postgres.yaml', 'config', '-q'],
            ['docker', 'compose', '-f', 'compose.yaml', '-f', 'docker/compose.mariadb.yaml', 'config', '-q'],
        ] as $command) {
            $process = new Process($command, $this->projectRoot);
            $process->run();
            self::assertSame(
                0,
                $process->getExitCode(),
                sprintf('Command "%s" failed: %s', implode(' ', $command), $process->getErrorOutput()),
            );
        }
    }
}
