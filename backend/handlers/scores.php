<?php
/**
 * handlers/scores.php - Penilaian Lomba (juri + admin)
 * Juri input nilai per kriteria, admin publish
 * Pendamping lihat nilai jika sudah published
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleAddScore - Input nilai (juri)
// Param: competition_id, scope, participant_id/team_id/registration_id,
//        criteria_scores (JSON {kriteria: nilai}), notes
// -------------------------------------------------------------------
function handle_add_score(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'juri') {
        return ['status' => 'error', 'message' => 'Hanya juri yang bisa input nilai.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    // Verify juri is assigned to this competition
    $competitionId = trim($data['competition_id'] ?? '');
    if ($competitionId === '') {
        return ['status' => 'error', 'message' => 'Lomba tidak valid.'];
    }

    $assignment = db_query_one(
        "SELECT 1 FROM juri_assignments WHERE juri_id = ? AND competition_id = ? LIMIT 1",
        [$user['id'], $competitionId]
    );
    if (!$assignment) {
        return ['status' => 'error', 'message' => 'Anda tidak ditugaskan untuk lomba ini.'];
    }

    $scope = trim($data['scope'] ?? 'siswa');
    if (!in_array($scope, ['siswa', 'team', 'kontingen'], true)) {
        return ['status' => 'error', 'message' => 'Scope penilaian tidak valid.'];
    }

    $participantId = trim($data['participant_id'] ?? '') ?: null;
    $teamId = trim($data['team_id'] ?? '') ?: null;
    $registrationId = trim($data['registration_id'] ?? '') ?: null;

    // Validate scope targets
    if ($scope === 'siswa' && !$participantId) {
        return ['status' => 'error', 'message' => 'Siswa harus dipilih.'];
    }
    if ($scope === 'team' && !$teamId) {
        return ['status' => 'error', 'message' => 'Team harus dipilih.'];
    }
    if ($scope === 'kontingen' && !$registrationId) {
        return ['status' => 'error', 'message' => 'Kontingen harus dipilih.'];
    }

    // Get competition criteria
    $comp = db_query_one("SELECT * FROM competitions WHERE id = ? AND is_active = 1 LIMIT 1", [$competitionId]);
    if (!$comp) {
        return ['status' => 'error', 'message' => 'Lomba tidak ditemukan.'];
    }

    $criteria = json_decode($comp['criteria'] ?? '[]', true) ?: [];
    $criteriaMap = [];
    foreach ($criteria as $c) {
        $criteriaMap[$c['name']] = (int)$c['max_score'];
    }

    // Validate criteria_scores
    $criteriaScores = $data['criteria_scores'] ?? [];
    if (is_string($criteriaScores)) {
        $criteriaScores = json_decode($criteriaScores, true) ?: [];
    }
    if (!is_array($criteriaScores) || empty($criteriaScores)) {
        return ['status' => 'error', 'message' => 'Nilai kriteria tidak valid.'];
    }

    $cleanScores = [];
    $total = 0;
    foreach ($criteriaScores as $cname => $score) {
        $cname = trim((string)$cname);
        $score = (float)$score;
        if (!isset($criteriaMap[$cname])) {
            return ['status' => 'error', 'message' => "Kriteria tidak valid: $cname"];
        }
        if ($score < 0 || $score > $criteriaMap[$cname]) {
            return ['status' => 'error', 'message' => "Nilai $cname harus 0-{$criteriaMap[$cname]}."];
        }
        $cleanScores[$cname] = $score;
        $total += $score;
    }

    // Check if score already exists for this scope target
    $existing = null;
    if ($scope === 'siswa') {
        $existing = db_query_one(
            "SELECT id FROM scores WHERE competition_id = ? AND scope = 'siswa' AND participant_id = ? LIMIT 1",
            [$competitionId, $participantId]
        );
    } elseif ($scope === 'team') {
        $existing = db_query_one(
            "SELECT id FROM scores WHERE competition_id = ? AND scope = 'team' AND team_id = ? LIMIT 1",
            [$competitionId, $teamId]
        );
    } else {
        $existing = db_query_one(
            "SELECT id FROM scores WHERE competition_id = ? AND scope = 'kontingen' AND registration_id = ? LIMIT 1",
            [$competitionId, $registrationId]
        );
    }

    $id = $existing ? $existing['id'] : 'SCR-' . time() . '-' . mt_rand(100, 999);
    $criteriaJson = json_encode($cleanScores, JSON_UNESCAPED_UNICODE);
    $notes = trim($data['notes'] ?? '');

    if ($existing) {
        // Check if already published
        $published = (int)($existing['is_published'] ?? 0) === 1;
        if ($published) {
            return ['status' => 'error', 'message' => 'Nilai sudah dipublish. Hubungi admin untuk mengubah.'];
        }
        db_execute(
            "UPDATE scores SET criteria_scores = ?, total = ?, notes = ?, updated_at = NOW() WHERE id = ?",
            [$criteriaJson, $total, $notes, $id]
        );
    } else {
        db_insert(
            "INSERT INTO scores (id, competition_id, scope, participant_id, team_id, registration_id,
                                 juri_id, criteria_scores, total, is_published, notes, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, NOW())",
            [$id, $competitionId, $scope, $participantId, $teamId, $registrationId,
             $user['id'], $criteriaJson, $total, $notes]
        );
    }

    log_audit('addScore', 'score', $id, $competitionId . ' / ' . $scope . ' / total=' . $total, $auth['u'] ?? '', 'juri');

    return [
        'status' => 'success',
        'message' => 'Nilai berhasil disimpan.',
        'id' => $id,
        'total' => $total,
    ];
}

// -------------------------------------------------------------------
// handleGetScores - Lihat nilai
// Role:
//   juri: hanya lomba yang di-assign
//   admin: semua
//   pendamping: hanya yang is_published=1 dan milik kontingen sendiri
// Param: competition_id (opsional), scope (opsional), registration_id (opsional)
// -------------------------------------------------------------------
function handle_get_scores(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $role = $auth['r'] ?? '';

    $where = [];
    $params = [];

    if (!empty($data['competition_id'])) {
        $where[] = "s.competition_id = ?";
        $params[] = $data['competition_id'];
    }

    if (!empty($data['scope'])) {
        $where[] = "s.scope = ?";
        $params[] = $data['scope'];
    }

    if ($role === 'juri') {
        $user = find_user_by_username($auth['u'] ?? '');
        if (!$user) {
            return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
        }
        // Juri only sees competitions they are assigned to
        $where[] = "EXISTS (SELECT 1 FROM juri_assignments ja WHERE ja.juri_id = ? AND ja.competition_id = s.competition_id)";
        $params[] = $user['id'];
    } elseif ($role === 'pendamping') {
        $user = find_user_by_username($auth['u'] ?? '');
        if (!$user) {
            return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
        }
        $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
        if (!$reg) {
            return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
        }
        $where[] = "s.is_published = 1";
        $where[] = "s.registration_id = ?";
        $params[] = $reg['id'];
    } elseif ($role !== 'admin') {
        return ['status' => 'error', 'message' => 'Tidak diizinkan.'];
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $rows = db_query(
        "SELECT s.*, c.nama AS competition_nama,
                p.nama AS participant_nama,
                t.nama AS team_nama,
                r.sekolah AS kontingen_nama,
                u.nama AS juri_nama
         FROM scores s
         JOIN competitions c ON s.competition_id = c.id
         LEFT JOIN participants p ON s.participant_id = p.id
         LEFT JOIN teams t ON s.team_id = t.id
         LEFT JOIN registrations r ON s.registration_id = r.id
         LEFT JOIN users u ON s.juri_id = u.id
         $whereClause
         ORDER BY s.created_at DESC",
        $params
    );

    $out = [];
    foreach ($rows as $s) {
        $criteriaScores = json_decode($s['criteria_scores'] ?? '{}', true) ?: [];
        $out[] = [
            'id'              => $s['id'],
            'competition_id'  => $s['competition_id'],
            'competition_nama' => $s['competition_nama'],
            'scope'           => $s['scope'],
            'participant_id'  => $s['participant_id'],
            'participant_nama' => $s['participant_nama'] ?? '',
            'team_id'         => $s['team_id'],
            'team_nama'       => $s['team_nama'] ?? '',
            'registration_id' => $s['registration_id'],
            'kontingen_nama'  => $s['kontingen_nama'] ?? '',
            'juri_id'         => $s['juri_id'],
            'juri_nama'       => $s['juri_nama'] ?? '',
            'criteria_scores' => $criteriaScores,
            'total'           => (float)$s['total'],
            'is_published'    => (int)$s['is_published'] === 1,
            'notes'           => $s['notes'] ?? '',
            'created_at'      => $s['created_at'],
        ];
    }

    return ['status' => 'success', 'data' => $out, 'total' => count($out)];
}

// -------------------------------------------------------------------
// handlePublishScores - Publish nilai (admin)
// Param: competition_id (opsional, publish semua untuk lomba ini)
// -------------------------------------------------------------------
function handle_publish_scores(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $competitionId = trim($data['competition_id'] ?? '');

    if ($competitionId) {
        db_execute(
            "UPDATE scores SET is_published = 1, updated_at = NOW() WHERE competition_id = ?",
            [$competitionId]
        );
        $count = db_query_one(
            "SELECT COUNT(*) AS c FROM scores WHERE competition_id = ? AND is_published = 1",
            [$competitionId]
        )['c'];
        log_audit('publishScores', 'score', $competitionId, 'published ' . $count . ' scores', $auth['u'] ?? 'admin', 'admin');
        return ['status' => 'success', 'message' => "$count nilai dipublish."];
    } else {
        // Publish all
        $count = db_execute("UPDATE scores SET is_published = 1, updated_at = NOW() WHERE is_published = 0");
        log_audit('publishScores', 'score', '', 'published all ' . $count . ' scores', $auth['u'] ?? 'admin', 'admin');
        return ['status' => 'success', 'message' => "$count nilai dipublish."];
    }
}

// -------------------------------------------------------------------
// handleGetJuriAssignments - Admin: kelola assign juri ke lomba
// Param: juri_id (opsional)
// -------------------------------------------------------------------
function handle_get_juri_assignments(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $where = [];
    $params = [];

    if (!empty($data['juri_id'])) {
        $where[] = "ja.juri_id = ?";
        $params[] = $data['juri_id'];
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $rows = db_query(
        "SELECT ja.*, u.nama AS juri_nama, u.username AS juri_username,
                c.nama AS competition_nama
         FROM juri_assignments ja
         JOIN users u ON ja.juri_id = u.id
         JOIN competitions c ON ja.competition_id = c.id
         $whereClause
         ORDER BY ja.juri_id ASC",
        $params
    );

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'juri_id'         => $r['juri_id'],
            'juri_username'   => $r['juri_username'],
            'juri_nama'       => $r['juri_nama'],
            'competition_id'  => $r['competition_id'],
            'competition_nama' => $r['competition_nama'],
            'assigned_at'     => $r['assigned_at'],
        ];
    }

    return ['status' => 'success', 'data' => $out, 'total' => count($out)];
}

// -------------------------------------------------------------------
// handleAssignJuri - Assign juri ke lomba (admin)
// Param: juri_id, competition_id
// -------------------------------------------------------------------
function handle_assign_juri(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $juriId = trim($data['juri_id'] ?? '');
    $competitionId = trim($data['competition_id'] ?? '');

    if ($juriId === '' || $competitionId === '') {
        return ['status' => 'error', 'message' => 'Juri dan lomba wajib dipilih.'];
    }

    // Verify juri role
    $juri = db_query_one("SELECT id, role FROM users WHERE username = ? AND role = 'juri' AND is_active = 1 LIMIT 1", [$juriId]);
    if (!$juri) {
        return ['status' => 'error', 'message' => 'Juri tidak ditemukan atau tidak aktif.'];
    }

    // Verify competition
    $comp = db_query_one("SELECT id FROM competitions WHERE id = ? AND is_active = 1 LIMIT 1", [$competitionId]);
    if (!$comp) {
        return ['status' => 'error', 'message' => 'Lomba tidak ditemukan.'];
    }

    db_execute(
        "INSERT IGNORE INTO juri_assignments (juri_id, competition_id) VALUES (?, ?)",
        [$juri['id'], $competitionId]
    );

    log_audit('assignJuri', 'juri', $juriId, $competitionId, $auth['u'] ?? 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Juri berhasil di-assign ke lomba.'];
}

// -------------------------------------------------------------------
// handleUnassignJuri - Hapus assign juri (admin)
// Param: juri_id, competition_id
// -------------------------------------------------------------------
function handle_unassign_juri(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'admin') {
        return ['status' => 'error', 'message' => 'Hanya admin.'];
    }

    $juriId = trim($data['juri_id'] ?? '');
    $competitionId = trim($data['competition_id'] ?? '');

    if ($juriId === '' || $competitionId === '') {
        return ['status' => 'error', 'message' => 'Juri dan lomba wajib dipilih.'];
    }

    $juri = db_query_one("SELECT id FROM users WHERE username = ? AND role = 'juri' LIMIT 1", [$juriId]);
    if (!$juri) {
        return ['status' => 'error', 'message' => 'Juri tidak ditemukan.'];
    }

    db_execute("DELETE FROM juri_assignments WHERE juri_id = ? AND competition_id = ?", [$juri['id'], $competitionId]);

    log_audit('unassignJuri', 'juri', $juriId, $competitionId, $auth['u'] ?? 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Juri di-unassign dari lomba.'];
}