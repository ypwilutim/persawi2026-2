<?php
/**
 * handlers/stats.php - Handler untuk statistik dan album stats
 * Port dari code.gs: handleGetStats, handleGetAlbumStats
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleGetStats - Statistik media untuk admin
// Param: token (via _auth)
// -------------------------------------------------------------------
function handle_get_stats(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (empty($auth)) {
        return ['status' => 'error', 'message' => 'Tidak diizinkan.'];
    }

    // Published media only, not deleted
    $rows = db_query(
        "SELECT timestamp, unit, kategori, filetype, storage_type, size_bytes
         FROM media
         WHERE deleted_at IS NULL AND status = 'published'"
    );

    $items = [];
    $perDay = [];
    $perUnit = [];
    $perKategori = [];
    $storageR2 = 0;
    $storageDrive = 0; // deprecated, always 0 now

    foreach ($rows as $row) {
        $item = [
            'timestamp'    => $row['timestamp'],
            'unit'         => $row['unit'],
            'kategori'     => $row['kategori'],
            'filetype'     => $row['filetype'],
            'storage_type' => $row['storage_type'] ?? 'r2',
            'size_bytes'   => (int)($row['size_bytes'] ?? 0),
        ];
        $items[] = $item;

        $day = timestamp_date_key($item['timestamp']);
        if ($day) {
            $perDay[$day] = ($perDay[$day] ?? 0) + 1;
        }
        if ($item['unit']) {
            $perUnit[$item['unit']] = ($perUnit[$item['unit']] ?? 0) + 1;
        }
        if ($item['kategori']) {
            $perKategori[$item['kategori']] = ($perKategori[$item['kategori']] ?? 0) + 1;
        }
        if ($item['storage_type'] === 'r2') {
            $storageR2 += $item['size_bytes'];
        } else {
            $storageDrive += $item['size_bytes'];
        }
    }

    return [
        'status'  => 'success',
        'summary' => [
            'total'         => count($items),
            'foto'          => count(array_filter($items, fn($i) => $i['filetype'] !== 'video')),
            'video'         => count(array_filter($items, fn($i) => $i['filetype'] === 'video')),
            'units'         => count(array_unique(array_column($items, 'unit'))),
            'storage_drive' => $storageDrive,
            'storage_r2'    => $storageR2,
        ],
        'per_day'      => $perDay,
        'per_unit'     => $perUnit,
        'per_kategori' => $perKategori,
    ];
}

// -------------------------------------------------------------------
// handleGetAlbumStats - Ambil statistik album (likes, comments, views)
// Param: visitor_id (opsional)
// -------------------------------------------------------------------
function handle_get_album_stats(array $data): array
{
    $visitorId = normalize_visitor_id($data['visitor_id'] ?? '');

    // Get all album stats
    $rows = db_query("SELECT * FROM album_stats");
    $out = [];
    foreach ($rows as $row) {
        $batchId = trim($row['batch_id']);
        if ($batchId === '') {
            continue;
        }
        $out[$batchId] = [
            'likes'    => (int)($row['likes'] ?? 0),
            'comments' => (int)($row['comments'] ?? 0),
            'views'    => (int)($row['views'] ?? 0),
            'liked'    => false,
            'viewed'   => false,
        ];
    }

    // If visitor_id provided, check liked/viewed
    if ($visitorId) {
        $likes = db_query("SELECT batch_id FROM likes WHERE visitor_id = ?", [$visitorId]);
        foreach ($likes as $like) {
            $batchId = $like['batch_id'];
            if (isset($out[$batchId])) {
                $out[$batchId]['liked'] = true;
            }
        }

        $views = db_query("SELECT batch_id FROM views WHERE visitor_id = ?", [$visitorId]);
        foreach ($views as $view) {
            $batchId = $view['batch_id'];
            if (isset($out[$batchId])) {
                $out[$batchId]['viewed'] = true;
            }
        }
    }

    return ['status' => 'success', 'data' => $out];
}

// -------------------------------------------------------------------
// handleGetComments - Ambil komentar untuk album
// Param: batch_id, limit, all (admin), token (via _auth)
// -------------------------------------------------------------------
function handle_get_comments(array $data): array
{
    $batchId = trim($data['batch_id'] ?? '');
    $limit = min(500, max(1, (int)($data['limit'] ?? 100)));
    $token = trim($data['token'] ?? '');
    $admin = verify_token($token, ['admin']);
    $all = $admin && ($data['all'] ?? '') === 'true';

    if ($batchId === '' && !$all) {
        return ['status' => 'success', 'data' => []];
    }

    $where = [];
    $params = [];

    if ($batchId) {
        $where[] = "batch_id = ?";
        $params[] = $batchId;
    }
    if (!$admin) {
        $where[] = "status = 'published'";
    }

    $whereClause = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

    $sql = "SELECT * FROM comments $whereClause ORDER BY created_at DESC LIMIT $limit";
    $rows = db_query($sql, $params);

    $out = [];
    foreach ($rows as $row) {
        $status = trim($row['status'] ?? 'published');
        if (!$admin && $status !== 'published') {
            continue;
        }
        $out[] = [
            'id'         => $row['id'],
            'batch_id'   => $row['batch_id'],
            'item_id'    => $row['item_id'],
            'name'       => $row['name'],
            'text'       => $row['text'],
            'created_at' => $row['created_at'],
            'status'     => $status,
        ];
    }

    return ['status' => 'success', 'data' => $out];
}

// -------------------------------------------------------------------
// handleDeleteComment - Hapus komentar (admin)
// Param: id
// -------------------------------------------------------------------
function handle_delete_comment(array $data): array
{
    $auth = $data['_auth'] ?? [];
    $id = trim($data['id'] ?? '');

    if ($id === '') {
        return ['status' => 'error', 'message' => 'ID komentar tidak valid.'];
    }

    $row = db_query_one("SELECT * FROM comments WHERE id = ? LIMIT 1", [$id]);
    if (!$row) {
        return ['status' => 'error', 'message' => 'Komentar tidak ditemukan.'];
    }

    db_execute("DELETE FROM comments WHERE id = ?", [$id]);

    // Decrement album stats
    $batchId = $row['batch_id'];
    if ($batchId) {
        db_execute(
            "UPDATE album_stats SET comments = GREATEST(comments - 1, 0), updated_at = NOW() WHERE batch_id = ?",
            [$batchId]
        );
    }

    log_audit('deleteComment', 'comment', $id, $batchId, $auth['u'] ?? 'admin', $auth['r'] ?? 'admin');

    return ['status' => 'success', 'message' => 'Komentar dihapus.'];
}

// -------------------------------------------------------------------
// Helper: normalize visitor ID
// -------------------------------------------------------------------
function normalize_visitor_id(string $value): string
{
    $id = substr(trim($value), 0, 64);
    return preg_match('/^[A-Za-z0-9_-]+$/', $id) ? $id : '';
}

// -------------------------------------------------------------------
// Helper: get album stat counts
// -------------------------------------------------------------------
function get_album_stat_counts(string $batchId): array
{
    $row = db_query_one("SELECT likes, comments, views FROM album_stats WHERE batch_id = ? LIMIT 1", [$batchId]);
    return [
        'likes'    => (int)($row['likes'] ?? 0),
        'comments' => (int)($row['comments'] ?? 0),
        'views'    => (int)($row['views'] ?? 0),
    ];
}

// -------------------------------------------------------------------
// Helper: increment album stat
// -------------------------------------------------------------------
function increment_album_stat(string $batchId, string $field, int $delta): void
{
    $validFields = ['likes', 'comments', 'views'];
    if (!in_array($field, $validFields, true)) {
        return;
    }

    // Ensure row exists
    db_execute(
        "INSERT INTO album_stats (batch_id, likes, comments, views, updated_at)
         VALUES (?, 0, 0, 0, NOW())
         ON DUPLICATE KEY UPDATE updated_at = NOW()",
        [$batchId]
    );

    // Increment
    $safeField = $field; // already validated
    $sql = "UPDATE album_stats SET $safeField = GREATEST($safeField + ?, 0), updated_at = NOW() WHERE batch_id = ?";
    db_execute($sql, [$delta, $batchId]);
}

// -------------------------------------------------------------------
// Helper: check if album exists
// -------------------------------------------------------------------
function album_exists(string $batchId): bool
{
    $row = db_query_one("SELECT 1 FROM media WHERE batch_id = ? LIMIT 1", [$batchId]);
    if ($row) {
        return true;
    }
    // Check single- prefixed (single media)
    $singleId = 'single-' . $batchId;
    $row = db_query_one("SELECT 1 FROM media WHERE id = ? LIMIT 1", [$singleId]);
    return (bool)$row;
}