<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Command\SiteInstallCommand;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Schema\UserSchemaInstaller;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Fast test-only database seeder that installs schemas and creates the default admin
 * role/user using a low-cost bcrypt hash (cost=4, cached per process) instead of
 * production Argon2id hashing.
 */
final class TestSiteSeeder
{
    public const string DEFAULT_PASSWORD = 'InitialAdminPassword123!';

    private static ?string $cachedHash = null;

    public static function seed(
        ContainerInterface $container,
        string $username = SiteInstallCommand::DEFAULT_ADMIN_USER,
        string $email = SiteInstallCommand::DEFAULT_ADMIN_EMAIL,
        string $password = self::DEFAULT_PASSWORD,
    ): User {
        $runner = $container->get(SchemaInstallRunner::class);
        if (!$runner instanceof SchemaInstallRunner) {
            throw new RuntimeException('Container missing SchemaInstallRunner for TestSiteSeeder.');
        }

        $runner->installAll();

        return self::seedAdminRoleAndUser($container, $username, $email, $password);
    }

    /**
     * Installs only UserSchemaInstaller and seeds the admin role/user, leaving other
     * module schemas untouched so schema-installation tests can assert fresh creation
     * without paying Argon2id hashing costs.
     */
    public static function seedAdminUserOnly(
        ContainerInterface $container,
        string $username = SiteInstallCommand::DEFAULT_ADMIN_USER,
        string $email = SiteInstallCommand::DEFAULT_ADMIN_EMAIL,
        string $password = self::DEFAULT_PASSWORD,
    ): User {
        $userSchemaInstaller = $container->get(UserSchemaInstaller::class);
        if (!$userSchemaInstaller instanceof UserSchemaInstaller) {
            throw new RuntimeException('Container missing UserSchemaInstaller for TestSiteSeeder.');
        }

        $userSchemaInstaller->install();

        return self::seedAdminRoleAndUser($container, $username, $email, $password);
    }

    public static function fastHash(string $password = self::DEFAULT_PASSWORD): string
    {
        if ($password === self::DEFAULT_PASSWORD) {
            return self::$cachedHash ??= password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        }

        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    private static function seedAdminRoleAndUser(
        ContainerInterface $container,
        string $username,
        string $email,
        string $password,
    ): User {
        $roles = $container->get(RoleRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $clock = $container->get(ClockInterface::class);

        if (
            !$roles instanceof RoleRepositoryInterface
            || !$users instanceof UserRepositoryInterface
            || !$clock instanceof ClockInterface
        ) {
            throw new RuntimeException('Container missing user/role/clock services for TestSiteSeeder.');
        }

        $adminRole = $roles->findByName(SiteInstallCommand::ADMIN_ROLE_NAME);
        if ($adminRole === null) {
            $adminRole = new Role(
                id: SiteInstallCommand::ADMIN_ROLE_ID,
                name: SiteInstallCommand::ADMIN_ROLE_NAME,
                label: 'Administrator',
                permissions: ['*'],
            );
            $roles->save($adminRole);
        }

        $existing = $users->findByUsername($username);
        if ($existing !== null) {
            return $existing;
        }

        $now = $clock->now();
        $user = new User(
            id: 'usr_' . bin2hex(random_bytes(16)),
            username: $username,
            email: $email,
            active: true,
            roleIds: [$adminRole->id],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: self::fastHash($password),
        );
        $users->save($user);

        return $user;
    }
}
