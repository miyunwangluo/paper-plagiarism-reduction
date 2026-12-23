<?php
declare(strict_types=1);

namespace app\service;

use PDO;
use PDOException;
use RuntimeException;

final class InstallService
{
    private const SCHEMA_VERSION = 1;

    public static function hasInstallLock(): bool
    {
        $path = app()->getRootPath() . 'runtime/install.lock';
        return is_file($path) && !is_link($path);
    }

    public static function isInstalled(): bool
    {
        $root = app()->getRootPath();

        $config = self::environmentConfig();
        if ($config['database'] === '') {
            return false;
        }

        try {
            $pdo = self::databaseConnection($config);
            $tables = self::tableNames($pdo);
            if (in_array('cnki_aigc_installations', $tables, true)) {
                $ready = (bool) $pdo->query('SELECT 1 FROM `cnki_aigc_installations` WHERE `id`=1 LIMIT 1')->fetchColumn();
            } else {
                $ready = in_array('cnki_aigc_admins', $tables, true)
                    && in_array('cnki_aigc_users', $tables, true)
                    && in_array('cnki_aigc_api_usage_logs', $tables, true)
                    && (bool) $pdo->query('SELECT 1 FROM `cnki_aigc_admins` WHERE `status`=\'active\' LIMIT 1')->fetchColumn();
            }
            if ($ready) {
                try {
                    self::writeLock($root);
                } catch (RuntimeException) {
                    // Existing databases remain usable if the runtime lock directory is read-only.
                }
            }
            return $ready;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function testConnection(array $input): void
    {
        $config = self::validateInput($input);
        self::assertWritablePaths();
        try {
            $pdo = self::serverConnection($config);
            $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $stmt->execute([$config['database']]);
            $exists = (bool) $stmt->fetchColumn();
            if ($exists) {
                self::databaseConnection($config);
            }
        } catch (\Throwable) {
            throw new RuntimeException('连接失败，请检查 MySQL 地址、端口、用户名、密码及数据库访问权限。');
        }
    }

    public static function install(array $input): array
    {
        $config = self::validateInput($input);
        self::assertWritablePaths();
        $root = app()->getRootPath();
        $lockHandle = self::acquireInstallLock($root);
        try {
            if (self::isInstalled()) {
                throw new RuntimeException('系统已经安装，不能重复执行安装。');
            }

            $pdo = self::connectOrCreateDatabase($config);
            $schemaPath = $root . 'database/install.sql';
            $schema = file_get_contents($schemaPath);
            if ($schema === false || trim($schema) === '') {
                throw new RuntimeException('初始化数据库文件不可用，请重新部署完整程序包。');
            }
            $statements = self::splitSql($schema);
            $expectedTables = self::schemaTableNames($statements);
            $existingTables = self::tableNames($pdo);
            if ($existingTables && self::resumeCompletedInstallation($pdo, $existingTables, $expectedTables, $config, $root)) {
                $row = $pdo->query('SELECT `installed_by_admin_id` FROM `cnki_aigc_installations` WHERE `id`=1')->fetch();
                return ['admin_username' => $config['admin_username'], 'admin_id' => (int) $row['installed_by_admin_id'], 'recovered' => true];
            }
            if ($existingTables && !self::isEmptyInstallSchema($pdo, $existingTables, $expectedTables)) {
                throw new RuntimeException('目标数据库不是空库或包含未完成安装。为保护现有数据，安装器不会删除或覆盖表；请指定一个新的空数据库。');
            }
            foreach ($statements as $statement) {
                $pdo->exec($statement);
            }

            $adminId = self::seed($pdo, $config['admin_username'], $config['admin_password']);
            self::writeEnvironment($root, $config);
            self::writeLock($root, $config['database']);
            return ['admin_username' => $config['admin_username'], 'admin_id' => $adminId, 'recovered' => false];
        } catch (PDOException $e) {
            throw new RuntimeException('数据库初始化失败。请确认目标库为空、账号有建库/建表权限，并检查 PHP MySQL 扩展。失败的数据库不会被自动清空。');
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
            @unlink($root . 'runtime/install.locking');
        }
    }

    public static function validateInput(array $input): array
    {
        $host = trim((string) ($input['db_host'] ?? ''));
        $port = trim((string) ($input['db_port'] ?? '3306'));
        $database = trim((string) ($input['db_name'] ?? ''));
        $username = trim((string) ($input['db_user'] ?? ''));
        $password = (string) ($input['db_password'] ?? '');
        $admin = trim((string) ($input['admin_username'] ?? ''));
        $adminPassword = (string) ($input['admin_password'] ?? '');
        $adminPasswordConfirm = (string) ($input['admin_password_confirm'] ?? '');

        if ($host === '' || strlen($host) > 253 || !preg_match('/^[A-Za-z0-9._:-]+$/', $host)) {
            throw new RuntimeException('MySQL 主机名格式不正确。');
        }
        if (!preg_match('/^\d{1,5}$/', $port) || (int) $port < 1 || (int) $port > 65535) {
            throw new RuntimeException('MySQL 端口格式不正确。');
        }
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $database)) {
            throw new RuntimeException('数据库名称只允许 1-64 位字母、数字和下划线。');
        }
        if ($username === '' || strlen($username) > 128 || str_contains($username, "\0") || str_contains($username, "\n") || str_contains($username, "\r")) {
            throw new RuntimeException('MySQL 用户名不能为空或包含换行。');
        }
        if (strlen($password) > 512 || str_contains($password, "\0") || str_contains($password, "\n") || str_contains($password, "\r")) {
            throw new RuntimeException('MySQL 密码长度或格式不正确。');
        }
        if (!preg_match('/^[A-Za-z0-9_.@-]{3,64}$/', $admin)) {
            throw new RuntimeException('Admin 用户名需为 3-64 位字母、数字、点、下划线、@ 或短横线。');
        }
        if (strlen($adminPassword) < 14 || strlen($adminPassword) > 256 || str_contains($adminPassword, "\0") || str_contains($adminPassword, "\n") || str_contains($adminPassword, "\r")) {
            throw new RuntimeException('Admin 密码需为 14-256 位，且不能包含换行。');
        }
        if (!hash_equals($adminPassword, $adminPasswordConfirm)) {
            throw new RuntimeException('两次输入的 Admin 密码不一致。');
        }

        return [
            'host' => $host,
            'port' => (int) $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'admin_username' => $admin,
            'admin_password' => $adminPassword,
        ];
    }

    private static function schemaTableNames(array $statements): array
    {
        $names = [];
        foreach ($statements as $statement) {
            if (preg_match('/^CREATE TABLE IF NOT EXISTS `([^`]+)`/i', ltrim($statement), $match)) {
                $names[] = $match[1];
            }
        }
        if (!$names) {
            throw new RuntimeException('初始化 SQL 文件没有可识别的数据表。');
        }
        sort($names);
        return $names;
    }

    private static function isEmptyInstallSchema(PDO $pdo, array $existingTables, array $expectedTables): bool
    {
        sort($existingTables);
        if ($existingTables !== $expectedTables) {
            return false;
        }
        foreach ($expectedTables as $table) {
            if ((int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() !== 0) {
                return false;
            }
        }
        return true;
    }

    private static function resumeCompletedInstallation(PDO $pdo, array $existingTables, array $expectedTables, array $config, string $root): bool
    {
        sort($existingTables);
        if ($existingTables !== $expectedTables) {
            return false;
        }
        $row = $pdo->query('SELECT i.`installed_by_admin_id`,a.`username`,a.`password_hash` FROM `cnki_aigc_installations` i INNER JOIN `cnki_aigc_admins` a ON a.`id`=i.`installed_by_admin_id` WHERE i.`id`=1 LIMIT 1')->fetch();
        if (!$row || !hash_equals((string) $row['username'], $config['admin_username']) || !password_verify($config['admin_password'], (string) $row['password_hash'])) {
            return false;
        }
        self::writeEnvironment($root, [
            'host' => $config['host'] ?? '',
            'port' => (int) ($config['port'] ?? 3306),
            'database' => $config['database'] ?? '',
            'username' => $config['username'] ?? '',
            'password' => $config['password'] ?? '',
            'admin_username' => $config['admin_username'],
            'admin_password' => $config['admin_password'],
        ]);
        self::writeLock($root, $config['database'] ?? '');
        return true;
    }

    private static function seed(PDO $pdo, string $adminUsername, string $adminPassword): int
    {
        $pdo->beginTransaction();
        try {
            $now = date('Y-m-d H:i:s');
            $admin = $pdo->prepare('INSERT INTO `cnki_aigc_admins` (`username`,`password_hash`,`status`,`created_at`,`updated_at`) VALUES (?,?,\'active\',?,?)');
            $admin->execute([$adminUsername, password_hash($adminPassword, PASSWORD_DEFAULT), $now, $now]);
            $adminId = (int) $pdo->lastInsertId();

            $gateway = $pdo->prepare('INSERT INTO `cnki_aigc_gateway_settings` (`id`,`upstream_enabled`,`upstream_base_url`,`upstream_timeout`,`updated_by_admin_id`,`updated_at`) VALUES (1,0,\'https://xueshu.51hots.com\',120,NULL,?)');
            $gateway->execute([$now]);
            $signin = $pdo->prepare('INSERT INTO `cnki_aigc_signin_configs` (`id`,`enabled`,`daily_points`,`streak_days`,`streak_bonus_points`,`updated_by_admin_id`,`updated_at`) VALUES (1,1,10,7,30,NULL,?)');
            $signin->execute([$now]);

            $price = $pdo->prepare('INSERT INTO `cnki_aigc_api_prices` (`endpoint`,`service_code`,`unit_name`,`unit_price`,`is_active`,`created_at`,`updated_at`) VALUES (?,?,\'1000_chars\',?,1,?,?)');
            foreach ([
                ['/api/v1/aigc/check', 'aigc_check', '0.50'],
                ['/api/v1/aigc/reduce', 'reduce_aigc', '0.80'],
                ['/api/v1/paper/rewrite', 'reduce_plag', '0.80'],
            ] as [$endpoint, $code, $amount]) {
                $price->execute([$endpoint, $code, $amount, $now, $now]);
            }

            $package = $pdo->prepare('INSERT INTO `cnki_aigc_recharge_packages` (`name`,`amount`,`bonus_amount`,`is_active`,`sort_order`,`created_at`,`updated_at`) VALUES (?,?,?,1,?,?,?)');
            foreach ([['体验充值','10.00','0.00',10],['标准充值','50.00','0.00',20],['进阶充值','100.00','10.00',30]] as [$name, $amount, $bonus, $sort]) {
                $package->execute([$name, $amount, $bonus, $sort, $now, $now]);
            }
            $marketing = $pdo->prepare('INSERT INTO `cnki_aigc_marketing_config` (`id`,`referral_enabled`,`inviter_points`,`invitee_points`,`updated_at`) VALUES (1,1,100,50,?)');
            $marketing->execute([$now]);
            $installed = $pdo->prepare('INSERT INTO `cnki_aigc_installations` (`id`,`schema_version`,`installed_by_admin_id`,`installed_at`) VALUES (1,?,?,?)');
            $installed->execute([self::SCHEMA_VERSION, $adminId, $now]);
            $pdo->commit();
            return $adminId;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function connectOrCreateDatabase(array $config): PDO
    {
        $server = self::serverConnection($config);
        $stmt = $server->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $stmt->execute([$config['database']]);
        if (!$stmt->fetchColumn()) {
            try {
                $server->exec('CREATE DATABASE `' . $config['database'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            } catch (PDOException) {
                // Existing databases may be usable even when this account lacks CREATE DATABASE privilege.
            }
        }
        return self::databaseConnection($config);
    }

    private static function serverConnection(array $config): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['host'], $config['port']);
        return new PDO($dsn, $config['username'], $config['password'], self::pdoOptions());
    }

    private static function databaseConnection(array $config): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']);
        return new PDO($dsn, $config['username'], $config['password'], self::pdoOptions());
    }

    private static function pdoOptions(): array
    {
        return [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    }

    private static function tableNames(PDO $pdo): array
    {
        return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function environmentConfig(): array
    {
        return [
            'host' => (string) env('DB_HOST', ''),
            'port' => (int) env('DB_PORT', 3306),
            'database' => (string) env('DB_NAME', ''),
            'username' => (string) env('DB_USER', ''),
            'password' => (string) env('DB_PASS', ''),
        ];
    }

    private static function assertWritablePaths(): void
    {
        $root = app()->getRootPath();
        if (is_link($root . '.env')) {
            throw new RuntimeException('.env 配置路径异常，请检查符号链接后重试。');
        }
        if (is_file($root . '.env') ? !is_writable($root . '.env') : !is_writable($root)) {
            throw new RuntimeException('程序目录当前不可写，无法安全保存数据库配置。请调整部署权限后重试。');
        }
        if (is_link($root . 'runtime/install.lock') || is_link($root . 'runtime/install.locking')) {
            throw new RuntimeException('安装状态文件路径异常，请检查 runtime 目录。');
        }
        if (!is_dir($root . 'runtime') && !@mkdir($root . 'runtime', 0750, true) && !is_dir($root . 'runtime')) {
            throw new RuntimeException('runtime 目录不可写，无法创建安装锁。');
        }
        if (!is_writable($root . 'runtime')) {
            throw new RuntimeException('runtime 目录不可写，无法创建安装锁。');
        }
    }

    private static function acquireInstallLock(string $root)
    {
        $path = $root . 'runtime/install.locking';
        $handle = fopen($path, 'c');
        if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) fclose($handle);
            throw new RuntimeException('安装正在进行中，请稍后刷新页面。');
        }
        return $handle;
    }

    private static function writeLock(string $root, string $database = ''): void
    {
        $path = $root . 'runtime/install.lock';
        if (is_link($path)) {
            throw new RuntimeException('安装锁文件路径异常。');
        }
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $payload = json_encode(['schema_version' => self::SCHEMA_VERSION, 'database' => $database, 'installed_at' => date(DATE_ATOM)], JSON_UNESCAPED_SLASHES);
        if (file_put_contents($tmp, $payload, LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('无法写入安装完成锁，请检查 runtime 目录权限。');
        }
        @chmod($path, 0640);
    }

    private static function writeEnvironment(string $root, array $config): void
    {
        $path = $root . '.env';
        if (is_link($path)) {
            throw new RuntimeException('.env 配置路径异常，安装已停止。');
        }
        $contents = is_file($path) ? file_get_contents($path) : '';
        if ($contents === false) {
            throw new RuntimeException('无法读取现有 .env 配置。');
        }
        $paymentKey = self::existingEnvironmentValue($contents, 'PAYMENT_CREDENTIALS_KEY');
        if ($paymentKey === null || $paymentKey === '' || str_contains(strtolower($paymentKey), 'replace-with')) {
            $paymentKey = bin2hex(random_bytes(32));
        }
        $values = [
            'APP_DEBUG' => 'false',
            'APP_ENV' => 'production',
            'DB_DRIVER' => 'mysql',
            'DB_TYPE' => 'mysql',
            'DB_HOST' => $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_NAME' => $config['database'],
            'DB_USER' => $config['username'],
            'DB_PASS' => $config['password'],
            'DB_CHARSET' => 'utf8mb4',
            'DB_PREFIX' => '',
            'ADMIN_USERNAME' => $config['admin_username'],
            'ADMIN_PASSWORD' => '',
            'TOKEN_TTL' => '604800',
            'ADMIN_TOKEN_TTL' => '28800',
            'CNKI_AIGC_REGISTER_BALANCE' => '0.00',
            'PAYMENT_CREDENTIALS_KEY' => $paymentKey,
        ];
        foreach ($values as $key => $value) {
            $line = $key . '=' . self::dotenvQuote($value);
            $pattern = '/^\s*' . preg_quote($key, '/') . '\s*=.*$/m';
            if (preg_match($pattern, $contents)) {
                $contents = preg_replace_callback($pattern, static fn (): string => $line, $contents);
            } else {
                $contents = rtrim($contents) . ($contents === '' ? '' : "\n") . $line . "\n";
            }
        }
        foreach ([
            'AIGC_UPSTREAM_ENABLED' => 'false',
            'AIGC_UPSTREAM_BASE_URL' => 'https://xueshu.51hots.com',
            'AIGC_UPSTREAM_API_KEY' => '',
            'AIGC_UPSTREAM_TIMEOUT' => '120',
            'PAYMENT_ORDER_TTL' => '1800',
        ] as $key => $value) {
            $pattern = '/^\s*' . preg_quote($key, '/') . '\s*=/m';
            if (!preg_match($pattern, $contents)) {
                $contents = rtrim($contents) . ($contents === '' ? '' : "\n") . $key . '=' . self::dotenvQuote($value) . "\n";
            }
        }
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException('无法保存 .env 配置，请检查程序目录权限。');
        }
        @chmod($tmp, 0600);
        $backup = null;
        if (is_file($path)) {
            $backup = $path . '.' . bin2hex(random_bytes(6)) . '.bak';
            if (!rename($path, $backup)) {
                @unlink($tmp);
                throw new RuntimeException('无法安全更新现有 .env 配置。');
            }
        }
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            if ($backup !== null) @rename($backup, $path);
            throw new RuntimeException('无法保存 .env 配置，请检查程序目录权限。');
        }
        @chmod($path, 0600);
        if ($backup !== null) @unlink($backup);
    }

    private static function existingEnvironmentValue(string $contents, string $key): ?string
    {
        $pattern = '/^\\s*' . preg_quote($key, '/') . '\\s*=\\s*(.*?)\\s*$/m';
        if (!preg_match($pattern, $contents, $matches)) {
            return null;
        }
        $value = trim($matches[1]);
        if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
            return stripcslashes(substr($value, 1, -1));
        }
        if (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'") {
            return substr($value, 1, -1);
        }
        return $value;
    }

    private static function dotenvQuote(string $value): string
    {
        if (str_contains($value, "\0") || str_contains($value, "\r") || str_contains($value, "\n")) {
            throw new RuntimeException('配置值包含不支持的控制字符。');
        }
        return '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value) . '"';
    }

    private static function splitSql(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $quote = '';
        $lineComment = false;
        $blockComment = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($lineComment) {
                if ($char === "\n") $lineComment = false;
                continue;
            }
            if ($blockComment) {
                if ($char === '*' && $next === '/') { $blockComment = false; $i++; }
                continue;
            }
            if ($quote !== '') {
                $buffer .= $char;
                if ($char === '\\' && $next !== '') { $buffer .= $next; $i++; continue; }
                if ($char === $quote) {
                    if ($next === $quote) { $buffer .= $next; $i++; continue; }
                    $quote = '';
                }
                continue;
            }
            if ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) { $lineComment = true; $i++; continue; }
            if ($char === '#') { $lineComment = true; continue; }
            if ($char === '/' && $next === '*') { $blockComment = true; $i++; continue; }
            if ($char === "'" || $char === '"' || $char === '`') { $quote = $char; $buffer .= $char; continue; }
            if ($char === ';') {
                if (trim($buffer) !== '') $statements[] = trim($buffer);
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        if (trim($buffer) !== '') $statements[] = trim($buffer);
        if ($quote !== '' || $blockComment) throw new RuntimeException('初始化 SQL 文件格式不完整。');
        return $statements;
    }
}
