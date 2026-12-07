<?php
/**
 * handlers/registration.php - Registrasi Kontingen (Pendamping)
 * Tahap 1: pendamping isi sekolah + nama + WA -> akun dibuat otomatis -> auto-login
 * Tahap 2: handled by participants.php (setelah token didapat)
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleRegisterKontingen - Tahap 1: buat kontingen + akun pendamping
// Param: sekolah, pendamping_nama, pendamping_telepon, email (opsional)
// Return: token + user info (auto-login)
// -------------------------------------------------------------------
function handle_register_kontingen(array $data): array
{
    $sekolah = trim($data['sekolah'] ?? '');
    $pendampingNama = trim($data['pendamping_nama'] ?? '');
    $pendampingTelepon = trim($data['pendamping_telepon'] ?? '');
    $email = trim($data['email'] ?? '');

    if ($sekolah === '' || $pendampingNama === '' || $pendampingTelepon === '') {
        return ['status' => 'error', 'message' => 'Nama sekolah, nama pendamping, dan nomor WhatsApp wajib diisi.'];
    }

    // Normalize phone
    $normalizedPhone = normalize_phone($pendampingTelepon);
    if (!preg_match('/^\+628\d{7,12}$/', $normalizedPhone)) {
        return ['status' => 'error', 'message' => 'Nomor WhatsApp tidak valid. Gunakan nomor Indonesia, contoh 081234567890.'];
    }

    // Check duplicate school
    $existing = db_query_one("SELECT id FROM registrations WHERE LOWER(sekolah) = LOWER(?) LIMIT 1", [$sekolah]);
    if ($existing) {
        return ['status' => 'error', 'message' => 'Sekolah "' . $sekolah . '" sudah terdaftar. Silakan login dengan akun pendamping.'];
    }

    // Check duplicate phone
    $existingPhone = db_query_one(
        "SELECT telepon FROM users WHERE telepon = ? AND role = 'pendamping' LIMIT 1",
        [$normalizedPhone]
    );
    if ($existingPhone) {
        return ['status' => 'error', 'message' => 'Nomor WhatsApp sudah terdaftar sebagai pendamping.'];
    }

    // Generate username: from first name of pendamping + counter
    $config = get_app_config();
    $counter = (int)($config['PENDDAFTARAN_USER_COUNTER'] ?? 0);
    $counter++;
    $firstName = trim(explode(' ', $pendampingNama)[0] ?? 'PENDAMPING');
    $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $firstName));
    $slug = substr($slug, 0, 20) ?: 'PENDAMPING';
    $username = $slug . '_' . $counter;

    while (db_query_one("SELECT 1 FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1", [$username])) {
        $counter++;
        $username = $slug . '_' . $counter;
    }

    // Generate default password
    $defaultPassword = 'persawi2026';
    $fields = build_password_fields($defaultPassword);

    db_begin();
    try {
        // Create user (pendamping)
        db_insert(
            "INSERT INTO users (username, password, role, unit, nama, telepon, email,
                                is_active, password_salt, password_hash, password_algo,
                                must_change_password, failed_attempts, token_version, created_at)
             VALUES (?, '', 'pendamping', ?, ?, ?, ?, 1, ?, ?, ?, 1, 0, 0, NOW())",
            [$username, $sekolah, $pendampingNama, $normalizedPhone, $email, $fields['salt'], $fields['hash'], $fields['algo']]
        );
        $userId = (int)db_last_insert_id();

        // Create registration
        $regId = 'REG-' . time() . '-' . mt_rand(1, 999);
        db_insert(
            "INSERT INTO registrations (id, sekolah, pendamping_nama, pendamping_telepon, user_id, status, created_at)
             VALUES (?, ?, ?, ?, ?, 'draft', NOW())",
            [$regId, $sekolah, $pendampingNama, $normalizedPhone, $userId]
        );

        // Update counter
        db_execute(
            "INSERT INTO config (config_key, config_value) VALUES ('PENDDAFTARAN_USER_COUNTER', ?)
             ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)",
            [(string)$counter]
        );

        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Gagal membuat akun: ' . $e->getMessage()];
    }

    // Build token
    $user = [
        'username' => $username,
        'role'     => 'pendamping',
        'unit'     => $sekolah,
        'nama'     => $pendampingNama,
    ];
    $token = create_token($user, 0);

    log_audit('registerKontingen', 'registration', $regId, $sekolah, $username, 'pendamping');

    return [
        'status'  => 'success',
        'message' => 'Pendaftaran tahap 1 berhasil. Silakan lanjutkan dengan data siswa.',
        'token'   => $token,
        'registration_id' => $regId,
        'user'    => [
            'username' => $username,
            'password' => $defaultPassword,
            'unit'     => $sekolah,
            'nama'     => $pendampingNama,
            'telepon'  => $normalizedPhone,
        ],
    ];
}

// -------------------------------------------------------------------
// getMyRegistration - Ambil data kontingen milik pendamping login
// -------------------------------------------------------------------
function handle_get_my_registration(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping yang bisa mengakses.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT * FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    return [
        'status'       => 'success',
        'registration' => [
            'id'               => $reg['id'],
            'sekolah'          => $reg['sekolah'],
            'pendamping_nama'  => $reg['pendamping_nama'],
            'pendamping_telepon' => $reg['pendamping_telepon'],
            'status'           => $reg['status'],
            'created_at'       => $reg['created_at'],
        ],
    ];
}

// -------------------------------------------------------------------
// updateRegistration - Edit profil kontingen (pendamping)
// Param: sekolah, pendamping_nama, pendamping_telepon, email
// -------------------------------------------------------------------
function handle_update_registration(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping yang bisa mengakses.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT * FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    $sekolah = trim($data['sekolah'] ?? $reg['sekolah']);
    $pendampingNama = trim($data['pendamping_nama'] ?? $reg['pendamping_nama']);
    $pendampingTelepon = trim($data['pendamping_telepon'] ?? $reg['pendamping_telepon']);
    $email = trim($data['email'] ?? '');

    if ($sekolah === '' || $pendampingNama === '' || $pendampingTelepon === '') {
        return ['status' => 'error', 'message' => 'Nama sekolah, nama pendamping, dan nomor WhatsApp wajib diisi.'];
    }

    $normalizedPhone = normalize_phone($pendampingTelepon);
    if (!preg_match('/^\+628\d{7,12}$/', $normalizedPhone)) {
        return ['status' => 'error', 'message' => 'Nomor WhatsApp tidak valid.'];
    }

    db_begin();
    try {
        db_execute(
            "UPDATE registrations SET sekolah=?, pendamping_nama=?, pendamping_telepon=?, updated_at=NOW() WHERE id=?",
            [$sekolah, $pendampingNama, $normalizedPhone, $reg['id']]
        );
        db_execute(
            "UPDATE users SET nama=?, telepon=?, email=?, unit=? WHERE id=?",
            [$pendampingNama, $normalizedPhone, $email, $sekolah, $user['id']]
        );
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Gagal memperbarui data.'];
    }

    log_audit('updateRegistration', 'registration', $reg['id'], $sekolah, $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Data kontingen diperbarui.'];
}

// -------------------------------------------------------------------
// handleGetRegistrations - Admin: daftar semua kontingen
// Param: status (filter), q (search)
// -------------------------------------------------------------------
function handle_get_registrations(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $where = [];
    $params = [];

    if (!empty($data['status'])) {
        $where[] = "r.status = ?";
        $params[] = $data['status'];
    }
    if (!empty($data['q'])) {
        $q = '%' . $data['q'] . '%';
        $where[] = "(r.sekolah LIKE ? OR r.pendamping_nama LIKE ?)";
        array_push($params, $q, $q);
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $rows = db_query(
        "SELECT r.*, u.username, u.is_active,
                (SELECT COUNT(*) FROM participants p WHERE p.registration_id = r.id) AS total_siswa
         FROM registrations r
         LEFT JOIN users u ON r.user_id = u.id
         $whereClause
         ORDER BY r.created_at DESC",
        $params
    );

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'               => $r['id'],
            'sekolah'          => $r['sekolah'],
            'pendamping_nama'  => $r['pendamping_nama'],
            'pendamping_telepon' => $r['pendamping_telepon'],
            'username'         => $r['username'] ?? '',
            'status'           => $r['status'],
            'is_active'        => (int)($r['is_active'] ?? 1) === 1,
            'total_siswa'      => (int)$r['total_siswa'],
            'created_at'       => $r['created_at'],
            'updated_at'       => $r['updated_at'] ?? '',
        ];
    }

    return ['status' => 'success', 'data' => $out, 'total' => count($out)];
}

// -------------------------------------------------------------------
// handleGetParticipants - Admin: daftar semua peserta (filter kontingen/lomba)
// Param: registration_id, competition_id, q
// -------------------------------------------------------------------
function handle_get_participants(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $where = [];
    $params = [];

    if (!empty($data['registration_id'])) {
        $where[] = "p.registration_id = ?";
        $params[] = $data['registration_id'];
    }
    if (!empty($data['competition_id'])) {
        $where[] = "EXISTS (SELECT 1 FROM participant_lomba pl WHERE pl.participant_id = p.id AND pl.competition_id = ?)";
        $params[] = $data['competition_id'];
    }
    if (!empty($data['q'])) {
        $q = '%' . $data['q'] . '%';
        $where[] = "(p.nama LIKE ? OR p.kelas LIKE ?)";
        array_push($params, $q, $q);
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $rows = db_query(
        "SELECT p.*, r.sekolah, r.id AS registration_ref
         FROM participants p
         JOIN registrations r ON p.registration_id = r.id
         $whereClause
         ORDER BY p.created_at DESC",
        $params
    );

    $out = [];
    foreach ($rows as $p) {
        $lomba = db_query(
            "SELECT c.id, c.nama FROM participant_lomba pl
             JOIN competitions c ON pl.competition_id = c.id
             WHERE pl.participant_id = ?",
            [$p['id']]
        );
        $out[] = [
            'id'              => $p['id'],
            'registration_id' => $p['registration_id'],
            'sekolah'         => $p['sekolah'],
            'nama'            => $p['nama'],
            'kelas'           => $p['kelas'],
            'ukuran_baju'     => $p['ukuran_baju'],
            'foto_url'        => $p['foto_url'],
            'surat_izin_url'  => $p['surat_izin_url'],
            'kartu_keluarga_url' => $p['kartu_keluarga_url'],
            'lomba'           => array_column($lomba, 'nama'),
            'lomba_ids'       => array_column($lomba, 'id'),
            'created_at'      => $p['created_at'],
        ];
    }

    return ['status' => 'success', 'data' => $out, 'total' => count($out)];
}

// -------------------------------------------------------------------
// Helper: get last insert id (PDO)
// -------------------------------------------------------------------
function db_last_insert_id(): int
{
    global $pdo;
    return (int)$pdo->lastInsertId();
}