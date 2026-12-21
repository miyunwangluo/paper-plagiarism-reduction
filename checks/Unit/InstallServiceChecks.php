<?php
declare(strict_types=1);

namespace Checks\Unit;

use app\service\InstallService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class InstallServiceChecks extends TestCase
{
    #[Test]
    public function validatesDatabaseAndAdminSettings(): void
    {
        $config = InstallService::validateInput([
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
            'db_name' => 'cnki_aigc_install_check',
            'db_user' => 'installer',
            'db_password' => 'p@ss#word',
            'admin_username' => 'site-admin',
            'admin_password' => 'Strong-password-2026',
            'admin_password_confirm' => 'Strong-password-2026',
        ]);
        self::assertSame('cnki_aigc_install_check', $config['database']);
        self::assertSame('p@ss#word', $config['password']);
        self::assertSame('site-admin', $config['admin_username']);
    }

    #[Test]
    public function rejectsDatabaseIdentifierInjection(): void
    {
        $this->expectException(RuntimeException::class);
        InstallService::validateInput([
            'db_host' => '127.0.0.1',
            'db_name' => 'valid` DROP DATABASE x',
            'db_user' => 'installer',
            'admin_username' => 'site-admin',
            'admin_password' => 'Strong-password-2026',
            'admin_password_confirm' => 'Strong-password-2026',
        ]);
    }

    #[Test]
    public function rejectsMismatchedAdminPasswords(): void
    {
        $this->expectException(RuntimeException::class);
        InstallService::validateInput([
            'db_host' => '127.0.0.1',
            'db_name' => 'cnki_aigc_install_check',
            'db_user' => 'installer',
            'admin_username' => 'site-admin',
            'admin_password' => 'Strong-password-2026',
            'admin_password_confirm' => 'Different-password-2026',
        ]);
    }
}
