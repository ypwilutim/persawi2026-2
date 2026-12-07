<?php
/**
 * handlers/admin.php - Handler untuk operasi admin (moderasi, trash, config, dll)
 * Port dari code.gs: handleSoftDeleteMedia, handleRestoreMedia, handlePurgeMedia,
 * handleUpdateMedia, handleSetMediaStatus, handleGetAuditLog, handleUpdateConfig,
 * handleRunReminders, handleBackfillMediaSizes
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../r2.php';
require_once __DIR__ . '/../handlers/progress.php';

// -------------------------------------------------------------------
// handleSoftDeleteMedia - Pindahkan media ke Trash
// Param: id
// -------------------------------------------------------------------
function handle_soft_delete_media(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $id = trim($data['id'] ?? '');

    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID media tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM media WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Data media tidak ditemukan.'];
    }

    $unit = $row['unit'];
    if (($auth['r'] ?? '') !== 'admin' && ($auth['un'] ?? '') !== $unit) {
        return ['status' => 'error', 'message' => 'Tidak diizinkan menghapus data unit lain.'];
    }

    $now = date('Y-m-d H:i:s');
    db_execute(
        "UPDATE media SET deleted_at = ?, deleted_by = ?, updated_at = ? WHERE id = ?",
        [$now, $auth['u'] ?? 'media', $now, $id]
    );

    $taskId = $row['task_id'];
    if ($taskId) {
        recalculate_task_progress($taskId, $unit);
    }

    log_audit('softDeleteMedia', 'media', $id, $unit . ' / ' . $row['filename'], $auth['u'] ?? '', $auth['r'] ?? '');

    return ['status' => 'success', 'message' => 'Dokumentasi dipindahkan ke Trash.'];
}

// -------------------------------------------------------------------
// handleRestoreMedia - Pulihkan media dari Trash
// Param: id
// -------------------------------------------------------------------
function handle_restore_media(array $data): array
{
    $id = trim($data['id'] ?? '');
    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID media tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM media WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Data media tidak ditemukan.'];
    }

    $now = date('Y-m-d H:i:s');
    db_execute(
        "UPDATE media SET deleted_at = NULL, deleted_by = '', updated_at = ? WHERE id = ?",
        [$now, $id]
    );

    $taskId = $row['task_id'];
    if ($taskId) {
        recalculate_task_progress($taskId, $row['unit']);
    }

    log_audit('restoreMedia', 'media', $id, $row['filename'], 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Dokumentasi dipulihkan.'];
}

// -------------------------------------------------------------------
// handlePurgeMedia - Hapus permanen media + file dari R2
// Param: id
// -------------------------------------------------------------------
function handle_purge_media(array $data): array
{
    $id = trim($data['id'] ?? '');
    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID media tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM media WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Data media tidak ditemukan.'];
    }

    $taskId = $row['task_id'];
    $unit = $row['unit'];
    $filename = $row['filename'];
    $storageType = trim($row['storage_type'] ?? 'r2');
    $fileKey = trim($row['file_id'] ?? ''); // For R2, file_id stores the key

    // Delete file from R2
    if ($storageType === 'r2' && $fileKey) {
        $deleted = r2_delete_object($fileKey);
        if (!$deleted) {
            return ['status' => 'error', 'message' => 'Gagal menghapus file dari R2.'];
        }
    }

    // Delete from DB
    db_execute("DELETE FROM media WHERE id = ?", [$id]);

    if ($taskId) {
        recalculate_task_progress($taskId, $unit);
    }

    log_audit('purgeMedia', 'media', $id, $unit . ' / ' . $filename, 'system', 'admin');

    return ['status' => 'success', 'message' => 'Data dihapus permanen'];
}

// -------------------------------------------------------------------
// handleUpdateMedia - Update metadata media
// Param: id, kategori, keterangan, task_id
// -------------------------------------------------------------------
function handle_update_media(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $id = trim($data['id'] ?? '');

    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID media tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM media WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Data media tidak ditemukan.'];
    }

    $unit = $row['unit'];
    if (($auth['r'] ?? '') !== 'admin' && ($auth['un'] ?? '') !== $unit) {
        return ['status' => 'error', 'message' => 'Tidak diizinkan mengubah data unit lain.'];
    }

    $oldTaskId = trim($row['task_id'] ?? '');
    $oldKategori = trim($row['kategori'] ?? '');
    $oldKeterangan = trim($row['keterangan'] ?? '');
    $status = normalize_media_status($row['status'] ?? 'published');
    $deletedAt = trim($row['deleted_at'] ?? '');
    $fileId = trim($row['file_id'] ?? ''); // R2 key
    $uploader = $row['uploader'];

    $newKeterangan = trim($data['keterangan'] ?? $oldKeterangan);
    $newKategori = trim($data['kategori'] ?? $oldKategori) ?: $oldKategori;
    $newTaskId = trim($data['task_id'] ?? $oldTaskId);

    if ($newTaskId) {
        $task = db_query_one("SELECT id FROM rundown WHERE id = ? LIMIT 1", [$newTaskId]);
        if (!$task) {
            return ['status' => 'error', 'message' => 'Tugas rundown tidak ditemukan.'];
        }
    }

    $now = date('Y-m-d H:i:s');
    db_execute(
        "UPDATE media SET kategori = ?, keterangan = ?, task_id = ?, updated_at = ? WHERE id = ?",
        [$newKategori, $newKeterangan, $newTaskId, $now, $id]
    );

    if ($oldTaskId && $oldTaskId !== $newTaskId) {
        recalculate_task_progress($oldTaskId, $unit);
    }
    if ($newTaskId && $newTaskId !== $oldTaskId && $deletedAt === '' && $status === 'published') {
        mark_task_complete($newTaskId, $unit, $uploader, $fileId, $newKeterangan);
    }

    log_audit('updateMedia', 'media', $id, 'keterangan=' . $newKeterangan . ', task=' . $newTaskId, $auth['u'] ?? '', $auth['r'] ?? '');

    return ['status' => 'success', 'message' => 'Dokumentasi diperbarui.'];
}

// -------------------------------------------------------------------
// handleSetMediaStatus - Set status media ( moderasi)
// Param: id, status, note
// -------------------------------------------------------------------
function handle_set_media_status(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $id = trim($data['id'] ?? '');
    $status = normalize_media_status($data['status'] ?? '');
    $note = trim($data['note'] ?? '');

    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID media tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM media WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Data media tidak ditemukan.'];
    }

    $now = date('Y-m-d H:i:s');
    db_execute(
        "UPDATE media SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?",
        [$status, $note, $auth['u'] ?? 'admin', $now, $now, $id]
    );

    $taskId = $row['task_id'];
    $unit = $row['unit'];
    if ($taskId) {
        recalculate_task_progress($taskId, $unit);
        if ($status === 'published' && empty($row['deleted_at'])) {
            mark_task_complete($taskId, $unit, $row['uploader'], $row['file_id'], $row['keterangan']);
        }
    }

    log_audit('setMediaStatus', 'media', $id, $status . ($note ? ' - ' . $note : ''), $auth['u'] ?? 'admin', $auth['r'] ?? 'admin');

    return ['status' => 'success', 'message' => 'Status dokumentasi diperbarui: ' . $status];
}

// -------------------------------------------------------------------
// handleGetAuditLog - Ambil audit log
// Param: action (filter), actor (filter), limit
// -------------------------------------------------------------------
function handle_get_audit_log(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (empty($auth)) {
        return ['status' => 'error', 'message' => 'Tidak diizinkan.'];
    }

    $action = strtolower(trim($data['action'] ?? ''));
    $actor = strtolower(trim($data['actor'] ?? ''));
    $limit = min(1000, max(1, (int)($data['limit'] ?? 200)));

    $where = [];
    $params = [];

    if ($action) {
        $where[] = "LOWER(action) LIKE ?";
        $params[] = '%' . $action . '%';
    }
    if ($actor) {
        $where[] = "LOWER(actor) LIKE ?";
        $params[] = '%' . $actor . '%';
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $sql = "SELECT * FROM audit_log $whereClause ORDER BY timestamp DESC LIMIT $limit";
    $rows = db_query($sql, $params);

    $out = [];
    foreach ($rows as $row) {
        $out[] = [
            'timestamp'  => $row['timestamp'],
            'actor'      => $row['actor'],
            'role'       => $row['role'],
            'action'     => $row['action'],
            'entity_type' => $row['entity_type'],
            'entity_id'  => $row['entity_id'],
            'detail'     => $row['detail'],
        ];
    }

    return ['status' => 'success', 'data' => $out];
}

// -------------------------------------------------------------------
// handleUpdateConfig - Update konfigurasi (admin)
// Param: configs (object key-value)
// -------------------------------------------------------------------
function handle_update_config(array $data): array
{
    $configs = $data['configs'] ?? [];
    if (!is_array($configs)) {
        $configs = [];
    }

    $validKeys = [
        'FOLDER_ID', 'EVENT_NAME', 'EVENT_SUBTITLE', 'EVENT_SLOGAN', 'SEKOLAH',
        'MAX_FILE_MB', 'MAX_R2_MB', 'FORCE_R2_ALL', 'GALLERY_PAGE_SIZE',
        'DEFAULT_MEDIA_STATUS', 'ENABLE_MODERATION', 'REMINDER_ENABLED',
        'REMINDER_HOURS_BEFORE', 'STORAGE_QUOTA_MB_PER_UNIT',
        'AUTH_ITERATIONS', 'AUTH_MAX_ATTEMPTS', 'AUTH_LOCK_MINUTES', 'ENABLE_PWA',
    ];

    $updates = [];
    foreach ($configs as $key => $value) {
        if (in_array($key, $validKeys, true)) {
            $updates[$key] = trim((string)$value);
        }
    }

    // Validate
    if (isset($updates['MAX_FILE_MB'])) {
        $maxMb = (int)$updates['MAX_FILE_MB'];
        if ($maxMb < 1 || $maxMb > 25) {
            return ['status' => 'error', 'message' => 'Maksimal ukuran file harus antara 1 dan 25 MB.'];
        }
        $updates['MAX_FILE_MB'] = (string)$maxMb;
    }

    if (isset($updates['MAX_R2_MB'])) {
        $maxR2Mb = (int)$updates['MAX_R2_MB'];
        if ($maxR2Mb < 1 || $maxR2Mb > 5120) {
            return ['status' => 'error', 'message' => 'Maksimal ukuran R2 harus antara 1 dan 5120 MB.'];
        }
        $updates['MAX_R2_MB'] = (string)$maxR2Mb;
    }

    if (isset($updates['DEFAULT_MEDIA_STATUS'])) {
        if (!in_array($updates['DEFAULT_MEDIA_STATUS'], ['published', 'pending', 'rejected', 'draft'], true)) {
            return ['status' => 'error', 'message' => 'Status default tidak valid.'];
        }
    }

    if (isset($updates['GALLERY_PAGE_SIZE'])) {
        $pageSize = (int)$updates['GALLERY_PAGE_SIZE'];
        if ($pageSize < 1 || $pageSize > 200) {
            return ['status' => 'error', 'message' => 'Ukuran halaman galeri harus 1-200.'];
        }
        $updates['GALLERY_PAGE_SIZE'] = (string)$pageSize;
    }

    if (isset($updates['REMINDER_HOURS_BEFORE'])) {
        $hours = (int)$updates['REMINDER_HOURS_BEFORE'];
        if ($hours < 1 || $hours > 72) {
            return ['status' => 'error', 'message' => 'Reminder harus 1-72 jam sebelum tugas.'];
        }
        $updates['REMINDER_HOURS_BEFORE'] = (string)$hours;
    }

    if (isset($updates['AUTH_ITERATIONS'])) {
        $iterations = (int)$updates['AUTH_ITERATIONS'];
        if ($iterations < 1000 || $iterations > 50000) {
            return ['status' => 'error', 'message' => 'AUTH_ITERATIONS harus 1000-50000.'];
        }
        $updates['AUTH_ITERATIONS'] = (string)$iterations;
    }

    if (isset($updates['AUTH_MAX_ATTEMPTS'])) {
        $attempts = (int)$updates['AUTH_MAX_ATTEMPTS'];
        if ($attempts < 1 || $attempts > 20) {
            return ['status' => 'error', 'message' => 'AUTH_MAX_ATTEMPTS harus 1-20.'];
        }
        $updates['AUTH_MAX_ATTEMPTS'] = (string)$attempts;
    }

    if (isset($updates['AUTH_LOCK_MINUTES'])) {
        $lockMinutes = (int)$updates['AUTH_LOCK_MINUTES'];
        if ($lockMinutes < 1 || $lockMinutes > 1440) {
            return ['status' => 'error', 'message' => 'AUTH_LOCK_MINUTES harus 1-1440.'];
        }
        $updates['AUTH_LOCK_MINUTES'] = (string)$lockMinutes;
    }

    // Boolean fields
    $boolKeys = ['ENABLE_MODERATION', 'REMINDER_ENABLED', 'ENABLE_PWA', 'FORCE_R2_ALL'];
    foreach ($boolKeys as $key) {
        if (isset($updates[$key])) {
            $val = strtolower($updates[$key]);
            if (!in_array($val, ['true', 'false'], true)) {
                throw new RuntimeException($key . ' harus true atau false.');
            }
        }
    }

    // Apply updates
    foreach ($updates as $key => $value) {
        db_execute(
            "INSERT INTO config (config_key, config_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_at = NOW()",
            [$key, $value]
        );
    }

    log_audit('updateConfig', 'config', '', implode(',', array_keys($updates)), 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Konfigurasi diperbarui'];
}

// -------------------------------------------------------------------
// handleRunReminders - Trigger reminder check (admin)
// -------------------------------------------------------------------
function handle_run_reminders(array $data): array
{
    $result = check_and_send_reminders();
    return ['status' => 'success', 'message' => 'Reminder dijalankan.', 'result' => $result];
}

// -------------------------------------------------------------------
// handleBackfillMediaSizes - Backfill size_bytes untuk media yang 0
// Param: limit
// -------------------------------------------------------------------
function handle_backfill_media_sizes(array $data): array
{
    $limit = min(500, max(1, (int)($data['limit'] ?? 100)));
    $processed = 0;

    $rows = db_query(
        "SELECT id, drive_url, storage_type FROM media WHERE size_bytes = 0 LIMIT $limit"
    );

    foreach ($rows as $row) {
        $size = 0;
        $storageType = $row['storage_type'] ?? 'r2';
        $url = $row['drive_url'] ?? ''; // R2 public URL stored here

        if ($storageType === 'r2' && $url) {
            // Try to get size from Content-Range header
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_NOBODY, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Range: bytes=0-0']);
            curl_exec($ch);
            $headerSize = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
            curl_close($ch);
            if ($headerSize > 0) {
                $size = (int)$headerSize;
            }
        }

        if ($size > 0) {
            db_execute("UPDATE media SET size_bytes = ? WHERE id = ?", [$size, $row['id']]);
            $processed++;
        }
    }

    log_audit('backfillMediaSizes', 'media', '', 'processed=' . $processed, 'admin', 'admin');

    return ['status' => 'success', 'message' => 'Backfill selesai.', 'processed' => $processed];
}

// -------------------------------------------------------------------
// Helper: check and send reminders
// -------------------------------------------------------------------
function check_and_send_reminders(): array
{
    $config = get_app_config();
    if (strtolower($config['REMINDER_ENABLED'] ?? '') !== 'true') {
        return ['sent' => 0, 'skipped' => 0, 'reason' => 'REMINDER_ENABLED=false'];
    }

    $hoursBefore = (int)($config['REMINDER_HOURS_BEFORE'] ?? 12) ?: 12;
    $now = time();
    $windowEnd = $now + ($hoursBefore * 3600);

    // Get tasks
    $tasks = handle_get_rundown()['data'];

    // Get units
    $units = array_column(
        db_query("SELECT DISTINCT unit FROM users WHERE role = 'media' AND unit != ''"),
        'unit'
    );

    // Get progress
    $progressRows = db_query("SELECT task_id, unit, status FROM task_progress");
    $progress = [];
    foreach ($progressRows as $row) {
        $taskId = $row['task_id'];
        $unit = $row['unit'];
        if (!isset($progress[$taskId])) {
            $progress[$taskId] = [];
        }
        $progress[$taskId][$unit] = $row['status'];
    }

    // Get users by role
    $userRows = db_query("SELECT role, unit, nama, email, is_active FROM users WHERE is_active = 1 AND email != ''");
    $mediaUsers = [];
    $adminUsers = [];
    foreach ($userRows as $u) {
        $entry = ['unit' => $u['unit'], 'nama' => $u['nama'], 'email' => $u['email']];
        if ($u['role'] === 'media') {
            $mediaUsers[] = $entry;
        } elseif ($u['role'] === 'admin') {
            $adminUsers[] = $entry;
        }
    }

    // Get already sent reminders
    $reminderRows = db_query("SELECT task_id, unit FROM reminder_log");
    $alreadySent = [];
    foreach ($reminderRows as $r) {
        $alreadySent[$r['task_id'] . '|' . $r['unit']] = true;
    }

    $sent = 0;
    $skipped = 0;
    $adminSummary = [];

    foreach ($tasks as $task) {
        $due = parse_task_date($task['tanggal'], $task['jam']);
        if (!$due || $due < $now || $due > $windowEnd) {
            continue;
        }

        $assigned = $task['assigned_units'];
        if (empty($assigned)) {
            $assigned = $units;
        }
        $assigned = array_values(array_filter($assigned, fn($u) => in_array($u, $units, true)));

        $incomplete = [];
        foreach ($assigned as $unit) {
            if (isset($progress[$task['id']][$unit]) && $progress[$task['id']][$unit] === 'Selesai') {
                continue;
            }
            $incomplete[] = $unit;

            $key = $task['id'] . '|' . $unit;
            if (isset($alreadySent[$key])) {
                $skipped++;
                continue;
            }

            $recipients = array_filter($mediaUsers, fn($u) => $u['unit'] === $unit);
            if (empty($recipients)) {
                $skipped++;
                continue;
            }

            foreach ($recipients as $user) {
                try {
                    send_email(
                        $user['email'],
                        '[PERSAWI] Pengingat tugas media: ' . $task['judul'],
                        'Halo ' . $user['nama'] . ",\n\n" +
                        'Tugas media "' . $task['judul'] . '" dijadwalkan pada ' . $task['tanggal'] . ' ' . $task['jam'] . ".\n" +
                        'Unit: ' . $unit . "\n" +
                        'Segera unggah dokumentasi melalui media.html.\n\n' +
                        'Terima kasih.'
                    );
                    db_insert(
                        "INSERT INTO reminder_log (task_id, unit, email, sent_at, status) VALUES (?, ?, ?, NOW(), 'sent')
                         ON DUPLICATE KEY UPDATE sent_at = NOW()",
                        [$task['id'], $unit, $user['email']]
                    );
                    $alreadySent[$key] = true;
                    $sent++;
                } catch (Throwable $e) {
                    $skipped++;
                }
            }
        }

        if (!empty($incomplete)) {
            $adminSummary[] = $task['tanggal'] . ' ' . $task['jam'] . ' - ' . $task['judul'] . ': ' . implode(', ', $incomplete);
        }
    }

    // Send admin summary
    if (!empty($adminSummary) && !empty($adminUsers)) {
        $body = "Unit yang belum menyelesaikan tugas segera:\n\n" . implode("\n", $adminSummary);
        foreach ($adminUsers as $admin) {
            try {
                send_email(
                    $admin['email'],
                    '[PERSAWI] Ringkasan tugas media belum selesai',
                    $body
                );
            } catch (Throwable $e) {
                // ignore
            }
        }
    }

    return ['sent' => $sent, 'skipped' => $skipped, 'tasks' => count($adminSummary)];
}

// -------------------------------------------------------------------
// Helper: parse task date
// -------------------------------------------------------------------
function parse_task_date(string $tanggal, string $jam): ?int
{
    $date = trim($tanggal);
    $time = trim($jam ?: '00:00');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return null;
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $time)) {
        return null;
    }
    $parsed = strtotime($date . ' ' . $time . ':00');
    return $parsed === false ? null : $parsed;
}

// -------------------------------------------------------------------
// Helper: send email (PHP mail() atau SMTP)
// -------------------------------------------------------------------
function send_email(string $to, string $subject, string $body): bool
{
    $headers = [
        'From' => 'noreply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'),
        'Content-Type' => 'text/plain; charset=UTF-8',
    ];
    return mail($to, $subject, $body, implode("\r\n", array_map(
        fn($k, $v) => "$k: $v",
        array_keys($headers),
        array_values($headers)
    )));
}