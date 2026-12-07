<?php
/**
 * auth.php - Autentikasi dan otorisasi
 * Menerapkan password hashing (PBKDF2 via password_hash PHP) dan token HMAC stateless
 * Port dari code.gs: buildPasswordFields_, hashPassword_, verifyPassword_, createToken_, verifyToken_
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

// -------------------------------------------------------------------
// Konfigurasi auth
// -------------------------------------------------------------------
define('AUTH_ITERATIONS_DEFAULT', 5000);
define('AUTH_MAX_ITERATIONS', 50000);
define('AUTH_MIN_ITERATIONS', 1000);
define('SESSION_HOURS', 12);

/**
 * Ambil AUTH_SECRET dari environment
 * Generate otomatis jika belum ada (simpan ke /etc/persawi/backend.env)
 */
function get_auth_secret(): string
{
    $secret = getenv('AUTH_SECRET');
    if ($secret) {
        return $secret;
    }
    // Fallback: generate random (warning: secret hilang setiap restart)
    return bin2hex(random_bytes(32)) . bin2hex(random_bytes(32));
}

/**
 * Ambil iterations dari config DB
 */
function get_auth_iterations(): int
{
    $config = get_app_config();
    $val = (int)($config['AUTH_ITERATIONS'] ?? AUTH_ITERATIONS_DEFAULT);
    if ($val < AUTH_MIN_ITERATIONS) return AUTH_ITERATIONS_DEFAULT;
    return min($val, AUTH_MAX_ITERATIONS);
}

/**
 * Build password hash fields (salt + hash + algo)
 * Return ['salt' => ..., 'hash' => ..., 'algo' => ...]
 */
function build_password_fields(string $password): array
{
    $iterations = get_auth_iterations();
    // Gunakan PHP password_hash dengan PASSWORD_ARGON2ID jika tersedia, else PASSWORD_BCRYPT
    // Untuk kompatibilitas dengan code.gs yang pakai PBKDF2 manual, kita gunakan
    // PBKDF2 via hash_pbkdf2 (PHP native) dengan salt random
    $salt = bin2hex(random_bytes(16)); // 32 char hex
    $hash = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
    $hashHex = bin2hex($hash); // 64 char hex
    return [
        'salt' => $salt,
        'hash' => $hashHex,
        'algo' => 'pbkdf2-sha256:' . $iterations,
    ];
}

/**
 * Verify password
 * Return true if match
 * Auto-hash legacy plaintext if password column not empty and hash column empty
 */
function verify_password(array $row, string $password): bool
{
    $hash = trim($row['password_hash'] ?? '');
    $salt = trim($row['password_salt'] ?? '');

    if ($hash !== '' && $salt !== '') {
        $algo = trim($row['password_algo'] ?? '');
        // Parse iterations dari algo "pbkdf2-sha256:5000"
        $iterations = AUTH_ITERATIONS_DEFAULT;
        if (preg_match('/:(\d+)$/', $algo, $m)) {
            $iterations = (int)$m[1];
        }
        $computed = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $computedHex = bin2hex($computed);
        return hash_equals(strtolower($hash), strtolower($computedHex));
    }

    // Legacy: plaintext comparison (column 'password')
    return ($row['password'] ?? '') === $password;
}

/**
 * Auto-hash legacy plaintext password jika login berhasil
 * Update row: kosongkan password, isi password_hash/salt/algo
 */
function upgrade_password_if_needed(array $row, string $password): void
{
    if (!empty($row['password_hash']) && !empty($row['password_salt'])) {
        return; // Sudah di-hash
    }
    $fields = build_password_fields($password);
    db_execute(
        "UPDATE users SET password='', password_salt=?, password_hash=?, password_algo=? WHERE id=?",
        [$fields['salt'], $fields['hash'], $fields['algo'], $row['id']]
    );
}

/**
 * Create token HMAC stateless
 * Format: body.signature (base64url encoded)
 * Payload: {u, r, un, n, tv, exp}
 */
function create_token(array $user, int $tokenVersion): string
{
    $payload = [
        'u'  => $user['username'] ?? '',
        'r'  => $user['role'] ?? 'media',
        'un' => $user['unit'] ?? '',
        'n'  => $user['nama'] ?? '',
        'tv' => $tokenVersion,
        'exp' => time() + (SESSION_HOURS * 3600),
    ];
    $body = base64url_encode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $secret = get_auth_secret();
    $signature = base64url_encode(hash_hmac('sha256', $body, $secret, true));
    return $body . '.' . $signature;
}

/**
 * Verify token HMAC stateless
 * Return decoded payload array if valid, null if invalid/expired
 * $roles: array of allowed roles, e.g. ['media', 'admin']
 */
function verify_token(string $token, array $roles = []): ?array
{
    if ($token === '') {
        return null;
    }
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }

    $body = $parts[0];
    $signature = $parts[1];

    // Verify HMAC
    $secret = get_auth_secret();
    $expected = base64url_encode(hash_hmac('sha256', $body, $secret, true));
    if (!hash_equals($expected, $signature)) {
        return null;
    }

    // Decode payload
    $payload = json_decode(base64url_decode($body), true);
    if (!is_array($payload)) {
        return null;
    }

    // Check expiry
    if (empty($payload['exp']) || (int)$payload['exp'] < time()) {
        return null;
    }

    // Check role
    if (!empty($roles) && !in_array($payload['r'] ?? '', $roles, true)) {
        return null;
    }

    // Check user still exists and active
    $user = db_query_one(
        "SELECT username, role, unit, nama, is_active, token_version FROM users WHERE username = ? LIMIT 1",
        [$payload['u'] ?? '']
    );
    if (!$user) {
        return null;
    }

    if ((int)$user['is_active'] !== 1) {
        return null;
    }

    // Check token_version
    if (isset($payload['tv']) && (int)$payload['tv'] !== (int)$user['token_version']) {
        return null;
    }

    return $payload;
}

/**
 * Base64 URL-safe encode
 */
function base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Base64 URL-safe decode
 */
function base64url_decode(string $data): string
{
    $remainder = strlen($data) % 4;
    if ($remainder) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode(strtr($data, '-_', '+/'));
}

// -------------------------------------------------------------------
// Helper: load user by username (case-insensitive)
// -------------------------------------------------------------------
function find_user_by_username(string $username): ?array
{
    return db_query_one(
        "SELECT id, username, password, role, unit, nama, telepon, email,
                is_active, password_salt, password_hash, password_algo,
                must_change_password, failed_attempts, locked_until,
                last_login_at, token_version, created_at
         FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1",
        [$username]
    );
}

// -------------------------------------------------------------------
// Helper: get app config (cached 5 min)
// -------------------------------------------------------------------
function get_app_config(): array
{
    static $configCache = null;
    static $configTime = 0;

    if ($configCache !== null && (time() - $configTime) < 300) {
        return $configCache;
    }

    $rows = db_query("SELECT config_key, config_value FROM config");
    $config = [];
    foreach ($rows as $row) {
        $key = trim($row['config_key'] ?? '');
        if ($key !== '') {
            $config[$key] = trim($row['config_value'] ?? '');
        }
    }
    $configCache = $config;
    $configTime = time();
    return $config;
}

// -------------------------------------------------------------------
// Helper: log audit
// -------------------------------------------------------------------
function log_audit(string $action, string $entityType, string $entityId, string $detail, string $actor = '', string $role = ''): void
{
    try {
        db_execute(
            "INSERT INTO audit_log (timestamp, actor, role, action, entity_type, entity_id, detail)
             VALUES (NOW(), ?, ?, ?, ?, ?, ?)",
            [$actor, $role, $action, $entityType, $entityId, substr($detail, 0, 500)]
        );
    } catch (Throwable $e) {
        error_log("Audit log failed: " . $e->getMessage());
    }
}
// -------------------------------------------------------------------
// handle_get_config - Ambil konfigurasi dari DB
// -------------------------------------------------------------------
function handle_get_config(): array
{
    $config = get_app_config();
    // Ensure defaults
    $defaults = [
        'EVENT_NAME' => 'PERSAWI 2026',
        'EVENT_SUBTITLE' => 'Perkemahan Santri Wahdah Islamiyah',
        'EVENT_SLOGAN' => 'Tunas Muda Berjiwa Rabbani Menuju Luwu Timur Juara',
        'SEKOLAH' => 'SDIT Insan Rabbani Malili',
        'MAX_FILE_MB' => '25',
        'MAX_R2_MB' => '2048',
        'FORCE_R2_ALL' => 'true',
    ];
    foreach ($defaults as $key => $val) {
        if (!isset($config[$key]) || $config[$key] === '') {
            $config[$key] = $val;
        }
    }
    return ['status' => 'success', 'config' => $config];
}
