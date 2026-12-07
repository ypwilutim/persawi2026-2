<?php
/**
 * handlers/rundown.php - Handler untuk operasi rundown (tugas)
 * Port dari code.gs: handleGetRundown, handleAddRundown, handleUpdateRundown, handleDeleteRundown
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleGetRundown - Ambil semua tugas, sorted by tanggal+jam
// -------------------------------------------------------------------
function handle_get_rundown(): array
{
    $rows = db_query("SELECT * FROM rundown ORDER BY tanggal ASC, jam ASC");
    $tasks = [];
    foreach ($rows as $row) {
        $tasks[] = [
            'id'            => $row['id'],
            'tanggal'       => $row['tanggal'],
            'jam'           => $row['jam'],
            'judul'         => $row['judul'],
            'kategori'      => $row['kategori'],
            'lokasi'        => $row['lokasi'],
            'keterangan'    => $row['keterangan'] ?? '',
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'] ?? '',
            'assigned_units' => parse_assigned_units($row['assigned_units'] ?? ''),
        ];
    }
    return ['status' => 'success', 'data' => $tasks];
}

// -------------------------------------------------------------------
// handleAddRundown - Tambah tugas baru
// Param: tanggal (YYYY-MM-DD), jam (HH:MM), judul, kategori, lokasi, keterangan, assigned_units
// -------------------------------------------------------------------
function handle_add_rundown(array $data): array
{
    $tanggal = trim($data['tanggal'] ?? '');
    $jam = trim($data['jam'] ?? '');
    $judul = trim($data['judul'] ?? '');
    $kategori = trim($data['kategori'] ?? 'Candid_Lainnya') ?: 'Candid_Lainnya';
    $lokasi = trim($data['lokasi'] ?? '');
    $keterangan = trim($data['keterangan'] ?? '');
    $assignedUnits = parse_assigned_units($data['assigned_units'] ?? []);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
        return ['status' => 'error', 'message' => 'Tanggal harus format YYYY-MM-DD.'];
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $jam)) {
        return ['status' => 'error', 'message' => 'Jam harus format HH:MM.'];
    }
    if ($judul === '') {
        return ['status' => 'error', 'message' => 'Judul tugas wajib diisi.'];
    }

    $id = 'RUN-' . time() . '-' . mt_rand(1, 999);
    $createdAt = date('Y-m-d H:i:s');
    $assignedStr = implode(', ', $assignedUnits);

    db_insert(
        "INSERT INTO rundown (id, tanggal, jam, judul, kategori, lokasi, keterangan, created_at, assigned_units)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
        [$id, $tanggal, $jam, $judul, $kategori, $lokasi, $keterangan, $createdAt, $assignedStr]
    );

    log_audit('addRundown', 'rundown', $id, $judul, $data['_auth']['u'] ?? 'admin', $data['_auth']['r'] ?? 'admin');

    return [
        'status'  => 'success',
        'message' => 'Rundown berhasil ditambahkan',
        'data'    => [
            'id'            => $id,
            'tanggal'       => $tanggal,
            'jam'           => $jam,
            'judul'         => $judul,
            'kategori'      => $kategori,
            'lokasi'        => $lokasi,
            'keterangan'    => $keterangan,
            'assigned_units' => $assignedUnits,
        ],
    ];
}

// -------------------------------------------------------------------
// handleUpdateRundown - Update tugas yang sudah ada
// Param: id, tanggal, jam, judul, kategori, lokasi, keterangan, assigned_units
// -------------------------------------------------------------------
function handle_update_rundown(array $data): array
{
    $id = trim($data['id'] ?? '');
    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID rundown tidak valid.'];
    }

    $tanggal = trim($data['tanggal'] ?? '');
    $jam = trim($data['jam'] ?? '');
    $judul = trim($data['judul'] ?? '');
    $kategori = trim($data['kategori'] ?? 'Candid_Lainnya') ?: 'Candid_Lainnya';
    $lokasi = trim($data['lokasi'] ?? '');
    $keterangan = trim($data['keterangan'] ?? '');
    $assignedUnits = parse_assigned_units($data['assigned_units'] ?? []);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
        return ['status' => 'error', 'message' => 'Tanggal harus format YYYY-MM-DD.'];
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $jam)) {
        return ['status' => 'error', 'message' => 'Jam harus format HH:MM.'];
    }
    if ($judul === '') {
        return ['status' => 'error', 'message' => 'Judul tugas wajib diisi.'];
    }

    $assignedStr = implode(', ', $assignedUnits);
    $updatedAt = date('Y-m-d H:i:s');

    $affected = db_execute(
        "UPDATE rundown SET tanggal=?, jam=?, judul=?, kategori=?, lokasi=?, keterangan=?, updated_at=?, assigned_units=?
         WHERE id=?",
        [$tanggal, $jam, $judul, $kategori, $lokasi, $keterangan, $updatedAt, $assignedStr, $id]
    );

    if ($affected === 0) {
        return ['status' => 'error', 'message' => 'Rundown tidak ditemukan.'];
    }

    log_audit('updateRundown', 'rundown', $id, $judul, $data['_auth']['u'] ?? 'admin', $data['_auth']['r'] ?? 'admin');

    return [
        'status'  => 'success',
        'message' => 'Rundown diperbarui',
        'data'    => [
            'id'            => $id,
            'tanggal'       => $tanggal,
            'jam'           => $jam,
            'judul'         => $judul,
            'kategori'      => $kategori,
            'lokasi'        => $lokasi,
            'keterangan'    => $keterangan,
            'assigned_units' => $assignedUnits,
        ],
    ];
}

// -------------------------------------------------------------------
// handleDeleteRundown - Hapus tugas dan progress terkait
// Param: id
// -------------------------------------------------------------------
function handle_delete_rundown(array $data): array
{
    $targetId = trim($data['id'] ?? '');
    if ($targetId === '') {
        return ['status' => 'error', 'message' => 'ID rundown tidak valid.'];
    }

    db_begin();

    // Delete task_progress first (FK)
    db_execute("DELETE FROM task_progress WHERE task_id = ?", [$targetId]);

    // Delete rundown
    $affected = db_execute("DELETE FROM rundown WHERE id = ?", [$targetId]);

    if ($affected === 0) {
        db_rollback();
        return ['status' => 'error', 'message' => 'Rundown tidak ditemukan.'];
    }

    db_commit();

    log_audit('deleteRundown', 'rundown', $targetId, 'dihapus', $data['_auth']['u'] ?? 'admin', $data['_auth']['r'] ?? 'admin');

    return ['status' => 'success', 'message' => 'Rundown dihapus'];
}

// -------------------------------------------------------------------
// Helper: parse assigned_units dari string comma-separated atau array
// -------------------------------------------------------------------
function parse_assigned_units($value): array
{
    if (is_array($value)) {
        return array_values(array_filter(array_map('trim', $value)));
    }
    $str = trim((string)$value);
    if ($str === '') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $str))));
}