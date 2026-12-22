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

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $this->projectRoot = dirname(__DIR__);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }
        $this->tempDirs = [];
    }

    public function testDockerFilesAreContainedUnderDockerDevAndNotInProjectRoot(): void
    {
        self::assertFileDoesNotExist($this->projectRoot . '/compose.yaml');
        self::assertFileDoesNotExist($this->projectRoot . '/.dockerignore');
        self::assertDirectoryDoesNotExist($this->projectRoot . '/docker');

        self::assertDirectoryExists($this->projectRoot . '/docker-dev');
        self::assertFileExists($this->projectRoot . '/docker-dev/README.md');
        self::assertFileExists($this->projectRoot . '/docker-dev/compose.yaml');
        self::assertFileExists($this->projectRoot . '/docker-dev/compose.postgres.yaml');
        self::assertFileExists($this->projectRoot . '/docker-dev/compose.mariadb.yaml');
        self::assertFileExists($this->projectRoot . '/docker-dev/php/Dockerfile');
        self::assertFileExists($this->projectRoot . '/docker-dev/php/.dockerignore');
        self::assertFileExists($this->projectRoot . '/docker-dev/nginx/default.conf');

        $readme = file_get_contents($this->projectRoot . '/docker-dev/README.md');
        self::assertIsString($readme);
        self::assertStringContainsString('Local development only', $readme);

        $envExample = file_get_contents($this->projectRoot . '/.env.example');
        self::assertIsString($envExample);
        self::assertStringContainsString('PHRAME_HTTP_PORT=8080', $envExample);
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
            'docker compose -f docker-dev/compose.yaml up -d',
        ];
        yield 'explicit sqlite with --print-cmd' => [
            ['up', '--db-backend=sqlite', '-d', '--print-cmd'],
            'docker compose -f docker-dev/compose.yaml up -d',
        ];
        yield 'postgres equals syntax' => [
            ['up', '--db-backend=postgres', '-d', '--dry-run'],
            'docker compose -f docker-dev/compose.yaml -f docker-dev/compose.postgres.yaml up -d',
        ];
        yield 'postgres space syntax' => [
            ['--db-backend', 'postgres', '--print-cmd', 'down'],
            'docker compose -f docker-dev/compose.yaml -f docker-dev/compose.postgres.yaml down',
        ];
        yield 'mariadb overlay' => [
            ['up', '--db-backend=mariadb', '-d', '--dry-run'],
            'docker compose -f docker-dev/compose.yaml -f docker-dev/compose.mariadb.yaml up -d',
        ];
        yield 'exec preserves inner --dry-run flag' => [
            ['--dry-run', '--db-backend=postgres', 'exec', 'php', './bin/phrame', 'op:run', 'config.import', '--dry-run'],
            'docker compose -f docker-dev/compose.yaml -f docker-dev/compose.postgres.yaml exec php ./bin/phrame op:run config.import --dry-run',
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('validBinDevProvider')]
    public function testBinDevDryRunPrintsExpectedDockerComposeCommandWithoutDotEnv(array $args, string $expectedCommand): void
    {
        $sandbox = $this->createBinDevSandbox(withDotEnv: false);

        $process = new Process([$sandbox . '/bin/dev', ...$args], $sandbox);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());
        self::assertSame($expectedCommand, trim($process->getOutput()));
    }

    public function testBinDevDryRunIncludesRootEnvFileWhenPresent(): void
    {
        $sandbox = $this->createBinDevSandbox(withDotEnv: true);

        $process = new Process([$sandbox . '/bin/dev', '--dry-run', '--db-backend=postgres', 'up', '-d'], $sandbox);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(
            'docker compose --env-file .env -f docker-dev/compose.yaml -f docker-dev/compose.postgres.yaml up -d',
            trim($process->getOutput()),
        );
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
            'docker-dev/compose.yaml',
            'docker-dev/compose.postgres.yaml',
            'docker-dev/compose.mariadb.yaml',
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

        // Default docker-dev/compose.yaml MUST contain only php and nginx (zero DB containers) with docker-dev-relative paths.
        $defaultServices = $parsed['docker-dev/compose.yaml']['services'];
        self::assertIsArray($defaultServices);
        $defaultServiceNames = array_keys($defaultServices);
        sort($defaultServiceNames);
        self::assertSame(['nginx', 'php'], $defaultServiceNames);

        self::assertIsArray($defaultServices['php'] ?? null);
        self::assertIsArray($defaultServices['php']['build'] ?? null);
        self::assertSame('./php', $defaultServices['php']['build']['context'] ?? null);
        self::assertSame('${PHRAME_UID:-1000}:${PHRAME_GID:-1000}', $defaultServices['php']['user'] ?? null);
        self::assertSame(['..:/app'], $defaultServices['php']['volumes'] ?? null);
        self::assertIsArray($defaultServices['php']['environment'] ?? null);
        self::assertSame('/tmp/composer', $defaultServices['php']['environment']['COMPOSER_HOME'] ?? null);
        self::assertSame('/tmp', $defaultServices['php']['environment']['HOME'] ?? null);

        self::assertIsArray($defaultServices['nginx'] ?? null);
        self::assertSame(
            ['${PHRAME_HTTP_BIND:-127.0.0.1}:${PHRAME_HTTP_PORT:-8080}:80'],
            $defaultServices['nginx']['ports'] ?? null,
        );
        self::assertSame(
            ['..:/app:ro', './nginx/default.conf:/etc/nginx/conf.d/default.conf:ro'],
            $defaultServices['nginx']['volumes'] ?? null,
        );

        // Postgres overlay MUST define postgres service with healthcheck and wire php depends_on + PHRAME_DSN.
        $postgresServices = $parsed['docker-dev/compose.postgres.yaml']['services'];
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
        $mariadbServices = $parsed['docker-dev/compose.mariadb.yaml']['services'];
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
        $nginxConf = file_get_contents($this->projectRoot . '/docker-dev/nginx/default.conf');
        self::assertIsString($nginxConf);
        self::assertStringContainsString('server_tokens off;', $nginxConf);
        self::assertStringContainsString('root /app/public;', $nginxConf);
        self::assertStringContainsString('try_files $uri /index.php$is_args$args;', $nginxConf);
        self::assertStringContainsString('fastcgi_pass php:9000;', $nginxConf);
        self::assertStringContainsString('fastcgi_param HTTP_AUTHORIZATION $http_authorization if_not_empty;', $nginxConf);
        self::assertStringContainsString('location ~ /\.(?!well-known(?:/|$)) {', $nginxConf);
        self::assertStringContainsString('deny all;', $nginxConf);
        self::assertMatchesRegularExpression('/location\s+~\*\s+\\\\\.php\$\s*\{\s*return\s+404;\s*\}/', $nginxConf);

        // Verify the case-insensitive PHP deny rule matches mixed/uppercase .PHP extensions too.
        self::assertSame(1, preg_match('/location\s+~\*\s+(\S+)\s*\{/', $nginxConf, $phpMatches));
        $phpPattern = $phpMatches[1] ?? '';
        self::assertNotSame('', $phpPattern);
        $phpDenyRegex = '#' . $phpPattern . '#i';
        foreach (['/other.php', '/index.PHP', '/nested/script.PhP'] as $blockedPhpPath) {
            self::assertSame(
                1,
                preg_match($phpDenyRegex, $blockedPhpPath),
                sprintf('Expected Nginx case-insensitive PHP deny rule to match "%s".', $blockedPhpPath),
            );
        }

        // Verify the Nginx dotfile deny regex blocks hidden files (including dotfiles under /.well-known/)
        // while allowing /.well-known/ discovery endpoints through to the application.
        self::assertSame(1, preg_match('/location\s+~\s+(\S+)\s*\{/', $nginxConf, $matches));
        $pattern = $matches[1] ?? '';
        self::assertNotSame('', $pattern);
        $dotfileRegex = '#' . $pattern . '#';

        foreach ([
            '/.env',
            '/.git/HEAD',
            '/.htaccess',
            '/.well-known-fake',
            '/.well-known/.env',
            '/sub/.hidden',
        ] as $deniedPath) {
            self::assertSame(
                1,
                preg_match($dotfileRegex, $deniedPath),
                sprintf('Expected Nginx dotfile deny rule to block "%s".', $deniedPath),
            );
        }

        foreach ([
            '/.well-known',
            '/.well-known/oauth-protected-resource',
            '/.well-known/oauth-protected-resource/mcp',
            '/.well-known/oauth-authorization-server',
            '/.well-known/openid-configuration',
            '/.well-known/acme-challenge/token123',
        ] as $allowedPath) {
            self::assertSame(
                0,
                preg_match($dotfileRegex, $allowedPath),
                sprintf('Expected Nginx dotfile deny rule to allow "%s".', $allowedPath),
            );
        }

        $dockerfile = file_get_contents($this->projectRoot . '/docker-dev/php/Dockerfile');
        self::assertIsString($dockerfile);
        self::assertStringContainsString('FROM php:8.5-fpm-alpine', $dockerfile);
        self::assertStringContainsString('pdo_sqlite', $dockerfile);
        self::assertStringContainsString('pdo_pgsql', $dockerfile);
        self::assertStringContainsString('pdo_mysql', $dockerfile);
        self::assertStringContainsString('composer:2', $dockerfile);
        self::assertStringContainsString('error_log = /proc/self/fd/2', $dockerfile);
        self::assertStringContainsString('access.log = /proc/self/fd/2', $dockerfile);
        self::assertStringContainsString('expose_php = Off', $dockerfile);
    }

    public function testPhpDockerfileDisablesExposePhpIniDirective(): void
    {
        $dockerfile = file_get_contents($this->projectRoot . '/docker-dev/php/Dockerfile');
        self::assertIsString($dockerfile);

        $withoutComments = preg_replace('/^\s*#.*$/m', '', $dockerfile);
        self::assertIsString($withoutComments);

        $normalized = preg_replace('/\\\\\r?\n/', ' ', $withoutComments);
        self::assertIsString($normalized);

        self::assertMatchesRegularExpression(
            '/expose_php\s*=\s*Off\b[^>]*>\s*(?:\$PHP_INI_DIR|\$\{PHP_INI_DIR\}|\/usr\/local\/etc\/php)\/conf\.d\/[^\s;&|]+\.ini\b/i',
            $normalized,
            'Expected docker-dev/php/Dockerfile to write "expose_php = Off" into a PHP conf.d/*.ini file.',
        );
        self::assertDoesNotMatchRegularExpression(
            '/\bexpose_php\s*=\s*(?:On|1|true)\b/i',
            $normalized,
            'docker-dev/php/Dockerfile must not enable expose_php.',
        );
    }

    public function testPhpDockerfileInstallsRuntimeBashPackage(): void
    {
        $dockerfile = file_get_contents($this->projectRoot . '/docker-dev/php/Dockerfile');
        self::assertIsString($dockerfile);

        $withoutComments = preg_replace('/^\s*#.*$/m', '', $dockerfile);
        self::assertIsString($withoutComments);

        $normalized = preg_replace('/\\\\\r?\n/', ' ', $withoutComments);
        self::assertIsString($normalized);

        $matched = preg_match_all('/\bapk\s+add\b([^;&|\r\n#]+)/', $normalized, $apkMatches);
        self::assertIsInt($matched);
        self::assertGreaterThan(0, $matched, 'Expected at least one apk add command in docker-dev/php/Dockerfile.');

        $installsRuntimeBash = false;
        foreach ($apkMatches[1] as $apkArgs) {
            $tokens = preg_split('/\s+/', trim($apkArgs), -1, PREG_SPLIT_NO_EMPTY);
            self::assertIsArray($tokens);

            $isVirtual = false;
            foreach ($tokens as $token) {
                if ($token === '--virtual' || str_starts_with($token, '--virtual=') || $token === '-t') {
                    $isVirtual = true;
                    break;
                }
            }

            if ($isVirtual || !in_array('--no-cache', $tokens, true)) {
                continue;
            }

            foreach ($tokens as $token) {
                if ($token === 'bash' || preg_match('/^bash[=<>~]/', $token) === 1) {
                    $installsRuntimeBash = true;
                    break 2;
                }
            }
        }

        self::assertTrue(
            $installsRuntimeBash,
            'Expected docker-dev/php/Dockerfile to install the "bash" package in a non-virtual "apk add --no-cache" command.',
        );
        self::assertDoesNotMatchRegularExpression(
            '/\bapk\s+del\b[^;&|\r\n#]*\bbash\b/',
            $normalized,
            'docker-dev/php/Dockerfile must not uninstall "bash" via apk del.',
        );
    }

    public function testBinDevExportsHostUidAndGidAndRespectsOverrides(): void
    {
        $sandbox = $this->createBinDevSandbox(withDotEnv: false);
        $fakeBinDir = $sandbox . '/fake-bin';
        self::assertTrue(mkdir($fakeBinDir, 0o755, true));

        $fakeDocker = $fakeBinDir . '/docker';
        $shim = "#!/usr/bin/env bash\nprintf 'PHRAME_UID=%s\\nPHRAME_GID=%s\\nARGS=%s\\n' \"\${PHRAME_UID:-}\" \"\${PHRAME_GID:-}\" \"\$*\"\n";
        self::assertNotFalse(file_put_contents($fakeDocker, $shim));
        self::assertTrue(chmod($fakeDocker, 0o755));

        $idUid = new Process(['id', '-u'], $this->projectRoot);
        $idUid->run();
        self::assertSame(0, $idUid->getExitCode(), $idUid->getErrorOutput());
        $expectedUid = trim($idUid->getOutput());

        $idGid = new Process(['id', '-g'], $this->projectRoot);
        $idGid->run();
        self::assertSame(0, $idGid->getExitCode(), $idGid->getErrorOutput());
        $expectedGid = trim($idGid->getOutput());

        $pathEnv = $fakeBinDir . PATH_SEPARATOR . (is_string(getenv('PATH')) ? getenv('PATH') : '/usr/bin:/bin');

        $defaultProcess = new Process(
            [$sandbox . '/bin/dev', 'up', '-d'],
            $sandbox,
            [
                'PATH' => $pathEnv,
                'PHRAME_UID' => false,
                'PHRAME_GID' => false,
            ],
        );
        $defaultProcess->run();

        self::assertSame(0, $defaultProcess->getExitCode(), $defaultProcess->getErrorOutput());
        self::assertSame('', $defaultProcess->getErrorOutput());
        self::assertSame(
            sprintf("PHRAME_UID=%s\nPHRAME_GID=%s\nARGS=compose -f docker-dev/compose.yaml up -d", $expectedUid, $expectedGid),
            trim($defaultProcess->getOutput()),
        );

        $overrideProcess = new Process(
            [$sandbox . '/bin/dev', 'up', '-d'],
            $sandbox,
            [
                'PATH' => $pathEnv,
                'PHRAME_UID' => '2048',
                'PHRAME_GID' => '2049',
            ],
        );
        $overrideProcess->run();

        self::assertSame(0, $overrideProcess->getExitCode(), $overrideProcess->getErrorOutput());
        self::assertSame('', $overrideProcess->getErrorOutput());
        self::assertSame(
            "PHRAME_UID=2048\nPHRAME_GID=2049\nARGS=compose -f docker-dev/compose.yaml up -d",
            trim($overrideProcess->getOutput()),
        );
    }

    public function testDockerComposeConfigValidatesWhenDockerCliIsAvailable(): void
    {
        $versionCheck = new Process(['docker', 'compose', 'version'], $this->projectRoot);
        $versionCheck->run();
        if ($versionCheck->getExitCode() !== 0) {
            self::markTestSkipped('docker compose CLI is not available in this environment.');
        }

        foreach ([
            ['docker', 'compose', '-f', 'docker-dev/compose.yaml', 'config', '-q'],
            ['docker', 'compose', '-f', 'docker-dev/compose.yaml', '-f', 'docker-dev/compose.postgres.yaml', 'config', '-q'],
            ['docker', 'compose', '-f', 'docker-dev/compose.yaml', '-f', 'docker-dev/compose.mariadb.yaml', 'config', '-q'],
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

    private function createBinDevSandbox(bool $withDotEnv): string
    {
        $sandbox = sys_get_temp_dir() . '/phrame-dev-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($sandbox . '/bin', 0o755, true));
        $this->tempDirs[] = $sandbox;

        $target = $sandbox . '/bin/dev';
        self::assertTrue(copy($this->projectRoot . '/bin/dev', $target));
        self::assertTrue(chmod($target, 0o755));

        if ($withDotEnv) {
            self::assertNotFalse(file_put_contents($sandbox . '/.env', "PHRAME_HTTP_PORT=8081\n"));
        }

        return $sandbox;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
