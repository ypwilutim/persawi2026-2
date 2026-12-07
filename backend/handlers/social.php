<?php
/**
 * handlers/social.php - Handler untuk like, comment, view (publik)
 * Port dari code.gs: handleLikeAlbum, handleUnlikeAlbum, handleAddComment, handleTrackView
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../handlers/stats.php';

// -------------------------------------------------------------------
// handleLikeAlbum - Like album
// Param: batch_id, visitor_id
// -------------------------------------------------------------------
function handle_like_album(array $data): array
{
    $batchId = trim($data['batch_id'] ?? '');
    $visitorId = normalize_visitor_id($data['visitor_id'] ?? '');

    if ($batchId === '') {
        return ['status' => 'error', 'message' => 'Album tidak valid.'];
    }
    if ($visitorId === '') {
        return ['status' => 'error', 'message' => 'Visitor tidak valid.'];
    }
    if (!album_exists($batchId)) {
        return ['status' => 'error', 'message' => 'Album tidak ditemukan.'];
    }

    // Check if already liked
    $existing = db_query_one("SELECT 1 FROM likes WHERE batch_id = ? AND visitor_id = ? LIMIT 1", [$batchId, $visitorId]);
    if (!$existing) {
        db_execute(
            "INSERT INTO likes (batch_id, visitor_id, created_at) VALUES (?, ?, NOW())",
            [$batchId, $visitorId]
        );
        increment_album_stat($batchId, 'likes', 1);
    }

    $stats = get_album_stat_counts($batchId);
    return [
        'status'   => 'success',
        'likes'    => $stats['likes'],
        'comments' => $stats['comments'],
        'views'    => $stats['views'],
        'liked'    => true,
    ];
}

// -------------------------------------------------------------------
// handleUnlikeAlbum - Unlike album
// Param: batch_id, visitor_id
// -------------------------------------------------------------------
function handle_unlike_album(array $data): array
{
    $batchId = trim($data['batch_id'] ?? '');
    $visitorId = normalize_visitor_id($data['visitor_id'] ?? '');

    if ($batchId === '') {
        return ['status' => 'error', 'message' => 'Album tidak valid.'];
    }
    if ($visitorId === '') {
        return ['status' => 'error', 'message' => 'Visitor tidak valid.'];
    }
    if (!album_exists($batchId)) {
        return ['status' => 'error', 'message' => 'Album tidak ditemukan.'];
    }

    $deleted = db_execute("DELETE FROM likes WHERE batch_id = ? AND visitor_id = ?", [$batchId, $visitorId]);
    if ($deleted > 0) {
        increment_album_stat($batchId, 'likes', -1);
    }

    $stats = get_album_stat_counts($batchId);
    return [
        'status'   => 'success',
        'likes'    => $stats['likes'],
        'comments' => $stats['comments'],
        'views'    => $stats['views'],
        'liked'    => false,
    ];
}

// -------------------------------------------------------------------
// handleAddComment - Tambah komentar
// Param: batch_id, visitor_id, name, text, item_id (opsional)
// -------------------------------------------------------------------
function handle_add_comment(array $data): array
{
    $batchId = trim($data['batch_id'] ?? '');
    $visitorId = normalize_visitor_id($data['visitor_id'] ?? '');
    $name = trim($data['name'] ?? '');
    $text = trim($data['text'] ?? '');
    $itemId = trim($data['item_id'] ?? $batchId);

    if ($batchId === '') {
        return ['status' => 'error', 'message' => 'Album tidak valid.'];
    }
    if ($visitorId === '') {
        return ['status' => 'error', 'message' => 'Visitor tidak valid.'];
    }
    if (!album_exists($batchId)) {
        return ['status' => 'error', 'message' => 'Album tidak ditemukan.'];
    }
    if (mb_strlen($name) < 2) {
        return ['status' => 'error', 'message' => 'Nama minimal 2 karakter.'];
    }
    if (mb_strlen($text) < 2) {
        return ['status' => 'error', 'message' => 'Komentar minimal 2 karakter.'];
    }

    // Rate limit: 30 detik per visitor
    $lastComment = db_query_one(
        "SELECT created_at FROM comments WHERE visitor_id = ? ORDER BY created_at DESC LIMIT 1",
        [$visitorId]
    );
    if ($lastComment && $lastComment['created_at']) {
        $lastTs = strtotime($lastComment['created_at']);
        if (time() - $lastTs < 30) {
            return ['status' => 'error', 'message' => 'Tunggu 30 detik sebelum mengirim komentar lagi.'];
        }
    }

    $id = 'CMT-' . time() . '-' . mt_rand(1, 999);
    $createdAt = date('Y-m-d H:i:s');
    $name = mb_substr($name, 0, 40);
    $text = mb_substr($text, 0, 500);

    db_insert(
        "INSERT INTO comments (id, batch_id, item_id, visitor_id, name, text, created_at, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'published')",
        [$id, $batchId, $itemId, $visitorId, $name, $text, $createdAt]
    );

    increment_album_stat($batchId, 'comments', 1);

    $stats = get_album_stat_counts($batchId);

    return [
        'status'   => 'success',
        'comment'  => [
            'id'         => $id,
            'batch_id'   => $batchId,
            'item_id'    => $itemId,
            'name'       => $name,
            'text'       => $text,
            'created_at' => $createdAt,
            'status'     => 'published',
        ],
        'likes'    => $stats['likes'],
        'comments' => $stats['comments'],
        'views'    => $stats['views'],
    ];
}

// -------------------------------------------------------------------
// handleTrackView - Track view album
// Param: batch_id, visitor_id
// -------------------------------------------------------------------
function handle_track_view(array $data): array
{
    $batchId = trim($data['batch_id'] ?? '');
    $visitorId = normalize_visitor_id($data['visitor_id'] ?? '');

    if ($batchId === '') {
        return ['status' => 'error', 'message' => 'Album tidak valid.'];
    }
    if ($visitorId === '') {
        return ['status' => 'error', 'message' => 'Visitor tidak valid.'];
    }
    if (!album_exists($batchId)) {
        return ['status' => 'error', 'message' => 'Album tidak ditemukan.'];
    }

    // Check if already viewed
    $existing = db_query_one("SELECT 1 FROM views WHERE batch_id = ? AND visitor_id = ? LIMIT 1", [$batchId, $visitorId]);
    if (!$existing) {
        db_execute(
            "INSERT INTO views (batch_id, visitor_id, created_at) VALUES (?, ?, NOW())",
            [$batchId, $visitorId]
        );
        increment_album_stat($batchId, 'views', 1);
    }

    $stats = get_album_stat_counts($batchId);
    return [
        'status'   => 'success',
        'likes'    => $stats['likes'],
        'comments' => $stats['comments'],
        'views'    => $stats['views'],
        'viewed'   => true,
    ];
}