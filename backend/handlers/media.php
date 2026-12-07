<?php
/**
 * handlers/media.php - Handler untuk operasi media (galeri, upload, R2)
 * Port dari code.gs: handleGetMedia, handleGetUploadUrl, handleCompleteR2Upload, handleUpload
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../r2.php';

// -------------------------------------------------------------------
// Helper: normalize media status
// -------------------------------------------------------------------
function normalize_media_status(string $value): string
{
    $valid = ['published', 'pending', 'rejected', 'draft'];
    $status = strtolower(trim($value));
    return in_array($status, $valid, true) ? $status : 'published';
}

// -------------------------------------------------------------------
// Helper: parse date key dari timestamp string
// Format didukung: "dd/mm/yyyy HH:mm:ss" atau "yyyy-mm-dd HH:mm:ss"
// -------------------------------------------------------------------
function timestamp_date_key(string $value): string
{
    $text = trim($value);
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $text, $m)) {
        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m)) {
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }
    return '';
}

// -------------------------------------------------------------------
// handleGetMedia - Galeri publik + admin
// Param: status, unit, kategori, task_id, q, date_from, date_to, limit, offset, include_deleted
// -------------------------------------------------------------------
function handle_get_media(array $data): array
{
    $filterUnit = trim($data['unit'] ?? '');
    $filterKategori = trim($data['kategori'] ?? '');
    $filterTaskId = trim($data['task_id'] ?? '');
    $filterStatus = trim($data['status'] ?? '');
    $includeDeleted = ($data['include_deleted'] ?? '') === 'true';
    $query = strtolower(trim($data['q'] ?? ''));
    $dateFrom = trim($data['date_from'] ?? '');
    $dateTo = trim($data['date_to'] ?? '');

    // Build WHERE
    $where = [];
    $params = [];

    if (!$includeDeleted) {
        $where[] = "m.deleted_at IS NULL";
    }

    if ($filterStatus && $filterStatus !== 'all') {
        $status = normalize_media_status($filterStatus);
        $where[] = "m.status = ?";
        $params[] = $status;
    }

    if ($filterUnit) {
        $where[] = "m.unit = ?";
        $params[] = $filterUnit;
    }

    if ($filterKategori) {
        $where[] = "m.kategori = ?";
        $params[] = $filterKategori;
    }

    if ($filterTaskId) {
        $where[] = "m.task_id = ?";
        $params[] = $filterTaskId;
    }

    if ($query) {
        $where[] = "(m.filename LIKE ? OR m.keterangan LIKE ? OR m.uploader LIKE ? OR m.unit LIKE ? OR m.kategori LIKE ?)";
        $q = "%" . $query . "%";
        array_push($params, $q, $q, $q, $q, $q);
    }

    // Date filter
    if ($dateFrom || $dateTo) {
        // Kita perlu filter berdasarkan timestamp (yang disimpan sebagai DATETIME)
        // Code.gs pakai string comparison karena format dd/mm/yyyy
        // Di MariaDB kita bisa pakai DATE(m.timestamp)
        if ($dateFrom) {
            $where[] = "DATE(m.timestamp) >= ?";
            $params[] = $dateFrom;
        }
        if ($dateTo) {
            $where[] = "DATE(m.timestamp) <= ?";
            $params[] = $dateTo;
        }
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    // Join rundown untuk task_judul dan task_schedule
    $sql = "SELECT m.*,
                   r.judul AS task_judul,
                   CONCAT(r.tanggal, ' ', r.jam) AS task_schedule
            FROM media m
            LEFT JOIN rundown r ON m.task_id = r.id
            $whereClause
            ORDER BY m.timestamp DESC";

    // Pagination
    $offset = max(0, (int)($data['offset'] ?? 0));
    $limit = (int)($data['limit'] ?? 0);

    // Count total (untuk stats)
    $countSql = "SELECT COUNT(*) AS total FROM media m $whereClause";
    $total = (int)db_query_one($countSql, $params)['total'];

    // Stats
    $statsSql = "SELECT
                   COUNT(*) AS total,
                   SUM(CASE WHEN m.filetype != 'video' THEN 1 ELSE 0 END) AS foto,
                   SUM(CASE WHEN m.filetype = 'video' THEN 1 ELSE 0 END) AS video,
                   COUNT(DISTINCT m.unit) AS units,
                   SUM(CASE WHEN m.status = 'published' THEN 1 ELSE 0 END) AS published,
                   SUM(CASE WHEN m.status = 'pending' THEN 1 ELSE 0 END) AS pending,
                   COALESCE(SUM(m.size_bytes), 0) AS storage_bytes
                 FROM media m $whereClause";
    $stats = db_query_one($statsSql, $params);

    // Fetch rows
    if ($limit > 0) {
        $sql .= " LIMIT $limit OFFSET $offset";
    }
    $rows = db_query($sql, $params);

    // Transform rows
    $data_out = [];
    foreach ($rows as $row) {
        $deletedAt = $row['deleted_at'] ?? '';
        $status = normalize_media_status($row['status'] ?? '');
        $batchId = trim($row['batch_id'] ?? '');
        if ($batchId === '') {
            $batchId = 'single-' . $row['id'];
        }

        $data_out[] = [
            'id'           => $row['id'],
            'timestamp'    => $row['timestamp'],
            'unit'         => $row['unit'],
            'uploader'     => $row['uploader'],
            'kategori'     => $row['kategori'],
            'filename'     => $row['filename'],
            'filetype'     => $row['filetype'],
            'drive_url'    => $row['drive_url'] ?? '',
            'file_id'      => $row['file_id'] ?? '',
            'keterangan'   => $row['keterangan'] ?? '',
            'task_id'      => $row['task_id'] ?? '',
            'storage_type' => trim($row['storage_type'] ?? 'r2'),
            'batch_id'     => $batchId,
            'size_bytes'   => (int)($row['size_bytes'] ?? 0),
            'status'       => $status,
            'review_note'  => $row['review_note'] ?? '',
            'reviewed_by'  => $row['reviewed_by'] ?? '',
            'reviewed_at'  => $row['reviewed_at'] ?? '',
            'deleted_at'   => $deletedAt ?? '',
            'deleted_by'   => $row['deleted_by'] ?? '',
            'updated_at'   => $row['updated_at'] ?? '',
            'poster_url'   => $row['poster_url'] ?? '',
            'checksum'     => $row['checksum'] ?? '',
            'task_judul'   => $row['task_judul'] ?? '',
            'task_schedule' => $row['task_schedule'] ?? '',
        ];
    }

    $page = array_slice($data_out, 0, $limit > 0 ? $limit : null);
    $hasMore = ($offset + count($page)) < $total;

    return [
        'status'   => 'success',
        'data'     => $page,
        'total'    => $total,
        'has_more' => $hasMore,
        'stats'    => [
            'total'         => (int)($stats['total'] ?? 0),
            'foto'          => (int)($stats['foto'] ?? 0),
            'video'         => (int)($stats['video'] ?? 0),
            'units'         => (int)($stats['units'] ?? 0),
            'published'     => (int)($stats['published'] ?? 0),
            'pending'       => (int)($stats['pending'] ?? 0),
            'storage_bytes' => (int)($stats['storage_bytes'] ?? 0),
        ],
    ];
}

// -------------------------------------------------------------------
// handleGetUploadUrl - Generate presigned PUT URL untuk R2
// Param: filename, mimeType, size (bytes)
// -------------------------------------------------------------------
function handle_get_upload_url(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $config = get_app_config();
    $maxMb = parse_max_r2_mb($config['MAX_R2_MB'] ?? '2048');

    $filename = sanitize_filename($data['filename'] ?? 'file');
    $mimeType = trim($data['mimeType'] ?? 'application/octet-stream');
    $size = (int)($data['size'] ?? 0);

    if (!preg_match('/^(image|video)\//', $mimeType)) {
        return ['status' => 'error', 'message' => 'Tipe file harus gambar atau video.'];
    }
    if ($size <= 0) {
        return ['status' => 'error', 'message' => 'Ukuran file tidak valid.'];
    }
    if ($size > $maxMb * 1024 * 1024) {
        return ['status' => 'error', 'message' => 'Ukuran file melebihi batas ' . $maxMb . 'MB.'];
    }

    // Quota check
    $quotaMb = (int)($config['STORAGE_QUOTA_MB_PER_UNIT'] ?? 0);
    if ($quotaMb > 0) {
        $unit = $auth['un'] ?? '';
        $currentBytes = get_unit_storage_bytes($unit);
        if ($currentBytes + $size > $quotaMb * 1024 * 1024) {
            return ['status' => 'error', 'message' => 'Kuota penyimpanan unit ' . $quotaMb . 'MB sudah terlampaui.'];
        }
    }

    $unit = $auth['un'] ?? '';
    if ($unit === '') {
        return ['status' => 'error', 'message' => 'Unit pengguna tidak ditemukan.'];
    }

    $slug = r2_unit_slug($unit);
    $key = r2_key_for($unit, $filename);

    try {
        $signed = r2_presign('PUT', $key, 'PutObject');
    } catch (Throwable $e) {
        return ['status' => 'error', 'message' => 'Gagal membuat URL upload: ' . $e->getMessage()];
    }

    $config_r2 = get_r2_config();

    return [
        'status'     => 'success',
        'uploadUrl'  => $signed['url'],
        'key'        => $key,
        'publicUrl'  => $config_r2['publicBase'] . '/' . $key,
    ];
}

// -------------------------------------------------------------------
// handleCompleteR2Upload - Verifikasi dan simpan metadata
// Param: key, publicUrl, mimeType, size, filename, keterangan, task_id, batch_id, checksum, poster_url
// -------------------------------------------------------------------
function handle_complete_r2_upload(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $config = get_app_config();
    $maxMb = parse_max_r2_mb($config['MAX_R2_MB'] ?? '2048');

    $key = trim($data['key'] ?? '');
    $publicUrl = trim($data['publicUrl'] ?? '');
    $mimeType = trim($data['mimeType'] ?? 'application/octet-stream');
    $size = (int)($data['size'] ?? 0);

    if ($key === '' || $publicUrl === '') {
        return ['status' => 'error', 'message' => 'Key atau URL file tidak valid.'];
    }
    if (!preg_match('#^https://#i', $publicUrl)) {
        return ['status' => 'error', 'message' => 'URL file harus HTTPS.'];
    }

    $unit = $auth['un'] ?? '';
    if ($unit === '') {
        return ['status' => 'error', 'message' => 'Unit pengguna tidak ditemukan.'];
    }

    $unitSlug = r2_unit_slug($unit);
    if (!str_starts_with($key, $unitSlug . '/')) {
        return ['status' => 'error', 'message' => 'Key file tidak sesuai unit pengguna.'];
    }
    if (!str_ends_with(parse_url($publicUrl, PHP_URL_PATH) ?: '', '/' . $key)) {
        return ['status' => 'error', 'message' => 'URL file tidak sesuai key.'];
    }
    if ($size <= 0) {
        return ['status' => 'error', 'message' => 'Ukuran file tidak valid.'];
    }
    if ($size > $maxMb * 1024 * 1024) {
        return ['status' => 'error', 'message' => 'Ukuran file melebihi batas ' . $maxMb . 'MB.'];
    }

    // Quota check
    $quotaMb = (int)($config['STORAGE_QUOTA_MB_PER_UNIT'] ?? 0);
    if ($quotaMb > 0) {
        $currentBytes = get_unit_storage_bytes($unit);
        if ($currentBytes + $size > $quotaMb * 1024 * 1024) {
            r2_delete_object($key);
            return ['status' => 'error', 'message' => 'Kuota penyimpanan unit ' . $quotaMb . 'MB sudah terlampaui.'];
        }
    }

    // Verify object exists in R2
    if (!r2_verify_object($publicUrl)) {
        return ['status' => 'error', 'message' => 'File tidak dapat diverifikasi di penyimpanan.'];
    }

    $taskId = trim($data['task_id'] ?? '');
    if ($taskId) {
        $task = db_query_one("SELECT id, judul FROM rundown WHERE id = ? LIMIT 1", [$taskId]);
        if (!$task) {
            return ['status' => 'error', 'message' => 'Tugas rundown tidak ditemukan.'];
        }
    }

    $uploader = $auth['n'] ?? ($data['uploader'] ?? '');
    $kategori = $task ? ($task['kategori'] ?? 'Candid_Lainnya') : trim($data['kategori'] ?? 'Candid_Lainnya');
    if ($kategori === '') {
        $kategori = 'Candid_Lainnya';
    }
    $keterangan = trim($data['keterangan'] ?? '');
    $filename = sanitize_filename($data['filename'] ?? $key);
    $batchId = trim($data['batch_id'] ?? '');
    if ($batchId === '') {
        $batchId = 'BATCH-' . time() . '-' . mt_rand(1, 999);
    }
    $filetype = str_starts_with($mimeType, 'video/') ? 'video' : 'image';
    $status = normalize_media_status($config['DEFAULT_MEDIA_STATUS'] ?? 'published');
    $checksum = trim($data['checksum'] ?? '');
    $posterUrl = trim($data['poster_url'] ?? '');

    $id = 'MED-' . time() . '-' . mt_rand(1, 999);
    $timestamp = date('Y-m-d H:i:s');

    db_insert(
        "INSERT INTO media (id, timestamp, unit, uploader, kategori, filename, filetype, drive_url,
                            file_id, keterangan, task_id, storage_type, batch_id, size_bytes, status,
                            review_note, reviewed_by, reviewed_at, deleted_at, deleted_by, updated_at,
                            poster_url, checksum)
         VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, '', ?, ?, 'r2', ?, ?, ?, '', '', '', '', '', ?, ?, ?)",
        [
            $id, $unit, $uploader, $kategori, $filename, $filetype, $publicUrl, $keterangan,
            $taskId, $batchId, $size, $status, $timestamp, $posterUrl, $checksum,
        ]
    );

    if ($taskId && $status === 'published') {
        mark_task_complete($taskId, $unit, $uploader, $key, $keterangan);
    }

    log_audit('upload', 'media', $id, $unit . ' / ' . $filename . ' (r2)', $auth['u'] ?? '', $auth['r'] ?? '');

    return ['status' => 'success', 'message' => 'Berhasil diunggah!', 'url' => $publicUrl];
}

// -------------------------------------------------------------------
// Helper: parse max R2 MB
// -------------------------------------------------------------------
function parse_max_r2_mb(string $value): int
{
    $maxMb = (int)$value;
    if ($maxMb < 1) return 2048;
    return min($maxMb, 5120);
}

// -------------------------------------------------------------------
// Helper: get unit storage bytes (sum of size_bytes for unit, excluding deleted)
// -------------------------------------------------------------------
function get_unit_storage_bytes(string $unit): int
{
    $row = db_query_one(
        "SELECT COALESCE(SUM(size_bytes), 0) AS total FROM media WHERE unit = ? AND deleted_at IS NULL",
        [$unit]
    );
    return (int)($row['total'] ?? 0);
}

// -------------------------------------------------------------------
// Local Storage Configuration
// -------------------------------------------------------------------
define('MEDIA_UPLOAD_BASE_DIR', __DIR__ . '/../../../persawi_uploads/media');
define('MEDIA_UPLOAD_URL_BASE', '/uploads/media');
define('MEDIA_MAX_FILE_SIZE_MB', 2048);
define('MEDIA_ALLOWED_MIME_PREFIX', ['image/', 'video/']);

// -------------------------------------------------------------------
// handleLocalUpload - Upload langsung ke server (multipart/form-data)
// -------------------------------------------------------------------
function handle_local_upload(array $data, array $files = []): array
{
    $auth = $data['_auth'] ?? [];
    $config = get_app_config();
    
    $file = null;
    foreach ($files as $f) {
        if (isset($f['error']) && $f['error'] === UPLOAD_ERR_OK) {
            $file = $f;
            break;
        }
    }
    if (!$file) {
        return ['status' => 'error', 'message' => 'File tidak ditemukan.'];
    }

    $maxBytes = MEDIA_MAX_FILE_SIZE_MB * 1024 * 1024;
    if ($file['size'] > $maxBytes) {
        return ['status' => 'error', 'message' => 'Ukuran file maksimal ' . MEDIA_MAX_FILE_SIZE_MB . 'MB.'];
    }

    // Validate MIME
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    $allowed = false;
    foreach (MEDIA_ALLOWED_MIME_PREFIX as $prefix) {
        if (str_starts_with($mimeType, $prefix)) {
            $allowed = true;
            break;
        }
    }
    if (!$allowed) {
        return ['status' => 'error', 'message' => 'Hanya gambar dan video yang diizinkan.'];
    }

    // Quota check
    $quotaMb = (int)($config['STORAGE_QUOTA_MB_PER_UNIT'] ?? 0);
    if ($quotaMb > 0) {
        $unit = $auth['un'] ?? '';
        $currentBytes = get_unit_storage_bytes($unit);
        if ($currentBytes + $file['size'] > $quotaMb * 1024 * 1024) {
            return ['status' => 'error', 'message' => 'Kuota penyimpanan unit ' . $quotaMb . 'MB sudah terlampaui.'];
        }
    }

    // Generate safe filename
    $originalName = $file['name'];
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $safeName = bin2hex(random_bytes(8)) . '.' . $ext;

    // Subdirectory per unit/date
    $unit = $auth['un'] ?? '';
    $unitSlug = r2_unit_slug($unit);
    $dateDir = date('Y/m/d');
    $targetDir = MEDIA_UPLOAD_BASE_DIR . '/' . $unitSlug . '/' . $dateDir;
    
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    $targetPath = $targetDir . '/' . $safeName;
    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        return ['status' => 'error', 'message' => 'Gagal menyimpan file.'];
    }

    $publicUrl = MEDIA_UPLOAD_URL_BASE . '/' . $unitSlug . '/' . $dateDir . '/' . $safeName;
    $relativePath = $unitSlug . '/' . $dateDir . '/' . $safeName;

    // Save metadata to DB (storage_type = 'local')
    $taskId = trim($data['task_id'] ?? '');
    $kategori = trim($data['kategori'] ?? 'Candid_Lainnya');
    $keterangan = trim($data['keterangan'] ?? '');
    $batchId = trim($data['batch_id'] ?? 'BATCH-' . time() . '-' . mt_rand(1, 999));
    $filetype = str_starts_with($mimeType, 'video/') ? 'video' : 'image';
    $status = normalize_media_status($config['DEFAULT_MEDIA_STATUS'] ?? 'published');
    $posterUrl = trim($data['poster_url'] ?? '');
    $checksum = trim($data['checksum'] ?? '');

    $id = 'MED-' . time() . '-' . mt_rand(1, 999);
    
    db_insert(
        "INSERT INTO media (id, timestamp, unit, uploader, kategori, filename, filetype, drive_url,
                            file_id, keterangan, task_id, storage_type, batch_id, size_bytes, status,
                            review_note, reviewed_by, reviewed_at, deleted_at, deleted_by, updated_at,
                            poster_url, checksum)
         VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, 'local', ?, ?, ?, '', '', '', '', '', ?, ?, ?)",
        [
            $id, $unit, $auth['n'] ?? '', $kategori, $originalName, $filetype, $publicUrl,
            $relativePath, $keterangan, $taskId, $batchId, $file['size'], $status,
            date('Y-m-d H:i:s'), $posterUrl, $checksum,
        ]
    );

    if ($taskId && $status === 'published') {
        mark_task_complete($taskId, $unit, $auth['n'] ?? '', $relativePath, $keterangan);
    }

    log_audit('upload', 'media', $id, $unit . ' / ' . $originalName . ' (local)', $auth['u'] ?? '', $auth['r'] ?? '');

    return ['status' => 'success', 'message' => 'Berhasil diunggah!', 'url' => $publicUrl];
}