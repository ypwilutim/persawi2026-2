<?php
/**
 * migrate/import_from_gs.php - Import data dari JSON export Apps Script ke MariaDB
 *
 * Usage:
 *   php migrate/import_from_gs.php /path/to/export.json
 *
 * Export JSON format (dari exportAllSheets di code.gs):
 * {
 *   "Config": [[key1, value1], ...],
 *   "Users": [[username, password, role, ...], ...],
 *   "Media": [[id, timestamp, ...], ...],
 *   ...
 * }
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

$exportFile = $argv[1] ?? 'export.json';

if (!is_readable($exportFile)) {
    fwrite(STDERR, "Error: Cannot read $exportFile\n");
    exit(1);
}

$json = file_get_contents($exportFile);
$data = json_decode($json, true);

if (!is_array($data)) {
    fwrite(STDERR, "Error: Invalid JSON in $exportFile\n");
    exit(1);
}

// -------------------------------------------------------------------
// Helper: convert Google Sheets date format to MySQL DATETIME
// -------------------------------------------------------------------
function convert_gs_date(?string $value): ?string
{
    if (empty($value)) return null;
    $trimmed = trim($value);

    // dd/mm/yyyy HH:mm:ss -> yyyy-mm-dd HH:mm:ss
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})\s+(\d{2}):(\d{2}):(\d{2})$/', $trimmed, $m)) {
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[3], $m[2], $m[1], $m[4], $m[5], $m[6]);
    }

    // dd/mm/yyyy -> yyyy-mm-dd
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $trimmed, $m)) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }

    // yyyy-mm-dd HH:mm:ss -> as is
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $trimmed)) {
        return $trimmed;
    }

    // Fallback: null
    return null;
}

// -------------------------------------------------------------------
// Import Config
// -------------------------------------------------------------------
echo "Importing Config...\n";
if (isset($data['Config'])) {
    $rows = $data['Config'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $key = trim($rows[$i][0] ?? '');
        $value = $rows[$i][1] ?? '';
        if ($key === '') continue;

        db_execute(
            "INSERT INTO config (config_key, config_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)",
            [$key, $value]
        );
        $imported++;
    }
    echo "  Config: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import Users
// -------------------------------------------------------------------
echo "Importing Users...\n";
if (isset($data['Users'])) {
    $rows = $data['Users'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $username = trim($row[0] ?? '');
        if ($username === '') continue;

        db_execute(
            "INSERT INTO users (username, password, role, unit, nama, telepon, email,
                                is_active, password_salt, password_hash, password_algo,
                                must_change_password, failed_attempts, locked_until,
                                last_login_at, token_version, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               password=VALUES(password), role=VALUES(role), unit=VALUES(unit),
               nama=VALUES(nama), telepon=VALUES(telepon), email=VALUES(email),
               is_active=VALUES(is_active), password_salt=VALUES(password_salt),
               password_hash=VALUES(password_hash), password_algo=VALUES(password_algo),
               must_change_password=VALUES(must_change_password),
               failed_attempts=VALUES(failed_attempts), locked_until=VALUES(locked_until),
               last_login_at=VALUES(last_login_at), token_version=VALUES(token_version)",
            [
                $username,
                trim($row[1] ?? ''),
                trim($row[2] ?? 'media'),
                trim($row[3] ?? ''),
                trim($row[4] ?? ''),
                trim($row[5] ?? ''),
                trim($row[6] ?? ''),
                convert_gs_bool($row[7] ?? 'TRUE') ? 1 : 0,
                trim($row[8] ?? ''),
                trim($row[9] ?? ''),
                trim($row[10] ?? ''),
                convert_gs_bool($row[11] ?? 'FALSE') ? 1 : 0,
                (int)($row[12] ?? 0),
                convert_gs_date($row[13] ?? null),
                convert_gs_date($row[14] ?? null),
                (int)($row[15] ?? 0),
                convert_gs_date($row[16] ?? null) ?: date('Y-m-d H:i:s'),
            ]
        );
        $imported++;
    }
    echo "  Users: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import Rundown
// -------------------------------------------------------------------
echo "Importing Rundown...\n";
if (isset($data['Rundown'])) {
    $rows = $data['Rundown'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $id = trim($row[0] ?? '');
        if ($id === '') continue;

        // Convert tanggal: "15/12/2026 00:00:00" -> "2026-12-15" (DATE)
        $tanggalRaw = trim($row[1] ?? '');
        $tanggalConverted = convert_gs_date($tanggalRaw);
        if ($tanggalConverted && strlen($tanggalConverted) > 10) {
            $tanggalConverted = substr($tanggalConverted, 0, 10); // Take date part only
        }
        if (!$tanggalConverted) {
            $tanggalConverted = date('Y-m-d');
        }

        // Convert jam: "30/12/1899 07:30:00" -> "07:30:00" (TIME)
        $jamRaw = trim($row[2] ?? '');
        $jamConverted = '00:00:00';
        if (preg_match('/(\d{1,2}):(\d{2}):(\d{2})/', $jamRaw, $jm)) {
            $jamConverted = sprintf('%02d:%s:%s', (int)$jm[1], $jm[2], $jm[3]);
        } elseif (preg_match('/^(\d{2}):(\d{2})$/', $jamRaw, $jm)) {
            $jamConverted = $jm[1] . ':' . $jm[2] . ':00';
        }

        db_execute(
            "INSERT INTO rundown (id, tanggal, jam, judul, kategori, lokasi, keterangan, created_at, updated_at, assigned_units)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               tanggal=VALUES(tanggal), jam=VALUES(jam), judul=VALUES(judul),
               kategori=VALUES(kategori), lokasi=VALUES(lokasi), keterangan=VALUES(keterangan),
               created_at=VALUES(created_at), updated_at=VALUES(updated_at),
               assigned_units=VALUES(assigned_units)",
            [
                $id,
                $tanggalConverted,
                $jamConverted,
                trim($row[3] ?? ''),
                trim($row[4] ?? ''),
                trim($row[5] ?? ''),
                trim($row[6] ?? ''),
                convert_gs_date($row[7] ?? null) ?: date('Y-m-d H:i:s'),
                convert_gs_date($row[8] ?? null),
                trim($row[9] ?? ''),
            ]
        );
        $imported++;
    }
    echo "  Rundown: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import Media
// -------------------------------------------------------------------
echo "Importing Media...\n";
if (isset($data['Media'])) {
    $rows = $data['Media'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $id = trim($row[0] ?? '');
        if ($id === '') continue;

        $storageType = trim($row[11] ?? 'r2') ?: 'r2';
        // Force R2 only after migration
        if ($storageType !== 'r2') {
            $storageType = 'r2';
        }

        db_execute(
            "INSERT INTO media (id, timestamp, unit, uploader, kategori, filename, filetype,
                                drive_url, file_id, keterangan, task_id, storage_type, batch_id,
                                size_bytes, status, review_note, reviewed_by, reviewed_at,
                                deleted_at, deleted_by, updated_at, poster_url, checksum)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               timestamp=VALUES(timestamp), unit=VALUES(unit), uploader=VALUES(uploader),
               kategori=VALUES(kategori), filename=VALUES(filename), filetype=VALUES(filetype),
               drive_url=VALUES(drive_url), file_id=VALUES(file_id), keterangan=VALUES(keterangan),
               task_id=VALUES(task_id), storage_type=VALUES(storage_type), batch_id=VALUES(batch_id),
               size_bytes=VALUES(size_bytes), status=VALUES(status), review_note=VALUES(review_note),
               reviewed_by=VALUES(reviewed_by), reviewed_at=VALUES(reviewed_at),
               deleted_at=VALUES(deleted_at), deleted_by=VALUES(deleted_by), updated_at=VALUES(updated_at),
               poster_url=VALUES(poster_url), checksum=VALUES(checksum)",
            [
                $id,
                convert_gs_date($row[1] ?? null) ?: date('Y-m-d H:i:s'),
                trim($row[2] ?? ''),
                trim($row[3] ?? ''),
                trim($row[4] ?? ''),
                trim($row[5] ?? ''),
                in_array(trim($row[6] ?? 'image'), ['image', 'video'], true) ? trim($row[6]) : 'image',
                trim($row[7] ?? ''),
                trim($row[8] ?? ''),
                trim($row[9] ?? ''),
                trim($row[10] ?? ''),
                $storageType,
                trim($row[12] ?? ''),
                (int)($row[13] ?? 0),
                ($st = trim($row[14] ?? '')) !== '' ? $st : 'published',
                trim($row[15] ?? ''),
                trim($row[16] ?? ''),
                convert_gs_date($row[17] ?? null),
                convert_gs_date($row[18] ?? null),
                trim($row[19] ?? ''),
                convert_gs_date($row[20] ?? null),
                trim($row[21] ?? ''),
                trim($row[22] ?? ''),
            ]
        );
        $imported++;
    }
    echo "  Media: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import TaskProgress
// -------------------------------------------------------------------
echo "Importing TaskProgress...\n";
if (isset($data['TaskProgress'])) {
    $rows = $data['TaskProgress'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $taskId = trim($row[0] ?? '');
        $unit = trim($row[1] ?? '');
        if ($taskId === '' || $unit === '') continue;

        db_execute(
            "INSERT INTO task_progress (task_id, unit, status, completed_at, completed_by, media_id, keterangan)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               status=VALUES(status), completed_at=VALUES(completed_at),
               completed_by=VALUES(completed_by), media_id=VALUES(media_id), keterangan=VALUES(keterangan)",
            [
                $taskId,
                $unit,
                trim($row[2] ?? 'Belum'),
                convert_gs_date($row[3] ?? null),
                trim($row[4] ?? ''),
                trim($row[5] ?? ''),
                trim($row[6] ?? ''),
            ]
        );
        $imported++;
    }
    echo "  TaskProgress: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import AuditLog
// -------------------------------------------------------------------
echo "Importing AuditLog...\n";
if (isset($data['AuditLog'])) {
    $rows = $data['AuditLog'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $action = trim($row[3] ?? '');
        if ($action === '') continue;

        db_execute(
            "INSERT INTO audit_log (timestamp, actor, role, action, entity_type, entity_id, detail)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [
                convert_gs_date($row[0] ?? null) ?: date('Y-m-d H:i:s'),
                trim($row[1] ?? ''),
                trim($row[2] ?? ''),
                $action,
                trim($row[4] ?? ''),
                trim($row[5] ?? ''),
                substr(trim($row[6] ?? ''), 0, 500),
            ]
        );
        $imported++;
    }
    echo "  AuditLog: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import ReminderLog
// -------------------------------------------------------------------
echo "Importing ReminderLog...\n";
if (isset($data['ReminderLog'])) {
    $rows = $data['ReminderLog'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $taskId = trim($row[0] ?? '');
        $unit = trim($row[1] ?? '');
        if ($taskId === '' || $unit === '') continue;

        db_execute(
            "INSERT INTO reminder_log (task_id, unit, email, sent_at, status)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE sent_at = VALUES(sent_at)",
            [
                $taskId,
                $unit,
                trim($row[2] ?? ''),
                convert_gs_date($row[3] ?? null) ?: date('Y-m-d H:i:s'),
                trim($row[4] ?? 'sent'),
            ]
        );
        $imported++;
    }
    echo "  ReminderLog: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import AlbumStats
// -------------------------------------------------------------------
echo "Importing AlbumStats...\n";
if (isset($data['AlbumStats'])) {
    $rows = $data['AlbumStats'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $batchId = trim($row[0] ?? '');
        if ($batchId === '') continue;

        db_execute(
            "INSERT INTO album_stats (batch_id, likes, comments, views, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               likes=VALUES(likes), comments=VALUES(comments), views=VALUES(views), updated_at=VALUES(updated_at)",
            [
                $batchId,
                (int)($row[1] ?? 0),
                (int)($row[2] ?? 0),
                (int)($row[3] ?? 0),
                convert_gs_date($row[4] ?? null) ?: date('Y-m-d H:i:s'),
            ]
        );
        $imported++;
    }
    echo "  AlbumStats: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import Likes
// -------------------------------------------------------------------
echo "Importing Likes...\n";
if (isset($data['Likes'])) {
    $rows = $data['Likes'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $batchId = trim($row[0] ?? '');
        $visitorId = trim($row[1] ?? '');
        if ($batchId === '' || $visitorId === '') continue;

        db_execute(
            "INSERT INTO likes (batch_id, visitor_id, created_at)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE created_at = VALUES(created_at)",
            [
                $batchId,
                $visitorId,
                convert_gs_date($row[2] ?? null) ?: date('Y-m-d H:i:s'),
            ]
        );
        $imported++;
    }
    echo "  Likes: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import Comments
// -------------------------------------------------------------------
echo "Importing Comments...\n";
if (isset($data['Comments'])) {
    $rows = $data['Comments'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $id = trim($row[0] ?? '');
        if ($id === '') continue;

        db_execute(
            "INSERT INTO comments (id, batch_id, item_id, visitor_id, name, text, created_at, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               batch_id=VALUES(batch_id), item_id=VALUES(item_id),
               visitor_id=VALUES(visitor_id), name=VALUES(name), text=VALUES(text),
               created_at=VALUES(created_at), status=VALUES(status)",
            [
                $id,
                trim($row[1] ?? ''),
                trim($row[2] ?? ''),
                trim($row[3] ?? ''),
                mb_substr(trim($row[4] ?? ''), 0, 40),
                mb_substr(trim($row[5] ?? ''), 0, 500),
                convert_gs_date($row[6] ?? null) ?: date('Y-m-d H:i:s'),
                trim($row[7] ?? 'published'),
            ]
        );
        $imported++;
    }
    echo "  Comments: $imported rows imported.\n";
}

// -------------------------------------------------------------------
// Import Views
// -------------------------------------------------------------------
echo "Importing Views...\n";
if (isset($data['Views'])) {
    $rows = $data['Views'];
    $imported = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        $batchId = trim($row[0] ?? '');
        $visitorId = trim($row[1] ?? '');
        if ($batchId === '' || $visitorId === '') continue;

        db_execute(
            "INSERT INTO views (batch_id, visitor_id, created_at)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE created_at = VALUES(created_at)",
            [
                $batchId,
                $visitorId,
                convert_gs_date($row[2] ?? null) ?: date('Y-m-d H:i:s'),
            ]
        );
        $imported++;
    }
    echo "  Views: $imported rows imported.\n";
}

echo "\nImport complete!\n";

// -------------------------------------------------------------------
// Helper: convert Google Sheets boolean string to PHP bool
// -------------------------------------------------------------------
function convert_gs_bool(string $value): bool
{
    $val = strtolower(trim($value));
    return !in_array($val, ['false', '0', 'no'], true);
}