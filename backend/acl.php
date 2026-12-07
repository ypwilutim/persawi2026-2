<?php
/**
 * acl.php - Access Control List
 * Mapping action -> allowed roles
 * Port dari code.gs: protection array di doPost (baris 320-343)
 */

declare(strict_types=1);

// -------------------------------------------------------------------
// Protected actions (require token verification)
// -------------------------------------------------------------------
$PROTECTED_ACTIONS = [
    // Upload (media, admin)
    'upload'              => ['media', 'admin'],
    'uploadMedia'         => ['media', 'admin'],
    'completeR2Upload'    => ['media', 'admin'],
    'getUploadUrl'        => ['media', 'admin'],

    // Rundown (admin only)
    'addRundown'          => ['admin'],
    'updateRundown'       => ['admin'],
    'deleteRundown'       => ['admin'],

    // Users (admin only)
    'addUser'             => ['admin'],
    'updateUser'          => ['admin'],
    'resetUserPassword'   => ['admin'],
    'setUserActive'       => ['admin'],

    // Media admin
    'deleteMedia'         => ['admin'],
    'purgeMedia'          => ['admin'],
    'restoreMedia'        => ['admin'],
    'setMediaStatus'      => ['admin'],
    'softDeleteMedia'     => ['media', 'admin'],
    'updateMedia'         => ['media', 'admin'],

    // Config (admin only)
    'updateConfig'        => ['admin'],

    // Social (admin for deleteComment)
    'deleteComment'       => ['admin'],

    // Cron/Reminders (admin only)
    'runReminders'        => ['admin'],
    'backfillMediaSizes'  => ['admin'],

    // Change password (any logged-in user)
    'changePassword'      => ['media', 'admin', 'pendamping', 'juri'],

    // Progress & Stats (read-only, require auth)
    'getMyProgress'       => ['media', 'admin'],
    'getTaskProgress'     => ['admin'],
    'getStats'            => ['admin'],
    'getUsers'            => ['admin'],
    'getAuditLog'         => ['admin'],

    // ============================================================
    // Registrasi Peserta (pendamping + admin)
    // ============================================================
    'registerKontingen'   => ['pendamping'], // tahap 1, publik -> lihat api.php
    'getMyRegistration'   => ['pendamping'],
    'updateRegistration'  => ['pendamping'],
    'getRegistrations'    => ['admin'],
    'getParticipants'     => ['admin'],

    // Participants (pendamping CRUD)
    'addParticipants'     => ['pendamping'],
    'getMyParticipants'   => ['pendamping'],
    'updateParticipant'   => ['pendamping'],
    'deleteParticipant'   => ['pendamping'],

    // Competitions (admin CRUD, publik read)
    'addCompetition'      => ['admin'],
    'updateCompetition'   => ['admin'],
    'deleteCompetition'   => ['admin'],
    'addCompetitionSchedule' => ['admin'],
    'deleteCompetitionSchedule' => ['admin'],

    // Teams (pendamping CRUD)
    'getTeams'            => ['pendamping', 'admin'],
    'addTeam'             => ['pendamping'],
    'updateTeam'          => ['pendamping'],
    'deleteTeam'          => ['pendamping'],
    'addTeamMember'       => ['pendamping'],
    'removeTeamMember'    => ['pendamping'],

    // Scores (juri input, admin publish)
    'addScore'            => ['juri'],
    'getScores'           => ['juri', 'admin', 'pendamping'],
    'publishScores'       => ['admin'],
    'getJuriAssignments'  => ['admin'],
    'assignJuri'          => ['admin'],
    'unassignJuri'        => ['admin'],

    // Files (pendamping upload/delete, admin+pendamping download)
    'uploadPendaftaranFile' => ['pendamping'],
    'deletePendaftaranFile' => ['pendamping'],
];

// -------------------------------------------------------------------
// Public actions (no auth required)
// -------------------------------------------------------------------
$PUBLIC_ACTIONS = [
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
    'registerKontingen',   // tahap 1 registrasi (publik)
    'getCompetitions',     // daftar lomba (publik)
    'getCompetitionSchedule', // jadwal lomba (publik)
    'verifySession', // special: token is in query param, not in POST body
];

/**
 * Check if action requires auth
 * Return allowed roles array, or null if public
 */
function acl_get_roles(string $action): ?array
{
    global $PROTECTED_ACTIONS;
    if (isset($PROTECTED_ACTIONS[$action])) {
        return $PROTECTED_ACTIONS[$action];
    }
    return null;
}

/**
 * Check if action is public
 */
function acl_is_public(string $action): bool
{
    global $PUBLIC_ACTIONS;
    return in_array($action, $PUBLIC_ACTIONS, true);
}

/**
 * Check if action is a write action (requires transaction + lock)
 */
function acl_is_write(string $action): bool
{
    global $PROTECTED_ACTIONS;
    return isset($PROTECTED_ACTIONS[$action]);
}