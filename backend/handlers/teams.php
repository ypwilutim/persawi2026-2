<?php
/**
 * handlers/teams.php - CRUD Team/Regu (pendamping)
 * Team = sub-grup di bawah kontingen untuk lomba beregu
 * Pendamping bisa buat/edit/hapus team + assign siswa
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleGetTeams - Daftar team (pendamping: milik sendiri, admin: semua)
// Param: registration_id (opsional, admin)
// -------------------------------------------------------------------
function handle_get_teams(array $data): array
{
    $auth = $data['_auth'] ?? [];

    $where = [];
    $params = [];

    if (($auth['r'] ?? '') === 'pendamping') {
        $user = find_user_by_username($auth['u'] ?? '');
        if (!$user) {
            return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
        }
        $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
        if (!$reg) {
            return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
        }
        $where[] = "t.registration_id = ?";
        $params[] = $reg['id'];
    } elseif (($auth['r'] ?? '') === 'admin') {
        if (!empty($data['registration_id'])) {
            $where[] = "t.registration_id = ?";
            $params[] = $data['registration_id'];
        }
    } else {
        return ['status' => 'error', 'message' => 'Tidak diizinkan.'];
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $rows = db_query(
        "SELECT t.*, c.nama AS competition_nama, r.sekolah
         FROM teams t
         JOIN competitions c ON t.competition_id = c.id
         JOIN registrations r ON t.registration_id = r.id
         $whereClause
         ORDER BY t.created_at ASC",
        $params
    );

    $out = [];
    foreach ($rows as $t) {
        $members = db_query(
            "SELECT p.id, p.nama, p.kelas FROM team_members tm
             JOIN participants p ON tm.participant_id = p.id
             WHERE tm.team_id = ?
             ORDER BY p.nama ASC",
            [$t['id']]
        );
        $out[] = [
            'id'              => $t['id'],
            'registration_id' => $t['registration_id'],
            'sekolah'         => $t['sekolah'],
            'competition_id'  => $t['competition_id'],
            'competition_nama' => $t['competition_nama'],
            'nama'            => $t['nama'],
            'members'         => $members,
            'member_count'    => count($members),
            'created_at'      => $t['created_at'],
        ];
    }

    return ['status' => 'success', 'data' => $out, 'total' => count($out)];
}

// -------------------------------------------------------------------
// handleAddTeam - Buat team baru (pendamping)
// Param: competition_id, nama
// -------------------------------------------------------------------
function handle_add_team(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    $competitionId = trim($data['competition_id'] ?? '');
    $nama = trim($data['nama'] ?? '');

    if ($competitionId === '' || $nama === '') {
        return ['status' => 'error', 'message' => 'Lomba dan nama team wajib diisi.'];
    }

    $comp = db_query_one("SELECT id FROM competitions WHERE id = ? AND is_active = 1 LIMIT 1", [$competitionId]);
    if (!$comp) {
        return ['status' => 'error', 'message' => 'Lomba tidak ditemukan.'];
    }

    $id = 'TEAM-' . time() . '-' . mt_rand(100, 999);

    db_insert(
        "INSERT INTO teams (id, registration_id, competition_id, nama, created_at)
         VALUES (?, ?, ?, ?, NOW())",
        [$id, $reg['id'], $competitionId, $nama]
    );

    log_audit('addTeam', 'team', $id, $nama, $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Team berhasil dibuat.', 'id' => $id];
}

// -------------------------------------------------------------------
// handleUpdateTeam - Edit team (pendamping)
// Param: id, nama
// -------------------------------------------------------------------
function handle_update_team(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    $id = trim($data['id'] ?? '');
    $nama = trim($data['nama'] ?? '');

    if ($id === '' || $nama === '') {
        return ['status' => 'error', 'message' => 'ID team dan nama wajib diisi.'];
    }

    $team = db_query_one("SELECT * FROM teams WHERE id = ? AND registration_id = ? LIMIT 1", [$id, $reg['id']]);
    if (!$team) {
        return ['status' => 'error', 'message' => 'Team tidak ditemukan.'];
    }

    db_execute("UPDATE teams SET nama = ?, updated_at = NOW() WHERE id = ?", [$nama, $id]);

    log_audit('updateTeam', 'team', $id, $nama, $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Team diperbarui.'];
}

// -------------------------------------------------------------------
// handleDeleteTeam - Hapus team (pendamping)
// Param: id
// -------------------------------------------------------------------
function handle_delete_team(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    $id = trim($data['id'] ?? '');
    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID team tidak valid.'];
    }

    $team = db_query_one("SELECT * FROM teams WHERE id = ? AND registration_id = ? LIMIT 1", [$id, $reg['id']]);
    if (!$team) {
        return ['status' => 'error', 'message' => 'Team tidak ditemukan.'];
    }

    db_begin();
    try {
        db_execute("DELETE FROM team_members WHERE team_id = ?", [$id]);
        db_execute("DELETE FROM teams WHERE id = ?", [$id]);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Gagal menghapus team.'];
    }

    log_audit('deleteTeam', 'team', $id, $team['nama'], $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Team dihapus.'];
}

// -------------------------------------------------------------------
// handleAddTeamMember - Assign siswa ke team (pendamping)
// Param: team_id, participant_id
// -------------------------------------------------------------------
function handle_add_team_member(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    $teamId = trim($data['team_id'] ?? '');
    $participantId = trim($data['participant_id'] ?? '');

    if ($teamId === '' || $participantId === '') {
        return ['status' => 'error', 'message' => 'Team dan siswa wajib dipilih.'];
    }

    // Verify team belongs to this registration
    $team = db_query_one("SELECT * FROM teams WHERE id = ? AND registration_id = ? LIMIT 1", [$teamId, $reg['id']]);
    if (!$team) {
        return ['status' => 'error', 'message' => 'Team tidak ditemukan.'];
    }

    // Verify participant belongs to this registration
    $participant = db_query_one("SELECT * FROM participants WHERE id = ? AND registration_id = ? LIMIT 1", [$participantId, $reg['id']]);
    if (!$participant) {
        return ['status' => 'error', 'message' => 'Siswa tidak ditemukan.'];
    }

    // Verify participant is registered for this competition
    $pl = db_query_one(
        "SELECT 1 FROM participant_lomba WHERE participant_id = ? AND competition_id = ? LIMIT 1",
        [$participantId, $team['competition_id']]
    );
    if (!$pl) {
        return ['status' => 'error', 'message' => 'Siswa belum terdaftar untuk lomba ini.'];
    }

    db_execute(
        "INSERT IGNORE INTO team_members (team_id, participant_id) VALUES (?, ?)",
        [$teamId, $participantId]
    );

    log_audit('addTeamMember', 'team', $teamId, $participantId, $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Siswa ditambahkan ke team.'];
}

// -------------------------------------------------------------------
// handleRemoveTeamMember - Hapus siswa dari team (pendamping)
// Param: team_id, participant_id
// -------------------------------------------------------------------
function handle_remove_team_member(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    $teamId = trim($data['team_id'] ?? '');
    $participantId = trim($data['participant_id'] ?? '');

    if ($teamId === '' || $participantId === '') {
        return ['status' => 'error', 'message' => 'Team dan siswa wajib dipilih.'];
    }

    $team = db_query_one("SELECT * FROM teams WHERE id = ? AND registration_id = ? LIMIT 1", [$teamId, $reg['id']]);
    if (!$team) {
        return ['status' => 'error', 'message' => 'Team tidak ditemukan.'];
    }

    db_execute("DELETE FROM team_members WHERE team_id = ? AND participant_id = ?", [$teamId, $participantId]);

    log_audit('removeTeamMember', 'team', $teamId, $participantId, $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Siswa dikeluarkan dari team.'];
}