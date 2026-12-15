<?php
/**
 * YADETO JSON API — single-entry PHP backend
 *
 * Upload this entire `php-api/` folder to your hosting (e.g. inside public_html/api/).
 * The frontend talks to this file via POST with a JSON body: { "action": "...", ...params }
 *
 * On first run it automatically creates all required MySQL tables.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');
set_time_limit(120);
ini_set('max_execution_time', '120');

// ─── CORS ─────────────────────────────────────────────────────
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Client-Info, Apikey');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ─── Config ───────────────────────────────────────────────────
$config = require __DIR__ . '/config.php';

// ─── Database ─────────────────────────────────────────────────
function db(): PDO {
    global $config;
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $dsn = "mysql:host={$config['db_host']};dbname={$config['db_name']};charset={$config['db_charset']}";
    try {
        $pdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        json_error('خطا در اتصال به دیتابیس', 500);
    }
    return $pdo;
}

// ─── Helpers ──────────────────────────────────────────────────
function json_out($data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(string $msg, int $status = 400): void {
    json_out(['error' => $msg], $status);
}

function body(): array {
    static $b = null;
    if ($b === null) {
        $raw = file_get_contents('php://input');
        $b = json_decode($raw, true) ?? [];
    }
    return $b;
}

function action(): string {
    // The frontend sends action inside the JSON body for most calls.
    $a = body()['action'] ?? '';
    if ($a) return $a;
    // For ai_proxy the action comes as a query param.
    return $_GET['action'] ?? '';
}

function gen_uuid(): string {
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function gen_token(): string {
    return bin2hex(random_bytes(32));
}

function gen_otp(): string {
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function hash_password(string $pw): string {
    return hash('sha256', $pw);
}

function get_auth_token(): ?string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', $h, $m)) return trim($m[1]);
    return null;
}

function now_iso(): string {
    return date('Y-m-d H:i:s');
}

// ─── Table Auto-Creation ──────────────────────────────────────
function init_tables(): void {
    $pdo = db();
    $ddl = [
        "CREATE TABLE IF NOT EXISTS YADETO_users (
            id CHAR(36) PRIMARY KEY,
            phone VARCHAR(20) UNIQUE NOT NULL,
            full_name TEXT DEFAULT '',
            password_hash TEXT NULL,
            is_admin TINYINT(1) DEFAULT 0,
            coins INT DEFAULT 10,
            plan_type VARCHAR(20) DEFAULT 'free',
            ai_assistant_usage_this_month INT DEFAULT 0,
            template_usage_this_month INT DEFAULT 0,
            usage_cycle_start DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS YADETO_otp_codes (
            id CHAR(36) PRIMARY KEY,
            phone VARCHAR(20) NOT NULL,
            code VARCHAR(6) NOT NULL,
            expires_at DATETIME NOT NULL,
            used TINYINT(1) DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_otp_phone (phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS YADETO_sessions (
            token VARCHAR(64) PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            phone VARCHAR(20) NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            INDEX idx_sessions_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS YADETO_settings (
            id INT PRIMARY KEY DEFAULT 1,
            sms_api_key TEXT DEFAULT '',
            sms_pattern_code TEXT DEFAULT '',
            sms_line_number TEXT DEFAULT '',
            ai_api_url TEXT DEFAULT '',
            ai_api_key TEXT DEFAULT '',
            ai_models TEXT DEFAULT '',
            web_search_api_key TEXT DEFAULT '',
            zarinpal_merchant_id TEXT DEFAULT '',
            zarinpal_sandbox TINYINT(1) DEFAULT 1,
            bazaar_client_id TEXT DEFAULT '',
            bazaar_client_secret TEXT DEFAULT '',
            bazaar_refresh_token TEXT DEFAULT '',
            bazaar_access_token TEXT DEFAULT '',
            bazaar_access_token_expires DATETIME NULL,
            basic_price_toman INT NOT NULL DEFAULT 299000,
            pro_price_toman INT NOT NULL DEFAULT 599000,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT single_row CHECK (id = 1)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS calendar_tasks (
            id CHAR(36) PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            title TEXT DEFAULT '',
            description TEXT NULL,
            due_date DATE NOT NULL,
            due_time TIME NULL,
            duration INT DEFAULT 60,
            priority VARCHAR(10) DEFAULT 'medium',
            category VARCHAR(20) DEFAULT 'other',
            status VARCHAR(12) DEFAULT 'pending',
            recurrence VARCHAR(16) DEFAULT 'none',
            recurrence_end_date DATE NULL,
            day_of_month INT NULL,
            month_of_year INT NULL,
            reminder INT NULL,
            completed_at DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cal_tasks_user (user_id),
            INDEX idx_cal_tasks_due (due_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS calendar_events (
            id CHAR(36) PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            title TEXT DEFAULT '',
            description TEXT NULL,
            event_date DATE NOT NULL,
            start_time TIME NOT NULL,
            end_time TIME NULL,
            location TEXT NULL,
            category VARCHAR(20) DEFAULT 'work',
            color VARCHAR(7) DEFAULT '#4f46e5',
            reminder INT NULL,
            recurrence VARCHAR(16) DEFAULT 'none',
            recurrence_end_date DATE NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cal_events_user (user_id),
            INDEX idx_cal_events_date (event_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS calendar_preferences (
            user_id CHAR(36) PRIMARY KEY,
            dark_mode TINYINT(1) DEFAULT 0,
            persian_numbers TINYINT(1) DEFAULT 1,
            work_start VARCHAR(5) DEFAULT '08:00',
            work_end VARCHAR(5) DEFAULT '20:00',
            work_days TEXT DEFAULT '[0,1,2,3,4]',
            default_reminder INT DEFAULT 15,
            notifications_enabled TINYINT(1) DEFAULT 1,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS coin_orders (
            id CHAR(36) PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            amount_toman INT NOT NULL,
            coins INT NOT NULL,
            status VARCHAR(20) DEFAULT 'pending',
            authority TEXT DEFAULT '',
            ref_id TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            paid_at DATETIME NULL,
            INDEX idx_orders_user (user_id),
            INDEX idx_orders_authority (authority(50))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS plan_orders (
            id CHAR(36) PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            plan_id VARCHAR(20) NOT NULL,
            amount_toman INT NOT NULL,
            status VARCHAR(20) DEFAULT 'pending',
            authority TEXT DEFAULT '',
            ref_id TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            paid_at DATETIME NULL,
            duration_months INT NOT NULL DEFAULT 1,
            payment_provider VARCHAR(20) DEFAULT 'zarinpal',
            product_id VARCHAR(100) DEFAULT '',
            purchase_token TEXT DEFAULT '',
            bazaar_purchase_id TEXT NULL,
            INDEX idx_plan_orders_user (user_id),
            INDEX idx_plan_orders_authority (authority(50)),
            INDEX idx_plan_orders_purchase_token (purchase_token(100))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS YADETO_gift_codes (
            id CHAR(36) PRIMARY KEY,
            code VARCHAR(64) UNIQUE NOT NULL,
            plan_id VARCHAR(20) NOT NULL DEFAULT 'basic',
            duration_days INT NOT NULL DEFAULT 7,
            max_uses INT NOT NULL DEFAULT 1,
            used_count INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            note TEXT DEFAULT '',
            expires_at DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS YADETO_gift_redemptions (
            id CHAR(36) PRIMARY KEY,
            gift_code_id CHAR(36) NOT NULL,
            user_id CHAR(36) NOT NULL,
            code VARCHAR(64) NOT NULL,
            redeemed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_gift_user (gift_code_id, user_id),
            INDEX idx_gift_redemptions_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS YADETO_notifications (
            id CHAR(36) PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            target_page VARCHAR(32) NOT NULL DEFAULT 'home',
            action_label VARCHAR(64) DEFAULT NULL,
            action_url VARCHAR(500) DEFAULT NULL,
            target_user_id CHAR(36) DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            created_by CHAR(36) DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_notif_target_created (target_user_id, created_at),
            INDEX idx_notif_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS YADETO_notification_reads (
            id CHAR(36) PRIMARY KEY,
            notification_id CHAR(36) NOT NULL,
            user_id CHAR(36) NOT NULL,
            read_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_notif_read (notification_id, user_id),
            INDEX idx_notif_reads_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS YADETO_ai_nudges (
            id CHAR(36) PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            title VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            target_page VARCHAR(32) NOT NULL DEFAULT 'home',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ai_nudges_user_created (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($ddl as $sql) {
        $pdo->exec($sql);
    }

    // Add plan/usage columns to existing YADETO_users table if missing
    $cols = $pdo->query("SHOW COLUMNS FROM YADETO_users")->fetchAll(PDO::FETCH_COLUMN);
    $addCols = [
        'plan_type' => "ADD COLUMN plan_type VARCHAR(20) DEFAULT 'free'",
        'ai_assistant_usage_this_month' => 'ADD COLUMN ai_assistant_usage_this_month INT DEFAULT 0',
        'template_usage_this_month' => 'ADD COLUMN template_usage_this_month INT DEFAULT 0',
        'usage_cycle_start' => 'ADD COLUMN usage_cycle_start DATETIME NULL',
        'plan_expires_at' => 'ADD COLUMN plan_expires_at DATETIME NULL',
    ];
    foreach ($addCols as $col => $sql) {
        if (!in_array($col, $cols)) {
            $pdo->exec("ALTER TABLE YADETO_users $sql");
        }
    }

    // Add duration_months to existing plan_orders table if missing
    $planCols = $pdo->query("SHOW COLUMNS FROM plan_orders")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('duration_months', $planCols)) {
        $pdo->exec("ALTER TABLE plan_orders ADD COLUMN duration_months INT NOT NULL DEFAULT 1");
    }

    // Add action_url column to existing YADETO_notifications table if missing
    $notifCols = $pdo->query("SHOW COLUMNS FROM YADETO_notifications")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('action_url', $notifCols)) {
        $pdo->exec("ALTER TABLE YADETO_notifications ADD COLUMN action_url VARCHAR(500) DEFAULT NULL AFTER action_label");
    }

    // Add recurrence_end_date and widen recurrence column on existing calendar_tasks table
    $calTaskCols = $pdo->query("SHOW COLUMNS FROM calendar_tasks")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('recurrence_end_date', $calTaskCols)) {
        $pdo->exec("ALTER TABLE calendar_tasks ADD COLUMN recurrence_end_date DATE NULL AFTER recurrence");
    }
    try {
        $pdo->exec("ALTER TABLE calendar_tasks MODIFY COLUMN recurrence VARCHAR(16) DEFAULT 'none'");
    } catch (Exception $e) {}

    // Add recurrence_end_date and widen recurrence column on existing calendar_events table
    $calEventCols = $pdo->query("SHOW COLUMNS FROM calendar_events")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('recurrence_end_date', $calEventCols)) {
        $pdo->exec("ALTER TABLE calendar_events ADD COLUMN recurrence_end_date DATE NULL AFTER recurrence");
    }
    try {
        $pdo->exec("ALTER TABLE calendar_events MODIFY COLUMN recurrence VARCHAR(16) DEFAULT 'none'");
    } catch (Exception $e) {}
    // Add Bazaar payment columns to existing plan_orders table if missing
    $bazaarOrderCols = [
        'payment_provider' => "ADD COLUMN payment_provider VARCHAR(20) DEFAULT 'zarinpal'",
        'product_id' => "ADD COLUMN product_id VARCHAR(100) DEFAULT ''",
        'purchase_token' => "ADD COLUMN purchase_token TEXT DEFAULT ''",
        'bazaar_purchase_id' => "ADD COLUMN bazaar_purchase_id TEXT NULL",
    ];
    foreach ($bazaarOrderCols as $col => $sql) {
        if (!in_array($col, $planCols)) {
            $pdo->exec("ALTER TABLE plan_orders $sql");
        }
    }
    // Add purchase_token index if missing
    $planIndexes = $pdo->query("SHOW INDEX FROM plan_orders")->fetchAll(PDO::FETCH_ASSOC);
    $hasTokenIdx = false;
    foreach ($planIndexes as $idx) {
        if ($idx['Key_name'] === 'idx_plan_orders_purchase_token') { $hasTokenIdx = true; break; }
    }
    if (!$hasTokenIdx) {
        try { $pdo->exec("ALTER TABLE plan_orders ADD INDEX idx_plan_orders_purchase_token (purchase_token(100))"); } catch (Exception $e) {}
    }

    // Add Bazaar credential columns to YADETO_settings if missing
    $settingsCols = $pdo->query("SHOW COLUMNS FROM YADETO_settings")->fetchAll(PDO::FETCH_COLUMN);
    $bazaarSettingsCols = [
        'bazaar_client_id' => "ADD COLUMN bazaar_client_id TEXT DEFAULT ''",
        'bazaar_client_secret' => "ADD COLUMN bazaar_client_secret TEXT DEFAULT ''",
        'bazaar_refresh_token' => "ADD COLUMN bazaar_refresh_token TEXT DEFAULT ''",
        'bazaar_access_token' => "ADD COLUMN bazaar_access_token TEXT DEFAULT ''",
        'bazaar_access_token_expires' => "ADD COLUMN bazaar_access_token_expires DATETIME NULL",
        'basic_price_toman' => "ADD COLUMN basic_price_toman INT NOT NULL DEFAULT 299000",
        'pro_price_toman' => "ADD COLUMN pro_price_toman INT NOT NULL DEFAULT 599000",
        'web_search_api_key' => "ADD COLUMN web_search_api_key TEXT DEFAULT ''",
    ];
    foreach ($bazaarSettingsCols as $col => $sql) {
        if (!in_array($col, $settingsCols)) {
            $pdo->exec("ALTER TABLE YADETO_settings $sql");
        }
    }

    // Insert default settings row ONLY on first run (when empty)
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM YADETO_settings WHERE id = 1");
    $stmt->execute();
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->prepare("INSERT INTO YADETO_settings (id, sms_api_key, sms_pattern_code, sms_line_number, ai_api_url, ai_api_key, ai_models, zarinpal_merchant_id, zarinpal_sandbox)
            VALUES (1, '', '', '', 'https://ai.parspack.com/v1', '', 'qwen/qwen3-32b', '00000000-0000-0000-0000-000000000000', 1)")
            ->execute();
    }

    // Insert default admin user (phone: 09120000000, password: admin123)
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM YADETO_users WHERE phone = '09120000000'");
    $stmt->execute();
    if ((int)$stmt->fetchColumn() === 0) {
        $adminId = 'a0000000-0000-0000-0000-000000000001';
        $pdo->prepare("INSERT INTO YADETO_users (id, phone, full_name, is_admin, password_hash, coins)
            VALUES (?, '09120000000', 'مدیر سیستم', 1, ?, 100)")
            ->execute([$adminId, hash_password('admin123')]);
    } else {
        // Ensure existing admin stays admin
        $pdo->prepare("UPDATE YADETO_users SET is_admin = 1 WHERE phone = '09120000000'")->execute();
    }
}

// ─── Settings (cached) ────────────────────────────────────────
function get_settings(): array {
    static $cached = null;
    if ($cached !== null) return $cached;
    $stmt = db()->prepare("SELECT * FROM YADETO_settings WHERE id = 1");
    $stmt->execute();
    $row = $stmt->fetch();
    $cached = $row ?: [
        'sms_api_key' => '', 'sms_pattern_code' => '', 'sms_line_number' => '',
        'ai_api_url' => '', 'ai_api_key' => '', 'ai_models' => '', 'web_search_api_key' => '',
        'zarinpal_merchant_id' => '', 'zarinpal_sandbox' => 1,
        'bazaar_client_id' => '', 'bazaar_client_secret' => '', 'bazaar_refresh_token' => '',
        'bazaar_access_token' => '', 'bazaar_access_token_expires' => null,
        'basic_price_toman' => 299000, 'pro_price_toman' => 599000,
    ];
    return $cached;
}

// ─── Session / Auth ───────────────────────────────────────────
function get_session_user(): ?array {
    $token = get_auth_token();
    if (!$token) return null;
    $stmt = db()->prepare("SELECT user_id, expires_at FROM YADETO_sessions WHERE token = ? LIMIT 1");
    $stmt->execute([$token]);
    $sess = $stmt->fetch();
    if (!$sess) return null;
    if (strtotime($sess['expires_at']) < time()) return null;
    $stmt = db()->prepare("SELECT id, phone, full_name, is_admin, coins, plan_type, ai_assistant_usage_this_month, template_usage_this_month, usage_cycle_start, plan_expires_at FROM YADETO_users WHERE id = ? LIMIT 1");
    $stmt->execute([$sess['user_id']]);
    $user = $stmt->fetch();
    if (!$user) return null;

    // Auto-downgrade expired paid/trial plans back to free
    $planType = $user['plan_type'] ?? 'free';
    $planExpires = $user['plan_expires_at'] ?? null;
    if ($planType !== 'free' && $planExpires && strtotime($planExpires) < time()) {
        db()->prepare("UPDATE YADETO_users SET plan_type = 'free', plan_expires_at = NULL, ai_assistant_usage_this_month = 0, template_usage_this_month = 0, usage_cycle_start = ? WHERE id = ?")
            ->execute([now_iso(), $user['id']]);
        $user['plan_type'] = 'free';
        $user['plan_expires_at'] = null;
        $user['ai_assistant_usage_this_month'] = 0;
        $user['template_usage_this_month'] = 0;
    }

    return [
        'id' => $user['id'],
        'phone' => $user['phone'],
        'full_name' => $user['full_name'] ?? '',
        'is_admin' => (bool)($user['is_admin'] ?? 0),
        'coins' => (int)($user['coins'] ?? 0),
        'plan_type' => $user['plan_type'] ?? 'free',
        'ai_assistant_usage_this_month' => (int)($user['ai_assistant_usage_this_month'] ?? 0),
        'template_usage_this_month' => (int)($user['template_usage_this_month'] ?? 0),
        'usage_cycle_start' => $user['usage_cycle_start'] ?? null,
        'plan_expires_at' => $user['plan_expires_at'] ?? null,
    ];
}

function reset_usage_if_needed(array &$user): void {
    $cycleStart = $user['usage_cycle_start'] ?? null;
    $needsReset = false;
    if (!$cycleStart) {
        $needsReset = true;
    } else {
        $startDay = date('Y-m-d', strtotime($cycleStart));
        $todayDay = date('Y-m-d');
        if ($startDay !== $todayDay) $needsReset = true;
    }
    if ($needsReset) {
        db()->prepare("UPDATE YADETO_users SET ai_assistant_usage_this_month = 0, template_usage_this_month = 0, usage_cycle_start = ? WHERE id = ?")
            ->execute([now_iso(), $user['id']]);
        $user['ai_assistant_usage_this_month'] = 0;
        $user['template_usage_this_month'] = 0;
    }
}

function create_session(string $userId, string $phone): string {
    $token = gen_token();
    $expires = date('Y-m-d H:i:s', time() + 180 * 86400);
    db()->prepare("INSERT INTO YADETO_sessions (token, user_id, phone, expires_at) VALUES (?, ?, ?, ?)")
        ->execute([$token, $userId, $phone, $expires]);
    return $token;
}

// ─── SMS ──────────────────────────────────────────────────────
function send_sms(string $phone, string $code): bool {
    $s = get_settings();
    if (!$s['sms_api_key'] || !$s['sms_pattern_code']) return false;
    $payload = json_encode([
        'code' => $s['sms_pattern_code'],
        'attributes' => ['code' => $code],
        'recipient' => $phone,
        'line_number' => $s['sms_line_number'],
        'number_format' => 'english',
    ]);
    $ch = curl_init('https://api.iranpayamak.com/ws/v1/sms/pattern');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Api-Key: ' . $s['sms_api_key'],
        ],
    ]);
    curl_exec($ch);
    $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) < 400;
    curl_close($ch);
    return $ok;
}

// ─── JSON field helpers ───────────────────────────────────────
function j_encode($v): string {
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function j_decode(string $v, $default = null) {
    $d = json_decode($v, true);
    return $d !== null ? $d : ($default ?? []);
}

// ─── Web search & webpage fetch helpers (for AI tool loop) ────
function http_get_text(string $url, int $timeout = 6, array $headers = []): string {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_ENCODING => 'gzip, deflate',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER => array_merge(['Accept-Language: fa-IR,fa;q=0.9,en;q=0.8'], $headers),
        ]);
        $out = curl_exec($ch);
        curl_close($ch);
        return is_string($out) ? $out : '';
    }
    $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
    $out = @file_get_contents($url, false, $ctx);
    return is_string($out) ? $out : '';
}

function http_multi_get(array $urls, int $timeout = 5): array {
    if (empty($urls)) return [];
    if (!function_exists('curl_multi_init')) {
        $res = [];
        foreach ($urls as $k => $u) {
            $res[$k] = http_get_text($u, min(4, $timeout));
        }
        return $res;
    }
    $mh = curl_multi_init();
    $handles = [];
    foreach ($urls as $key => $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_ENCODING => 'gzip, deflate',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['Accept-Language: fa-IR,fa;q=0.9,en;q=0.8'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
    }
    $running = null;
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 0.15);
    } while ($running > 0 && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $key => $ch) {
        $body = curl_multi_getcontent($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $results[$key] = ($code === 200 && is_string($body)) ? $body : '';
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
}

function parse_rss_items(string $xml, string $defaultSource = '', bool $filterCalendarNoise = false): array {
    if ($xml === '' || !preg_match_all('/<item>(.*?)<\/item>/s', $xml, $im)) return [];
    $out = [];
    foreach (array_slice($im[1], 0, 8) as $block) {
        $t = preg_match('/<title>(.*?)<\/title>/s', $block, $tm) ? trim(strip_tags(html_entity_decode($tm[1], ENT_QUOTES, 'UTF-8'))) : '';
        $t = preg_replace('/^<!\[CDATA\[(.*)\]\]>$/s', '$1', $t);
        $d = preg_match('/<description>(.*?)<\/description>/s', $block, $dm) ? trim(strip_tags(html_entity_decode($dm[1], ENT_QUOTES, 'UTF-8'))) : '';
        $d = preg_replace('/^<!\[CDATA\[(.*)\]\]>$/s', '$1', $d);
        $u = preg_match('/<link>(.*?)<\/link>/s', $block, $um) ? trim(strip_tags(html_entity_decode($um[1], ENT_QUOTES, 'UTF-8'))) : '';
        $pub = preg_match('/<pubDate>(.*?)<\/pubDate>/s', $block, $pm) ? trim($pm[1]) : '';
        $src = '';
        if (preg_match('/<News:Source>(.*?)<\/News:Source>/si', $block, $sm)) {
            $src = trim(strip_tags(html_entity_decode($sm[1], ENT_QUOTES, 'UTF-8')));
        } elseif (preg_match('/<source[^>]*>(.*?)<\/source>/si', $block, $sm)) {
            $src = trim(strip_tags(html_entity_decode($sm[1], ENT_QUOTES, 'UTF-8')));
        }
        if ($src === '') $src = $defaultSource;
        if ($t === '' && $d === '') continue;
        if ($filterCalendarNoise && preg_match('/time\.ir|تاریخ امروز|ساعت و تقویم/ui', $t . ' ' . $u)) continue;
        // Score items containing Persian dates/months/days/hours higher for schedule & event queries
        $score = 0;
        $combined = $t . ' ' . $d;
        if (preg_match('/فروردین|اردیبهشت|خرداد|تیر|مرداد|شهریور|مهر|آبان|آذر|دی\s|دی‌ماه|بهمن|اسفند/u', $combined)) $score += 3;
        if (preg_match('/ساعت\s*[۰-۹0-9]|شنبه|یکشنبه|دوشنبه|سه‌شنبه|سه شنبه|چهارشنبه|پنجشنبه|جمعه/u', $combined)) $score += 2;
        if (preg_match('/۱۴۰[۴۵۶]|140[456]|202[67]/u', $combined)) $score += 2;
        $out[] = ['title' => $t, 'desc' => mb_substr($d, 0, 240), 'source' => $src, 'pub' => $pub, 'score' => $score];
    }
    return $out;
}

function resolve_iran_city(string $text): array {
    $map = [
        'تهران' => 'Tehran', 'مشهد' => 'Mashhad', 'اصفهان' => 'Isfahan', 'شیراز' => 'Shiraz',
        'تبریز' => 'Tabriz', 'کرج' => 'Karaj', 'قم' => 'Qom', 'اهواز' => 'Ahvaz',
        'کرمانشاه' => 'Kermanshah', 'ارومیه' => 'Urmia', 'رشت' => 'Rasht', 'زاهدان' => 'Zahedan',
        'همدان' => 'Hamadan', 'کرمان' => 'Kerman', 'یزد' => 'Yazd', 'اردبیل' => 'Ardabil',
        'بندرعباس' => 'Bandar Abbas', 'بندر عباس' => 'Bandar Abbas', 'اراک' => 'Arak',
        'قزوین' => 'Qazvin', 'زنجان' => 'Zanjan', 'ساری' => 'Sari', 'گرگان' => 'Gorgan',
        'بوشهر' => 'Bushehr', 'کیش' => 'Kish', 'قشم' => 'Qeshm', 'سنندج' => 'Sanandaj',
        'خرم‌آباد' => 'Khorramabad', 'خرم آباد' => 'Khorramabad', 'ایلام' => 'Ilam',
        'بیرجند' => 'Birjand', 'بجنورد' => 'Bojnurd', 'سمنان' => 'Semnan', 'یاسوج' => 'Yasuj',
        'شهرکرد' => 'Shahrekord', 'کاشان' => 'Kashan', 'آبادان' => 'Abadan',
    ];
    foreach ($map as $fa => $en) {
        if (mb_stripos($text, $fa) !== false) {
            return [$en, $fa];
        }
    }
    return ['Tehran', 'تهران'];
}

function fetch_iran_prices(): string {
    $raw = http_get_text('https://call.tgju.org/ajax.json', 8);
    if ($raw === '') return '';
    $j = json_decode($raw, true);
    $c = $j['current'] ?? null;
    if (!is_array($c)) return '';

    $toToman = function (?string $rialStr): string {
        if (!$rialStr) return '';
        $num = (float)str_replace(',', '', $rialStr);
        if ($num <= 0) return '';
        return number_format((int)round($num / 10)) . ' تومان';
    };

    $lines = [];
    $rialMap = [
        'price_dollar_rl' => 'دلار آزاد',
        'price_eur' => 'یورو',
        'price_aed' => 'درهم امارات',
        'geram18' => 'طلای ۱۸ عیار (هر گرم)',
        'sekee' => 'سکه امامی',
        'nim' => 'نیم‌سکه',
        'rob' => 'ربع‌سکه',
        'crypto-tether-irr' => 'تتر (USDT)',
    ];
    foreach ($rialMap as $k => $label) {
        if (!empty($c[$k]['p'])) {
            $t = $c[$k]['t'] ?? '';
            $lines[] = "• {$label}: " . $toToman($c[$k]['p']) . ($t ? " (ساعت {$t})" : '');
        }
    }
    if (!empty($c['ons']['p'])) {
        $lines[] = "• انس جهانی طلا: {$c['ons']['p']} دلار";
    }
    if (!empty($c['crypto-bitcoin']['p'])) {
        $lines[] = "• بیت‌کوین: {$c['crypto-bitcoin']['p']} دلار";
    }
    if (count($lines) === 0) return '';
    return "نرخ لحظه‌ای بازار (منبع TGJU):\n" . implode("\n", $lines);
}

function fetch_weather(string $cityEn, string $cityFa): string {
    $raw = http_get_text('https://wttr.in/' . rawurlencode($cityEn) . '?format=j1', 8);
    if ($raw === '') return '';
    $j = json_decode($raw, true);
    $cur = $j['current_condition'][0] ?? null;
    if (!is_array($cur)) return '';
    $temp = $cur['temp_C'] ?? '';
    $feels = $cur['FeelsLikeC'] ?? '';
    $hum = $cur['humidity'] ?? '';
    $wind = $cur['windspeedKmph'] ?? '';
    $desc = $cur['weatherDesc'][0]['value'] ?? '';
    $todayW = $j['weather'][0] ?? null;
    $tomW = $j['weather'][1] ?? null;
    $out = "آب‌وهوای زنده {$cityFa} ({$cityEn}):\n"
        . "• دمای فعلی: {$temp}°C (حس واقعی: {$feels}°C) | وضعیت: {$desc} | رطوبت: {$hum}% | باد: {$wind} km/h";
    if (is_array($todayW)) {
        $out .= "\n• امروز: حداقل {$todayW['mintempC']}°C / حداکثر {$todayW['maxtempC']}°C";
    }
    if (is_array($tomW)) {
        $out .= "\n• فردا: حداقل {$tomW['mintempC']}°C / حداکثر {$tomW['maxtempC']}°C";
    }
    return $out;
}

function fetch_prayer_times(string $cityEn, string $cityFa): string {
    $raw = http_get_text('https://api.aladhan.com/v1/timingsByCity?city=' . rawurlencode($cityEn) . '&country=Iran&method=7', 8);
    if ($raw === '') return '';
    $j = json_decode($raw, true);
    $t = $j['data']['timings'] ?? null;
    if (!is_array($t)) return '';
    return "اوقات شرعی امروز {$cityFa} (مؤسسه ژئوفیزیک دانشگاه تهران):\n"
        . "• اذان صبح (سحر): " . ($t['Fajr'] ?? '') . "\n"
        . "• طلوع آفتاب: " . ($t['Sunrise'] ?? '') . "\n"
        . "• اذان ظهر: " . ($t['Dhuhr'] ?? '') . "\n"
        . "• غروب آفتاب: " . ($t['Sunset'] ?? '') . "\n"
        . "• اذان مغرب (افطار): " . ($t['Maghrib'] ?? '') . "\n"
        . "• نیمه‌شب شرعی: " . ($t['Midnight'] ?? '');
}

function gregorian_to_jalali(int $gy, int $gm, int $gd): string {
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + (int)(($gy2 + 3) / 4) - (int)(($gy2 + 99) / 100) + (int)(($gy2 + 399) / 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * (int)($days / 12053));
    $days %= 12053;
    $jy += 4 * (int)($days / 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += (int)(($days - 1) / 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + (int)($days / 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + (int)(($days - 186) / 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
}

function fetch_sports_schedule(string $query): string {
    // Popular football clubs & national teams mapped to ESPN Soccer Team IDs
    $teams = [
        'بارسلونا' => ['83', 'بارسلونا'], 'بارسا' => ['83', 'بارسلونا'], 'barcelona' => ['83', 'بارسلونا'],
        'رئال مادرید' => ['86', 'رئال مادرید'], 'رئال' => ['86', 'رئال مادرید'], 'real madrid' => ['86', 'رئال مادرید'],
        'اتلتیکو مادرید' => ['1068', 'اتلتیکو مادرید'], 'اتلتیکو' => ['1068', 'اتلتیکو مادرید'],
        'منچستر سیتی' => ['382', 'منچستر سیتی'], 'من سیتی' => ['382', 'منچستر سیتی'], 'سیتی' => ['382', 'منچستر سیتی'],
        'منچستر یونایتد' => ['360', 'منچستر یونایتد'], 'من یونایتد' => ['360', 'منچستر یونایتد'], 'یونایتد' => ['360', 'منچستر یونایتد'],
        'آرسنال' => ['359', 'آرسنال'], 'ارسنال' => ['359', 'آرسنال'], 'arsenal' => ['359', 'آرسنال'],
        'لیورپول' => ['364', 'لیورپول'], 'liverpool' => ['364', 'لیورپول'],
        'چلسی' => ['363', 'چلسی'], 'chelsea' => ['363', 'چلسی'],
        'تاتنهام' => ['367', 'تاتنهام'], 'tottenham' => ['367', 'تاتنهام'],
        'بایرن مونیخ' => ['132', 'بایرن مونیخ'], 'بایرن' => ['132', 'بایرن مونیخ'], 'bayern' => ['132', 'بایرن مونیخ'],
        'دورتموند' => ['124', 'دورتموند'], 'dortmund' => ['124', 'دورتموند'],
        'پاری سن ژرمن' => ['160', 'پاری سن ژرمن'], 'پاریس' => ['160', 'پاری سن ژرمن'], 'psg' => ['160', 'پاری سن ژرمن'],
        'اینتر میلان' => ['110', 'اینتر میلان'], 'اینترمیلان' => ['110', 'اینتر میلان'],
        'آث میلان' => ['103', 'آث میلان'], 'آ ث میلان' => ['103', 'آث میلان'], 'میلان' => ['103', 'آث میلان'],
        'یوونتوس' => ['111', 'یوونتوس'], 'یووه' => ['111', 'یوونتوس'], 'juventus' => ['111', 'یوونتوس'],
        'ناپولی' => ['114', 'ناپولی'], 'رم' => ['104', 'آاس رم'], 'آاس رم' => ['104', 'آاس رم'],
        'النصر' => ['17572', 'النصر'], 'الهلال' => ['17570', 'الهلال'],
        'اینتر میامی' => ['20232', 'اینتر میامی'], 'مسی' => ['20232', 'اینتر میامی'],
        'تیم ملی ایران' => ['469', 'تیم ملی ایران'],
        'آرژانتین' => ['202', 'آرژانتین'], 'برزیل' => ['205', 'برزیل'],
        'فرانسه' => ['478', 'فرانسه'], 'اسپانیا' => ['164', 'اسپانیا'],
        'آلمان' => ['481', 'آلمان'], 'انگلیس' => ['448', 'انگلیس'],
        'پرتغال' => ['482', 'پرتغال'], 'ایتالیا' => ['162', 'ایتالیا'],
    ];

    $matchedId = null;
    $matchedName = '';
    foreach ($teams as $kw => $info) {
        if (mb_stripos($query, $kw) !== false) {
            $matchedId = $info[0];
            $matchedName = $info[1];
            break;
        }
    }
    if (!$matchedId) return '';

    $raw = http_get_text("https://site.api.espn.com/apis/site/v2/sports/soccer/all/teams/{$matchedId}/schedule?fixture=true", 8);
    if ($raw === '') return '';
    $j = json_decode($raw, true);
    $events = $j['events'] ?? [];
    if (!is_array($events) || count($events) === 0) return '';

    $tz = new DateTimeZone('Asia/Tehran');
    $weekDaysFa = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];
    $lines = [];
    foreach (array_slice($events, 0, 5) as $ev) {
        $name = trim((string)($ev['name'] ?? ''));
        $league = trim((string)($ev['league']['name'] ?? ($ev['season']['displayName'] ?? '')));
        $ts = strtotime((string)($ev['date'] ?? ''));
        if (!$ts || $name === '') continue;
        $dt = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
        $jalali = gregorian_to_jalali((int)$dt->format('Y'), (int)$dt->format('m'), (int)$dt->format('d'));
        $wday = $weekDaysFa[(int)$dt->format('w')] ?? '';
        $timeStr = $dt->format('H:i');
        $gregStr = $dt->format('Y-m-d');
        $lines[] = "• {$name}" . ($league !== '' ? " ({$league})" : '') . " — {$wday} {$jalali} (میلادی {$gregStr}) ساعت {$timeStr} به وقت تهران";
    }
    if (count($lines) === 0) return '';
    return "برنامه بازی‌های آینده {$matchedName} (منبع رسمی ESPN، زمان به وقت تهران):\n" . implode("\n", $lines);
}

function fetch_iran_sports_news(string $query): string {
    $iranTeams = [
        'پرسپولیس', 'استقلال', 'سپاهان', 'تراکتور', 'فولاد', 'ذوب‌آهن', 'ذوب آهن',
        'ملوان', 'گل‌گهر', 'گل گهر', 'آلومینیوم', 'نساجی', 'خیبر', 'شمس آذر',
        'چادرملو', 'فجرسپاسی', 'فجر سپاسی', 'مس رفسنجان', 'پیکان', 'هوادار',
        'صنعت نفت', 'تیم ملی والیبال', 'تیم ملی بسکتبال', 'تیم ملی کشتی', 'لیگ برتر ایران',
    ];
    $matched = '';
    foreach ($iranTeams as $t) {
        if (mb_stripos($query, $t) !== false) {
            $matched = $t;
            break;
        }
    }
    if ($matched === '') return '';

    $q1 = (mb_stripos($matched, 'لیگ') !== false) ? "برنامه مسابقات {$matched}" : "برنامه بازی {$matched}";
    $q2 = "بازی بعدی {$matched} ساعت";
    $responses = http_multi_get([
        'bnews1' => 'https://www.bing.com/news/search?q=' . urlencode($q1) . '&format=rss',
        'bnews2' => 'https://www.bing.com/news/search?q=' . urlencode($q2) . '&format=rss',
        'gnews'  => 'https://news.google.com/rss/search?q=' . urlencode($q1) . '&hl=fa&gl=IR&ceid=IR:fa',
    ], 5);

    $all = array_merge(
        parse_rss_items($responses['bnews1'] ?? '', 'Bing News'),
        parse_rss_items($responses['bnews2'] ?? '', 'Bing News'),
        parse_rss_items($responses['gnews'] ?? '', 'Google News')
    );
    usort($all, fn($a, $b) => $b['score'] <=> $a['score']);

    $seen = [];
    $lines = [];
    foreach ($all as $item) {
        $key = mb_substr($item['title'], 0, 35);
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $meta = [];
        if ($item['source'] !== '') $meta[] = "منبع: {$item['source']}";
        if ($item['pub'] !== '') $meta[] = $item['pub'];
        $lines[] = "• {$item['title']}" . ($item['desc'] !== '' ? " — {$item['desc']}" : '') . (count($meta) ? ' (' . implode(' | ', $meta) . ')' : '');
        if (count($lines) >= 6) break;
    }
    if (count($lines) === 0) return '';
    return "آخرین برنامه و اخبار مسابقات {$matched} (منبع: خبرگزاری‌های ورزشی ایران):\n" . implode("\n", $lines);
}

function collect_live_context_for_query(string $query): string {
    $parts = [];
    if (preg_match('/قیمت|دلار|طلا|سکه|تتر|بیت\s*کوین|بیتکوین|یورو|درهم|ارز|انس/u', $query)) {
        $p = fetch_iran_prices();
        if ($p !== '') $parts[] = $p;
    }
    if (preg_match('/آب\s*و\s*هوا|هواشناسی|دما|هوای\s|باران|برف|پیش\s*بینی\s*هوا/u', $query)) {
        [$en, $fa] = resolve_iran_city($query);
        $w = fetch_weather($en, $fa);
        if ($w !== '') $parts[] = $w;
    }
    if (preg_match('/اوقات\s*شرعی|اذان|وقت\s*نماز|سحر|افطار|طلوع\s*آفتاب|غروب\s*آفتاب|نیمه\s*شب\s*شرعی/u', $query)) {
        [$en, $fa] = resolve_iran_city($query);
        $pt = fetch_prayer_times($en, $fa);
        if ($pt !== '') $parts[] = $pt;
    }
    if (preg_match('/بازی|مسابقه|فوتبال|لیگ|چمپیونز|لالیگا|دربی|بارسلونا|بارسا|رئال|منچستر|آرسنال|ارسنال|لیورپول|چلسی|تاتنهام|بایرن|دورتموند|پاری|میلان|اینتر|یوونتوس|ناپولی|النصر|الهلال|تیم\s*ملی/u', $query)) {
        $sp = fetch_sports_schedule($query);
        if ($sp !== '') $parts[] = $sp;
    }
    if (preg_match('/پرسپولیس|استقلال|سپاهان|تراکتور|فولاد|ذوب|ملوان|گل\s*گهر|گل‌گهر|آلومینیوم|نساجی|خیبر|شمس\s*آذر|چادرملو|فجر|مس\s*رفسنجان|پیکان|والیبال|بسکتبال|کشتی|لیگ\s*برتر/u', $query)) {
        $irSp = fetch_iran_sports_news($query);
        if ($irSp !== '') $parts[] = $irSp;
    }
    return implode("\n\n", $parts);
}

function normalize_search_query(string $q): string {
    $q = preg_replace('/[؟?!،,\.\-\(\)\[\]«»"\']+/u', ' ', $q);
    $stop = [
        'کی', 'هست', 'است', 'هستند', 'میشه', 'میشود', 'می‌شود', 'شود', 'بگو', 'برام', 'برایم',
        'لطفا', 'لطفاً', 'میخوام', 'می‌خوام', 'میخواهم', 'بدونم', 'بدانم', 'چنده', 'چند', 'چطوره',
        'چه', 'تاریخی', 'ساعتی', 'و', 'در', 'از', 'به', 'با', 'را', 'رو', 'که', 'این', 'آن', 'برای', 'توی', 'تقویمم', 'ثبت', 'کن'
    ];
    $words = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
    $kept = [];
    foreach ($words as $w) {
        if (in_array($w, $stop, true)) continue;
        $kept[] = $w;
        if (count($kept) >= 4) break;
    }
    return count($kept) > 0 ? implode(' ', $kept) : trim($q);
}

function web_search(string $query, bool $skipSpecialized = false): string {
    $query = trim($query);
    if ($query === '') return 'عبارت جستجو خالی بود.';

    $items = [];
    $liveSpecialized = $skipSpecialized ? '' : collect_live_context_for_query($query);
    if ($liveSpecialized !== '') {
        $items[] = $liveSpecialized;
    }

    $s = get_settings();
    $searchKey = trim((string)($s['web_search_api_key'] ?? ''));

    // 1. Optional Google Search (Serper.dev / Google Custom Search API / Tavily) if configured in Admin Panel
    if ($searchKey !== '') {
        if (stripos($searchKey, 'tvly-') === 0) {
            $res = http_post_json('https://api.tavily.com/search', [
                'api_key' => $searchKey,
                'query' => $query,
                'search_depth' => 'basic',
                'include_answer' => true,
                'max_results' => 5,
            ]);
            if (!empty($res['body'])) {
                $ans = trim((string)($res['body']['answer'] ?? ''));
                if ($ans !== '') $items[] = "خلاصه پاسخ (منبع: Tavily): {$ans}";
                foreach (array_slice($res['body']['results'] ?? [], 0, 5) as $i => $r) {
                    $t = trim((string)($r['title'] ?? ''));
                    $c = mb_substr(trim((string)($r['content'] ?? '')), 0, 280);
                    $u = trim((string)($r['url'] ?? ''));
                    if ($t || $c) $items[] = ($i + 1) . ". {$t}" . ($c ? " — {$c}" : '') . ($u ? " ({$u})" : '');
                }
            }
        } elseif (stripos($searchKey, 'AIza') === 0 && strpos($searchKey, ':') !== false) {
            // Google Custom Search JSON API (format: API_KEY:CX_ID)
            [$gKey, $gCx] = explode(':', $searchKey, 2);
            $gUrl = 'https://www.googleapis.com/customsearch/v1?key=' . urlencode(trim($gKey))
                . '&cx=' . urlencode(trim($gCx))
                . '&q=' . urlencode($query)
                . '&gl=ir&hl=fa&num=5';
            $gRaw = http_get_text($gUrl, 5);
            $gData = json_decode($gRaw, true);
            foreach (array_slice($gData['items'] ?? [], 0, 5) as $i => $r) {
                $t = trim((string)($r['title'] ?? ''));
                $sn = trim((string)($r['snippet'] ?? ''));
                $u = trim((string)($r['link'] ?? ''));
                $host = trim((string)($r['displayLink'] ?? 'Google'));
                if ($t || $sn) $items[] = ($i + 1) . ". {$t}" . ($sn ? " — {$sn}" : '') . " (منبع: {$host}" . ($u ? " | {$u}" : '') . ")";
            }
        } else {
            // Serper.dev Google Search API (gl=ir, hl=fa — supports answerBox, knowledgeGraph, sportsResults, organic)
            $res = http_post_json('https://google.serper.dev/search', [
                'q' => $query,
                'gl' => 'ir',
                'hl' => 'fa',
                'num' => 6,
            ], ["X-API-KEY: {$searchKey}"]);
            if (!empty($res['body'])) {
                $b = $res['body'];
                if (!empty($b['answerBox']['answer'])) {
                    $items[] = 'پاسخ مستقیم گوگل: ' . $b['answerBox']['answer'];
                } elseif (!empty($b['answerBox']['snippet'])) {
                    $items[] = 'پاسخ مستقیم گوگل: ' . $b['answerBox']['snippet'];
                }
                if (!empty($b['knowledgeGraph']['description'])) {
                    $kgTitle = $b['knowledgeGraph']['title'] ?? '';
                    $items[] = "کارت دانش گوگل ({$kgTitle}): " . $b['knowledgeGraph']['description'];
                }
                if (!empty($b['sportsResults']) && is_array($b['sportsResults'])) {
                    $sr = $b['sportsResults'];
                    $spText = trim(($sr['title'] ?? '') . ' ' . ($sr['gameSpotlight']['date'] ?? '') . ' ' . ($sr['gameSpotlight']['venue'] ?? ''));
                    if ($spText !== '') $items[] = "نتیجه ورزشی گوگل: {$spText}";
                }
                foreach (array_slice($b['organic'] ?? [], 0, 6) as $i => $r) {
                    $t = trim((string)($r['title'] ?? ''));
                    $sn = trim((string)($r['snippet'] ?? ''));
                    $dt = trim((string)($r['date'] ?? ''));
                    $u = trim((string)($r['link'] ?? ''));
                    $host = $u ? (parse_url($u, PHP_URL_HOST) ?: 'Google') : 'Google';
                    if ($t || $sn) $items[] = ($i + 1) . ". {$t}" . ($sn ? " — {$sn}" : '') . " (منبع: {$host}" . ($dt ? " | {$dt}" : '') . ")";
                }
            }
        }
        if (count($items) > 0) {
            return "نتایج زنده گوگل/وب برای «{$query}»:\n" . implode("\n", $items);
        }
    }

    // 2. Fast Parallel Free Search (Google News RSS + Bing News RSS + Bing Web RSS — single 5s parallel batch!)
    if ($liveSpecialized === '' && count($items) < 2) {
        $normQ = normalize_search_query($query);
        $normWords = preg_split('/\s+/u', $normQ, -1, PREG_SPLIT_NO_EMPTY);
        $shortQ = count($normWords) > 2 ? implode(' ', array_slice($normWords, 0, 2)) : '';
        $webQ = trim(preg_replace('/^(تاریخ|زمان)\s+/u', '', $normQ)) ?: $normQ;

        $urls = [
            'gnews'  => 'https://news.google.com/rss/search?q=' . urlencode($normQ) . '&hl=fa&gl=IR&ceid=IR:fa',
            'bnews1' => 'https://www.bing.com/news/search?q=' . urlencode($normQ) . '&format=rss',
            'bweb'   => 'https://www.bing.com/search?q=' . urlencode($webQ) . '&format=rss',
        ];
        if ($shortQ !== '' && $shortQ !== $normQ) {
            $urls['bnews2'] = 'https://www.bing.com/news/search?q=' . urlencode($shortQ) . '&format=rss';
        }

        $responses = http_multi_get($urls, 5);
        $all = array_merge(
            parse_rss_items($responses['bnews1'] ?? '', 'Bing News'),
            parse_rss_items($responses['gnews'] ?? '', 'Google News'),
            parse_rss_items($responses['bnews2'] ?? '', 'Bing News'),
            parse_rss_items($responses['bweb'] ?? '', 'Bing Web', true)
        );
        // Prioritize items containing real dates/months/hours so event & exam schedules appear first
        usort($all, fn($a, $b) => $b['score'] <=> $a['score']);

        $seen = [];
        foreach ($all as $item) {
            $key = mb_substr($item['title'], 0, 35);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $meta = [];
            if ($item['source'] !== '') $meta[] = "منبع: {$item['source']}";
            if ($item['pub'] !== '') $meta[] = $item['pub'];
            $items[] = (count($items) + 1) . ". {$item['title']}" . ($item['desc'] !== '' ? " — {$item['desc']}" : '') . (count($meta) ? ' (' . implode(' | ', $meta) . ')' : '');
            if (count($items) >= 7) break;
        }
    }

    if (count($items) === 0) {
        return 'نتیجه‌ای برای این جستجو در وب پیدا نشد. اگر پاسخ قطعی می‌دانی بگو و اشاره کن که دریافت اطلاعات زنده ممکن نبود.';
    }
    return "نتایج زنده وب برای «{$query}»:\n" . implode("\n", array_slice($items, 0, 8));
}

function fetch_webpage(string $url): string {
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) return 'آدرس صفحه باید با http:// یا https:// شروع شود.';
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return 'آدرس صفحه نامعتبر است.';
    // Block SSRF to localhost / private IP ranges
    $ip = gethostbyname($host);
    if (preg_match('/^(127\.|10\.|192\.168\.|169\.254\.|0\.|::1)/', $ip) || strtolower($host) === 'localhost') {
        return 'دسترسی به آدرس داخلی مجاز نیست.';
    }
    $html = http_get_text($url, 12);
    if ($html === '') return 'امکان دریافت محتوای این صفحه وجود نداشت.';
    $html = preg_replace('#<(script|style|noscript|svg|header|footer|nav)\b[^>]*>.*?</\1>#is', ' ', $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($text === '') return 'متن قابل خواندنی در این صفحه یافت نشد.';
    return "محتوای صفحه ({$url}):\n" . mb_substr($text, 0, 3500);
}

// ─── HTTP fetch helper ────────────────────────────────────────
function http_post_json(string $url, array $body, array $headers = []): array {
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
    $allHeaders = array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers);

    // Method 1: cURL with forced HTTP/1.1
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 55,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING => 'gzip, deflate',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER => $allHeaders,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp !== false) {
            return ['body' => json_decode($resp, true), 'code' => (int)$code, 'raw' => $resp, 'error' => ''];
        }
        // cURL failed — try fallback below
    }

    // Method 2: file_get_contents with stream context (no HTTP/2 involved)
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $allHeaders),
            'content' => $payload,
            'timeout' => 55,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
        ],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp !== false) {
        $code = 200;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int)$m[1];
        }
        return ['body' => json_decode($resp, true), 'code' => $code, 'raw' => $resp, 'error' => ''];
    }

    return ['body' => null, 'code' => 0, 'raw' => '', 'error' => 'هم cURL و هم file_get_contents ناموفق بودند'];
}

// ─── Main ─────────────────────────────────────────────────────
try {
    init_tables();
    $act = action();
    $b = body();

    // ─── AI Proxy (action via query param) ────────────────────
    if ($act === 'ai_proxy') {
        $user = get_session_user();
        if (!$user) json_error('احراز هویت نشده', 401);
        $s = get_settings();
        $aiUrl = rtrim($s['ai_api_url'] ?: 'https://ai.parspack.com/v1', '/');
        $aiKey = $s['ai_api_key'] ?: '';
        $defaultModel = trim(explode(',', $s['ai_models'] ?? '')[0] ?? 'qwen/qwen3-32b');
        $model = $b['model'] ?? $defaultModel;
        $messages = $b['messages'] ?? [];
        $temperature = $b['temperature'] ?? 0.7;
        $maxTokens = $b['max_tokens'] ?? 2000;
        $userPlan = (string)($user['plan_type'] ?? 'free');
        $isProUser = ($userPlan === 'pro');
        $allowToolsRequested = !empty($b['allow_tools']);
        $allowTools = $allowToolsRequested && $isProUser;

        // Extract last user message to detect whether online search is needed
        $lastUserMsg = '';
        for ($mi = count($messages) - 1; $mi >= 0; $mi--) {
            if (($messages[$mi]['role'] ?? '') === 'user') {
                $lastUserMsg = trim((string)($messages[$mi]['content'] ?? ''));
                break;
            }
        }
        $webSearchPattern = '/قیمت|دلار|طلا|سکه|تتر|بیت\s*کوین|بیتکوین|یورو|درهم|ارز|انس|آب\s*و\s*هوا|هواشناسی|دما|هوای\s|باران|برف|پیش\s*بینی\s*هوا|اوقات\s*شرعی|اذان|وقت\s*نماز|سحر|افطار|طلوع\s*آفتاب|غروب\s*آفتاب|جستجو|سرچ|اینترنت|گوگل|آنلاین|اخبار|خبر|بازی|مسابقه|فوتبال|لیگ|چمپیونز|لالیگا|دربی|بارسلونا|بارسا|رئال|پرسپولیس|استقلال|تراکتور|سپاهان|منچستر|آرسنال|ارسنال|لیورپول|چلسی|تاتنهام|بایرن|دورتموند|پاری|میلان|اینتر|یوونتوس|ناپولی|النصر|الهلال|تیم\s*ملی|والیبال|بسکتبال|کشتی|نتیجه\s*بازی|بورس|شاخص\s*کل|جدیدترین|آخرین|کنکور|آزمون|سنجش|استخدامی|ارشد|دکتری|آیلتس|تافل|ثبت\s*نام|ثبت‌نام|نتایج|نمایشگاه|جشنواره|قرعه\s*کشی|قرعه‌کشی|کی\s*برگزار|چه\s*تاریخی|چه\s*ساعتی|تاریخ\s+.+کی|زمان\s+برگزاری|رویداد/u';
        $needsWebSearch = $allowToolsRequested && $lastUserMsg !== '' && (bool)preg_match($webSearchPattern, $lastUserMsg);

        // Online search is exclusive to Pro plan users — inform non-Pro users immediately
        if ($needsWebSearch && !$isProUser) {
            $proMsg = "🔍 ابزار جستجوی زنده در اینترنت (تاریخ مسابقات ورزشی، کنکور و آزمون‌ها، قیمت لحظه‌ای، آب‌وهوا و رویدادها) ویژه کاربران **طرح حرفه‌ای** است.\n\nبرای دسترسی به جستجوی آنلاین و ثبت مستقیم تاریخ رویدادها در تقویم، لطفاً طرح خود را به **حرفه‌ای** ارتقا دهید.";
            $replyJson = json_encode([
                'reply' => $proMsg,
                'intent' => null,
                'needsConfirmation' => false,
                'clarify' => null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            json_out([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => $replyJson],
                    'finish_reason' => 'stop',
                ]],
                '_web_search_used' => false,
                '_web_search_pro_required' => true,
            ]);
        }

        // Tool loop: the model may request a web_search tool call (up to N rounds).
        // This lets the assistant answer real-world questions ("بازی بعدی پرسپولیس")
        // by searching the web, then continue planning with the result.
        $tools = $allowTools ? [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'web_search',
                    'description' => 'جستجوی زنده در اینترنت برای دریافت اطلاعات به‌روز (اخبار، آب‌وهوا، قیمت ارز/طلا، زمان و نتیجه مسابقات، اوقات شرعی، اطلاعات مکان‌ها و پاسخ سؤالات عمومی). پارامتر query را کوتاه و دقیق به فارسی یا انگلیسی بفرست.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'عبارت جستجو در اینترنت'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'fetch_url',
                    'description' => 'دریافت و خواندن متن یک صفحه وب از طریق آدرس URL برای استخراج جزئیات بیشتر.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'url' => ['type' => 'string', 'description' => 'آدرس کامل صفحه (https://...)'],
                        ],
                        'required' => ['url'],
                    ],
                ],
            ],
        ] : null;

        $endpoint = $aiUrl . '/chat/completions';
        $rounds = 0;
        $MAX_TOOL_ROUNDS = 3;
        $usedWebSearch = false;

        // Helper to inject live web context into the leading system message (compatible with all OpenAI gateways)
        $injectSystemContext = function (string $extra) use (&$messages): void {
            if (!empty($messages) && ($messages[0]['role'] ?? '') === 'system') {
                $messages[0]['content'] = rtrim((string)$messages[0]['content']) . "\n\n" . $extra;
            } else {
                array_unshift($messages, ['role' => 'system', 'content' => $extra]);
            }
        };

        // Server-side automatic pre-search: guarantees live internet answers even when
        // the LLM gateway/model ignores OpenAI `tools` or skips tool_calls in JSON mode.
        if ($allowTools) {
            $lastUserMsg = '';
            for ($mi = count($messages) - 1; $mi >= 0; $mi--) {
                if (($messages[$mi]['role'] ?? '') === 'user') {
                    $lastUserMsg = trim((string)($messages[$mi]['content'] ?? ''));
                    break;
                }
            }
            if ($lastUserMsg !== '') {
                $preData = collect_live_context_for_query($lastUserMsg);
                $wantsGeneralWeb = preg_match('/جستجو|سرچ|اینترنت|گوگل|آنلاین|اخبار|خبر|بازی|مسابقه|فوتبال|لیگ|پرسپولیس|استقلال|تراکتور|سپاهان|والیبال|بسکتبال|کشتی|نتیجه\s*بازی|بورس|شاخص\s*کل|جدیدترین|آخرین|کنکور|آزمون|سنجش|استخدامی|ارشد|دکتری|آیلتس|تافل|ثبت\s*نام|ثبت‌نام|نتایج|نمایشگاه|جشنواره|قرعه\s*کشی|قرعه‌کشی|کی\s*برگزار|چه\s*تاریخی|چه\s*ساعتی|تاریخ\s+.+کی|زمان\s+برگزاری|رویداد/u', $lastUserMsg);
                if ($preData === '' && $wantsGeneralWeb) {
                    $preData = web_search($lastUserMsg, true);
                }
                if ($preData !== '') {
                    $usedWebSearch = true;
                    $injectSystemContext(
                        "اطلاعات زنده و واقعی که همین الان از اینترنت دریافت شد (قانون الزامی:\n"
                        . "۱) حتماً در پاسخ به کاربر بگو «طبق جستجو در اینترنت» و نام منبع دقیق را هم ذکر کن (مثلاً ESPN، ورزش سه، طرفداری، TGJU، wttr.in، Aladhan یا خبرگزاری مربوطه).\n"
                        . "۲) هدف اصلی دستیار یادتو تبدیل این اطلاعات به ثبت کار، رویداد یا یادداشت است: اگر کاربر صریحاً خواسته ثبت شود، مستقیم intent مربوطه (create_event / create_task / create_note) را با تاریخ و ساعت واقعی و needsConfirmation:false برگردان. اگر فقط سؤال پرسیده، پس از اعلام دقیق تاریخ/ساعت و منبع، حتماً پیشنهاد بده آن را به عنوان «رویداد در تقویم»، «کار» یا «یادداشت» ثبت کنی و در clarify گزینه‌های سریع quickReplies مثل [\"ثبت در تقویم (رویداد)\", \"ثبت به عنوان کار\", \"ذخیره در یادداشت‌ها\"] و partialIntent آماده قرار بده):\n"
                        . $preData
                    );
                }
            }
        }

        while (true) {
            $payload = [
                'model' => $model,
                'messages' => $messages,
                'temperature' => $temperature,
                'max_tokens' => (int)$maxTokens,
            ];
            if ($tools !== null) {
                $payload['tools'] = $tools;
            }

            $result = http_post_json($endpoint, $payload, [
                "Authorization: Bearer {$aiKey}",
            ]);
            if ($result['error']) {
                json_error('خطا در ارتباط با سرور هوش مصنوعی: ' . $result['error'], 502);
            }
            if ($result['code'] >= 400) {
                // Some providers reject the tools field — retry once without it,
                // and if the user asked a live web question, inject search results directly.
                if ($tools !== null && $result['code'] === 400) {
                    $tools = null;
                    $allowTools = false;
                    if (!$usedWebSearch) {
                        $lastUser = '';
                        for ($mi = count($messages) - 1; $mi >= 0; $mi--) {
                            if (($messages[$mi]['role'] ?? '') === 'user') {
                                $lastUser = (string)($messages[$mi]['content'] ?? '');
                                break;
                            }
                        }
                        if ($lastUser !== '' && preg_match('/جستجو|سرچ|اینترنت|گوگل|قیمت|دلار|طلا|سکه|هوا|آب\s*و\s*هوا|بازی|مسابقه|اخبار|خبر|نتیجه|ساعت\s*شرعی|اذان|کی\s*هست/u', $lastUser)) {
                            $fallbackSearch = web_search($lastUser);
                            $usedWebSearch = true;
                            $injectSystemContext(
                                "نتایج جستجوی اینترنت برای سؤال کاربر (از این اطلاعات به‌روز برای پاسخ استفاده کن):\n" . $fallbackSearch
                            );
                        }
                    }
                    continue;
                }
                $detail = substr($result['raw'] ?? '', 0, 500);
                json_error("AI API error {$result['code']}: {$detail}", 502);
            }
            if ($result['body'] === null) {
                json_error('پاسخ هوش مصنوعی خالی است', 502);
            }

            $body = $result['body'];
            if (isset($body['choices'][0]['message'])) {
                $msg = $body['choices'][0]['message'];
                if (empty($msg['content']) && !empty($msg['reasoning'])) {
                    $body['choices'][0]['message']['content'] = $msg['reasoning'];
                }
            }

            // Check for tool_calls in the response
            $toolCalls = $body['choices'][0]['message']['tool_calls'] ?? null;
            if ($allowTools && $toolCalls && $rounds < $MAX_TOOL_ROUNDS) {
                $rounds++;
                // Append the assistant message (with tool_calls) to the conversation
                $messages[] = $body['choices'][0]['message'];
                foreach ($toolCalls as $tc) {
                    $fnName = $tc['function']['name'] ?? '';
                    $fnArgsRaw = $tc['function']['arguments'] ?? '{}';
                    $fnArgs = json_decode($fnArgsRaw, true) ?: [];
                    if ($fnName === 'web_search') {
                        $query = trim((string)($fnArgs['query'] ?? ''));
                        $searchResult = web_search($query);
                        $usedWebSearch = true;
                        $messages[] = [
                            'role' => 'tool',
                            'tool_call_id' => $tc['id'] ?? ('call_' . $rounds),
                            'content' => $searchResult,
                        ];
                    } elseif ($fnName === 'fetch_url') {
                        $targetUrl = trim((string)($fnArgs['url'] ?? ''));
                        $pageText = fetch_webpage($targetUrl);
                        $usedWebSearch = true;
                        $messages[] = [
                            'role' => 'tool',
                            'tool_call_id' => $tc['id'] ?? ('call_' . $rounds),
                            'content' => $pageText,
                        ];
                    } else {
                        $messages[] = [
                            'role' => 'tool',
                            'tool_call_id' => $tc['id'] ?? ('call_' . $rounds),
                            'content' => 'ابزار ناشناخته: ' . $fnName,
                        ];
                    }
                }
                continue; // feed results back to the model for the next round
            }

            $body['_web_search_used'] = $usedWebSearch;
            json_out($body);
        }
    }

    // ─── AI Test (admin only) ────────────────────────────────
    if ($act === 'ai_test') {
        $user = get_session_user();
        if (!$user || !$user['is_admin']) json_error('دسترسی غیرمجاز', 403);
        $s = get_settings();
        $aiUrl = rtrim($s['ai_api_url'] ?: 'https://ai.parspack.com/v1', '/');
        $aiKey = $s['ai_api_key'] ?: '';
        $defaultModel = trim(explode(',', $s['ai_models'] ?? '')[0] ?? 'qwen/qwen3-32b');

        $testPrompt = 'سلام! لطفاً یک جمله کوتاه و مفید بگو.';
        $endpoint = $aiUrl . '/chat/completions';
        $payload = [
            'model' => $defaultModel,
            'messages' => [['role' => 'user', 'content' => $testPrompt]],
            'temperature' => 0.7,
            'max_tokens' => 200,
        ];

        $result = http_post_json($endpoint, $payload, [
            "Authorization: Bearer {$aiKey}",
        ]);

        if ($result['error']) {
            json_out(['success' => false, 'message' => 'خطا در اتصال: ' . $result['error']]);
        }
        if ($result['code'] >= 400) {
            $detail = substr($result['raw'] ?? '', 0, 300);
            json_out(['success' => false, 'message' => "خطای API ({$result['code']}): {$detail}"]);
        }
        if ($result['body'] === null) {
            json_out(['success' => false, 'message' => 'پاسخ خالی دریافت شد']);
        }

        // Extract response text, handling reasoning models
        $text = '';
        $msg = $result['body']['choices'][0]['message'] ?? null;
        if ($msg) {
            $text = $msg['content'] ?? '';
            if (!$text && !empty($msg['reasoning'])) $text = $msg['reasoning'];
        }

        if ($text) {
            json_out(['success' => true, 'message' => 'اتصال موفق!', 'response' => $text]);
        } else {
            json_out(['success' => false, 'message' => 'پاسخی از هوش مصنوعی دریافت نشد']);
        }
    }

    // ─── Payment Callback (public, no auth — called by Zarinpal redirect) ──
    if ($act === 'payment_callback') {
        $authority = (string)($b['authority'] ?? '');
        $statusParam = (string)($b['status'] ?? '');
        if (!$authority) json_error('Authority یافت نشد', 400);
        if ($statusParam !== 'OK') json_out(['success' => false, 'status' => 'failed', 'message' => 'پرداخت ناموفق']);

        // Check coin_orders first
        $stmt = db()->prepare("SELECT * FROM coin_orders WHERE authority = ? LIMIT 1");
        $stmt->execute([$authority]);
        $order = $stmt->fetch();
        if ($order) {
            if ($order['status'] === 'paid') json_out(['success' => true, 'status' => 'paid', 'order_id' => $order['id'], 'already_paid' => true, 'coins' => (int)$order['coins']]);
            $s = get_settings();
            $merchantId = $s['zarinpal_merchant_id'] ?: '00000000-0000-0000-0000-000000000000';
            $sandbox = (bool)($s['zarinpal_sandbox'] ?? true);
            $verifyUrl = $sandbox ? 'https://sandbox.zarinpal.com/pg/v4/payment/verify.json' : 'https://payment.zarinpal.com/pg/v4/payment/verify.json';
            $result = http_post_json($verifyUrl, ['merchant_id' => $merchantId, 'amount' => (int)$order['amount_toman'], 'authority' => $authority]);
            $refId = $result['body']['data']['ref_id'] ?? null;
            $code = $result['body']['data']['code'] ?? null;
            if ($code == 100 || $code == 101 || $refId) {
                db()->prepare("UPDATE coin_orders SET status='paid', ref_id=?, paid_at=? WHERE id=?")->execute([(string)$refId, now_iso(), $order['id']]);
                $stmt = db()->prepare("SELECT coins FROM YADETO_users WHERE id = ? LIMIT 1");
                $stmt->execute([$order['user_id']]);
                $newCoins = (int)$stmt->fetchColumn() + (int)$order['coins'];
                db()->prepare("UPDATE YADETO_users SET coins = ? WHERE id = ?")->execute([$newCoins, $order['user_id']]);
                json_out(['success' => true, 'status' => 'paid', 'order_id' => $order['id'], 'coins' => $newCoins, 'added' => (int)$order['coins'], 'ref_id' => $refId]);
            }
            db()->prepare("UPDATE coin_orders SET status='failed' WHERE id=?")->execute([$order['id']]);
            json_out(['success' => false, 'status' => 'failed', 'order_id' => $order['id'], 'message' => 'تأیید پرداخت ناموفق']);
        }

        // Check plan_orders
        $stmt = db()->prepare("SELECT * FROM plan_orders WHERE authority = ? LIMIT 1");
        $stmt->execute([$authority]);
        $planOrder = $stmt->fetch();
        if ($planOrder) {
            if ($planOrder['status'] === 'paid') json_out(['success' => true, 'status' => 'paid', 'order_id' => $planOrder['id'], 'already_paid' => true]);
            $s = get_settings();
            $merchantId = $s['zarinpal_merchant_id'] ?: '00000000-0000-0000-0000-000000000000';
            $sandbox = (bool)($s['zarinpal_sandbox'] ?? true);
            $verifyUrl = $sandbox ? 'https://sandbox.zarinpal.com/pg/v4/payment/verify.json' : 'https://payment.zarinpal.com/pg/v4/payment/verify.json';
            $result = http_post_json($verifyUrl, ['merchant_id' => $merchantId, 'amount' => (int)$planOrder['amount_toman'], 'authority' => $authority]);
            $refId = $result['body']['data']['ref_id'] ?? null;
            $code = $result['body']['data']['code'] ?? null;
            if ($code == 100 || $code == 101 || $refId) {
                $durationMonths = (int)($planOrder['duration_months'] ?? 1);
                db()->prepare("UPDATE plan_orders SET status='paid', ref_id=?, paid_at=? WHERE id=?")->execute([(string)$refId, now_iso(), $planOrder['id']]);
                $expiryDate = date('Y-m-d H:i:s', strtotime("+{$durationMonths} months"));
                db()->prepare("UPDATE YADETO_users SET plan_type=?, ai_assistant_usage_this_month=0, template_usage_this_month=0, usage_cycle_start=?, plan_expires_at=? WHERE id=?")
                    ->execute([$planOrder['plan_id'], now_iso(), $expiryDate, $planOrder['user_id']]);
                json_out(['success' => true, 'status' => 'paid', 'order_id' => $planOrder['id'], 'ref_id' => $refId, 'plan_id' => $planOrder['plan_id']]);
            }
            db()->prepare("UPDATE plan_orders SET status='failed' WHERE id=?")->execute([$planOrder['id']]);
            json_out(['success' => false, 'status' => 'failed', 'order_id' => $planOrder['id'], 'message' => 'تأیید پرداخت ناموفق']);
        }

        json_out(['success' => false, 'status' => 'failed', 'message' => 'سفارش یافت نشد']);
    }

    // ─── Payment Status (public, no auth — called from payment result page) ──
    if ($act === 'payment_status') {
        $orderId = (string)($b['order_id'] ?? '');
        if (!$orderId) json_error('شناسه سفارش یافت نشد', 400);
        // Check coin_orders
        $stmt = db()->prepare("SELECT * FROM coin_orders WHERE id = ? LIMIT 1");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if ($order) {
            json_out(['success' => $order['status'] === 'paid', 'status' => $order['status'], 'order_id' => $order['id'], 'coins' => (int)$order['coins'], 'ref_id' => $order['ref_id'] ?? '']);
        }
        // Check plan_orders
        $stmt = db()->prepare("SELECT * FROM plan_orders WHERE id = ? LIMIT 1");
        $stmt->execute([$orderId]);
        $planOrder = $stmt->fetch();
        if ($planOrder) {
            json_out(['success' => $planOrder['status'] === 'paid', 'status' => $planOrder['status'], 'order_id' => $planOrder['id'], 'plan_id' => $planOrder['plan_id'], 'ref_id' => $planOrder['ref_id'] ?? '']);
        }
        json_error('سفارش یافت نشد', 404);
    }

    // ─── Ping (health check) ─────────────────────────────────
    if ($act === 'ping') {
        json_out(['success' => true, 'message' => 'pong']);
    }

    // ─── Plans Pricing (public) ───────────────────────────────
    if ($act === 'plans_pricing_get') {
        $s = get_settings();
        json_out([
            'basic' => max(1000, (int)($s['basic_price_toman'] ?? 299000)),
            'pro'   => max(1000, (int)($s['pro_price_toman'] ?? 599000)),
        ]);
    }

    // ─── OTP: Send ────────────────────────────────────────────
    if ($act === 'otp_send') {
        $phone = (string)($b['phone'] ?? '');
        if (!preg_match('/^09\d{9}$/', $phone)) json_error('شماره موبایل نامعتبر', 400);
        $stmt = db()->prepare("SELECT COUNT(*) FROM YADETO_otp_codes WHERE phone = ? AND created_at > ?");
        $stmt->execute([$phone, date('Y-m-d H:i:s', time() - 600)]);
        if ((int)$stmt->fetchColumn() >= 5) json_error('تعداد درخواست زیاد است. کمی صبر کنید.', 429);
        $stmt = db()->prepare("SELECT id, phone, full_name, is_admin, coins, plan_type, ai_assistant_usage_this_month, template_usage_this_month FROM YADETO_users WHERE phone = ? LIMIT 1");
        $stmt->execute([$phone]);
        $isExisting = (bool)$stmt->fetch();
        $code = gen_otp();
        $expires = date('Y-m-d H:i:s', time() + 120);
        db()->prepare("INSERT INTO YADETO_otp_codes (id, phone, code, expires_at, used) VALUES (?, ?, ?, ?, 0)")
            ->execute([gen_uuid(), $phone, $code, $expires]);
        $smsSent = send_sms($phone, $code);
        json_out(['success' => true, 'message' => 'کد تایید ارسال شد', 'sms_sent' => $smsSent, 'is_existing_user' => $isExisting, 'code' => $smsSent ? null : $code]);
    }

    // ─── OTP: Verify ──────────────────────────────────────────
    if ($act === 'otp_verify') {
        $phone = (string)($b['phone'] ?? '');
        $code = (string)($b['code'] ?? '');
        $fullName = (string)($b['full_name'] ?? '');
        $password = (string)($b['password'] ?? '');
        $giftCodeRaw = strtoupper(trim((string)($b['gift_code'] ?? '')));
        if (!preg_match('/^09\d{9}$/', $phone)) json_error('شماره موبایل نامعتبر', 400);
        $stmt = db()->prepare("SELECT id, used, expires_at FROM YADETO_otp_codes WHERE phone = ? AND code = ? AND used = 0 AND expires_at > ? ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$phone, $code, now_iso()]);
        $otp = $stmt->fetch();
        if (!$otp) json_error('کد تایید اشتباه یا منقضی شده', 400);

        $stmt = db()->prepare("SELECT id, phone, full_name, is_admin, coins, plan_type, ai_assistant_usage_this_month, template_usage_this_month, plan_expires_at FROM YADETO_users WHERE phone = ? LIMIT 1");
        $stmt->execute([$phone]);
        $user = $stmt->fetch();
        $isNewUser = false;

        if (!$user) {
            if (!trim($fullName)) json_error('نام و نام خانوادگی الزامی است', 400);
            if (strlen($password) < 4) json_error('رمز عبور باید حداقل ۴ کاراکتر باشد', 400);

            $gift = null;
            if ($giftCodeRaw !== '') {
                $gStmt = db()->prepare("SELECT * FROM YADETO_gift_codes WHERE code = ? LIMIT 1");
                $gStmt->execute([$giftCodeRaw]);
                $gift = $gStmt->fetch();
                if (!$gift || !(bool)$gift['active']) {
                    json_error('کد هدیه واردشده نامعتبر یا غیرفعال است', 400);
                }
                if (!empty($gift['expires_at']) && strtotime($gift['expires_at']) < time()) {
                    json_error('مهلت استفاده از این کد هدیه به پایان رسیده است', 400);
                }
                if ((int)$gift['used_count'] >= (int)$gift['max_uses']) {
                    json_error('ظرفیت استفاده از این کد هدیه تکمیل شده است', 400);
                }
            }

            // Mark OTP as used only after registration inputs & optional gift code pass validation
            db()->prepare("UPDATE YADETO_otp_codes SET used = 1 WHERE id = ?")->execute([$otp['id']]);

            $isNewUser = true;
            $newId = gen_uuid();
            $hash = hash_password($password);
            $initialPlan = 'free';
            $planExpiresAt = null;
            if ($gift) {
                $initialPlan = $gift['plan_id'] ?: 'basic';
                $days = max(1, (int)($gift['duration_days'] ?? 7));
                $planExpiresAt = date('Y-m-d H:i:s', strtotime("+{$days} days"));
            }

            $now = now_iso();
            db()->prepare("INSERT INTO YADETO_users (id, phone, full_name, password_hash, is_admin, coins, plan_type, ai_assistant_usage_this_month, template_usage_this_month, usage_cycle_start, plan_expires_at) VALUES (?, ?, ?, ?, 0, 10, ?, 0, 0, ?, ?)")
                ->execute([$newId, $phone, $fullName, $hash, $initialPlan, $now, $planExpiresAt]);

            if ($gift) {
                db()->prepare("UPDATE YADETO_gift_codes SET used_count = used_count + 1 WHERE id = ?")->execute([$gift['id']]);
                db()->prepare("INSERT INTO YADETO_gift_redemptions (id, gift_code_id, user_id, code, redeemed_at) VALUES (?, ?, ?, ?, ?)")
                    ->execute([gen_uuid(), $gift['id'], $newId, $gift['code'], $now]);
            }

            $user = [
                'id' => $newId,
                'phone' => $phone,
                'full_name' => $fullName,
                'is_admin' => 0,
                'coins' => 10,
                'plan_type' => $initialPlan,
                'ai_assistant_usage_this_month' => 0,
                'template_usage_this_month' => 0,
                'plan_expires_at' => $planExpiresAt,
            ];
        } else {
            db()->prepare("UPDATE YADETO_otp_codes SET used = 1 WHERE id = ?")->execute([$otp['id']]);
            if ($fullName && !$user['full_name']) {
                db()->prepare("UPDATE YADETO_users SET full_name = ? WHERE id = ?")->execute([$fullName, $user['id']]);
                $user['full_name'] = $fullName;
            }
        }
        $token = create_session($user['id'], $phone);
        json_out([
            'success' => true,
            'session' => [
                'access_token' => $token,
                'user' => [
                    'id' => $user['id'], 'phone' => $user['phone'],
                    'full_name' => $user['full_name'] ?? '',
                    'is_admin' => (bool)($user['is_admin'] ?? 0),
                    'coins' => (int)($user['coins'] ?? 10),
                    'plan_type' => $user['plan_type'] ?? 'free',
                    'ai_assistant_usage_this_month' => (int)($user['ai_assistant_usage_this_month'] ?? 0),
                    'template_usage_this_month' => (int)($user['template_usage_this_month'] ?? 0),
                    'plan_expires_at' => $user['plan_expires_at'] ?? null,
                ],
            ],
            'is_new_user' => $isNewUser,
        ]);
    }

    // ─── Password Login ───────────────────────────────────────
    if ($act === 'password_login') {
        $phone = (string)($b['phone'] ?? '');
        $password = (string)($b['password'] ?? '');
        if (!preg_match('/^09\d{9}$/', $phone)) json_error('شماره موبایل نامعتبر', 400);
        if (!$password) json_error('رمز عبور را وارد کنید', 400);
        $stmt = db()->prepare("SELECT id, phone, full_name, password_hash, is_admin, coins, plan_type, ai_assistant_usage_this_month, template_usage_this_month FROM YADETO_users WHERE phone = ? LIMIT 1");
        $stmt->execute([$phone]);
        $user = $stmt->fetch();
        if (!$user || !$user['password_hash']) json_error('شماره موبایل یا رمز عبور اشتباه است', 401);
        $hashed = hash_password($password);
        if ($hashed !== $user['password_hash'] && $password !== $user['password_hash']) {
            json_error('شماره موبایل یا رمز عبور اشتباه است', 401);
        }
        $token = create_session($user['id'], $user['phone']);
        json_out([
            'success' => true,
            'session' => [
                'access_token' => $token,
                'user' => [
                    'id' => $user['id'], 'phone' => $user['phone'],
                    'full_name' => $user['full_name'] ?? '',
                    'is_admin' => (bool)($user['is_admin'] ?? 0),
                    'coins' => (int)($user['coins'] ?? 10),
                    'plan_type' => $user['plan_type'] ?? 'free',
                    'ai_assistant_usage_this_month' => (int)($user['ai_assistant_usage_this_month'] ?? 0),
                    'template_usage_this_month' => (int)($user['template_usage_this_month'] ?? 0),
                ],
            ],
        ]);
    }

    // ─── Auth: me ─────────────────────────────────────────────
    if ($act === 'me') {
        $user = get_session_user();
        if (!$user) json_error('احراز هویت نشده', 401);
        reset_usage_if_needed($user);
        json_out(['user' => $user]);
    }

    // ─── Auth: signout ────────────────────────────────────────
    if ($act === 'signout') {
        $token = get_auth_token();
        if ($token) db()->prepare("DELETE FROM YADETO_sessions WHERE token = ?")->execute([$token]);
        json_out(['success' => true]);
    }

    // ─── Auth: set password ───────────────────────────────────
    if ($act === 'set_password') {
        $user = get_session_user();
        if (!$user) json_error('احراز هویت نشده', 401);
        $password = (string)($b['password'] ?? '');
        if (strlen($password) < 4) json_error('رمز عبور باید حداقل ۴ کاراکتر باشد', 400);
        db()->prepare("UPDATE YADETO_users SET password_hash = ? WHERE id = ?")
            ->execute([hash_password($password), $user['id']]);
        json_out(['success' => true]);
    }

    // ─── Auth: update account ─────────────────────────────────
    if ($act === 'update_account') {
        $user = get_session_user();
        if (!$user) json_error('احراز هویت نشده', 401);
        $fullName = trim((string)($b['full_name'] ?? ''));
        if (!$fullName) json_error('نام نمی‌تواند خالی باشد', 400);
        db()->prepare("UPDATE YADETO_users SET full_name = ? WHERE id = ?")->execute([$fullName, $user['id']]);
        json_out(['success' => true, 'user' => array_merge($user, ['full_name' => $fullName])]);
    }

    // ─── Require auth for everything below ────────────────────
    $user = get_session_user();
    if (!$user) json_error('احراز هویت نشده', 401);
    $uid = $user['id'];

    // ─── Usage: increment AI assistant ───────────────────────
    if ($act === 'increment_ai_usage') {
        $newCount = (int)$user['ai_assistant_usage_this_month'] + 1;
        db()->prepare("UPDATE YADETO_users SET ai_assistant_usage_this_month = ? WHERE id = ?")->execute([$newCount, $uid]);
        json_out(['success' => true, 'ai_assistant_usage_this_month' => $newCount]);
    }

    // ─── Usage: increment template ──────────────────────────
    if ($act === 'increment_template_usage') {
        $newCount = (int)$user['template_usage_this_month'] + 1;
        db()->prepare("UPDATE YADETO_users SET template_usage_this_month = ? WHERE id = ?")->execute([$newCount, $uid]);
        json_out(['success' => true, 'template_usage_this_month' => $newCount]);
    }

    // ─── Usage: get current ───────────────────────────────────
    if ($act === 'usage_get') {
        json_out([
            'plan_type' => $user['plan_type'] ?? 'free',
            'ai_assistant_usage_this_month' => (int)($user['ai_assistant_usage_this_month'] ?? 0),
            'template_usage_this_month' => (int)($user['template_usage_this_month'] ?? 0),
            'expires_at' => $user['plan_expires_at'] ?? null,
            'cycle_start' => $user['usage_cycle_start'] ?? null,
        ]);
    }

    // ─── In-App Notifications: fetch unread for current user ─
    if ($act === 'notifications_fetch') {
        $now = now_iso();
        $stmt = db()->prepare(
            "SELECT n.id, n.title, n.body, n.target_page, n.action_label, n.action_url, n.target_user_id, n.expires_at, n.created_at
             FROM YADETO_notifications n
             LEFT JOIN YADETO_notification_reads r
               ON r.notification_id = n.id AND r.user_id = ?
             WHERE r.id IS NULL
               AND (n.target_user_id IS NULL OR n.target_user_id = ?)
               AND (n.expires_at IS NULL OR n.expires_at > ?)
             ORDER BY n.created_at DESC
             LIMIT 20"
        );
        $stmt->execute([$uid, $uid, $now]);
        json_out($stmt->fetchAll());
    }

    // ─── In-App Notifications: mark read ──────────────────────
    if ($act === 'notifications_mark_read') {
        $nid = trim((string)($b['notification_id'] ?? ''));
        if (!$nid) json_error('شناسه اعلان نامعتبر است', 400);
        $stmt = db()->prepare(
            "INSERT IGNORE INTO YADETO_notification_reads (id, notification_id, user_id, read_at)
             VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([gen_uuid(), $nid, $uid, now_iso()]);
        json_out(['success' => true]);
    }

    // ─── Proactive AI Agent Nudge (online motivational / follow-up) ──
    if ($act === 'ai_agent_nudge') {
        $includeLatest = !empty($b['include_latest']);
        // Respect Iran daytime quiet hours (08:00 - 22:00 Asia/Tehran) for push nudges
        try {
            $tehranNow = new DateTime('now', new DateTimeZone('Asia/Tehran'));
        } catch (Exception $e) {
            $tehranNow = new DateTime('now');
        }
        $hour = (int)$tehranNow->format('G');
        $todayDate = $tehranNow->format('Y-m-d');

        $fetchTodayLatest = function () use ($uid) {
            $st = db()->prepare("SELECT id, title, body, target_page, created_at FROM YADETO_ai_nudges WHERE user_id = ? AND DATE(created_at) = ? ORDER BY created_at DESC LIMIT 1");
            $st->execute([$uid, date('Y-m-d')]);
            $row = $st->fetch();
            if (!$row) return null;
            return [
                'id' => $row['id'],
                'title' => $row['title'],
                'body' => $row['body'],
                'target_page' => $row['target_page'] ?: 'home',
                'action_label' => 'مشاهده در یادتو',
                'action_url' => null,
                'target_user_id' => $uid,
                'expires_at' => null,
                'created_at' => $row['created_at'],
            ];
        };

        if (!$includeLatest && ($hour < 8 || $hour >= 22)) {
            json_out(['nudge' => null, 'reason' => 'quiet_hours']);
        }

        // Rate-limit: at least 4 hours since last nudge & max 3 nudges per day
        $lastStmt = db()->prepare("SELECT created_at FROM YADETO_ai_nudges WHERE user_id = ? ORDER BY created_at DESC LIMIT 1");
        $lastStmt->execute([$uid]);
        $lastRow = $lastStmt->fetch();
        if ($lastRow && !empty($lastRow['created_at']) && (time() - strtotime($lastRow['created_at'])) < 4 * 3600) {
            json_out(['nudge' => $includeLatest ? $fetchTodayLatest() : null, 'reason' => 'cooldown']);
        }
        $cntStmt = db()->prepare("SELECT COUNT(*) FROM YADETO_ai_nudges WHERE user_id = ? AND DATE(created_at) = ?");
        $cntStmt->execute([$uid, date('Y-m-d')]);
        if ((int)$cntStmt->fetchColumn() >= 3) {
            json_out(['nudge' => $includeLatest ? $fetchTodayLatest() : null, 'reason' => 'daily_cap']);
        }

        // Gather user's real pending tasks & today events for personalized follow-up
        $tStmt = db()->prepare("SELECT title, due_date, due_time, priority FROM calendar_tasks WHERE user_id = ? AND status = 'pending' AND due_date <= ? ORDER BY due_date ASC, due_time ASC LIMIT 6");
        $tStmt->execute([$uid, $todayDate]);
        $pendingTasks = $tStmt->fetchAll();

        $eStmt = db()->prepare("SELECT title, start_time FROM calendar_events WHERE user_id = ? AND event_date = ? ORDER BY start_time ASC LIMIT 5");
        $eStmt->execute([$uid, $todayDate]);
        $todayEvents = $eStmt->fetchAll();

        $firstName = trim(explode(' ', (string)($user['full_name'] ?? ''))[0] ?? '');
        $period = $hour < 12 ? 'صبح' : ($hour < 17 ? 'ظهر' : 'عصر و شب');

        $title = '';
        $body = '';
        $targetPage = count($pendingTasks) > 0 ? 'tasks' : (count($todayEvents) > 0 ? 'calendar' : 'assistant');

        $s = get_settings();
        $aiKey = trim((string)($s['ai_api_key'] ?? ''));
        $aiUrl = rtrim($s['ai_api_url'] ?: 'https://ai.parspack.com/v1', '/');
        $defaultModel = trim(explode(',', $s['ai_models'] ?? '')[0] ?? 'qwen/qwen3-32b');

        if ($aiKey !== '') {
            $taskLines = array_map(function ($t) {
                return $t['title'] . (!empty($t['due_time']) ? ' (' . $t['due_time'] . ')' : '');
            }, $pendingTasks);
            $eventLines = array_map(function ($e) {
                return $e['title'] . (!empty($e['start_time']) ? ' (' . $e['start_time'] . ')' : '');
            }, $todayEvents);

            $sys = "تو ایجنت هوشمند اپلیکیشن «یادتو» هستی. یک نوتیفیکیشن بسیار کوتاه، صمیمی، انگیزشی یا پیگیری برنامه به فارسی بنویس. فقط JSON معتبر با کلیدهای title (حداکثر ۳۵ کاراکتر)، body (حداکثر ۱۲۰ کاراکتر، ۱ تا ۲ جمله کوتاه) و target_page (یکی از: tasks, calendar, assistant, home) برگردان.";
            $usr = "زمان: {$period}" . ($firstName ? " | نام کاربر: {$firstName}" : "")
                . " | کارهای باز امروز/عقب‌افتاده: " . (count($taskLines) ? implode('، ', $taskLines) : 'ندارد')
                . " | رویدادهای امروز: " . (count($eventLines) ? implode('، ', $eventLines) : 'ندارد')
                . " | یک پیام کوتاه انگیزشی یا پیگیری محترمانه بساز.";

            $res = http_post_json($aiUrl . '/chat/completions', [
                'model' => $defaultModel,
                'messages' => [
                    ['role' => 'system', 'content' => $sys],
                    ['role' => 'user', 'content' => $usr],
                ],
                'temperature' => 0.85,
                'max_tokens' => 180,
            ], ["Authorization: Bearer {$aiKey}"]);

            $rawContent = $res['body']['choices'][0]['message']['content'] ?? '';
            if (is_string($rawContent) && $rawContent !== '') {
                $clean = trim(str_replace(['```json', '```'], '', $rawContent));
                $sIdx = strpos($clean, '{');
                $eIdx = strrpos($clean, '}');
                if ($sIdx !== false && $eIdx !== false && $eIdx > $sIdx) {
                    $parsed = json_decode(substr($clean, $sIdx, $eIdx - $sIdx + 1), true);
                    if (is_array($parsed) && !empty($parsed['title']) && !empty($parsed['body'])) {
                        $title = mb_substr(trim((string)$parsed['title']), 0, 80);
                        $body = mb_substr(trim((string)$parsed['body']), 0, 240);
                        $tp = trim((string)($parsed['target_page'] ?? $targetPage));
                        if (in_array($tp, ['home', 'calendar', 'tasks', 'notes', 'assistant'], true)) {
                            $targetPage = $tp;
                        }
                    }
                }
            }
        }

        // Smart personalized fallback if AI API is unavailable
        if ($title === '' || $body === '') {
            $greet = $firstName ? "{$firstName} عزیز، " : '';
            if (count($pendingTasks) > 0) {
                $firstTask = $pendingTasks[0]['title'];
                $title = 'پیگیری هوشمند یادتو ✨';
                $body = "{$greet}هنوز «{$firstTask}» در لیست کارهایت منتظر است. یک قدم کوچک همین حالا، روزت را فوق‌العاده می‌کند!";
                $targetPage = 'tasks';
            } elseif (count($todayEvents) > 0) {
                $firstEv = $todayEvents[0]['title'];
                $title = 'یادآوری برنامه امروز 📅';
                $body = "{$greet}امروز «{$firstEv}» را در تقویم داری. با آرامش و انرژی پیش برو، کنارت هستم!";
                $targetPage = 'calendar';
            } else {
                $quotes = [
                    ['شروع پرانرژی روز 🚀', "{$greet}هر قدم کوچک امروزت، تو را به هدف‌های بزرگ‌تر نزدیک‌تر می‌کند. برنامه امروزت را بچین!"],
                    ['پیشنهاد یادتو ✨', "{$greet}بهترین راه برای آرامش ذهن، نوشتن کارهای مهم روز است. اگر برنامه‌ای داری به من بگو ثبتش کنم."],
                    ['تو می‌تونی! 💪', "{$greet}موفقیت نتیجه قدم‌های کوچک و پیوسته است. امروز روی مهم‌ترین کارت تمرکز کن."],
                ];
                $pick = $quotes[array_rand($quotes)];
                $title = $pick[0];
                $body = $pick[1];
                $targetPage = 'assistant';
            }
        }

        $nudgeId = 'ai_' . gen_uuid();
        $now = now_iso();
        db()->prepare("INSERT INTO YADETO_ai_nudges (id, user_id, title, body, target_page, created_at) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$nudgeId, $uid, $title, $body, $targetPage, $now]);

        json_out([
            'nudge' => [
                'id' => $nudgeId,
                'title' => $title,
                'body' => $body,
                'target_page' => $targetPage,
                'action_label' => 'مشاهده در یادتو',
                'action_url' => null,
                'target_user_id' => $uid,
                'expires_at' => null,
                'created_at' => $now,
            ],
        ]);
    }

    // ─── Profiles ─────────────────────────────────────────────
    // ─── Calendar sync (tasks) ────────────────────────────────
    if ($act === 'calendar_tasks_list') {
        $stmt = db()->prepare("SELECT * FROM calendar_tasks WHERE user_id = ? ORDER BY due_date ASC");
        $stmt->execute([$uid]);
        json_out(['data' => $stmt->fetchAll()]);
    }
    if ($act === 'calendar_task_save') {
        $t = $b['task'] ?? [];
        $id = (string)($t['id'] ?? '');
        if (!$id) json_error('شناسه نامعتبر', 400);
        $recurrence = $t['recurrence'] ?? 'none';
        if (!in_array($recurrence, ['none','daily','weekly','monthly','yearly','even_days','odd_days'], true)) $recurrence = 'none';
        $recurrenceEndDate = !empty($t['recurrence_end_date']) ? substr((string)$t['recurrence_end_date'], 0, 10) : null;
        $status = $t['status'] ?? 'pending';
        if (!in_array($status, ['pending','completed','skipped','cancelled'], true)) $status = 'pending';
        $priority = $t['priority'] ?? 'medium';
        if (!in_array($priority, ['low','medium','high'], true)) $priority = 'medium';
        $category = $t['category'] ?? 'other';
        $stmt = db()->prepare("INSERT INTO calendar_tasks (id, user_id, title, description, due_date, due_time, duration, priority, category, status, recurrence, recurrence_end_date, day_of_month, month_of_year, reminder, completed_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()), NOW())
            ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description), due_date = VALUES(due_date),
              due_time = VALUES(due_time), duration = VALUES(duration), priority = VALUES(priority), category = VALUES(category),
              status = VALUES(status), recurrence = VALUES(recurrence), recurrence_end_date = VALUES(recurrence_end_date),
              day_of_month = VALUES(day_of_month), month_of_year = VALUES(month_of_year), reminder = VALUES(reminder),
              completed_at = VALUES(completed_at), updated_at = NOW()");
        $stmt->execute([
            $id, $uid,
            mb_substr((string)($t['title'] ?? ''), 0, 255),
            $t['description'] ?? null,
            $t['due_date'] ?? date('Y-m-d'),
            $t['due_time'] ?? null,
            (int)($t['duration'] ?? 60),
            $priority, $category, $status, $recurrence, $recurrenceEndDate,
            $t['day_of_month'] ?? null,
            $t['month_of_year'] ?? null,
            $t['reminder'] ?? null,
            $t['completed_at'] ?? null,
            $t['created_at'] ?? null,
        ]);
        json_out(['success' => true]);
    }
    if ($act === 'calendar_task_delete') {
        db()->prepare("DELETE FROM calendar_tasks WHERE id = ? AND user_id = ?")->execute([$b['id'] ?? '', $uid]);
        json_out(['success' => true]);
    }

    // ─── Calendar sync (events) ───────────────────────────────
    if ($act === 'calendar_events_list') {
        $stmt = db()->prepare("SELECT * FROM calendar_events WHERE user_id = ? ORDER BY event_date ASC, start_time ASC");
        $stmt->execute([$uid]);
        json_out(['data' => $stmt->fetchAll()]);
    }
    if ($act === 'calendar_event_save') {
        $e = $b['event'] ?? [];
        $id = (string)($e['id'] ?? '');
        if (!$id) json_error('شناسه نامعتبر', 400);
        $recurrence = $e['recurrence'] ?? 'none';
        if (!in_array($recurrence, ['none','daily','weekly','monthly','yearly','even_days','odd_days'], true)) $recurrence = 'none';
        $recurrenceEndDate = !empty($e['recurrence_end_date']) ? substr((string)$e['recurrence_end_date'], 0, 10) : null;
        $category = $e['category'] ?? 'work';
        $color = (string)($e['color'] ?? '#4f46e5');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#4f46e5';
        $stmt = db()->prepare("INSERT INTO calendar_events (id, user_id, title, description, event_date, start_time, end_time, location, category, color, reminder, recurrence, recurrence_end_date, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()), NOW())
            ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description), event_date = VALUES(event_date),
              start_time = VALUES(start_time), end_time = VALUES(end_time), location = VALUES(location),
              category = VALUES(category), color = VALUES(color), reminder = VALUES(reminder),
              recurrence = VALUES(recurrence), recurrence_end_date = VALUES(recurrence_end_date), updated_at = NOW()");
        $stmt->execute([
            $id, $uid,
            mb_substr((string)($e['title'] ?? ''), 0, 255),
            $e['description'] ?? null,
            $e['event_date'] ?? date('Y-m-d'),
            $e['start_time'] ?? '10:00',
            $e['end_time'] ?? null,
            $e['location'] ?? null,
            $category, $color,
            $e['reminder'] ?? null,
            $recurrence,
            $recurrenceEndDate,
            $e['created_at'] ?? null,
        ]);
        json_out(['success' => true]);
    }
    if ($act === 'calendar_event_delete') {
        db()->prepare("DELETE FROM calendar_events WHERE id = ? AND user_id = ?")->execute([$b['id'] ?? '', $uid]);
        json_out(['success' => true]);
    }

    // ─── Calendar preferences ─────────────────────────────────
    if ($act === 'calendar_prefs_get') {
        $stmt = db()->prepare("SELECT * FROM calendar_preferences WHERE user_id = ?");
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        if (!$row) { json_out(['data' => null]); return; }
        $row['work_days'] = j_decode($row['work_days'], [0,1,2,3,4]);
        json_out(['data' => $row]);
    }
    if ($act === 'calendar_prefs_set') {
        $pr = $b['prefs'] ?? [];
        $workDays = j_encode(is_array($pr['work_days'] ?? null) ? $pr['work_days'] : [0,1,2,3,4]);
        db()->prepare("INSERT INTO calendar_preferences (user_id, dark_mode, persian_numbers, work_start, work_end, work_days, default_reminder, notifications_enabled, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE dark_mode = VALUES(dark_mode), persian_numbers = VALUES(persian_numbers),
              work_start = VALUES(work_start), work_end = VALUES(work_end), work_days = VALUES(work_days),
              default_reminder = VALUES(default_reminder), notifications_enabled = VALUES(notifications_enabled), updated_at = NOW()")
            ->execute([
                $uid,
                !empty($pr['dark_mode']) ? 1 : 0,
                !isset($pr['persian_numbers']) || $pr['persian_numbers'] ? 1 : 0,
                (string)($pr['work_start'] ?? '08:00'),
                (string)($pr['work_end'] ?? '20:00'),
                $workDays,
                (int)($pr['default_reminder'] ?? 15),
                !isset($pr['notifications_enabled']) || $pr['notifications_enabled'] ? 1 : 0,
            ]);
        json_out(['success' => true]);
    }

    if ($act === 'coins_balance') {
        $stmt = db()->prepare("SELECT coins FROM YADETO_users WHERE id = ? LIMIT 1");
        $stmt->execute([$uid]);
        json_out(['coins' => (int)($stmt->fetchColumn() ?? 0)]);
    }
    if ($act === 'coins_deduct') {
        $amount = max(1, (int)($b['amount'] ?? 0));
        $reason = (string)($b['reason'] ?? '');
        $stmt = db()->prepare("SELECT coins FROM YADETO_users WHERE id = ? LIMIT 1");
        $stmt->execute([$uid]);
        $current = (int)$stmt->fetchColumn();
        if ($current < $amount) json_error('سکه کافی ندارید', 402);
        $newCoins = $current - $amount;
        db()->prepare("UPDATE YADETO_users SET coins = ? WHERE id = ?")->execute([$newCoins, $uid]);
        json_out(['success' => true, 'coins' => $newCoins, 'reason' => $reason]);
    }

    // ─── Discovery Usage ──────────────────────────────────────
    if ($act === 'coin_packages') {
        json_out(['data' => [
            ['id' => 'small', 'coins' => 10, 'price' => 50000, 'label' => '۱۰ سکه — ۵۰٬۰۰۰ تومان'],
            ['id' => 'medium', 'coins' => 20, 'price' => 100000, 'label' => '۲۰ سکه — ۱۰۰٬۰۰۰ تومان', 'popular' => true],
            ['id' => 'large', 'coins' => 40, 'price' => 200000, 'label' => '۴۰ سکه — ۲۰۰٬۰۰۰ تومان'],
            ['id' => 'xlarge', 'coins' => 90, 'price' => 450000, 'label' => '۹۰ سکه — ۴۵۰٬۰۰۰ تومان'],
        ]]);
    }
    if ($act === 'zarinpal_request') {
        $pkgId = (string)($b['package_id'] ?? '');
        $s = get_settings();
        $merchantId = $s['zarinpal_merchant_id'] ?: '00000000-0000-0000-0000-000000000000';
        $sandbox = (bool)($s['zarinpal_sandbox'] ?? true);
        $packages = ['small' => [10, 50000], 'medium' => [20, 100000], 'large' => [40, 200000], 'xlarge' => [90, 450000]];
        if (!isset($packages[$pkgId])) json_error('بسته نامعتبر', 400);
        [$coins, $price] = $packages[$pkgId];
        $callbackUrl = (string)($b['callback_url'] ?? '');
        // Reject localhost / insecure callback URLs — always use production HTTPS
        if ($callbackUrl === '' || preg_match('#^https?://(localhost|127\.0\.0\.1|10\.|192\.168\.)#i', $callbackUrl)) {
            $callbackUrl = 'https://app.YADETO.site/payment/callback';
        }
        $baseUrl = $sandbox ? 'https://sandbox.zarinpal.com/pg/v4/payment/request.json' : 'https://payment.zarinpal.com/pg/v4/payment/request.json';
        $gatewayUrl = $sandbox ? 'https://sandbox.zarinpal.com/pg/StartPay/' : 'https://payment.zarinpal.com/pg/StartPay/';
        $result = http_post_json($baseUrl, [
            'merchant_id' => $merchantId, 'amount' => $price, 'currency' => 'IRT',
            'description' => "خرید {$coins} سکه - یادتو", 'callback_url' => $callbackUrl,
        ]);
        $authority = $result['body']['data']['authority'] ?? null;
        if (!$authority) {
            $errMsg = $result['body']['errors'][0]['message'] ?? 'خطا در ارتباط با زرین‌پال';
            json_error($errMsg, 500);
        }
        $orderId = gen_uuid();
        db()->prepare("INSERT INTO coin_orders (id, user_id, amount_toman, coins, status, authority) VALUES (?, ?, ?, ?, 'pending', ?)")
            ->execute([$orderId, $uid, $price, $coins, $authority]);
        json_out(['data' => ['authority' => $authority, 'redirect_url' => $gatewayUrl . $authority, 'order_id' => $orderId]]);
    }
    if ($act === 'zarinpal_verify') {
        $authority = (string)($b['authority'] ?? '');
        $statusParam = (string)($b['status'] ?? '');
        if ($statusParam !== 'OK') json_error('پرداخت ناموفق', 400);
        $stmt = db()->prepare("SELECT * FROM coin_orders WHERE authority = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$authority, $uid]);
        $order = $stmt->fetch();
        if (!$order) json_error('سفارش یافت نشد', 404);
        if ($order['status'] === 'paid') json_out(['success' => true, 'already_paid' => true, 'coins' => (int)$order['coins']]);
        $s = get_settings();
        $merchantId = $s['zarinpal_merchant_id'] ?: '00000000-0000-0000-0000-000000000000';
        $sandbox = (bool)($s['zarinpal_sandbox'] ?? true);
        $verifyUrl = $sandbox ? 'https://sandbox.zarinpal.com/pg/v4/payment/verify.json' : 'https://payment.zarinpal.com/pg/v4/payment/verify.json';
        $result = http_post_json($verifyUrl, ['merchant_id' => $merchantId, 'amount' => (int)$order['amount_toman'], 'authority' => $authority]);
        $refId = $result['body']['data']['ref_id'] ?? null;
        $code = $result['body']['data']['code'] ?? null;
        if ($code == 100 || $code == 101 || $refId) {
            db()->prepare("UPDATE coin_orders SET status='paid', ref_id=?, paid_at=? WHERE id=?")
                ->execute([(string)$refId, now_iso(), $order['id']]);
            $stmt = db()->prepare("SELECT coins FROM YADETO_users WHERE id = ? LIMIT 1");
            $stmt->execute([$uid]);
            $newCoins = (int)$stmt->fetchColumn() + (int)$order['coins'];
            db()->prepare("UPDATE YADETO_users SET coins = ? WHERE id = ?")->execute([$newCoins, $uid]);
            json_out(['success' => true, 'coins' => $newCoins, 'ref_id' => $refId, 'added' => (int)$order['coins']]);
        }
        db()->prepare("UPDATE coin_orders SET status='failed' WHERE id=?")->execute([$order['id']]);
        json_error('تأیید پرداخت ناموفق', 400);
    }
    if ($act === 'coin_orders_list') {
        $stmt = db()->prepare("SELECT * FROM coin_orders WHERE user_id = ? ORDER BY created_at DESC LIMIT 20");
        $stmt->execute([$uid]);
        json_out(['data' => $stmt->fetchAll()]);
    }

    // ─── Plan Purchase via Zarinpal ───────────────────────────
    if ($act === 'plan_request') {
        $planId = (string)($b['plan_id'] ?? '');
        $s = get_settings();
        $planPrices = [
            'basic' => max(1000, (int)($s['basic_price_toman'] ?? 299000)),
            'pro'   => max(1000, (int)($s['pro_price_toman'] ?? 599000)),
        ];
        if (!isset($planPrices[$planId])) json_error('طرح نامعتبر', 400);
        $monthlyPrice = $planPrices[$planId];
        $durationMonths = (int)($b['duration_months'] ?? 1);
        if (!in_array($durationMonths, [1, 3, 6], true)) json_error('مدت زمان نامعتبر', 400);
        $discountRate = $durationMonths === 6 ? 0.20 : ($durationMonths === 3 ? 0.10 : 0);
        $baseTotal = $monthlyPrice * $durationMonths;
        $price = (int)round($baseTotal * (1 - $discountRate));
        $merchantId = $s['zarinpal_merchant_id'] ?: '00000000-0000-0000-0000-000000000000';
        $sandbox = (bool)($s['zarinpal_sandbox'] ?? true);
        $callbackUrl = (string)($b['callback_url'] ?? '');
        if ($callbackUrl === '' || preg_match('#^https?://(localhost|127\.0\.0\.1|10\.|192\.168\.)#i', $callbackUrl)) {
            $callbackUrl = 'https://app.YADETO.site/payment/callback';
        }
        $baseUrl = $sandbox ? 'https://sandbox.zarinpal.com/pg/v4/payment/request.json' : 'https://payment.zarinpal.com/pg/v4/payment/request.json';
        $gatewayUrl = $sandbox ? 'https://sandbox.zarinpal.com/pg/StartPay/' : 'https://payment.zarinpal.com/pg/StartPay/';
        $result = http_post_json($baseUrl, [
            'merchant_id' => $merchantId, 'amount' => $price, 'currency' => 'IRT',
            'description' => "خرید طرح {$planId} ({$durationMonths} ماه) - یادتو", 'callback_url' => $callbackUrl,
        ]);
        $authority = $result['body']['data']['authority'] ?? null;
        if (!$authority) {
            $errMsg = $result['body']['errors'][0]['message'] ?? 'خطا در ارتباط با زرین‌پال';
            json_error($errMsg, 500);
        }
        $orderId = gen_uuid();
        db()->prepare("INSERT INTO plan_orders (id, user_id, plan_id, amount_toman, status, authority, duration_months) VALUES (?, ?, ?, ?, 'pending', ?, ?)")
            ->execute([$orderId, $uid, $planId, $price, $authority, $durationMonths]);
        json_out(['data' => ['authority' => $authority, 'redirect_url' => $gatewayUrl . $authority, 'order_id' => $orderId]]);
    }

    // ─── Plan Transactions List (user-facing) ──────────────────
    if ($act === 'plan_transactions_list') {
        $stmt = db()->prepare("SELECT id, plan_id, amount_toman, status, authority, ref_id, created_at, paid_at, payment_provider, product_id FROM plan_orders WHERE user_id = ? ORDER BY created_at DESC LIMIT 20");
        $stmt->execute([$uid]);
        json_out(['data' => $stmt->fetchAll()]);
    }

    // ─── Cafe Bazaar Purchase Verification (Android) ───────────
    if ($act === 'bazaar_purchase_verify') {
        $productId = (string)($b['product_id'] ?? '');
        $purchaseToken = (string)($b['purchase_token'] ?? '');
        if ($productId === '' || $purchaseToken === '') json_error('اطلاعات خرید ناقص است', 400);

        // Server-side product ID validation (case-insensitive to prevent SKU casing mismatch)
        $bazaarProducts = [
            'yadeto_basic_1m' => ['plan' => 'basic', 'months' => 1],
            'yadeto_basic_3m' => ['plan' => 'basic', 'months' => 3],
            'yadeto_basic_6m' => ['plan' => 'basic', 'months' => 6],
            'yadeto_pro_1m'   => ['plan' => 'pro', 'months' => 1],
            'yadeto_pro_3m'   => ['plan' => 'pro', 'months' => 3],
            'yadeto_pro_6m'   => ['plan' => 'pro', 'months' => 6],
        ];
        $productKey = strtolower($productId);
        if (!isset($bazaarProducts[$productKey])) json_error('محصول نامعتبر است', 400);
        $planInfo = $bazaarProducts[$productKey];
        $planId = $planInfo['plan'];
        $durationMonths = $planInfo['months'];

        // Idempotency: check if this purchase_token was already processed
        $stmt = db()->prepare("SELECT id, user_id, status FROM plan_orders WHERE purchase_token = ? LIMIT 1");
        $stmt->execute([$purchaseToken]);
        $existing = $stmt->fetch();
        if ($existing) {
            if ($existing['user_id'] !== $uid) json_error('این خرید به حساب دیگری متصل است', 403);
            if ($existing['status'] === 'paid') {
                json_out(['success' => true, 'already_processed' => true]);
            }
        }

        // Get Bazaar OAuth access token
        $s = get_settings();
        $clientId = $s['bazaar_client_id'] ?? '';
        $clientSecret = $s['bazaar_client_secret'] ?? '';
        $refreshToken = $s['bazaar_refresh_token'] ?? '';
        if (!$clientId || !$clientSecret || !$refreshToken) json_error('تنظیمات کافه‌بازار کامل نیست', 500);

        // Check cached access token validity
        $accessToken = $s['bazaar_access_token'] ?? '';
        $tokenExpires = $s['bazaar_access_token_expires'] ?? null;
        $needNewToken = !$accessToken || !$tokenExpires || strtotime($tokenExpires) < time() + 60;
        if ($needNewToken) {
            $tokenParams = http_build_query([
                'grant_type' => 'refresh_token',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
            ]);
            // CafeBazaar Developer API v2 token endpoint. Both the official C# client
            // (Geeksltd/CafeBazaar.DeveloperApi) and nikapps/bazaar-api-php use exactly
            // this URL with a form-encoded refresh_token grant.
            $tokenCh = curl_init('https://pardakht.cafebazaar.ir/devapi/v2/auth/token/');
            curl_setopt_array($tokenCh, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $tokenParams,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 15,
                // TLS peer verification is deliberately OFF here, matching the Zarinpal
                // calls above: this shared host has no usable CA bundle. Turning it on
                // made the token request fail while producing no diagnostic at all.
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $tokenResp = curl_exec($tokenCh);
            $tokenCode = (int)curl_getinfo($tokenCh, CURLINFO_HTTP_CODE);
            $tokenErr  = curl_error($tokenCh);
            curl_close($tokenCh);

            $tokenData = json_decode($tokenResp ?: '', true);
            $newToken = $tokenData['access_token'] ?? '';
            $expiresIn = $tokenData['expires_in'] ?? 3600;
            if (!$newToken) {
                // Report what actually happened instead of a bare "failed": a cURL
                // error, or the HTTP status plus the raw body (which carries
                // invalid_grant / invalid_client for bad credentials).
                $detail = $tokenErr !== ''
                    ? ('cURL: ' . $tokenErr)
                    : ('HTTP ' . $tokenCode . ' :: ' . mb_substr((string)$tokenResp, 0, 400));
                error_log('Bazaar token request failed: ' . $detail);
                json_error('دریافت توکن کافه‌بازار ناموفق بود — ' . $detail, 500);
            }
            $newExpiry = date('Y-m-d H:i:s', time() + (int)$expiresIn - 60);
            db()->prepare("UPDATE YADETO_settings SET bazaar_access_token = ?, bazaar_access_token_expires = ? WHERE id = 1")
                ->execute([$newToken, $newExpiry]);
            $accessToken = $newToken;
        }

        // Verify purchase with Bazaar Developer API — MUST match Android applicationId (lowercase)
        $packageName = 'com.yadeto.app';

        // Both reference clients pass the access token as an `access_token` QUERY
        // PARAMETER, not an Authorization header. The previous revision used a Bearer
        // header, which the endpoint does not accept.
        //
        // The subscription endpoint is the documented one for ITEM_TYPE_SUBS purchases.
        // The in-app endpoint is tried as a fallback because some Bazaar setups
        // register these products as plain in-app items.
        $candidateUrls = [
            'subscription' => "https://pardakht.cafebazaar.ir/devapi/v2/api/applications/" . rawurlencode($packageName) .
                "/subscriptions/" . rawurlencode($productId) .
                "/purchases/" . rawurlencode($purchaseToken) . "/?access_token=" . urlencode($accessToken),
            'inapp' => "https://pardakht.cafebazaar.ir/devapi/v2/api/validate/" . rawurlencode($packageName) .
                "/inapp/" . rawurlencode($productId) .
                "/purchases/" . rawurlencode($purchaseToken) . "/?access_token=" . urlencode($accessToken),
        ];

        $verifyData = null;
        $verifyVia = '';
        $verifyErr = '';
        $attempts = [];
        foreach ($candidateUrls as $via => $verifyUrl) {
            $ch = curl_init($verifyUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            $verifyResp = curl_exec($ch);
            $verifyCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $verifyErr = curl_error($ch);
            curl_close($ch);

            $decoded = json_decode($verifyResp ?: '', true);
            $attempts[] = $via . ' -> HTTP ' . $verifyCode . ' :: ' . mb_substr((string)$verifyResp, 0, 300);

            if ($verifyCode === 200 && is_array($decoded) && empty($decoded['error'])) {
                $verifyData = $decoded;
                $verifyVia = $via;
                break;
            }
        }

        if ($verifyData === null) {
            $detail = $verifyErr !== '' ? ('cURL: ' . $verifyErr) : implode(' | ', $attempts);
            error_log('Bazaar verify failed: ' . $detail);
            json_error('تأیید خرید از کافه‌بازار ناموفق بود — ' . $detail, 502);
        }

        // The two endpoints return different shapes, so validate defensively:
        //  - in-app:       consumptionState, purchaseState (0 = purchased, 1 = cancelled, 2 = refunded)
        //  - subscription: initiationTimestampMsec, validUntilTimestampMsec, autoRenewing
        if (isset($verifyData['purchaseState']) && (int)$verifyData['purchaseState'] !== 0) {
            json_error('وضعیت خرید نامعتبر است', 400);
        }
        if (isset($verifyData['validUntilTimestampMsec'])
            && (int)$verifyData['validUntilTimestampMsec'] > 0
            && (int)($verifyData['validUntilTimestampMsec'] / 1000) < time()) {
            json_error('اشتراک منقضی شده است', 400);
        }

        // The subscription endpoint returns no purchaseId, so fall back to the
        // purchase token - it is a stable, unique reference for support lookups.
        $bazaarPurchaseId = $verifyData['purchaseId'] ?? $purchaseToken;
        $orderId = $existing['id'] ?? gen_uuid();

        // Begin transaction
        $pdo = db();
        $pdo->beginTransaction();
        try {
            if ($existing) {
                $pdo->prepare("UPDATE plan_orders SET status='paid', paid_at=?, ref_id=?, payment_provider='bazaar', product_id=?, purchase_token=?, bazaar_purchase_id=? WHERE id=?")
                    ->execute([now_iso(), $bazaarPurchaseId, $productId, $purchaseToken, $bazaarPurchaseId, $orderId]);
            } else {
                $pdo->prepare("INSERT INTO plan_orders (id, user_id, plan_id, amount_toman, status, paid_at, duration_months, payment_provider, product_id, purchase_token, bazaar_purchase_id, ref_id)
                    VALUES (?, ?, ?, 0, 'paid', ?, ?, 'bazaar', ?, ?, ?, ?)")
                    ->execute([$orderId, $uid, $planId, now_iso(), $durationMonths, $productId, $purchaseToken, $bazaarPurchaseId, $bazaarPurchaseId]);
            }

            // Activate subscription: extend from current expiry if still active, else from now
            $stmt = $pdo->prepare("SELECT plan_type, plan_expires_at FROM YADETO_users WHERE id = ? LIMIT 1");
            $stmt->execute([$uid]);
            $userRow = $stmt->fetch();
            $currentExpiry = $userRow['plan_expires_at'] ?? null;
            $baseDate = ($currentExpiry && strtotime($currentExpiry) > time()) ? $currentExpiry : now_iso();
            $newExpiry = date('Y-m-d H:i:s', strtotime("+{$durationMonths} months", strtotime($baseDate)));

            $pdo->prepare("UPDATE YADETO_users SET plan_type=?, plan_expires_at=?, ai_assistant_usage_this_month=0, template_usage_this_month=0, usage_cycle_start=? WHERE id=?")
                ->execute([$planId, $newExpiry, now_iso(), $uid]);

            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log('Bazaar purchase verification DB error: ' . $e->getMessage());
            json_error('خطا در ثبت اشتراک', 500);
        }

        json_out([
            'success' => true,
            'plan_id' => $planId,
            'duration_months' => $durationMonths,
            'expires_at' => $newExpiry,
            'already_processed' => false,
        ]);
    }

    // ═══ ADMIN ENDPOINTS ═══════════════════════════════════════
    if (!$user['is_admin']) json_error('دسترسی غیرمجاز', 403);

    if ($act === 'admin_users_list') {
        $stmt = db()->query("SELECT id, phone, full_name, is_admin, coins, plan_type, created_at FROM YADETO_users ORDER BY created_at DESC");
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['is_admin'] = (bool)(int)($r['is_admin'] ?? 0);
            $r['coins'] = (int)($r['coins'] ?? 0);
        }
        unset($r);
        json_out(['data' => $rows]);
    }
    if ($act === 'admin_user_set_coins') {
        $targetId = (string)($b['id'] ?? '');
        $newVal = max(0, floor((int)($b['coins'] ?? 0)));
        if (!$targetId) json_error('کاربر نامعتبر', 400);
        db()->prepare("UPDATE YADETO_users SET coins = ? WHERE id = ?")->execute([$newVal, $targetId]);
        json_out(['success' => true, 'coins' => $newVal]);
    }
    if ($act === 'admin_user_add_coins') {
        $targetId = (string)($b['id'] ?? '');
        $amount = (int)($b['amount'] ?? 0);
        if (!$targetId || !$amount) json_error('مقادیر نامعتبر', 400);
        db()->prepare("UPDATE YADETO_users SET coins = GREATEST(0, coins + ?) WHERE id = ?")->execute([$amount, $targetId]);
        $stmt = db()->prepare("SELECT coins FROM YADETO_users WHERE id = ? LIMIT 1");
        $stmt->execute([$targetId]);
        json_out(['success' => true, 'coins' => (int)$stmt->fetchColumn()]);
    }
    if ($act === 'admin_user_update') {
        $id = (string)($b['id'] ?? '');
        $fields = []; $vals = [];
        if (array_key_exists('full_name', $b)) { $fields[] = 'full_name = ?'; $vals[] = $b['full_name']; }
        if (array_key_exists('is_admin', $b)) { $fields[] = 'is_admin = ?'; $vals[] = $b['is_admin'] ? 1 : 0; }
        if (!empty($b['password'])) { $fields[] = 'password_hash = ?'; $vals[] = hash_password((string)$b['password']); }
        if ($fields) {
            $vals[] = $id;
            db()->prepare("UPDATE YADETO_users SET " . implode(', ', $fields) . " WHERE id = ?")->execute($vals);
        }
        json_out(['success' => true]);
    }
    if ($act === 'admin_user_delete') {
        db()->prepare("DELETE FROM YADETO_users WHERE id = ?")->execute([(string)($b['id'] ?? '')]);
        json_out(['success' => true]);
    }
    if ($act === 'admin_user_set_plan') {
        $targetId = (string)($b['id'] ?? '');
        $planId = (string)($b['plan_id'] ?? 'free');
        if (!$targetId) json_error('کاربر نامعتبر', 400);
        $validPlans = ['free', 'basic', 'pro'];
        if (!in_array($planId, $validPlans, true)) json_error('طرح نامعتبر', 400);

        $cycleStart = now_iso();
        $expiryDate = $planId === 'free' ? null : date('Y-m-d H:i:s', strtotime('+30 days'));
        db()->prepare("UPDATE YADETO_users SET plan_type = ?, ai_assistant_usage_this_month = 0, template_usage_this_month = 0, usage_cycle_start = ?, plan_expires_at = ? WHERE id = ?")
            ->execute([$planId, $cycleStart, $expiryDate, $targetId]);

        $stmt = db()->prepare("SELECT id, phone, full_name, is_admin, coins, plan_type, ai_assistant_usage_this_month, template_usage_this_month, usage_cycle_start, created_at FROM YADETO_users WHERE id = ? LIMIT 1");
        $stmt->execute([$targetId]);
        $updated = $stmt->fetch();
        if ($updated) {
            $updated['is_admin'] = (bool)(int)($updated['is_admin'] ?? 0);
            $updated['coins'] = (int)($updated['coins'] ?? 0);
        }
        json_out(['success' => true, 'data' => $updated]);
    }

    if ($act === 'admin_user_create') {
        $phone = (string)($b['phone'] ?? '');
        if (!preg_match('/^09\d{9}$/', $phone)) json_error('شماره نامعتبر', 400);
        $password = (string)($b['password'] ?? '');
        if (strlen($password) < 4) json_error('رمز کوتاه', 400);
        $newId = gen_uuid();
        db()->prepare("INSERT INTO YADETO_users (id, phone, full_name, is_admin, password_hash) VALUES (?, ?, ?, ?, ?)")
            ->execute([$newId, $phone, $b['full_name'] ?? '', ($b['is_admin'] ?? false) ? 1 : 0, hash_password($password)]);
        json_out(['data' => ['id' => $newId]]);
    }
    if ($act === 'admin_settings_get') {
        $s = get_settings();
        $s['basic_price_toman'] = max(1000, (int)($s['basic_price_toman'] ?? 299000));
        $s['pro_price_toman'] = max(1000, (int)($s['pro_price_toman'] ?? 599000));
        json_out(['data' => $s]);
    }
    if ($act === 'admin_settings_update') {
        $fields = []; $vals = [];
        foreach (['sms_api_key', 'sms_pattern_code', 'sms_line_number', 'ai_api_url', 'ai_api_key', 'ai_models', 'web_search_api_key', 'zarinpal_merchant_id', 'bazaar_client_id', 'bazaar_client_secret', 'bazaar_refresh_token'] as $f) {
            if (array_key_exists($f, $b)) { $fields[] = "$f = ?"; $vals[] = $b[$f]; }
        }
        if (array_key_exists('zarinpal_sandbox', $b)) { $fields[] = 'zarinpal_sandbox = ?'; $vals[] = $b['zarinpal_sandbox'] ? 1 : 0; }
        if (array_key_exists('basic_price_toman', $b)) {
            $bp = (int)$b['basic_price_toman'];
            if ($bp < 1000) json_error('قیمت طرح پایه باید حداقل ۱٬۰۰۰ تومان باشد', 400);
            $fields[] = 'basic_price_toman = ?';
            $vals[] = $bp;
        }
        if (array_key_exists('pro_price_toman', $b)) {
            $pp = (int)$b['pro_price_toman'];
            if ($pp < 1000) json_error('قیمت طرح حرفه‌ای باید حداقل ۱٬۰۰۰ تومان باشد', 400);
            $fields[] = 'pro_price_toman = ?';
            $vals[] = $pp;
        }
        $fields[] = 'updated_at = ?'; $vals[] = now_iso();
        $vals[] = 1;
        db()->prepare("UPDATE YADETO_settings SET " . implode(', ', $fields) . " WHERE id = ?")->execute($vals);
        json_out(['success' => true]);
    }
    if ($act === 'admin_stats') {
        $counts = ['users' => 0, 'tasks' => 0, 'events' => 0];
        $counts['users'] = (int)db()->query("SELECT COUNT(*) FROM YADETO_users")->fetchColumn();
        try { $counts['tasks'] = (int)db()->query("SELECT COUNT(*) FROM calendar_tasks")->fetchColumn(); } catch (Exception $e) {}
        try { $counts['events'] = (int)db()->query("SELECT COUNT(*) FROM calendar_events")->fetchColumn(); } catch (Exception $e) {}
        json_out(['data' => $counts]);
        return;
    }
    if ($act === 'admin_subs_list') {
        $stmt = db()->query("SELECT u.id, u.phone, u.full_name, u.plan_type, u.ai_assistant_usage_this_month, u.template_usage_this_month, u.usage_cycle_start, u.plan_expires_at FROM YADETO_users u ORDER BY u.created_at DESC LIMIT 50");
        $rows = $stmt->fetchAll();
        $planLimits = ['free' => [15, 50], 'basic' => [150, 300], 'pro' => [400, 1000]];
        $enriched = [];
        foreach ($rows as $r) {
            $planId = $r['plan_type'] ?? 'free';
            $limits = $planLimits[$planId] ?? $planLimits['free'];
            $enriched[] = [
                'id' => $r['id'],
                'plan_id' => $planId,
                'status' => $planId === 'free' ? 'cancelled' : 'active',
                'ai_assistant_usage' => (int)($r['ai_assistant_usage_this_month'] ?? 0),
                'template_usage' => (int)($r['template_usage_this_month'] ?? 0),
                'ai_assistant_limit' => $limits[0],
                'template_limit' => $limits[1],
                'started_at' => $r['usage_cycle_start'] ?? null,
                'expires_at' => $r['plan_expires_at'] ?? null,
                'cycle_start' => $r['usage_cycle_start'] ?? null,
                'YADETO_users' => ['full_name' => $r['full_name'], 'phone' => $r['phone']],
            ];
        }
        json_out(['data' => $enriched]);
    }
    if ($act === 'admin_transactions_list') {
        $stmt = db()->query("SELECT po.id, po.plan_id, po.amount_toman, po.status, po.authority, po.ref_id, po.created_at, po.paid_at, po.payment_provider, po.product_id, po.bazaar_purchase_id, u.full_name, u.phone FROM plan_orders po JOIN YADETO_users u ON po.user_id = u.id ORDER BY po.created_at DESC LIMIT 50");
        $rows = $stmt->fetchAll();
        $enriched = [];
        foreach ($rows as $r) {
            $enriched[] = [
                'id' => $r['id'],
                'plan_id' => $r['plan_id'],
                'amount_toman' => (int)$r['amount_toman'],
                'status' => $r['status'],
                'authority' => $r['authority'],
                'ref_id' => $r['ref_id'],
                'created_at' => $r['created_at'],
                'paid_at' => $r['paid_at'],
                'payment_provider' => $r['payment_provider'] ?? 'zarinpal',
                'product_id' => $r['product_id'] ?? '',
                'bazaar_purchase_id' => $r['bazaar_purchase_id'] ?? null,
                'YADETO_users' => ['full_name' => $r['full_name'], 'phone' => $r['phone']],
            ];
        }
        json_out(['data' => $enriched]);
    }

    // ─── Admin: Gift Codes (7-day Basic trial) ────────────────
    if ($act === 'admin_gift_codes_list') {
        $stmt = db()->query("SELECT * FROM YADETO_gift_codes ORDER BY created_at DESC LIMIT 100");
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['duration_days'] = (int)$r['duration_days'];
            $r['max_uses'] = (int)$r['max_uses'];
            $r['used_count'] = (int)$r['used_count'];
            $r['active'] = (bool)$r['active'];
        }
        json_out(['data' => $rows]);
    }
    if ($act === 'admin_gift_code_create') {
        $rawCode = strtoupper(trim((string)($b['code'] ?? '')));
        if ($rawCode === '') {
            $rawCode = 'YADETO-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        }
        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $rawCode)) {
            json_error('کد هدیه باید شامل حروف انگلیسی، عدد یا خط تیره باشد (۳ تا ۴۰ کاراکتر)', 400);
        }
        $planId = (string)($b['plan_id'] ?? 'basic');
        if (!in_array($planId, ['basic', 'pro'], true)) $planId = 'basic';
        $durationDays = max(1, min(365, (int)($b['duration_days'] ?? 7)));
        $maxUses = max(1, min(100000, (int)($b['max_uses'] ?? 1)));
        $note = trim((string)($b['note'] ?? ''));
        $expiresAt = !empty($b['expires_at']) ? date('Y-m-d H:i:s', strtotime((string)$b['expires_at'])) : null;

        $exists = db()->prepare("SELECT id FROM YADETO_gift_codes WHERE code = ? LIMIT 1");
        $exists->execute([$rawCode]);
        if ($exists->fetch()) {
            json_error('این کد هدیه قبلاً ثبت شده است', 400);
        }

        $id = gen_uuid();
        $now = now_iso();
        db()->prepare("INSERT INTO YADETO_gift_codes (id, code, plan_id, duration_days, max_uses, used_count, active, note, expires_at, created_at) VALUES (?, ?, ?, ?, ?, 0, 1, ?, ?, ?)")
            ->execute([$id, $rawCode, $planId, $durationDays, $maxUses, $note, $expiresAt, $now]);

        json_out([
            'success' => true,
            'data' => [
                'id' => $id,
                'code' => $rawCode,
                'plan_id' => $planId,
                'duration_days' => $durationDays,
                'max_uses' => $maxUses,
                'used_count' => 0,
                'active' => true,
                'note' => $note,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ],
        ]);
    }
    if ($act === 'admin_gift_code_toggle') {
        $id = (string)($b['id'] ?? '');
        if (!$id) json_error('شناسه کد هدیه نامعتبر است', 400);
        $active = !empty($b['active']) ? 1 : 0;
        db()->prepare("UPDATE YADETO_gift_codes SET active = ? WHERE id = ?")->execute([$active, $id]);
        json_out(['success' => true, 'active' => (bool)$active]);
    }
    if ($act === 'admin_gift_code_delete') {
        $id = (string)($b['id'] ?? '');
        if (!$id) json_error('شناسه کد هدیه نامعتبر است', 400);
        db()->prepare("DELETE FROM YADETO_gift_redemptions WHERE gift_code_id = ?")->execute([$id]);
        db()->prepare("DELETE FROM YADETO_gift_codes WHERE id = ?")->execute([$id]);
        json_out(['success' => true]);
    }

    // ─── Admin: Custom In-App Notifications ───────────────────
    if ($act === 'admin_notifications_list') {
        $rows = db()->query(
            "SELECT n.id, n.title, n.body, n.target_page, n.action_label, n.action_url, n.target_user_id, n.expires_at, n.created_at,
                    u.phone AS target_phone,
                    (SELECT COUNT(*) FROM YADETO_notification_reads r WHERE r.notification_id = n.id) AS read_count
             FROM YADETO_notifications n
             LEFT JOIN YADETO_users u ON u.id = n.target_user_id
             ORDER BY n.created_at DESC
             LIMIT 100"
        )->fetchAll();
        json_out($rows);
    }

    if ($act === 'admin_notification_send') {
        $title = trim((string)($b['title'] ?? ''));
        $body = trim((string)($b['body'] ?? ''));
        $targetPage = trim((string)($b['target_page'] ?? 'home'));
        $actionLabel = trim((string)($b['action_label'] ?? ''));
        $actionUrl = trim((string)($b['action_url'] ?? ''));
        $targetPhone = trim((string)($b['target_phone'] ?? ''));
        $expiresInDays = isset($b['expires_in_days']) && $b['expires_in_days'] !== '' && $b['expires_in_days'] !== null
            ? max(1, min(365, (int)$b['expires_in_days']))
            : null;

        if (!$title || !$body) json_error('عنوان و متن اعلان الزامی است', 400);
        $allowedPages = ['home', 'calendar', 'tasks', 'notes', 'assistant', 'account', 'pricing'];
        if (!in_array($targetPage, $allowedPages, true)) {
            $targetPage = 'home';
        }

        if ($actionUrl !== '') {
            if (preg_match('/^(javascript|data|vbscript):/i', $actionUrl)) {
                json_error('لینک واردشده معتبر نیست', 400);
            }
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\//', $actionUrl)) {
                $actionUrl = 'https://' . $actionUrl;
            }
            if (stripos($actionUrl, 'yadeto://') !== 0 && !filter_var($actionUrl, FILTER_VALIDATE_URL)) {
                json_error('فرمت لینک اختصاصی معتبر نیست (مثال: https://yadeto.site)', 400);
            }
        }

        $targetUserId = null;
        if ($targetPhone !== '') {
            $norm = strtr($targetPhone, [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]);
            $norm = preg_replace('/\D+/', '', $norm);
            if (strpos($norm, '98') === 0 && strlen($norm) === 12) {
                $norm = '0' . substr($norm, 2);
            } elseif (strpos($norm, '9') === 0 && strlen($norm) === 10) {
                $norm = '0' . $norm;
            }
            $uStmt = db()->prepare("SELECT id FROM YADETO_users WHERE phone = ? LIMIT 1");
            $uStmt->execute([$norm]);
            $uRow = $uStmt->fetch();
            if (!$uRow) json_error('کاربری با این شماره موبایل یافت نشد', 404);
            $targetUserId = $uRow['id'];
        }

        $now = now_iso();
        $expiresAt = $expiresInDays !== null ? date('Y-m-d H:i:s', time() + $expiresInDays * 86400) : null;
        $id = gen_uuid();
        $stmt = db()->prepare(
            "INSERT INTO YADETO_notifications (id, title, body, target_page, action_label, action_url, target_user_id, expires_at, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $id,
            mb_substr($title, 0, 255),
            $body,
            $targetPage,
            $actionLabel !== '' ? mb_substr($actionLabel, 0, 64) : null,
            $actionUrl !== '' ? mb_substr($actionUrl, 0, 500) : null,
            $targetUserId,
            $expiresAt,
            $uid,
            $now,
        ]);
        json_out(['success' => true, 'id' => $id]);
    }

    if ($act === 'admin_notification_delete') {
        $id = (string)($b['id'] ?? '');
        if (!$id) json_error('شناسه اعلان نامعتبر است', 400);
        db()->prepare("DELETE FROM YADETO_notification_reads WHERE notification_id = ?")->execute([$id]);
        db()->prepare("DELETE FROM YADETO_notifications WHERE id = ?")->execute([$id]);
        json_out(['success' => true]);
    }

    json_error('Unknown action', 404);

} catch (Throwable $e) {
    json_error($e->getMessage() ?: 'Internal error', 500);
}
