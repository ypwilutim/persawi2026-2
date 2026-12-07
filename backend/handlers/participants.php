<?php
/**
 * handlers/participants.php - CRUD Peserta (siswa)
 * Pendamping: tambah banyak siswa sekaligus (bulk), edit, hapus
 * Admin: lihat semua peserta
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleAddParticipants - Bulk tambah siswa (pendamping)
// Param: participants (array of {nama, kelas, ukuran_baju, lomba_ids[], foto_url, surat_izin_url, kartu_keluarga_url})
// -------------------------------------------------------------------
function handle_add_participants(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (($auth['r'] ?? '') !== 'pendamping') {
        return ['status' => 'error', 'message' => 'Hanya pendamping.'];
    }

    $user = find_user_by_username($auth['u'] ?? '');
    if (!$user) {
        return ['status' => 'error', 'message' => 'User tidak ditemukan.'];
    }

    $reg = db_query_one("SELECT * FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
    if (!$reg) {
        return ['status' => 'error', 'message' => 'Data kontingen tidak ditemukan.'];
    }

    $config = get_app_config();
    $maxSiswa = (int)($config['MAX_SISWA_PER_KONTINGEN'] ?? 50) ?: 50;

    $currentCount = (int)db_query_one(
        "SELECT COUNT(*) AS c FROM participants WHERE registration_id = ?",
        [$reg['id']]
    )['c'];

    $participants = $data['participants'] ?? [];
    if (!is_array($participants) || empty($participants)) {
        return ['status' => 'error', 'message' => 'Data siswa tidak valid.'];
    }

    $toAdd = count($participants);
    if ($currentCount + $toAdd > $maxSiswa) {
        return ['status' => 'error', 'message' => "Maksimal $maxSiswa siswa per kontingen. Saat ini $currentCount siswa, mencoba tambah $toAdd."];
    }

    // Validate competition IDs exist
    $competitionIds = [];
    foreach ($participants as $p) {
        foreach (($p['lomba_ids'] ?? []) as $cid) {
            $competitionIds[] = trim($cid);
        }
    }
    $competitionIds = array_values(array_unique(array_filter($competitionIds)));
    if (!empty($competitionIds)) {
        $placeholders = implode(',', array_fill(0, count($competitionIds), '?'));
        $valid = db_query("SELECT id FROM competitions WHERE id IN ($placeholders) AND is_active = 1", $competitionIds);
        $validIds = array_column($valid, 'id');
        $invalid = array_diff($competitionIds, $validIds);
        if (!empty($invalid)) {
            return ['status' => 'error', 'message' => 'Lomba tidak valid: ' . implode(', ', $invalid)];
        }
    }

    $added = [];
    db_begin();
    try {
        foreach ($participants as $p) {
            $nama = trim($p['nama'] ?? '');
            $kelas = trim($p['kelas'] ?? '');
            $ukuranBaju = trim($p['ukuran_baju'] ?? '');

            if ($nama === '' || $kelas === '') {
                throw new RuntimeException('Nama dan kelas wajib diisi untuk setiap siswa.');
            }

            $pid = 'SIS-' . time() . '-' . mt_rand(1000, 9999);

            db_insert(
                "INSERT INTO participants (id, registration_id, nama, kelas, ukuran_baju,
                                            foto_url, surat_izin_url, kartu_keluarga_url, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                [
                    $pid,
                    $reg['id'],
                    $nama,
                    $kelas,
                    $ukuranBaju,
                    trim($p['foto_url'] ?? '') ?: null,
                    trim($p['surat_izin_url'] ?? '') ?: null,
                    trim($p['kartu_keluarga_url'] ?? '') ?: null,
                ]
            );

            // Link lomba
            foreach (($p['lomba_ids'] ?? []) as $cid) {
                $cid = trim($cid);
                if ($cid !== '') {
                    db_execute(
                        "INSERT IGNORE INTO participant_lomba (participant_id, competition_id) VALUES (?, ?)",
                        [$pid, $cid]
                    );
                }
            }

            $added[] = $pid;
        }

        // Update registration status to submitted
        db_execute("UPDATE registrations SET status = 'submitted', updated_at = NOW() WHERE id = ?", [$reg['id']]);

        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => $e->getMessage()];
    }

    log_audit('addParticipants', 'participants', $reg['id'], 'added ' . count($added) . ' siswa', $auth['u'] ?? '', 'pendamping');

    return [
        'status'  => 'success',
        'message' => count($added) . ' siswa berhasil ditambahkan.',
        'ids'     => $added,
    ];
}

// -------------------------------------------------------------------
// handleGetMyParticipants - Pendamping: daftar siswa sendiri
// -------------------------------------------------------------------
function handle_get_my_participants(array $data): array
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

    $rows = db_query("SELECT * FROM participants WHERE registration_id = ? ORDER BY created_at ASC", [$reg['id']]);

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
// handleUpdateParticipant - Edit siswa (pendamping)
// Param: id, nama, kelas, ukuran_baju, lomba_ids, foto_url, surat_izin_url, kartu_keluarga_url
// -------------------------------------------------------------------
function handle_update_participant(array $data): array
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
        return ['status' => 'error', 'message' => 'ID siswa tidak valid.'];
    }

    $p = db_query_one("SELECT * FROM participants WHERE id = ? AND registration_id = ? LIMIT 1", [$id, $reg['id']]);
    if (!$p) {
        return ['status' => 'error', 'message' => 'Siswa tidak ditemukan.'];
    }

    $nama = trim($data['nama'] ?? $p['nama']);
    $kelas = trim($data['kelas'] ?? $p['kelas']);
    $ukuranBaju = trim($data['ukuran_baju'] ?? $p['ukuran_baju']);

    if ($nama === '' || $kelas === '') {
        return ['status' => 'error', 'message' => 'Nama dan kelas wajib diisi.'];
    }

    // Validate lomba_ids if provided
    $lombaIds = $data['lomba_ids'] ?? null;
    if ($lombaIds !== null) {
        if (!is_array($lombaIds)) {
            $lombaIds = array_filter(array_map('trim', explode(',', (string)$lombaIds)));
        }
        if (!empty($lombaIds)) {
            $placeholders = implode(',', array_fill(0, count($lombaIds), '?'));
            $valid = db_query("SELECT id FROM competitions WHERE id IN ($placeholders) AND is_active = 1", $lombaIds);
            $validIds = array_column($valid, 'id');
            if (array_diff($lombaIds, $validIds)) {
                return ['status' => 'error', 'message' => 'Ada lomba tidak valid.'];
            }
        }
    }

    db_begin();
    try {
        db_execute(
            "UPDATE participants SET nama=?, kelas=?, ukuran_baju=?,
                    foto_url=?, surat_izin_url=?, kartu_keluarga_url=?, updated_at=NOW()
             WHERE id=?",
            [
                $nama,
                $kelas,
                $ukuranBaju,
                trim($data['foto_url'] ?? $p['foto_url']) ?: null,
                trim($data['surat_izin_url'] ?? $p['surat_izin_url']) ?: null,
                trim($data['kartu_keluarga_url'] ?? $p['kartu_keluarga_url']) ?: null,
                $id,
            ]
        );

        // Update lomba links if provided
        if ($lombaIds !== null) {
            db_execute("DELETE FROM participant_lomba WHERE participant_id = ?", [$id]);
            foreach ($lombaIds as $cid) {
                db_execute(
                    "INSERT IGNORE INTO participant_lomba (participant_id, competition_id) VALUES (?, ?)",
                    [$id, $cid]
                );
            }
        }

        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Gagal memperbarui: ' . $e->getMessage()];
    }

    log_audit('updateParticipant', 'participant', $id, $nama, $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Data siswa diperbarui.'];
}

// -------------------------------------------------------------------
// handleDeleteParticipant - Hapus siswa (pendamping)
// Param: id
// -------------------------------------------------------------------
function handle_delete_participant(array $data): array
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
        return ['status' => 'error', 'message' => 'ID siswa tidak valid.'];
    }

    $p = db_query_one("SELECT * FROM participants WHERE id = ? AND registration_id = ? LIMIT 1", [$id, $reg['id']]);
    if (!$p) {
        return ['status' => 'error', 'message' => 'Siswa tidak ditemukan.'];
    }

    db_begin();
    try {
        // Delete lomba links
        db_execute("DELETE FROM participant_lomba WHERE participant_id = ?", [$id]);
        // Delete team memberships
        db_execute("DELETE FROM team_members WHERE participant_id = ?", [$id]);
        // Delete participant
        db_execute("DELETE FROM participants WHERE id = ?", [$id]);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Gagal menghapus: ' . $e->getMessage()];
    }

    log_audit('deleteParticipant', 'participant', $id, $p['nama'], $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Siswa dihapus.'];
}