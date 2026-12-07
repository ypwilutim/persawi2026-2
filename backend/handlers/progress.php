<?php
/**
 * handlers/progress.php - Handler untuk progress tugas
 * Port dari code.gs: handleGetMyProgress, handleGetTaskProgress
 */

declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

// -------------------------------------------------------------------
// handleGetMyProgress - Progress tugas untuk unit user login
// Param: token (via _auth)
// -------------------------------------------------------------------
function handle_get_my_progress(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (empty($auth)) {
        return ['status' => 'error', 'message' => 'Tidak diizinkan.'];
    }

    $unit = $auth['un'] ?? '';
    if ($unit === '') {
        return ['status' => 'error', 'message' => 'Unit pengguna tidak ditemukan.'];
    }

    // Get all tasks
    $tasks = handle_get_rundown()['data'];

    // Filter tasks by unit assignment
    $filteredTasks = [];
    foreach ($tasks as $task) {
        $assigned = $task['assigned_units'];
        if (empty($assigned) || in_array($unit, $assigned, true)) {
            $filteredTasks[] = $task;
        }
    }

    // Get progress for this unit
    $progressRows = db_query("SELECT * FROM task_progress WHERE unit = ?", [$unit]);
    $progressMap = [];
    foreach ($progressRows as $row) {
        $progressMap[$row['task_id']] = [
            'task_id'     => $row['task_id'],
            'unit'        => $row['unit'],
            'status'      => $row['status'],
            'completed_at' => $row['completed_at'] ?? '',
            'completed_by' => $row['completed_by'] ?? '',
            'media_id'    => $row['media_id'] ?? '',
            'keterangan'  => $row['keterangan'] ?? '',
        ];
    }

    // Merge
    $data = [];
    foreach ($filteredTasks as $task) {
        $row = $progressMap[$task['id']] ?? null;
        $data[] = array_merge($task, [
            'status'      => $row ? $row['status'] : 'Belum',
            'completed_at' => $row ? $row['completed_at'] : '',
            'media_id'    => $row ? $row['media_id'] : '',
        ]);
    }

    $completed = count(array_filter($data, fn($t) => $t['status'] === 'Selesai'));
    $total = count($data);
    $percent = $total > 0 ? round(($completed / $total) * 100) : 0;

    return [
        'status'  => 'success',
        'data'    => $data,
        'summary' => [
            'unit'      => $unit,
            'total'     => $total,
            'completed' => $completed,
            'percent'   => $percent,
        ],
    ];
}

// -------------------------------------------------------------------
// handleGetTaskProgress - Progress semua tugas untuk admin
// Param: token (via _auth)
// -------------------------------------------------------------------
function handle_get_task_progress(array $data): array
{
    $auth = $data['_auth'] ?? [];
    if (empty($auth)) {
        return ['status' => 'error', 'message' => 'Tidak diizinkan.'];
    }

    $tasks = handle_get_rundown()['data'];

    // Get all units from users
    $units = db_query("SELECT DISTINCT unit FROM users WHERE role = 'media' AND unit != ''");
    $unitList = array_column($units, 'unit');

    // Get all progress
    $progressRows = db_query("SELECT task_id, unit, status FROM task_progress WHERE status = 'Selesai'");
    $completedMap = [];
    foreach ($progressRows as $row) {
        $taskId = $row['task_id'];
        $unit = $row['unit'];
        if (!in_array($unit, $unitList, true)) {
            continue;
        }
        if (!isset($completedMap[$taskId])) {
            $completedMap[$taskId] = [];
        }
        $completedMap[$taskId][$unit] = true;
    }

    $data = [];
    foreach ($tasks as $task) {
        $assigned = $task['assigned_units'];
        if (empty($assigned)) {
            $assigned = $unitList;
        }
        // Filter assigned to valid units only
        $assigned = array_values(array_filter($assigned, fn($u) => in_array($u, $unitList, true)));

        $completedUnits = 0;
        if (isset($completedMap[$task['id']])) {
            foreach ($completedMap[$task['id']] as $u) {
                if (in_array($u, $assigned, true)) {
                    $completedUnits++;
                }
            }
        }

        $totalUnits = count($assigned);
        $percent = $totalUnits > 0 ? round(($completedUnits / $totalUnits) * 100) : 0;

        $data[] = array_merge($task, [
            'completed_units' => $completedUnits,
            'total_units'     => $totalUnits,
            'percent'         => $percent,
        ]);
    }

    $totalAssignments = 0;
    $totalCompleted = 0;
    foreach ($data as $t) {
        $totalAssignments += $t['total_units'];
        $totalCompleted += $t['completed_units'];
    }
    $percent = $totalAssignments > 0 ? round(($totalCompleted / $totalAssignments) * 100) : 0;

    return [
        'status'  => 'success',
        'data'    => $data,
        'summary' => [
            'total_tasks'       => count($tasks),
            'total_units'       => count($unitList),
            'total_assignments' => $totalAssignments,
            'total_completed'   => $totalCompleted,
            'percent'           => $percent,
        ],
    ];
}

// -------------------------------------------------------------------
// Helper: mark task complete
// Called from media handlers when upload with task_id is published
// -------------------------------------------------------------------
function mark_task_complete(string $taskId, string $unit, string $uploader, string $mediaId, string $keterangan): void
{
    $completedAt = date('Y-m-d H:i:s');

    // Check if progress row exists
    $existing = db_query_one(
        "SELECT id FROM task_progress WHERE task_id = ? AND unit = ? LIMIT 1",
        [$taskId, $unit]
    );

    if ($existing) {
        db_execute(
            "UPDATE task_progress SET status='Selesai', completed_at=?, completed_by=?, media_id=?, keterangan=? WHERE task_id=? AND unit=?",
            [$completedAt, $uploader, $mediaId, $keterangan, $taskId, $unit]
        );
    } else {
        db_insert(
            "INSERT INTO task_progress (task_id, unit, status, completed_at, completed_by, media_id, keterangan)
             VALUES (?, ?, 'Selesai', ?, ?, ?, ?)",
            [$taskId, $unit, $completedAt, $uploader, $mediaId, $keterangan]
        );
    }
}

// -------------------------------------------------------------------
// Helper: recalculate task progress
// Called when media is deleted, restored, or status changed
// -------------------------------------------------------------------
function recalculate_task_progress(string $taskId, string $unit): void
{
    // Find latest published media for this task+unit that is not deleted
    $latestMedia = db_query_one(
        "SELECT id, file_id, uploader, keterangan
         FROM media
         WHERE task_id = ? AND unit = ? AND deleted_at IS NULL AND status = 'published'
         ORDER BY timestamp DESC LIMIT 1",
        [$taskId, $unit]
    );

    // Check if progress row exists
    $existing = db_query_one(
        "SELECT id FROM task_progress WHERE task_id = ? AND unit = ? LIMIT 1",
        [$taskId, $unit]
    );

    if ($latestMedia) {
        if ($existing) {
            db_execute(
                "UPDATE task_progress SET media_id=?, completed_by=?, keterangan=? WHERE task_id=? AND unit=?",
                [$latestMedia['file_id'], $latestMedia['uploader'], $latestMedia['keterangan'], $taskId, $unit]
            );
        } else {
            db_insert(
                "INSERT INTO task_progress (task_id, unit, status, completed_at, completed_by, media_id, keterangan)
                 VALUES (?, ?, 'Selesai', NOW(), ?, ?, ?)",
                [$taskId, $unit, $latestMedia['uploader'], $latestMedia['file_id'], $latestMedia['keterangan']]
            );
        }
    } else {
        // No published media, delete progress
        if ($existing) {
            db_execute("DELETE FROM task_progress WHERE task_id = ? AND unit = ?", [$taskId, $unit]);
        }
    }
}