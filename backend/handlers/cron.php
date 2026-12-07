<?php
/**
 * handlers/cron.php - CLI script untuk cron job
 * Menjalankan: check_and_send_reminders(), purge_old_trash()
 *
 * Usage:
 *   php handlers/cron.php reminders
 *   php handlers/cron.php purge
 *   php handlers/cron.php all
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../r2.php';
require_once __DIR__ . '/../handlers/admin.php';
require_once __DIR__ . '/../handlers/progress.php';

$command = $argv[1] ?? 'all';

switch ($command) {
    case 'reminders':
        $result = check_and_send_reminders();
        echo "Reminders: sent={$result['sent']}, skipped={$result['skipped']}, tasks=" . count($result['tasks'] ?? []) . "\n";
        break;

    case 'purge':
        purge_old_trash();
        echo "Trash purge completed.\n";
        break;

    case 'all':
    default:
        $r = check_and_send_reminders();
        echo "Reminders: sent={$r['sent']}, skipped={$r['skipped']}, tasks=" . count($r['tasks'] ?? []) . "\n";
        purge_old_trash();
        echo "Trash purge completed.\n";
        break;
}

/**
 * Purge trash older than N days
 * Currently deletes media with deleted_at older than 30 days
 */
function purge_old_trash(): void
{
    $days = 30; // Configurable
    $threshold = date('Y-m-d H:i:s', strtotime("-$days days"));

    $rows = db_query(
        "SELECT id, file_id, storage_type FROM media WHERE deleted_at IS NOT NULL AND deleted_at < ?",
        [$threshold]
    );

    $purged = 0;
    foreach ($rows as $row) {
        $storageType = $row['storage_type'] ?? 'r2';
        $fileKey = $row['file_id'] ?? '';

        if ($storageType === 'r2' && $fileKey) {
            r2_delete_object($fileKey);
        }

        db_execute("DELETE FROM media WHERE id = ?", [$row['id']]);
        $purged++;
    }

    if ($purged > 0) {
        log_audit('purgeTrash', 'media', '', "purged $purged items older than $days days", 'system', 'admin');
        echo "Purged $purged items from trash (older than $days days).\n";
    }
}