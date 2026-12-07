<?php
/**
 * handlers/files.php - Upload & Download dokumen pendaftaran
 * File disimpan di server (dalam webroot + deny rule Nginx)
 * Upload: multipart/form-data, divalidasi MIME + ukuran
 * Download: stream via PHP dengan cek auth
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// Konfigurasi upload
// -------------------------------------------------------------------
define('UPLOAD_BASE_DIR', '/var/www/persawi/uploads');
define('UPLOAD_URL_BASE', '/uploads');
define('ALLOWED_MIME_TYPES', ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']);
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'webp', 'pdf']);
define('MAX_FILE_SIZE_MB', 5);

// -------------------------------------------------------------------
// handleUploadPendaftaranFile - Upload dokumen (pendamping)
// Multipart form-data: file field, participant_id (opsional), doc_type (foto/surat_izin/kartu_keluarga)
// -------------------------------------------------------------------
function handle_upload_pendaftaran_file(array $data, array $files = []): array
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

    $participantId = trim($data['participant_id'] ?? '');
    $docType = trim($data['doc_type'] ?? '');

    if (!in_array($docType, ['foto', 'surat_izin', 'kartu_keluarga'], true)) {
        return ['status' => 'error', 'message' => 'Tipe dokumen tidak valid.'];
    }

    // Find uploaded file
    $file = null;
    foreach ($files as $f) {
        if (isset($f['error']) && $f['error'] === UPLOAD_ERR_OK) {
            $file = $f;
            break;
        }
    }
    if (!$file) {
        return ['status' => 'error', 'message' => 'File tidak ditemukan. Pilih file terlebih dahulu.'];
    }

    // Validate size
    $maxBytes = MAX_FILE_SIZE_MB * 1024 * 1024;
    if ($file['size'] > $maxBytes) {
        return ['status' => 'error', 'message' => 'Ukuran file maksimal ' . MAX_FILE_SIZE_MB . 'MB.'];
    }

    // Validate MIME via finfo (don't trust $_FILES type)
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mimeType, ALLOWED_MIME_TYPES, true)) {
        return ['status' => 'error', 'message' => 'Tipe file tidak diizinkan. Hanya JPG, PNG, WebP, PDF.'];
    }

    // Validate extension
    $originalName = $file['name'];
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED_EXTENSIONS, true)) {
        return ['status' => 'error', 'message' => 'Ekstensi file tidak diizinkan.'];
    }

    // Generate safe filename
    $safeName = bin2hex(random_bytes(8)) . '.' . $ext;

    // Determine subdirectory
    $subDir = $participantId ? "p_$participantId" : 'tmp';
    $targetDir = UPLOAD_BASE_DIR . '/' . $subDir;

    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    $targetPath = $targetDir . '/' . $safeName;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        return ['status' => 'error', 'message' => 'Gagal menyimpan file.'];
    }

    $publicUrl = UPLOAD_URL_BASE . '/' . $subDir . '/' . $safeName;

    // If participant_id provided, update participant record
    if ($participantId) {
        $participant = db_query_one(
            "SELECT * FROM participants WHERE id = ? AND registration_id = ? LIMIT 1",
            [$participantId, $reg['id']]
        );
        if (!$participant) {
            // Delete uploaded file
            unlink($targetPath);
            return ['status' => 'error', 'message' => 'Siswa tidak ditemukan.'];
        }

        $column = match ($docType) {
            'foto' => 'foto_url',
            'surat_izin' => 'surat_izin_url',
            'kartu_keluarga' => 'kartu_keluarga_url',
        };

        db_execute(
            "UPDATE participants SET $column = ?, updated_at = NOW() WHERE id = ?",
            [$publicUrl, $participantId]
        );

        log_audit('uploadPendaftaranFile', 'participant', $participantId, $docType, $auth['u'] ?? '', 'pendamping');

        return ['status' => 'success', 'message' => 'Dokumen berhasil diupload.', 'url' => $publicUrl];
    }

    return ['status' => 'success', 'message' => 'File berhasil diupload.', 'url' => $publicUrl];
}

// -------------------------------------------------------------------
// handleDownloadPendaftaranFile - Download dokumen (admin/pendamping)
// Param: path (relatif dari /uploads/)
// -------------------------------------------------------------------
function handle_download_pendaftaran_file(array $data): void
{
    $auth = $data['_auth'] ?? [];
    $role = $auth['r'] ?? '';

    if (!in_array($role, ['admin', 'pendamping'], true)) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    $path = trim($data['path'] ?? '');
    if ($path === '') {
        http_response_code(400);
        echo 'Bad Request';
        exit;
    }

    // Security: prevent path traversal
    $path = str_replace('..', '', $path);
    $fullPath = UPLOAD_BASE_DIR . '/' . $path;

    if (!is_file($fullPath)) {
        http_response_code(404);
        echo 'File not found';
        exit;
    }

    // Verify pendamping owns this file (check if path contains their registration's participants)
    if ($role === 'pendamping') {
        $user = find_user_by_username($auth['u'] ?? '');
        if (!$user) {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }
        $reg = db_query_one("SELECT id FROM registrations WHERE user_id = ? LIMIT 1", [$user['id']]);
        if (!$reg) {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }

        // Check if any participant of this registration has this file URL
        $owned = db_query_one(
            "SELECT 1 FROM participants
             WHERE registration_id = ?
               AND (foto_url LIKE ? OR surat_izin_url LIKE ? OR kartu_keluarga_url LIKE ?)
             LIMIT 1",
            [$reg['id'], '%' . $path, '%' . $path, '%' . $path]
        );
        if (!$owned) {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }
    }

    // Serve file
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $fullPath);
    finfo_close($finfo);

    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . filesize($fullPath));
    header('Content-Disposition: inline; filename="' . basename($fullPath) . '"');
    readfile($fullPath);
    exit;
}

// -------------------------------------------------------------------
// handleDeletePendaftaranFile - Hapus dokumen (pendamping, jika belum diverifikasi)
// Param: participant_id, doc_type
// -------------------------------------------------------------------
function handle_delete_pendaftaran_file(array $data): array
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

    $participantId = trim($data['participant_id'] ?? '');
    $docType = trim($data['doc_type'] ?? '');

    if ($participantId === '' || !in_array($docType, ['foto', 'surat_izin', 'kartu_keluarga'], true)) {
        return ['status' => 'error', 'message' => 'Parameter tidak valid.'];
    }

    $participant = db_query_one(
        "SELECT * FROM participants WHERE id = ? AND registration_id = ? LIMIT 1",
        [$participantId, $reg['id']]
    );
    if (!$participant) {
        return ['status' => 'error', 'message' => 'Siswa tidak ditemukan.'];
    }

    $column = match ($docType) {
        'foto' => 'foto_url',
        'surat_izin' => 'surat_izin_url',
        'kartu_keluarga' => 'kartu_keluarga_url',
    };

    $currentUrl = $participant[$column] ?? '';
    if ($currentUrl) {
        // Delete file from disk
        $relativePath = str_replace(UPLOAD_URL_BASE . '/', '', $currentUrl);
        $fullPath = UPLOAD_BASE_DIR . '/' . $relativePath;
        if (is_file($fullPath)) {
            unlink($fullPath);
        }
    }

    db_execute(
        "UPDATE participants SET $column = NULL, updated_at = NOW() WHERE id = ?",
        [$participantId]
    );

    log_audit('deletePendaftaranFile', 'participant', $participantId, $docType, $auth['u'] ?? '', 'pendamping');

    return ['status' => 'success', 'message' => 'Dokumen dihapus.'];
}