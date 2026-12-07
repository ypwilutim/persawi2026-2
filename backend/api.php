<?php
/**
 * api.php - Main API Router
 * Menangani semua request dari frontend (public.html, media.html, admin.html, login.html, register.html)
 *
 * Format request:
 * - GET:  ?action=xxx&param1=val1&param2=val2
 * - POST: JSON body { action: "xxx", param1: "val1", ... }
 *
 * Format response (sama dengan code.gs):
 * - Success: { status: "success", ...data }
 * - Error:   { status: "error", message: "..." }
 *
 * @see code.gs untuk reference implementation
 */

declare(strict_types=1);

// -------------------------------------------------------------------
// Headers & error handling
// -------------------------------------------------------------------
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Suppress warnings/notices in production
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// -------------------------------------------------------------------
// Include dependencies
// -------------------------------------------------------------------
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/r2.php';
require_once __DIR__ . '/acl.php';
require_once __DIR__ . '/handlers/media.php';
require_once __DIR__ . '/handlers/rundown.php';
require_once __DIR__ . '/handlers/users.php';
require_once __DIR__ . '/handlers/progress.php';
require_once __DIR__ . '/handlers/stats.php';
require_once __DIR__ . '/handlers/social.php';
require_once __DIR__ . '/handlers/admin.php';
require_once __DIR__ . '/handlers/registration.php';
require_once __DIR__ . '/handlers/participants.php';
require_once __DIR__ . '/handlers/competitions.php';
require_once __DIR__ . '/handlers/teams.php';
require_once __DIR__ . '/handlers/scores.php';
require_once __DIR__ . '/handlers/files.php';

// -------------------------------------------------------------------
// Parse input
// -------------------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'];

$data = [];
if ($method === 'POST') {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    // Multipart form-data (file upload)
    if (str_contains($contentType, 'multipart/form-data')) {
        $data = $_POST;
    } else {
        // JSON body
        $raw = file_get_contents('php://input');
        if ($raw) {
            $tmp = json_decode($raw, true);
            if (is_array($tmp)) {
                $data = $tmp;
            }
        }
    }
}

// Merge GET params
foreach ($_GET as $k => $v) {
    if (!isset($data[$k]) || $data[$k] === '' || $data[$k] === null) {
        $data[$k] = $v;
    }
}

$action = trim($data['action'] ?? '');

if ($action === '') {
    api_response(['status' => 'error', 'message' => 'Aksi tidak ditentukan.']);
}

// -------------------------------------------------------------------
// Public actions (no auth)
// -------------------------------------------------------------------
$publicActions = [
    'ping',
    'getConfig',
    'getMedia',
    'getRundown',
    'getAlbumStats',
    'getComments',
    'likeAlbum',
    'unlikeAlbum',
    'addComment',
    'trackView',
    'login',
    'registerMedia',
    'registerKontingen',
    'getCompetitions',
    'getCompetitionSchedule',
];

if (in_array($action, $publicActions, true)) {
    $result = dispatch_public_action($action, $data);
    api_response($result);
}

// downloadPendaftaranFile is special: streams file, not JSON
if ($action === 'downloadPendaftaranFile') {
    $token = trim($data['token'] ?? '');
    $auth = verify_token($token, ['admin', 'pendamping']);
    if ($auth === null) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }
    $data['_auth'] = $auth;
    handle_download_pendaftaran_file($data);
    exit; // handle_download_pendaftaran_file calls readfile() + exit
}

// verifySession is special: token in query/POST, not in protected list
if ($action === 'verifySession') {
    $token = trim($data['token'] ?? '');
    $result = handle_verify_session($token);
    api_response($result);
}

// -------------------------------------------------------------------
// Protected actions (require token)
// -------------------------------------------------------------------
$allowedRoles = acl_get_roles($action);
if ($allowedRoles === null) {
    // Unknown action
    api_response(['status' => 'error', 'message' => 'Aksi tidak dikenal: ' . $action]);
}

$token = trim($data['token'] ?? '');
$auth = verify_token($token, $allowedRoles);

if ($auth === null) {
    api_response(['status' => 'error', 'message' => 'Sesi berakhir atau tidak valid. Silakan login kembali.']);
}

// Attach auth to data
$data['_auth'] = $auth;

// -------------------------------------------------------------------
// Write actions: wrap in transaction
// -------------------------------------------------------------------
if (acl_is_write($action)) {
    db_begin();
    try {
        $result = dispatch_protected_action($action, $data);
        db_commit();
        api_response($result);
    } catch (Throwable $e) {
        db_rollback();
        error_log("Transaction failed for action=$action: " . $e->getMessage());
        api_response(['status' => 'error', 'message' => 'Terjadi kesalahan server. Silakan coba lagi.']);
    }
} else {
    $result = dispatch_protected_action($action, $data);
    api_response($result);
}

// -------------------------------------------------------------------
// Dispatch functions
// -------------------------------------------------------------------
function dispatch_public_action(string $action, array $data): array
{
    switch ($action) {
        case 'ping':
            return ['status' => 'ok', 'version' => '2026-11-17-php-r1', 'build' => 'php'];

        case 'getConfig':
            return handle_get_config();

        case 'getMedia':
            return handle_get_media($data);

        case 'getRundown':
            return handle_get_rundown();

        case 'getAlbumStats':
            return handle_get_album_stats($data);

        case 'getComments':
            return handle_get_comments($data);

        case 'likeAlbum':
            return handle_like_album($data);

        case 'unlikeAlbum':
            return handle_unlike_album($data);

        case 'addComment':
            return handle_add_comment($data);

        case 'trackView':
            return handle_track_view($data);

        case 'login':
            return handle_login($data);

        case 'registerMedia':
            return handle_register_media($data);

        case 'registerKontingen':
            return handle_register_kontingen($data);

        case 'getCompetitions':
            return handle_get_competitions($data);

        case 'getCompetitionSchedule':
            return handle_get_competition_schedule($data);

        default:
            return ['status' => 'error', 'message' => 'Aksi tidak dikenal.'];
    }
}

function dispatch_protected_action(string $action, array $data): array
{
    switch ($action) {
        // Upload
        case 'getUploadUrl':
            return handle_get_upload_url($data);
        case 'completeR2Upload':
            return handle_complete_r2_upload($data);
        case 'uploadMedia':
            return handle_local_upload($data, $_FILES ?? []);

        // Rundown
        case 'addRundown':
            return handle_add_rundown($data);
        case 'updateRundown':
            return handle_update_rundown($data);
        case 'deleteRundown':
            return handle_delete_rundown($data);

        // Users
        case 'getUsers':
            return handle_get_users($data);
        case 'addUser':
            return handle_add_user($data);
        case 'updateUser':
            return handle_update_user($data);
        case 'resetUserPassword':
            return handle_reset_user_password($data);
        case 'setUserActive':
            return handle_set_user_active($data);
        case 'registerMedia':
            return handle_register_media($data);
        case 'changePassword':
            return handle_change_password($data);

        // Progress
        case 'getMyProgress':
            return handle_get_my_progress($data);
        case 'getTaskProgress':
            return handle_get_task_progress($data);

        // Stats
        case 'getStats':
            return handle_get_stats($data);

        // Admin
        case 'softDeleteMedia':
            return handle_soft_delete_media($data);
        case 'restoreMedia':
            return handle_restore_media($data);
        case 'purgeMedia':
        case 'deleteMedia':
            return handle_purge_media($data);
        case 'updateMedia':
            return handle_update_media($data);
        case 'setMediaStatus':
            return handle_set_media_status($data);
        case 'getAuditLog':
            return handle_get_audit_log($data);
        case 'updateConfig':
            return handle_update_config($data);
        case 'deleteComment':
            return handle_delete_comment($data);
        case 'runReminders':
            return handle_run_reminders($data);
        case 'backfillMediaSizes':
            return handle_backfill_media_sizes($data);

        // ============================================================
        // Registrasi Peserta
        // ============================================================
        case 'getMyRegistration':
            return handle_get_my_registration($data);
        case 'updateRegistration':
            return handle_update_registration($data);
        case 'getRegistrations':
            return handle_get_registrations($data);
        case 'getParticipants':
            return handle_get_participants($data);
        case 'addParticipants':
            return handle_add_participants($data);
        case 'getMyParticipants':
            return handle_get_my_participants($data);
        case 'updateParticipant':
            return handle_update_participant($data);
        case 'deleteParticipant':
            return handle_delete_participant($data);

        // ============================================================
        // Lomba
        // ============================================================
        case 'addCompetition':
            return handle_add_competition($data);
        case 'updateCompetition':
            return handle_update_competition($data);
        case 'deleteCompetition':
            return handle_delete_competition($data);
        case 'addCompetitionSchedule':
            return handle_add_competition_schedule($data);
        case 'deleteCompetitionSchedule':
            return handle_delete_competition_schedule($data);

        // ============================================================
        // Team
        // ============================================================
        case 'getTeams':
            return handle_get_teams($data);
        case 'addTeam':
            return handle_add_team($data);
        case 'updateTeam':
            return handle_update_team($data);
        case 'deleteTeam':
            return handle_delete_team($data);
        case 'addTeamMember':
            return handle_add_team_member($data);
        case 'removeTeamMember':
            return handle_remove_team_member($data);

        // ============================================================
        // Penilaian
        // ============================================================
        case 'addScore':
            return handle_add_score($data);
        case 'getScores':
            return handle_get_scores($data);
        case 'publishScores':
            return handle_publish_scores($data);
        case 'getJuriAssignments':
            return handle_get_juri_assignments($data);
        case 'assignJuri':
            return handle_assign_juri($data);
        case 'unassignJuri':
            return handle_unassign_juri($data);

        // ============================================================
        // Dokumen
        // ============================================================
        case 'uploadPendaftaranFile':
            return handle_upload_pendaftaran_file($data, $_FILES ?? []);
        case 'deletePendaftaranFile':
            return handle_delete_pendaftaran_file($data);

        default:
            return ['status' => 'error', 'message' => 'Aksi tidak dikenal: ' . $action];
    }
}

// -------------------------------------------------------------------
// Response helper
// -------------------------------------------------------------------
function api_response(array $data): void
{
    http_response_code(200);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// -------------------------------------------------------------------
// CORS preflight handler
// -------------------------------------------------------------------
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}