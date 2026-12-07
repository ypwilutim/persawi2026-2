<?php
/**
 * handlers/users.php - Handler untuk operasi user (login, register, CRUD)
 * Port dari code.gs: handleLogin, handleRegisterMedia, handleGetUsers, handleAddUser,
 * handleUpdateUser, handleResetUserPassword, handleSetUserActive, handleChangePassword
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// Helper: normalize phone number
// -------------------------------------------------------------------
function normalize_phone(string $value): string
{
    $phone = preg_replace('/[^0-9+]/', '', $value);
    if (preg_match('/^\+?62/', $phone)) {
        return '+' . ltrim($phone, '+');
    }
    if (preg_match('/^0/', $phone)) {
        return '+62' . substr($phone, 1);
    }
    return '';
}

// -------------------------------------------------------------------
// handleLogin
// Param: username, password
// -------------------------------------------------------------------
function handle_login(array $data): array
{
    $username = trim($data['username'] ?? '');
    $password = $data['password'] ?? '';

    if ($username === '' || $password === '') {
        return ['status' => 'error', 'message' => 'Username dan password wajib diisi.'];
    }

    $user = find_user_by_username($username);

    if (!$user) {
        return ['status' => 'error', 'message' => 'Username atau Password salah!'];
    }

    // Check if active
    if ((int)$user['is_active'] !== 1) {
        return ['status' => 'error', 'message' => 'Akun dinonaktifkan. Hubungi admin.'];
    }

    // Check lockout
    $config = get_app_config();
    $maxAttempts = (int)($config['AUTH_MAX_ATTEMPTS'] ?? 5) ?: 5;
    $lockMinutes = (int)($config['AUTH_LOCK_MINUTES'] ?? 15) ?: 15;

    if ($user['locked_until']) {
        $lockedUntil = strtotime($user['locked_until']);
        if ($lockedUntil > time()) {
            $minsLeft = max(1, ceil(($lockedUntil - time()) / 60));
            return ['status' => 'error', 'message' => 'Akun terkunci. Coba lagi dalam ' . $minsLeft . ' menit.'];
        }
        // Lock expired, reset
        db_execute("UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?", [$user['id']]);
    }

    // Verify password
    $passwordOk = verify_password($user, $password);

    if (!$passwordOk) {
        $newAttempts = (int)$user['failed_attempts'] + 1;
        if ($newAttempts >= $maxAttempts) {
            $lockedUntil = date('Y-m-d H:i:s', time() + $lockMinutes * 60);
            db_execute("UPDATE users SET failed_attempts = 0, locked_until = ? WHERE id = ?", [$lockedUntil, $user['id']]);
            log_audit('loginFailed', 'user', $user['username'], 'terkunci ' . $lockMinutes . ' menit', $user['username'], 'media');
            return ['status' => 'error', 'message' => 'Terlalu banyak percobaan. Akun terkunci ' . $lockMinutes . ' menit.'];
        }
        db_execute("UPDATE users SET failed_attempts = ? WHERE id = ?", [$newAttempts, $user['id']]);
        log_audit('loginFailed', 'user', $user['username'], 'percobaan ' . $newAttempts . '/' . $maxAttempts, $user['username'], 'media');
        return ['status' => 'error', 'message' => 'Username atau Password salah!'];
    }

    // Upgrade password if legacy plaintext
    upgrade_password_if_needed($user, $password);

    // Reset failed attempts + lockout
    db_execute("UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?", [$user['id']]);

    $token = create_token($user, (int)$user['token_version']);

    log_audit('login', 'user', $user['username'], 'login berhasil', $user['username'], $user['role']);

    return [
        'status'  => 'success',
        'token'   => $token,
        'user'    => [
            'username'            => $user['username'],
            'role'                => $user['role'],
            'unit'                => $user['unit'],
            'nama'                => $user['nama'],
            'must_change_password' => (int)$user['must_change_password'] === 1,
        ],
    ];
}

// -------------------------------------------------------------------
// handleRegisterMedia - Registrasi akun media baru
// Param: nama, unit, telepon, email
// -------------------------------------------------------------------
function handle_register_media(array $data): array
{
    $nama = trim($data['nama'] ?? '');
    $unit = trim($data['unit'] ?? '');
    $telepon = trim($data['telepon'] ?? '');
    $email = trim($data['email'] ?? '');

    if ($nama === '' || $unit === '' || $telepon === '') {
        return ['status' => 'error', 'message' => 'Nama, asal sekolah, dan nomor telepon wajib diisi.'];
    }

    $normalizedPhone = normalize_phone($telepon);
    if (!preg_match('/^\+628\d{7,12}$/', $normalizedPhone)) {
        return ['status' => 'error', 'message' => 'Nomor telepon tidak valid. Gunakan nomor Indonesia, contoh 081234567890.'];
    }

    // Check unit already registered
    $existingUnit = db_query_one("SELECT unit FROM users WHERE role = 'media' AND LOWER(unit) = LOWER(?) LIMIT 1", [$unit]);
    if ($existingUnit) {
        return ['status' => 'error', 'message' => 'Unit ' . $existingUnit['unit'] . ' sudah terdaftar. Silakan login atau hubungi admin.'];
    }

    // Check phone already registered
    $existingPhone = db_query_one(
        "SELECT telepon FROM users WHERE telepon = ? OR (telepon != '' AND telepon = ?) LIMIT 1",
        [$normalizedPhone, $normalizedPhone]
    );
    if ($existingPhone && $existingPhone['telepon'] !== '') {
        return ['status' => 'error', 'message' => 'Nomor ' . $existingPhone['telepon'] . ' sudah terdaftar.'];
    }

    // Generate username
    $config = get_app_config();
    $userId = (int)($config['USER_COUNTER'] ?? 0) + 1;
    $username = generate_registration_username($nama, $userId);

    // Check username taken
    while (db_query_one("SELECT 1 FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1", [$username])) {
        $userId++;
        $username = generate_registration_username($nama, $userId);
    }

    // Update user counter
    db_execute("UPDATE config SET config_value = ? WHERE config_key = 'USER_COUNTER'", [(string)$userId]);

    $password = 'persawi2026';
    $fields = build_password_fields($password);

    db_insert(
        "INSERT INTO users (username, password, role, unit, nama, telepon, email,
                            is_active, password_salt, password_hash, password_algo,
                            must_change_password, failed_attempts, token_version, created_at)
         VALUES (?, '', 'media', ?, ?, ?, ?, 1, ?, ?, ?, 1, 0, 0, NOW())",
        [$username, $unit, $nama, $normalizedPhone, $email, $fields['salt'], $fields['hash'], $fields['algo']]
    );

    log_audit('registerMedia', 'user', $username, $unit . ' / ' . $nama, '', '');

    return [
        'status'  => 'success',
        'message' => 'Pendaftaran berhasil',
        'user'    => [
            'username' => $username,
            'password' => $password,
            'unit'     => $unit,
            'nama'     => $nama,
            'telepon'  => $normalizedPhone,
            'email'    => $email,
        ],
    ];
}

// -------------------------------------------------------------------
// handleGetUsers - Ambil daftar semua user (admin only)
// -------------------------------------------------------------------
function handle_get_users(array $data): array
{
    $users = db_query("SELECT username, role, unit, nama, telepon, email, is_active, last_login_at FROM users ORDER BY created_at ASC");
    $out = [];
    foreach ($users as $u) {
        $out[] = [
            'username'     => $u['username'],
            'role'         => $u['role'],
            'unit'         => $u['unit'],
            'nama'         => $u['nama'],
            'telepon'      => $u['telepon'],
            'email'        => $u['email'],
            'is_active'    => (int)$u['is_active'] === 1,
            'last_login_at' => $u['last_login_at'] ?? '',
        ];
    }
    return ['status' => 'success', 'users' => $out];
}

// -------------------------------------------------------------------
// handleAddUser - Tambah user baru (admin only)
// Param: username, password, role, unit, nama, telepon, email
// -------------------------------------------------------------------
function handle_add_user(array $data): array
{
    $role = in_array($data['role'] ?? '', ['admin', 'media', 'pendamping', 'juri'], true) ? $data['role'] : 'media';
    $nama = trim($data['nama'] ?? '');
    $telepon = trim($data['telepon'] ?? '');
    $email = trim($data['email'] ?? '');
    $unit = trim($data['unit'] ?? '');

    if ($nama === '') {
        return ['status' => 'error', 'message' => 'Nama wajib diisi.'];
    }

    // Auto-generate username if not provided
    $username = trim($data['username'] ?? '');
    if ($username === '') {
        $config = get_app_config();
        $counter = (int)($config['USER_COUNTER'] ?? 0) + 1;
        $firstName = trim(explode(' ', $nama)[0] ?? 'USER');
        $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $firstName));
        $slug = substr($slug, 0, 20) ?: 'USER';
        $username = $slug . '_' . $counter;

        while (db_query_one("SELECT 1 FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1", [$username])) {
            $counter++;
            $username = $slug . '_' . $counter;
        }

        // Update counter
        db_execute(
            "INSERT INTO config (config_key, config_value) VALUES ('USER_COUNTER', ?)
             ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)",
            [(string)$counter]
        );
    } else {
        // Check username unique
        if (db_query_one("SELECT 1 FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1", [$username])) {
            return ['status' => 'error', 'message' => 'Username sudah digunakan.'];
        }
    }

    // Auto-generate password if not provided
    $password = $data['password'] ?? '';
    if ($password === '') {
        $password = 'persawi' . mt_rand(1000, 9999);
    }

    // Default unit for admin
    if ($unit === '' && $role === 'admin') {
        $unit = 'Koordinator YPWI';
    }

    // Pendamping & juri need unit
    if (in_array($role, ['pendamping', 'media'], true) && $unit === '') {
        return ['status' => 'error', 'message' => 'Unit / Sekolah wajib diisi.'];
    }

    $fields = build_password_fields($password);

    $mustChange = in_array($role, ['admin', 'juri'], true) ? 1 : 0;

    db_begin();
    try {
        db_insert(
            "INSERT INTO users (username, password, role, unit, nama, telepon, email,
                                is_active, password_salt, password_hash, password_algo,
                                must_change_password, failed_attempts, token_version, created_at)
             VALUES (?, '', ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, 0, 0, NOW())",
            [$username, $role, $unit, $nama, $telepon, $email, $fields['salt'], $fields['hash'], $fields['algo'], $mustChange]
        );
        $userId = (int)db_last_insert_id();

        // For juri: assign competitions
        if ($role === 'juri') {
            $competitionIds = $data['competition_ids'] ?? [];
            if (!is_array($competitionIds)) {
                $competitionIds = array_filter(array_map('trim', explode(',', (string)$competitionIds)));
            }
            foreach ($competitionIds as $cid) {
                $cid = trim($cid);
                if ($cid !== '') {
                    db_execute(
                        "INSERT IGNORE INTO juri_assignments (juri_id, competition_id) VALUES (?, ?)",
                        [$userId, $cid]
                    );
                }
            }
        }

        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Gagal membuat akun: ' . $e->getMessage()];
    }

    log_audit('addUser', 'user', $username, $unit . ' / ' . $nama . ' (' . $role . ')', $data['_auth']['u'] ?? 'admin', $data['_auth']['r'] ?? 'admin');

    return [
        'status'   => 'success',
        'message'  => 'Akun berhasil ditambahkan.',
        'username' => $username,
        'password' => $password,
    ];
}

// -------------------------------------------------------------------
// handleUpdateUser - Update user (admin only)
// Param: username, role, unit, nama, telepon, email, is_active
// -------------------------------------------------------------------
function handle_update_user(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $username = trim($data['username'] ?? '');

    if ($username === '') {
        return ['status' => 'error', 'message' => 'Username wajib diisi.'];
    }

    $user = find_user_by_username($username);
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $role = in_array($data['role'] ?? '', ['admin', 'media', 'pendamping', 'juri'], true) ? $data['role'] : 'media';
    $unit = trim($data['unit'] ?? $user['unit']);
    $nama = trim($data['nama'] ?? $user['nama']);
    $telepon = trim($data['telepon'] ?? $user['telepon']);
    $email = trim($data['email'] ?? $user['email']);
    $active = isset($data['is_active']) ? (bool)$data['is_active'] : ((int)$user['is_active'] === 1);

    if ($unit === '' || $nama === '') {
        return ['status' => 'error', 'message' => 'Unit dan nama wajib diisi.'];
    }

    // Tidak bisa menonaktifkan diri sendiri
    if (($auth['u'] ?? '') === $username && !$active) {
        return ['status' => 'error', 'message' => 'Tidak dapat menonaktifkan akun sendiri.'];
    }

    db_execute(
        "UPDATE users SET role=?, unit=?, nama=?, telepon=?, email=?, is_active=? WHERE id=?",
        [$role, $unit, $nama, $telepon, $email, $active ? 1 : 0, $user['id']]
    );

    log_audit('updateUser', 'user', $username, $unit . ' / ' . $nama, $auth['u'] ?? 'admin', $auth['r'] ?? 'admin');

    return ['status' => 'success', 'message' => 'Akun diperbarui.'];
}

// -------------------------------------------------------------------
// handleResetUserPassword - Reset password user (admin only)
// Param: username
// -------------------------------------------------------------------
function handle_reset_user_password(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $username = trim($data['username'] ?? '');

    if ($username === '') {
        return ['status' => 'error', 'message' => 'Username wajib diisi.'];
    }

    $user = find_user_by_username($username);
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $tempPassword = 'persawi' . mt_rand(1000, 9999);
    $fields = build_password_fields($tempPassword);

    db_execute(
        "UPDATE users SET password='', password_salt=?, password_hash=?, password_algo=?, must_change_password=1, token_version=token_version+1 WHERE id=?",
        [$fields['salt'], $fields['hash'], $fields['algo'], $user['id']]
    );

    log_audit('resetUserPassword', 'user', $username, 'password sementara diterbitkan', $auth['u'] ?? 'admin', $auth['r'] ?? 'admin');

    return [
        'status'   => 'success',
        'message'  => 'Password sementara berhasil dibuat.',
        'password' => $tempPassword,
    ];
}

// -------------------------------------------------------------------
// handleSetUserActive - Aktifkan/nonaktifkan user (admin only)
// Param: username, active
// -------------------------------------------------------------------
function handle_set_user_active(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $username = trim($data['username'] ?? '');
    $active = (bool)($data['active'] ?? false);

    if ($username === '') {
        return ['status' => 'error', 'message' => 'Username wajib diisi.'];
    }

    $user = find_user_by_username($username);
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    if (($auth['u'] ?? '') === $username && !$active) {
        return ['status' => 'error', 'message' => 'Tidak dapat menonaktifkan akun sendiri.'];
    }

    db_execute("UPDATE users SET is_active=? WHERE id=?", [$active ? 1 : 0, $user['id']]);

    log_audit('setUserActive', 'user', $username, $active ? 'aktif' : 'nonaktif', $auth['u'] ?? 'admin', $auth['r'] ?? 'admin');

    return ['status' => 'success', 'message' => $active ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.'];
}

// -------------------------------------------------------------------
// handleVerifySession - Verifikasi token (special: token in query)
// Param: token
// -------------------------------------------------------------------
function handle_verify_session(string $token): array
{
    $auth = verify_token($token, ['media', 'admin']);
    if ($auth === null) {
        return ['status' => 'error', 'message' => 'Sesi berakhir atau tidak valid.'];
    }
    return [
        'status' => 'success',
        'user'   => [
            'username' => $auth['u'] ?? '',
            'role'     => $auth['r'] ?? '',
            'unit'     => $auth['un'] ?? '',
            'nama'     => $auth['n'] ?? '',
        ],
    ];
}

// -------------------------------------------------------------------
// handleChangePassword - Ganti password user sendiri
// Param: oldPassword, newPassword
// -------------------------------------------------------------------
function handle_change_password(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $oldPassword = $data['oldPassword'] ?? '';
    $newPassword = $data['newPassword'] ?? '';

    if (strlen($newPassword) < 6) {
        return ['status' => 'error', 'message' => 'Password baru minimal 6 karakter.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    if (!verify_password($user, $oldPassword)) {
        return ['status' => 'error', 'message' => 'Password lama salah.'];
    }

    $fields = build_password_fields($newPassword);

    db_begin();
    try {
        db_execute(
            "UPDATE users SET password='', password_salt=?, password_hash=?, password_algo=?, must_change_password=0, token_version=token_version+1 WHERE id=?",
            [$fields['salt'], $fields['hash'], $fields['algo'], $user['id']]
        );
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Gagal mengubah password.'];
    }

    log_audit('changePassword', 'user', $auth['u'] ?? '', 'password diubah', $auth['u'] ?? '', $auth['r'] ?? '');

    return ['status' => 'success', 'message' => 'Password berhasil diubah.'];
}

// -------------------------------------------------------------------
// Helper: generate registration username
// -------------------------------------------------------------------
function generate_registration_username(string $nama, int $userId): string
{
    $firstName = trim(explode(' ', $nama)[0] ?? 'USER');
    $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $firstName));
    $slug = substr($slug, 0, 20) ?: 'USER';
    return $slug . '_' . $userId;
}