<?php
/**
 * handlers/competitions.php - CRUD Lomba + Rubrik Penilaian + Jadwal
 * Admin: kelola lomba + kriteria
 * Publik: lihat daftar lomba + jadwal
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleGetCompetitions - Daftar lomba (publik)
// -------------------------------------------------------------------
function handle_get_competitions(array $data): array
{
    $rows = db_query("SELECT * FROM competitions WHERE is_active = 1 ORDER BY kategori ASC, nama ASC");
    $out = [];
    foreach ($rows as $r) {
        $criteria = json_decode($r['criteria'] ?? '[]', true) ?: [];
        $out[] = [
            'id'          => $r['id'],
            'nama'        => $r['nama'],
            'kategori'    => $r['kategori'],
            'criteria'    => $criteria,
            'description' => $r['description'] ?? '',
        ];
    }
    return ['status' => 'success', 'data' => $out, 'total' => count($out)];
}

// -------------------------------------------------------------------
// handleAddCompetition - Tambah lomba baru (admin)
// Param: id (opsional), nama, kategori, criteria (array {name, max_score}), description
// -------------------------------------------------------------------
function handle_add_competition(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $id = trim($data['id'] ?? '');
    if ($id === '') {
        $id = 'COMP-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $data['nama'] ?? 'LOMBA'), 0, 20)) . '-' . mt_rand(100, 999);
    }

    $nama = trim($data['nama'] ?? '');
    $kategori = trim($data['kategori'] ?? 'Kegiatan_Lomba') ?: 'Kegiatan_Lomba';
    $description = trim($data['description'] ?? '');
    $criteria = $data['criteria'] ?? [];

    if ($nama === '') {
        return ['status' => 'error', 'message' => 'Nama lomba wajib diisi.'];
    }

    // Validate criteria
    if (!is_array($criteria) || empty($criteria)) {
        return ['status' => 'error', 'message' => 'Minimal satu kriteria penilaian.'];
    }

    $cleanCriteria = [];
    foreach ($criteria as $c) {
        $cname = trim($c['name'] ?? '');
        $cmax = (int)($c['max_score'] ?? 0);
        if ($cname === '' || $cmax <= 0) {
            return ['status' => 'error', 'message' => 'Setiap kriteria harus punya nama dan nilai maksimal.'];
        }
        $cleanCriteria[] = ['name' => $cname, 'max_score' => $cmax];
    }

    $criteriaJson = json_encode($cleanCriteria, JSON_UNESCAPED_UNICODE);

    db_execute(
        "INSERT INTO competitions (id, nama, kategori, criteria, description, is_active, created_at)
         VALUES (?, ?, ?, ?, ?, 1, NOW())
         ON DUPLICATE KEY UPDATE nama=VALUES(nama), kategori=VALUES(kategori),
           criteria=VALUES(criteria), description=VALUES(description)",
        [$id, $nama, $kategori, $criteriaJson, $description]
    );

    log_audit('addCompetition', 'competition', $id, $nama, $auth['u'] ?? 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Lomba berhasil ditambahkan.', 'id' => $id];
}

// -------------------------------------------------------------------
// handleUpdateCompetition - Edit lomba (admin)
// Param: id, nama, kategori, criteria, description, is_active
// -------------------------------------------------------------------
function handle_update_competition(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $id = trim($data['id'] ?? '');
    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID lomba tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM competitions WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Lomba tidak ditemukan.'];
    }

    $nama = trim($data['nama'] ?? $row['nama']);
    $kategori = trim($data['kategori'] ?? $row['kategori']);
    $description = trim($data['description'] ?? ($row['description'] ?? ''));
    $criteria = $data['criteria'] ?? (json_decode($row['criteria'] ?? '[]', true) ?: []);

    if ($nama === '') {
        return ['status' => 'error', 'message' => 'Nama lomba wajib diisi.'];
    }

    if (!is_array($criteria) || empty($criteria)) {
        return ['status' => 'error', 'message' => 'Minimal satu kriteria penilaian.'];
    }

    $cleanCriteria = [];
    foreach ($criteria as $c) {
        $cname = trim($c['name'] ?? '');
        $cmax = (int)($c['max_score'] ?? 0);
        if ($cname === '' || $cmax <= 0) {
            return ['status' => 'error', 'message' => 'Setiap kriteria harus punya nama dan nilai maksimal.'];
        }
        $cleanCriteria[] = ['name' => $cname, 'max_score' => $cmax];
    }

    $criteriaJson = json_encode($cleanCriteria, JSON_UNESCAPED_UNICODE);
    $isActive = isset($data['is_active']) ? (bool)$data['is_active'] : ((int)$row['is_active'] === 1);

    db_execute(
        "UPDATE competitions SET nama=?, kategori=?, criteria=?, description=?, is_active=?, updated_at=NOW() WHERE id=?",
        [$nama, $kategori, $criteriaJson, $description, $isActive ? 1 : 0, $id]
    );

    log_audit('updateCompetition', 'competition', $id, $nama, $auth['u'] ?? 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Lomba diperbarui.'];
}

// -------------------------------------------------------------------
// handleDeleteCompetition - Hapus/nonaktifkan lomba (admin)
// Param: id
// -------------------------------------------------------------------
function handle_delete_competition(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $id = trim($data['id'] ?? '');
    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID lomba tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM competitions WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Lomba tidak ditemukan.'];
    }

    // Soft delete: set is_active = 0 (jangan hapus karena ada scores terkait)
    db_execute("UPDATE competitions SET is_active = 0, updated_at = NOW() WHERE id = ?", [$id]);

    log_audit('deleteCompetition', 'competition', $id, $row['nama'], $auth['u'] ?? 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Lomba dinonaktifkan.'];
}

// -------------------------------------------------------------------
// handleGetCompetitionSchedule - Jadwal lomba (publik)
// Param: competition_id (opsional)
// -------------------------------------------------------------------
function handle_get_competition_schedule(array $data): array
{
    $where = [];
    $params = [];

    if (!empty($data['competition_id'])) {
        $where[] = "cs.competition_id = ?";
        $params[] = $data['competition_id'];
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $rows = db_query(
        "SELECT cs.*, c.nama AS competition_nama, c.kategori
         FROM competition_schedule cs
         JOIN competitions c ON cs.competition_id = c.id
         $whereClause
         ORDER BY cs.tanggal ASC, cs.jam ASC",
        $params
    );

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'              => $r['id'],
            'competition_id'  => $r['competition_id'],
            'competition_nama' => $r['competition_nama'],
            'kategori'        => $r['kategori'],
            'tanggal'         => $r['tanggal'],
            'jam'             => $r['jam'],
            'lokasi'          => $r['lokasi'],
            'keterangan'      => $r['keterangan'] ?? '',
        ];
    }

    return ['status' => 'success', 'data' => $out, 'total' => count($out)];
}

// -------------------------------------------------------------------
// handleAddCompetitionSchedule - Tambah jadwal lomba (admin)
// Param: competition_id, tanggal, jam, lokasi, keterangan
// -------------------------------------------------------------------
function handle_add_competition_schedule(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $competitionId = trim($data['competition_id'] ?? '');
    $tanggal = trim($data['tanggal'] ?? '');
    $jam = trim($data['jam'] ?? '');
    $lokasi = trim($data['lokasi'] ?? '');
    $keterangan = trim($data['keterangan'] ?? '');

    if ($competitionId === '' || $tanggal === '' || $jam === '') {
        return ['status' => 'error', 'message' => 'Lomba, tanggal, dan jam wajib diisi.'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
        return ['status' => 'error', 'message' => 'Tanggal harus format YYYY-MM-DD.'];
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $jam)) {
        return ['status' => 'error', 'message' => 'Jam harus format HH:MM.'];
    }

    $comp = db_query_one("SELECT id FROM competitions WHERE id = ? AND is_active = 1 LIMIT 1", [$competitionId]);
    if (!$comp) {
        return ['status' => 'error', 'message' => 'Lomba tidak ditemukan.'];
    }

    $id = 'SCH-' . time() . '-' . mt_rand(100, 999);

    db_insert(
        "INSERT INTO competition_schedule (id, competition_id, tanggal, jam, lokasi, keterangan, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())",
        [$id, $competitionId, $tanggal, $jam, $lokasi, $keterangan]
    );

    log_audit('addCompetitionSchedule', 'competition_schedule', $id, $competitionId . ' ' . $tanggal . ' ' . $jam, $auth['u'] ?? 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Jadwal lomba ditambahkan.', 'id' => $id];
}

// -------------------------------------------------------------------
// handleDeleteCompetitionSchedule - Hapus jadwal lomba (admin)
// Param: id
// -------------------------------------------------------------------
function handle_delete_competition_schedule(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $id = trim($data['id'] ?? '');
    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID jadwal tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM competition_schedule WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Jadwal tidak ditemukan.'];
    }

    db_execute("DELETE FROM competition_schedule WHERE id = ?", [$id]);

    log_audit('deleteCompetitionSchedule', 'competition_schedule', $id, $row['competition_id'], $auth['u'] ?? 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Jadwal dihapus.'];
}