<?php
declare(strict_types=1);

namespace app;

use app\service\MemberService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

final class AigcSeedCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('aigc:seed')->setDescription('写入会员门户初始套餐、价格和开发账户');
    }

    protected function execute(Input $input, Output $output): int
    {
        $now = date('Y-m-d H:i:s');
        $adminUsername = trim((string) env('ADMIN_USERNAME', ''));
        $adminPassword = (string) env('ADMIN_PASSWORD', '');
        $existingAdmin = $adminUsername !== ''
            ? Db::name('cnki_aigc_admins')->where('username', $adminUsername)->find()
            : null;
        if (!$existingAdmin) {
            if ($adminUsername === '' || strlen($adminPassword) < 14 || str_contains(strtolower($adminPassword), 'replace-with')) {
                throw new \RuntimeException('首次初始化 Admin 需配置用户名和至少 14 位的随机密码');
            }
            Db::name('cnki_aigc_admins')->insert([
                'username' => $adminUsername,
                'password_hash' => password_hash($adminPassword, PASSWORD_DEFAULT),
                'status' => 'active',
                'last_login_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $gatewayBase = rtrim((string) env('AIGC_UPSTREAM_BASE_URL', 'https://xueshu.51hots.com'), '/');
        $gatewayEnabled = filter_var(env('AIGC_UPSTREAM_ENABLED', false), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        self::insertIfMissing('cnki_aigc_gateway_settings', ['id' => 1], [
            'id' => 1,
            'upstream_enabled' => $gatewayEnabled,
            'upstream_base_url' => $gatewayBase,
            'upstream_timeout' => max(15, min(300, (int) env('AIGC_UPSTREAM_TIMEOUT', 120))),
            'updated_by_admin_id' => null,
            'updated_at' => $now,
        ]);

        self::insertIfMissing('cnki_aigc_signin_configs', ['id' => 1], [
            'id' => 1,
            'enabled' => 1,
            'daily_points' => 10,
            'streak_days' => 7,
            'streak_bonus_points' => 30,
            'updated_by_admin_id' => null,
            'updated_at' => $now,
        ]);

        if ((string) env('APP_ENV', 'development') !== 'production') {
            self::insertIfMissing('cnki_aigc_users', ['username' => 'publisher'], [
                'username' => 'publisher',
                'email' => null,
                'password_hash' => password_hash('change-me-now', PASSWORD_DEFAULT),
                'balance' => '20.00',
                'points_balance' => 0,
                'referral_code' => MemberService::makeReferralCode(),
                'inviter_id' => null,
                'status' => 'active',
                'total_spent' => '0.00',
                'total_calls' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Db::name('cnki_aigc_users')->where('username', 'publisher')->whereNull('referral_code')->update([
                'referral_code' => MemberService::makeReferralCode(),
                'updated_at' => $now,
            ]);
        }

        foreach ([
            ['/api/v1/aigc/check', 'aigc_check', '0.50'],
            ['/api/v1/aigc/reduce', 'reduce_aigc', '0.80'],
            ['/api/v1/paper/rewrite', 'reduce_plag', '0.80'],
        ] as [$endpoint, $code, $price]) {
            self::insertIfMissing('cnki_aigc_api_prices', ['endpoint' => $endpoint], [
                'endpoint' => $endpoint,
                'service_code' => $code,
                'unit_name' => '1000_chars',
                'unit_price' => $price,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ([
            ['体验充值', '10.00', '0.00', 10],
            ['标准充值', '50.00', '0.00', 20],
            ['进阶充值', '100.00', '10.00', 30],
        ] as [$name, $amount, $bonus, $sort]) {
            self::insertIfMissing('cnki_aigc_recharge_packages', ['name' => $name], [
                'name' => $name,
                'amount' => $amount,
                'bonus_amount' => $bonus,
                'is_active' => 1,
                'sort_order' => $sort,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        self::insertIfMissing('cnki_aigc_marketing_config', ['id' => 1], [
            'id' => 1,
            'referral_enabled' => 1,
            'inviter_points' => 100,
            'invitee_points' => 50,
            'updated_at' => $now,
        ]);

        $output->writeln('<info>会员门户、Admin 账户、服务价格、充值套餐和营销配置已就绪。</info>');
        if ((string) env('APP_ENV', 'development') !== 'production') {
            $output->writeln('<comment>本地开发账户 publisher / change-me-now 已准备。</comment>');
        }
        $output->writeln('<comment>管理员用户名来自 ADMIN_USERNAME；密码仅从 ADMIN_PASSWORD 环境变量读取。</comment>');
        return 0;
    }

    private static function insertIfMissing(string $table, array $where, array $data): void
    {
        if (!Db::name($table)->where($where)->find()) {
            Db::name($table)->insert($data);
        }
    }
}
