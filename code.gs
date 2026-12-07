const CONFIG_PLACEHOLDER = 'TEMPEL_FOLDER_ID_DISINI';
const DEFAULT_MAX_MB = 25;
const DEFAULT_MAX_R2_MB = 2048;
const SESSION_HOURS = 12;
const CONFIG_KEYS = [
  'FOLDER_ID', 'EVENT_NAME', 'EVENT_SUBTITLE', 'EVENT_SLOGAN', 'SEKOLAH', 'USER_COUNTER',
  'MAX_FILE_MB', 'MAX_R2_MB', 'FORCE_R2_ALL', 'GALLERY_PAGE_SIZE', 'DEFAULT_MEDIA_STATUS',
  'ENABLE_MODERATION', 'REMINDER_ENABLED', 'REMINDER_HOURS_BEFORE',
  'STORAGE_QUOTA_MB_PER_UNIT', 'AUTH_ITERATIONS', 'AUTH_MAX_ATTEMPTS',
  'AUTH_LOCK_MINUTES', 'ENABLE_PWA'
];
const R2_REGION = 'auto';
const R2_SERVICE = 's3';
const R2_UPLOAD_EXPIRY_SECONDS = 6 * 60 * 60;
const R2_PROPERTY_KEYS = ['R2_ACCOUNT_ID', 'R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_BUCKET', 'R2_PUBLIC_BASE'];
const API_VERSION = '2026-11-13-social-r1';
const DB_SCHEMA_VERSION = '2026-11-13-social-r1';

const MEDIA_STATUSES = ['published', 'pending', 'rejected', 'draft'];
const WRITE_ACTIONS = [
  'registerMedia', 'addRundown', 'deleteRundown', 'updateRundown', 'addUser',
  'updateUser', 'resetUserPassword', 'setUserActive', 'deleteMedia', 'purgeMedia',
  'softDeleteMedia', 'restoreMedia', 'updateMedia', 'updateConfig', 'setMediaStatus',
  'likeAlbum', 'unlikeAlbum', 'addComment', 'trackView', 'deleteComment'
];

function withLock_(fn) {
  const lock = LockService.getScriptLock();
  if (!lock.tryLock(15000)) {
    throw new Error('Server sedang sibuk. Coba lagi beberapa detik lagi.');
  }
  try {
    return fn();
  } finally {
    lock.releaseLock();
  }
}

function setupDatabaseSheets() {
  ensureDatabase_();
}

function setupR2Config() {
  const props = PropertiesService.getScriptProperties();
  R2_PROPERTY_KEYS.forEach(function (key) {
    if (!props.getProperty(key)) props.setProperty(key, '');
  });
  return 'Script Property R2 siap. Isi nilainya di Project Settings → Script Properties.';
}

function testR2Connection() {
  const lines = [];
  let key = '';

  try {
    const config = getR2Config_();
    lines.push('OK: Script Property R2 lengkap.');

    key = 'test/connection-' + Date.now() + '.txt';
    const signed = r2Presign_('PUT', key, 'PutObject');
    lines.push('OK: Presigned PUT URL dibuat.');
    lines.push('Access key length: ' + config.accessKeyId.length);
    lines.push('Secret length: ' + config.secretAccessKey.length);
    lines.push('PUT URL: ' + signed.url);

    const put = UrlFetchApp.fetch(signed.url, {
      method: 'put',
      contentType: 'text/plain',
      payload: 'persawi-r2-test-' + Date.now(),
      muteHttpExceptions: true
    });
    lines.push('PUT status: ' + put.getResponseCode());
    if (put.getResponseCode() < 200 || put.getResponseCode() >= 300) {
      lines.push('PUT body: ' + put.getContentText().substring(0, 2000));
      lines.push('GAGAL: Upload test ditolak. Periksa Access Key, Secret, dan bucket.');
      return lines.join('\n');
    }

    const publicUrl = config.publicBase + '/' + key;
    const head = UrlFetchApp.fetch(publicUrl, {
      method: 'get',
      headers: { Range: 'bytes=0-0' },
      muteHttpExceptions: true,
      followRedirects: true
    });
    lines.push('GET range public status: ' + head.getResponseCode());
    if (head.getResponseCode() !== 200 && head.getResponseCode() !== 206) {
      lines.push('GAGAL: File tidak dapat diakses publik. Aktifkan public access R2.');
      return lines.join('\n');
    }
    lines.push('OK: File dapat diakses di ' + publicUrl);

    const del = r2Presign_('DELETE', key, 'DeleteObject');
    const delRes = UrlFetchApp.fetch(del.url, { method: 'delete', muteHttpExceptions: true });
    lines.push('DELETE status: ' + delRes.getResponseCode());
    if (delRes.getResponseCode() < 200 || delRes.getResponseCode() >= 300) {
      lines.push('GAGAL: Delete test ditolak. Periksa izin token R2.');
      return lines.join('\n');
    }

    lines.push('SUKSES: R2 terhubung dan berfungsi.');
  } catch (e) {
    lines.push('ERROR: ' + e.message);
  }

  const result = lines.join('\n');
  Logger.log(result);
  return result;
}

function ensureDatabase_() {
  const props = PropertiesService.getScriptProperties();
  if (props.getProperty('DB_SCHEMA_VERSION') === DB_SCHEMA_VERSION) {
    const current = SpreadsheetApp.getActiveSpreadsheet();
    if (current && current.getSheetByName('Config')) return;
  }

  const ss = SpreadsheetApp.getActiveSpreadsheet();
  if (!ss) throw new Error('Spreadsheet tidak ditemukan.');

  const configDefaults = [
    ['FOLDER_ID', CONFIG_PLACEHOLDER],
    ['EVENT_NAME', 'PERSAWI 2026'],
    ['EVENT_SUBTITLE', 'Perkemahan Santri Wahdah Islamiyah'],
    ['EVENT_SLOGAN', 'Tunas Muda Berjiwa Rabbani Menuju Luwu Timur Juara'],
    ['SEKOLAH', 'SDIT Insan Rabbani Malili'],
    ['USER_COUNTER', '0'],
    ['MAX_FILE_MB', String(DEFAULT_MAX_MB)],
    ['MAX_R2_MB', String(DEFAULT_MAX_R2_MB)],
    ['FORCE_R2_ALL', 'true'],
    ['GALLERY_PAGE_SIZE', '24'],
    ['DEFAULT_MEDIA_STATUS', 'published'],
    ['ENABLE_MODERATION', 'false'],
    ['REMINDER_ENABLED', 'false'],
    ['REMINDER_HOURS_BEFORE', '12'],
    ['STORAGE_QUOTA_MB_PER_UNIT', '0'],
    ['AUTH_ITERATIONS', '5000'],
    ['AUTH_MAX_ATTEMPTS', '5'],
    ['AUTH_LOCK_MINUTES', '15'],
    ['ENABLE_PWA', 'true']
  ];

  let sheetConfig = ss.getSheetByName('Config');
  if (!sheetConfig) {
    sheetConfig = ss.insertSheet('Config');
    sheetConfig.appendRow(['Key', 'Value']);
    configDefaults.forEach(row => sheetConfig.appendRow(row));
  } else {
    const existing = {};
    const rows = sheetConfig.getDataRange().getValues();
    for (let i = 1; i < rows.length; i++) {
      const key = String(rows[i][0] == null ? '' : rows[i][0]).trim();
      if (key) existing[key] = true;
    }
    configDefaults.forEach(row => {
      if (!existing[row[0]]) sheetConfig.appendRow(row);
    });
  }

  let sheetUsers = ss.getSheetByName('Users');
  if (!sheetUsers) {
    sheetUsers = ss.insertSheet('Users');
    sheetUsers.appendRow([
      'username', 'password', 'role', 'unit', 'nama', 'telepon',
      'email', 'is_active', 'password_salt', 'password_hash', 'password_algo',
      'must_change_password', 'failed_attempts', 'locked_until', 'last_login_at',
      'token_version', 'created_at'
    ]);
    sheetUsers.appendRow(['admin', 'admin2026', 'admin', 'Koordinator YPWI', 'Akbar Irwansya', '']);
    sheetUsers.appendRow(['malili1', 'media2026', 'media', 'SDIT Insan Rabbani Malili', 'Tim Media 1', '']);
  } else {
    [
      'telepon', 'email', 'is_active', 'password_salt', 'password_hash', 'password_algo',
      'must_change_password', 'failed_attempts', 'locked_until', 'last_login_at',
      'token_version', 'created_at'
    ].forEach(name => ensureColumn_(sheetUsers, name));
  }

  let sheetMedia = ss.getSheetByName('Media');
  if (!sheetMedia) {
    sheetMedia = ss.insertSheet('Media');
    sheetMedia.appendRow([
      'id', 'timestamp', 'unit', 'uploader', 'kategori',
      'filename', 'filetype', 'drive_url', 'file_id', 'keterangan', 'task_id', 'storage_type', 'batch_id',
      'size_bytes', 'status', 'review_note', 'reviewed_by', 'reviewed_at',
      'deleted_at', 'deleted_by', 'updated_at', 'poster_url', 'checksum'
    ]);
  } else {
    [
      'task_id', 'storage_type', 'batch_id', 'size_bytes', 'status', 'review_note',
      'reviewed_by', 'reviewed_at', 'deleted_at', 'deleted_by', 'updated_at',
      'poster_url', 'checksum'
    ].forEach(name => ensureColumn_(sheetMedia, name));
  }

  let sheetRundown = ss.getSheetByName('Rundown');
  if (!sheetRundown) {
    sheetRundown = ss.insertSheet('Rundown');
    sheetRundown.appendRow([
      'id', 'tanggal', 'jam', 'judul', 'kategori', 'lokasi', 'keterangan', 'created_at',
      'updated_at', 'assigned_units'
    ]);
  } else {
    ensureColumn_(sheetRundown, 'updated_at');
    ensureColumn_(sheetRundown, 'assigned_units');
  }

  let sheetProgress = ss.getSheetByName('TaskProgress');
  if (!sheetProgress) {
    sheetProgress = ss.insertSheet('TaskProgress');
    sheetProgress.appendRow(['task_id', 'unit', 'status', 'completed_at', 'completed_by', 'media_id', 'keterangan']);
  }

  let sheetAudit = ss.getSheetByName('AuditLog');
  if (!sheetAudit) {
    sheetAudit = ss.insertSheet('AuditLog');
    sheetAudit.appendRow(['timestamp', 'actor', 'role', 'action', 'entity_type', 'entity_id', 'detail']);
  }

  let sheetReminder = ss.getSheetByName('ReminderLog');
  if (!sheetReminder) {
    sheetReminder = ss.insertSheet('ReminderLog');
    sheetReminder.appendRow(['task_id', 'unit', 'email', 'sent_at', 'status']);
  }

  let sheetStats = ss.getSheetByName('AlbumStats');
  if (!sheetStats) {
    sheetStats = ss.insertSheet('AlbumStats');
    sheetStats.appendRow(['batch_id', 'likes', 'comments', 'views', 'updated_at']);
  }

  let sheetLikes = ss.getSheetByName('Likes');
  if (!sheetLikes) {
    sheetLikes = ss.insertSheet('Likes');
    sheetLikes.appendRow(['batch_id', 'visitor_id', 'created_at']);
  }

  let sheetComments = ss.getSheetByName('Comments');
  if (!sheetComments) {
    sheetComments = ss.insertSheet('Comments');
    sheetComments.appendRow(['id', 'batch_id', 'item_id', 'visitor_id', 'name', 'text', 'created_at', 'status']);
  }

  let sheetViews = ss.getSheetByName('Views');
  if (!sheetViews) {
    sheetViews = ss.insertSheet('Views');
    sheetViews.appendRow(['batch_id', 'visitor_id', 'created_at']);
  }

  props.setProperty('DB_SCHEMA_VERSION', DB_SCHEMA_VERSION);
  getAuthSecret_();
}

function ensureColumn_(sheet, name) {
  const lastCol = Math.max(sheet.getLastColumn(), 1);
  const header = sheet.getRange(1, 1, 1, lastCol).getValues()[0];
  if (header.indexOf(name) === -1) {
    sheet.getRange(1, lastCol + 1).setValue(name);
  }
}

function getAppConfig() {
  ensureDatabase_();
  const cache = CacheService.getScriptCache();
  const cached = cache.get('APP_CONFIG');
  if (cached) {
    try { return JSON.parse(cached); } catch (e) {}
  }

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Config');
  const rows = sheet.getDataRange().getValues();
  const config = {};

  for (let i = 1; i < rows.length; i++) {
    const key = rows[i][0] == null ? '' : String(rows[i][0]).trim();
    if (key) {
      config[key] = rows[i][1] == null ? '' : String(rows[i][1]).trim();
    }
  }
  cache.put('APP_CONFIG', JSON.stringify(config), 300);
  return config;
}

function doGet(e) {
  try {
    ensureDatabase_();
    const params = (e && e.parameter) || {};
    const action = params.action || '';

    if (action === 'getMedia') return handleGetMedia(params);
    if (action === 'getRundown') return handleGetRundown();
    if (action === 'verifySession') return handleVerifySession(params.token);
    if (action === 'getMyProgress') return handleGetMyProgress(params.token);
    if (action === 'getTaskProgress') return handleGetTaskProgress(params.token);
    if (action === 'getUsers') return handleGetUsers(params.token);
    if (action === 'getStats') return handleGetStats(params.token);
    if (action === 'getAuditLog') return handleGetAuditLog(params);
    if (action === 'getAlbumStats') return handleGetAlbumStats(params);
    if (action === 'getComments') return handleGetComments(params);
    if (action === 'getConfig') return responseJSON({ status: 'success', config: getAppConfig() });
    if (action === 'ping') return responseJSON({ status: 'ok', version: API_VERSION, build: 'sha256' });
    return responseJSON({ status: 'ok', message: 'API Media Center Aktif', version: API_VERSION });
  } catch (err) {
    return responseJSON({ status: 'error', message: err.message });
  }
}

function doPost(e) {
  try {
    ensureDatabase_();

    let data = {};
    if (e && e.postData && e.postData.contents) {
      data = JSON.parse(e.postData.contents);
    } else if (e && e.parameter) {
      data = e.parameter;
    }

    const action = data.action;
    const protection = {
      upload: ['media', 'admin'],
      addRundown: ['admin'],
      deleteRundown: ['admin'],
      updateRundown: ['admin'],
      addUser: ['admin'],
      updateUser: ['admin'],
      resetUserPassword: ['admin'],
      setUserActive: ['admin'],
      deleteMedia: ['admin'],
      purgeMedia: ['admin'],
      restoreMedia: ['admin'],
      setMediaStatus: ['admin'],
      updateConfig: ['admin'],
      changePassword: ['media', 'admin'],
      completeR2Upload: ['media', 'admin'],
      getUploadUrl: ['media', 'admin'],
      deleteR2Object: ['admin'],
      updateMedia: ['media', 'admin'],
      softDeleteMedia: ['media', 'admin'],
      runReminders: ['admin'],
      backfillMediaSizes: ['admin'],
      deleteComment: ['admin']
    };

    if (Object.prototype.hasOwnProperty.call(protection, action)) {
      const auth = verifyToken_(data.token, protection[action]);
      if (!auth) {
        return responseJSON({ status: 'error', message: 'Sesi berakhir atau tidak valid. Silakan login kembali.' });
      }
      data._auth = auth;
    }

    const dispatch = function () {
      if (action === 'login') {
        return handleLogin(data.username, data.password);
      } else if (action === 'registerMedia') {
        return handleRegisterMedia(data);
      } else if (action === 'upload') {
        return handleUpload(data);
      } else if (action === 'completeR2Upload') {
        return handleCompleteR2Upload(data);
      } else if (action === 'getUploadUrl') {
        return handleGetUploadUrl(data);
      } else if (action === 'deleteR2Object') {
        return handleDeleteR2Object(data);
      } else if (action === 'addRundown') {
        return handleAddRundown(data);
      } else if (action === 'updateRundown') {
        return handleUpdateRundown(data);
      } else if (action === 'deleteRundown') {
        return handleDeleteRundown(data.id);
      } else if (action === 'addUser') {
        return handleAddUser(data);
      } else if (action === 'updateUser') {
        return handleUpdateUser(data);
      } else if (action === 'resetUserPassword') {
        return handleResetUserPassword(data);
      } else if (action === 'setUserActive') {
        return handleSetUserActive(data);
      } else if (action === 'deleteMedia') {
        return handlePurgeMedia(data.id, data.fileId);
      } else if (action === 'purgeMedia') {
        return handlePurgeMedia(data.id, data.fileId);
      } else if (action === 'softDeleteMedia') {
        return handleSoftDeleteMedia(data);
      } else if (action === 'restoreMedia') {
        return handleRestoreMedia(data);
      } else if (action === 'updateMedia') {
        return handleUpdateMedia(data);
      } else if (action === 'setMediaStatus') {
        return handleSetMediaStatus(data);
      } else if (action === 'likeAlbum') {
        return handleLikeAlbum(data);
      } else if (action === 'unlikeAlbum') {
        return handleUnlikeAlbum(data);
      } else if (action === 'addComment') {
        return handleAddComment(data);
      } else if (action === 'trackView') {
        return handleTrackView(data);
      } else if (action === 'deleteComment') {
        return handleDeleteComment(data);
      } else if (action === 'updateConfig') {
        return handleUpdateConfig(data.configs);
      } else if (action === 'changePassword') {
        return handleChangePassword(data);
      } else if (action === 'runReminders') {
        return handleRunReminders(data);
      } else if (action === 'backfillMediaSizes') {
        return handleBackfillMediaSizes(data);
      }
      return responseJSON({ status: 'error', message: 'Aksi tidak dikenal' });
    };

    if (WRITE_ACTIONS.indexOf(action) !== -1) {
      return withLock_(dispatch);
    }
    return dispatch();
  } catch (err) {
    return responseJSON({ status: 'error', message: err.message });
  }
}

function handleLogin(username, password) {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const rows = sheet.getDataRange().getValues();
  const inputUser = String(username == null ? '' : username).trim();
  const inputPass = String(password == null ? '' : password);
  const inputPhone = normalizePhone_(inputUser);

  let foundRow = -1;
  for (let i = 1; i < rows.length; i++) {
    const rowUser = String(rows[i][0] == null ? '' : rows[i][0]).trim();
    const rowPhone = normalizePhone_(rowUser) || normalizePhone_(rows[i][5]);
    const matchesUser = rowUser === inputUser || (inputPhone && rowPhone && rowPhone === inputPhone);
    if (matchesUser) {
      foundRow = i;
      break;
    }
  }

  if (foundRow === -1) {
    return responseJSON({ status: 'error', message: 'Username atau Password salah!' });
  }

  const row = rows[foundRow];
  const active = !/^(FALSE|0|NO)$/i.test(cell_(row[7]).trim());
  if (!active) {
    return responseJSON({ status: 'error', message: 'Akun dinonaktifkan. Hubungi admin.' });
  }

  const config = getAppConfig();
  const maxAttempts = parseInt(config.AUTH_MAX_ATTEMPTS, 10) || 5;
  const lockMinutes = parseInt(config.AUTH_LOCK_MINUTES, 10) || 15;
  const lockedUntil = parseTextDate_(row[13]);
  if (lockedUntil && lockedUntil.getTime() > Date.now()) {
    const minutes = Math.max(1, Math.ceil((lockedUntil.getTime() - Date.now()) / 60000));
    return responseJSON({ status: 'error', message: 'Akun terkunci. Coba lagi dalam ' + minutes + ' menit.' });
  }

  const passwordOk = verifyPassword_(row, inputPass);
  if (!passwordOk) {
    const attempts = (parseInt(cell_(row[12]), 10) || 0) + 1;
    return withLock_(function () {
      const latest = sheet.getRange(foundRow + 1, 1, 1, 17).getValues()[0];
      const currentAttempts = (parseInt(cell_(latest[12]), 10) || 0) + 1;
      if (currentAttempts >= maxAttempts) {
        const until = new Date(Date.now() + lockMinutes * 60000);
        sheet.getRange(foundRow + 1, 13).setValue(0);
        sheet.getRange(foundRow + 1, 14).setValue(formatTextDate_(until));
        logAudit_('loginFailed', 'user', cell_(latest[0]), 'terkunci ' + lockMinutes + ' menit', cell_(latest[0]), 'media');
        return responseJSON({ status: 'error', message: 'Terlalu banyak percobaan. Akun terkunci ' + lockMinutes + ' menit.' });
      }
      sheet.getRange(foundRow + 1, 13).setValue(currentAttempts);
      logAudit_('loginFailed', 'user', cell_(latest[0]), 'percobaan ' + currentAttempts + '/' + maxAttempts, cell_(latest[0]), 'media');
      return responseJSON({ status: 'error', message: 'Username atau Password salah!' });
    });
  }

  const passwordFields = cell_(row[9]).trim() ? null : buildPasswordFields_(inputPass);

  return withLock_(function () {
    const latest = sheet.getRange(foundRow + 1, 1, 1, 17).getValues()[0];
    if (!cell_(latest[9]).trim() && passwordFields) {
      sheet.getRange(foundRow + 1, 9).setValue(passwordFields.salt);
      sheet.getRange(foundRow + 1, 10).setValue(passwordFields.hash);
      sheet.getRange(foundRow + 1, 11).setValue(passwordFields.algo);
      sheet.getRange(foundRow + 1, 2).setValue('');
    }
    sheet.getRange(foundRow + 1, 13).setValue(0);
    sheet.getRange(foundRow + 1, 14).setValue('');
    sheet.getRange(foundRow + 1, 15).setValue(nowText_());

    const tokenVersion = parseInt(cell_(latest[15]), 10) || 0;
    const user = {
      username: cell_(latest[0]),
      role: String(latest[2] == null ? '' : latest[2]).trim(),
      unit: String(latest[3] == null ? '' : latest[3]).trim(),
      nama: String(latest[4] == null ? '' : latest[4]).trim(),
      must_change_password: /^TRUE$/i.test(cell_(latest[11]).trim())
    };
    logAudit_('login', 'user', user.username, 'login berhasil', user.username, user.role);
    return responseJSON({
      status: 'success',
      token: createToken_(user, tokenVersion),
      user: user
    });
  });
}

function handleRegisterMedia(data) {
  const nama = String(data.nama == null ? '' : data.nama).trim();
  const unit = String(data.unit == null ? '' : data.unit).trim();
  const telepon = String(data.telepon == null ? '' : data.telepon).trim();
  const email = String(data.email == null ? '' : data.email).trim();

  if (!nama || !unit || !telepon) {
    return responseJSON({ status: 'error', message: 'Nama, asal sekolah, dan nomor telepon wajib diisi.' });
  }

  const normalizedPhone = normalizePhone_(telepon);
  if (!normalizedPhone || !/^\+628\d{7,12}$/.test(normalizedPhone)) {
    return responseJSON({ status: 'error', message: 'Nomor telepon tidak valid. Gunakan nomor Indonesia, contoh 081234567890.' });
  }

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const rows = sheet.getDataRange().getValues();
  let existingUnit = '';
  let existingPhone = '';
  const takenUsernames = {};

  for (let i = 1; i < rows.length; i++) {
    const role = cell_(rows[i][2]).trim();
    const rowUnit = cell_(rows[i][3]).trim();
    const rowUser = cell_(rows[i][0]).trim();
    const rowPhone = normalizePhone_(rowUser) || normalizePhone_(cell_(rows[i][5]));
    if (rowUser) takenUsernames[rowUser.toLowerCase()] = true;
    if (role === 'media' && rowUnit.toLowerCase() === unit.toLowerCase()) {
      existingUnit = rowUnit;
    }
    if (rowPhone && rowPhone === normalizedPhone) {
      existingPhone = rowPhone;
    }
  }

  if (existingUnit) {
    return responseJSON({ status: 'error', message: 'Unit ' + existingUnit + ' sudah terdaftar. Silakan login atau hubungi admin.' });
  }
  if (existingPhone) {
    return responseJSON({ status: 'error', message: 'Nomor ' + existingPhone + ' sudah terdaftar.' });
  }

  let userId = getNextUserId_();
  let username = generateRegistrationUsername_(nama, userId);
  while (takenUsernames[username.toLowerCase()]) {
    userId = getNextUserId_();
    username = generateRegistrationUsername_(nama, userId);
  }

  const password = 'persawi2026';
  sheet.appendRow([
    username, '', 'media', unit, nama, normalizedPhone, email,
    'TRUE', '', '', '', 'TRUE', '0', '', '', '0', nowText_()
  ]);
  setUserPassword_(sheet, sheet.getLastRow() - 1, password);
  logAudit_('registerMedia', 'user', username, unit + ' / ' + nama, '', '');

  return responseJSON({
    status: 'success',
    message: 'Pendaftaran berhasil',
    user: { username: username, password: password, unit: unit, nama: nama, telepon: normalizedPhone, email: email }
  });
}

function handleUpload(data) {
  const auth = data._auth;
  const config = getAppConfig();
  const folderId = getFolderId_(config);
  const maxMb = parseMaxMb_(config.MAX_FILE_MB);
  const base64 = String(data.base64 == null ? '' : data.base64);

  if (!base64) {
    return responseJSON({ status: 'error', message: 'File kosong.' });
  }

  const approxBytes = Math.floor(base64.length * 0.75);
  if (approxBytes > maxMb * 1024 * 1024) {
    return responseJSON({
      status: 'error',
      message: 'Ukuran file melebihi batas ' + maxMb + 'MB.'
    });
  }

  const quotaMb = parseInt(config.STORAGE_QUOTA_MB_PER_UNIT, 10) || 0;
  if (quotaMb > 0 && getUnitStorageBytes_(auth.un) + approxBytes > quotaMb * 1024 * 1024) {
    return responseJSON({
      status: 'error',
      message: 'Kuota penyimpanan unit ' + quotaMb + 'MB sudah terlampaui.'
    });
  }

  const taskId = String(data.task_id == null ? '' : data.task_id).trim();
  const task = taskId ? getTaskById_(taskId) : null;
  if (taskId && !task) {
    return responseJSON({ status: 'error', message: 'Tugas rundown tidak ditemukan.' });
  }

  const contentType = String(data.mimeType || 'application/octet-stream');
  const filename = sanitizeFilename_(data.filename || ('file_' + Date.now()));
  const unit = auth.un;
  const uploader = auth.n || String(data.uploader == null ? '' : data.uploader).trim();
  const kategori = task ? task.kategori : (String(data.kategori == null ? '' : data.kategori).trim() || 'Candid_Lainnya');
  const keterangan = String(data.keterangan == null ? '' : data.keterangan).trim();
  const batchId = String(data.batch_id == null ? '' : data.batch_id).trim() || ('BATCH-' + Date.now() + '-' + Math.floor(Math.random() * 1000));

  if (!unit) {
    return responseJSON({ status: 'error', message: 'Unit pengguna tidak ditemukan.' });
  }

  const mainFolder = DriveApp.getFolderById(folderId);
  const unitFolder = getOrCreateUnitFolder_(mainFolder, unit);

  const bytes = Utilities.base64Decode(base64);
  const blob = Utilities.newBlob(bytes, contentType, filename);
  const file = unitFolder.createFile(blob);
  file.setSharing(DriveApp.Access.ANYONE_WITH_LINK, DriveApp.Permission.VIEW);

  const fileId = file.getId();
  const driveUrl = 'https://drive.google.com/file/d/' + fileId + '/view';
  const sizeBytes = file.getSize();
  const id = 'MED-' + Date.now() + '-' + Math.floor(Math.random() * 1000);
  const timestamp = nowText_();
  const status = normalizeMediaStatus_(config.DEFAULT_MEDIA_STATUS);
  const checksum = String(data.checksum == null ? '' : data.checksum).trim();
  const posterUrl = String(data.poster_url == null ? '' : data.poster_url).trim();

  withLock_(function () {
    const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
    sheet.appendRow([
      id, timestamp, unit, uploader, kategori, filename,
      contentType.indexOf('video') === 0 ? 'video' : 'image',
      driveUrl, fileId, keterangan, taskId, 'drive', batchId,
      sizeBytes, status, '', '', '', '', '', timestamp, posterUrl, checksum
    ]);

    if (taskId && status === 'published') {
      markTaskComplete_(taskId, unit, uploader, fileId, keterangan);
    }
    bumpMediaCache_();
    logAudit_('upload', 'media', id, unit + ' / ' + filename + ' (' + storageLabel_('drive') + ')', auth.u, auth.r);
  });

  return responseJSON({ status: 'success', message: 'Berhasil diunggah!', url: driveUrl });
}

function handleCompleteR2Upload(data) {
  const auth = data._auth;
  const config = getAppConfig();
  const maxMb = parseMaxR2Mb_(config.MAX_R2_MB);
  const key = String(data.key == null ? '' : data.key).trim();
  const publicUrl = String(data.publicUrl == null ? '' : data.publicUrl).trim();
  const mimeType = String(data.mimeType || 'application/octet-stream');
  const size = parseInt(data.size, 10);

  if (!key || !publicUrl) {
    return responseJSON({ status: 'error', message: 'Key atau URL file tidak valid.' });
  }
  if (!/^https:\/\//i.test(publicUrl)) {
    return responseJSON({ status: 'error', message: 'URL file harus HTTPS.' });
  }

  const unitSlug = r2UnitSlug_(auth.un);
  if (!unitSlug || key.indexOf(unitSlug + '/') !== 0) {
    return responseJSON({ status: 'error', message: 'Key file tidak sesuai unit pengguna.' });
  }
  if (!publicUrl.split('?')[0].endsWith('/' + key)) {
    return responseJSON({ status: 'error', message: 'URL file tidak sesuai key.' });
  }
  if (!Number.isFinite(size) || size <= 0) {
    return responseJSON({ status: 'error', message: 'Ukuran file tidak valid.' });
  }
  if (size > maxMb * 1024 * 1024) {
    return responseJSON({ status: 'error', message: 'Ukuran file melebihi batas ' + maxMb + 'MB.' });
  }

  const quotaMb = parseInt(config.STORAGE_QUOTA_MB_PER_UNIT, 10) || 0;
  if (quotaMb > 0 && getUnitStorageBytes_(auth.un) + size > quotaMb * 1024 * 1024) {
    deleteR2ObjectByKey_(key);
    return responseJSON({ status: 'error', message: 'Kuota penyimpanan unit ' + quotaMb + 'MB sudah terlampaui.' });
  }

  try {
    const head = UrlFetchApp.fetch(publicUrl, {
      method: 'get',
      headers: { Range: 'bytes=0-0' },
      muteHttpExceptions: true,
      followRedirects: true
    });
    const code = head.getResponseCode();
    if (code !== 200 && code !== 206) {
      return responseJSON({ status: 'error', message: 'File tidak dapat diverifikasi di penyimpanan (HTTP ' + code + ').' });
    }
  } catch (e) {
    return responseJSON({ status: 'error', message: 'File tidak dapat diverifikasi di penyimpanan.' });
  }

  const taskId = String(data.task_id == null ? '' : data.task_id).trim();
  const task = taskId ? getTaskById_(taskId) : null;
  if (taskId && !task) {
    return responseJSON({ status: 'error', message: 'Tugas rundown tidak ditemukan.' });
  }

  const unit = auth.un;
  const uploader = auth.n || String(data.uploader == null ? '' : data.uploader).trim();
  const kategori = task ? task.kategori : (String(data.kategori == null ? '' : data.kategori).trim() || 'Candid_Lainnya');
  const keterangan = String(data.keterangan == null ? '' : data.keterangan).trim();
  const filename = sanitizeFilename_(data.filename || key.split('/').pop() || ('file_' + Date.now()));
  const batchId = String(data.batch_id == null ? '' : data.batch_id).trim() || ('BATCH-' + Date.now() + '-' + Math.floor(Math.random() * 1000));

  if (!unit) {
    return responseJSON({ status: 'error', message: 'Unit pengguna tidak ditemukan.' });
  }

  const id = 'MED-' + Date.now() + '-' + Math.floor(Math.random() * 1000);
  const timestamp = nowText_();
  const status = normalizeMediaStatus_(config.DEFAULT_MEDIA_STATUS);
  const checksum = String(data.checksum == null ? '' : data.checksum).trim();
  const posterUrl = String(data.poster_url == null ? '' : data.poster_url).trim();

  withLock_(function () {
    const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
    sheet.appendRow([
      id, timestamp, unit, uploader, kategori, filename,
      mimeType.indexOf('video') === 0 ? 'video' : 'image',
      publicUrl, key, keterangan, taskId, 'r2', batchId,
      size, status, '', '', '', '', '', timestamp, posterUrl, checksum
    ]);

    if (taskId && status === 'published') {
      markTaskComplete_(taskId, unit, uploader, key, keterangan);
    }
    bumpMediaCache_();
    logAudit_('upload', 'media', id, unit + ' / ' + filename + ' (r2)', auth.u, auth.r);
  });

  return responseJSON({ status: 'success', message: 'Berhasil diunggah!', url: publicUrl });
}

function handleVerifySession(token) {
  const auth = verifyToken_(token, ['media', 'admin']);
  if (!auth) {
    return responseJSON({ status: 'error', message: 'Sesi berakhir atau tidak valid.' });
  }
  return responseJSON({
    status: 'success',
    user: {
      username: auth.u,
      role: auth.r,
      unit: auth.un,
      nama: auth.n
    }
  });
}

function handleGetUploadUrl(data) {
  const auth = data._auth;
  const config = getAppConfig();
  const maxMb = parseMaxR2Mb_(config.MAX_R2_MB);
  const filename = sanitizeFilename_(data.filename || ('file_' + Date.now()));
  const mimeType = String(data.mimeType || 'application/octet-stream');
  const size = parseInt(data.size, 10);

  if (!/^(image|video)\//.test(mimeType)) {
    return responseJSON({ status: 'error', message: 'Tipe file harus gambar atau video.' });
  }
  if (!Number.isFinite(size) || size <= 0) {
    return responseJSON({ status: 'error', message: 'Ukuran file tidak valid.' });
  }
  if (size > maxMb * 1024 * 1024) {
    return responseJSON({ status: 'error', message: 'Ukuran file melebihi batas ' + maxMb + 'MB.' });
  }

  const quotaMb = parseInt(config.STORAGE_QUOTA_MB_PER_UNIT, 10) || 0;
  if (quotaMb > 0 && getUnitStorageBytes_(auth.un) + size > quotaMb * 1024 * 1024) {
    return responseJSON({ status: 'error', message: 'Kuota penyimpanan unit ' + quotaMb + 'MB sudah terlampaui.' });
  }

  const slug = r2UnitSlug_(auth.un);
  if (!slug) {
    return responseJSON({ status: 'error', message: 'Unit pengguna tidak ditemukan.' });
  }

  const key = r2KeyFor_(auth.un, filename);
  let signed;
  try {
    signed = r2Presign_('PUT', key, 'PutObject');
  } catch (e) {
    return responseJSON({ status: 'error', message: e.message });
  }

  return responseJSON({
    status: 'success',
    uploadUrl: signed.url,
    key: key,
    publicUrl: signed.config.publicBase + '/' + key
  });
}

function deleteR2ObjectByKey_(key) {
  const targetKey = String(key == null ? '' : key).trim();
  if (!targetKey) {
    return { status: 'error', message: 'Key file tidak valid.' };
  }

  let signed;
  try {
    signed = r2Presign_('DELETE', targetKey, 'DeleteObject');
  } catch (e) {
    return { status: 'error', message: e.message };
  }

  try {
    const res = UrlFetchApp.fetch(signed.url, { method: 'delete', muteHttpExceptions: true });
    const code = res.getResponseCode();
    if (code < 200 || code >= 300) {
      return { status: 'error', message: 'Gagal menghapus file R2 (HTTP ' + code + ').' };
    }
    return { status: 'success', message: 'File R2 dihapus.' };
  } catch (e) {
    return { status: 'error', message: 'Gagal menghapus file R2.' };
  }
}

function handleDeleteR2Object(data) {
  return responseJSON(deleteR2ObjectByKey_(data.key));
}

function getR2Config_() {
  const props = PropertiesService.getScriptProperties();
  const config = {
    accountId: String(props.getProperty('R2_ACCOUNT_ID') || '').trim(),
    accessKeyId: String(props.getProperty('R2_ACCESS_KEY_ID') || '').trim(),
    secretAccessKey: String(props.getProperty('R2_SECRET_ACCESS_KEY') || '').trim(),
    bucket: String(props.getProperty('R2_BUCKET') || '').trim(),
    publicBase: String(props.getProperty('R2_PUBLIC_BASE') || '').trim().replace(/\/+$/, '')
  };

  const missing = [];
  if (!config.accountId) missing.push('R2_ACCOUNT_ID');
  if (!config.accessKeyId) missing.push('R2_ACCESS_KEY_ID');
  if (!config.secretAccessKey) missing.push('R2_SECRET_ACCESS_KEY');
  if (!config.bucket) missing.push('R2_BUCKET');
  if (!config.publicBase) missing.push('R2_PUBLIC_BASE');
  if (missing.length) {
    throw new Error('Script Property R2 belum lengkap: ' + missing.join(', '));
  }
  return config;
}

function r2KeyFor_(unit, filename) {
  const now = new Date();
  const pad = function (value) { return ('0' + value).slice(-2); };
  const stamp = now.getUTCFullYear() + '/' + pad(now.getUTCMonth() + 1) + '/' + pad(now.getUTCDate());
  const random = Math.random().toString(36).slice(2, 10);
  return r2UnitSlug_(unit) + '/' + stamp + '/' + Date.now() + '-' + random + '-' + sanitizeFilename_(filename);
}

function r2Presign_(method, key, xid) {
  const config = getR2Config_();
  const host = config.accountId + '.r2.cloudflarestorage.com';
  const now = new Date();
  const pad = function (value) { return ('0' + value).slice(-2); };
  const amzDate = now.getUTCFullYear() + pad(now.getUTCMonth() + 1) + pad(now.getUTCDate()) +
    'T' + pad(now.getUTCHours()) + pad(now.getUTCMinutes()) + pad(now.getUTCSeconds()) + 'Z';
  const dateStamp = amzDate.substring(0, 8);
  const scope = dateStamp + '/' + R2_REGION + '/' + R2_SERVICE + '/aws4_request';
  const canonicalUri = '/' + config.bucket + '/' + r2EncodeKeyPath_(key);
  const params = {
    'X-Amz-Algorithm': 'AWS4-HMAC-SHA256',
    'X-Amz-Content-Sha256': 'UNSIGNED-PAYLOAD',
    'X-Amz-Credential': config.accessKeyId + '/' + scope,
    'X-Amz-Date': amzDate,
    'X-Amz-Expires': String(R2_UPLOAD_EXPIRY_SECONDS),
    'X-Amz-SignedHeaders': 'host',
    'x-id': xid
  };

  const canonicalQuery = Object.keys(params).sort().map(function (name) {
    return rfc3986_(name) + '=' + rfc3986_(params[name]);
  }).join('&');
  const canonicalHeaders = 'host:' + host + '\n';
  const canonicalRequest = [method, canonicalUri, canonicalQuery, canonicalHeaders, 'host', 'UNSIGNED-PAYLOAD'].join('\n');
  const stringToSign = ['AWS4-HMAC-SHA256', amzDate, scope, sha256Hex_(canonicalRequest)].join('\n');

  const kDate = hmacSha256Bytes_(utf8Bytes_('AWS4' + config.secretAccessKey), utf8Bytes_(dateStamp));
  const kRegion = hmacSha256Bytes_(kDate, utf8Bytes_(R2_REGION));
  const kService = hmacSha256Bytes_(kRegion, utf8Bytes_(R2_SERVICE));
  const kSigning = hmacSha256Bytes_(kService, utf8Bytes_('aws4_request'));
  const signature = bytesToHex_(hmacSha256Bytes_(kSigning, utf8Bytes_(stringToSign)));

  return {
    url: 'https://' + host + canonicalUri + '?' + canonicalQuery + '&X-Amz-Signature=' + signature,
    config: config
  };
}

function hmacSha256Bytes_(keyBytes, valueBytes) {
  let key = unsignedBytes_(keyBytes);
  if (key.length > 64) key = sha256Bytes_(key);

  const padded = [];
  for (let i = 0; i < 64; i++) padded.push(i < key.length ? key[i] : 0);

  const inner = sha256Bytes_(concatBytes_(xorBytes_(padded, 0x36), valueBytes));
  const outer = sha256Bytes_(concatBytes_(xorBytes_(padded, 0x5c), inner));
  return outer;
}

function sha256Bytes_(bytes) {
  const k = [
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
  ];

  const msg = unsignedBytes_(bytes).slice(0);
  const bitLength = msg.length * 8;
  msg.push(0x80);
  while (msg.length % 64 !== 56) msg.push(0);

  const high = Math.floor(bitLength / 0x100000000);
  const low = bitLength >>> 0;
  msg.push((high >>> 24) & 0xff, (high >>> 16) & 0xff, (high >>> 8) & 0xff, high & 0xff);
  msg.push((low >>> 24) & 0xff, (low >>> 16) & 0xff, (low >>> 8) & 0xff, low & 0xff);

  const h = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19];
  const w = new Array(64);

  for (let offset = 0; offset < msg.length; offset += 64) {
    for (let i = 0; i < 16; i++) {
      const j = offset + i * 4;
      w[i] = (msg[j] << 24) | (msg[j + 1] << 16) | (msg[j + 2] << 8) | msg[j + 3];
    }

    for (let i = 16; i < 64; i++) {
      const s0 = rotr_(w[i - 15], 7) ^ rotr_(w[i - 15], 18) ^ (w[i - 15] >>> 3);
      const s1 = rotr_(w[i - 2], 17) ^ rotr_(w[i - 2], 19) ^ (w[i - 2] >>> 10);
      w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0;
    }

    let a = h[0];
    let b = h[1];
    let c = h[2];
    let d = h[3];
    let e = h[4];
    let f = h[5];
    let g = h[6];
    let hh = h[7];

    for (let i = 0; i < 64; i++) {
      const s1 = rotr_(e, 6) ^ rotr_(e, 11) ^ rotr_(e, 25);
      const ch = (e & f) ^ (~e & g);
      const temp1 = (hh + s1 + ch + k[i] + w[i]) | 0;
      const s0 = rotr_(a, 2) ^ rotr_(a, 13) ^ rotr_(a, 22);
      const maj = (a & b) ^ (a & c) ^ (b & c);
      const temp2 = (s0 + maj) | 0;

      hh = g;
      g = f;
      f = e;
      e = (d + temp1) | 0;
      d = c;
      c = b;
      b = a;
      a = (temp1 + temp2) | 0;
    }

    h[0] = (h[0] + a) | 0;
    h[1] = (h[1] + b) | 0;
    h[2] = (h[2] + c) | 0;
    h[3] = (h[3] + d) | 0;
    h[4] = (h[4] + e) | 0;
    h[5] = (h[5] + f) | 0;
    h[6] = (h[6] + g) | 0;
    h[7] = (h[7] + hh) | 0;
  }

  return wordsToBytes_(h);
}

function rotr_(value, shift) {
  return (value >>> shift) | (value << (32 - shift));
}

function wordsToBytes_(words) {
  const bytes = [];
  for (let i = 0; i < words.length; i++) {
    const value = words[i] >>> 0;
    bytes.push((value >>> 24) & 0xff, (value >>> 16) & 0xff, (value >>> 8) & 0xff, value & 0xff);
  }
  return bytes;
}

function sha256Hex_(value) {
  return bytesToHex_(sha256Bytes_(utf8Bytes_(value)));
}

function unsignedBytes_(bytes) {
  return bytes.map(function (value) { return (value + 256) % 256; });
}

function xorBytes_(bytes, mask) {
  return bytes.map(function (value) { return ((value + 256) % 256) ^ mask; });
}

function concatBytes_(first, second) {
  const result = first.slice(0);
  for (let i = 0; i < second.length; i++) result.push((second[i] + 256) % 256);
  return result;
}

function utf8Bytes_(value) {
  const str = String(value);
  const bytes = [];

  for (let i = 0; i < str.length; i++) {
    const code = str.charCodeAt(i);

    if (code < 0x80) {
      bytes.push(code);
    } else if (code < 0x800) {
      bytes.push(0xc0 | (code >> 6), 0x80 | (code & 0x3f));
    } else if (code >= 0xd800 && code <= 0xdbff && i + 1 < str.length) {
      const next = str.charCodeAt(i + 1);
      if (next >= 0xdc00 && next <= 0xdfff) {
        const codePoint = 0x10000 + ((code - 0xd800) << 10) + (next - 0xdc00);
        bytes.push(
          0xf0 | (codePoint >> 18),
          0x80 | ((codePoint >> 12) & 0x3f),
          0x80 | ((codePoint >> 6) & 0x3f),
          0x80 | (codePoint & 0x3f)
        );
        i++;
      } else {
        bytes.push(0xef, 0xbf, 0xbd);
      }
    } else if (code >= 0xdc00 && code <= 0xdfff) {
      bytes.push(0xef, 0xbf, 0xbd);
    } else {
      bytes.push(0xe0 | (code >> 12), 0x80 | ((code >> 6) & 0x3f), 0x80 | (code & 0x3f));
    }
  }

  return bytes;
}

function bytesToHex_(bytes) {
  let result = '';
  for (let i = 0; i < bytes.length; i++) {
    const value = (bytes[i] + 256) % 256;
    result += (value < 16 ? '0' : '') + value.toString(16);
  }
  return result;
}

function rfc3986_(value) {
  return encodeURIComponent(value).replace(/[!'()*]/g, function (char) {
    return '%' + char.charCodeAt(0).toString(16).toUpperCase();
  });
}

function r2EncodeKeyPath_(key) {
  return String(key).split('/').map(rfc3986_).join('/');
}

function getMediaCacheVersion_() {
  const cache = CacheService.getScriptCache();
  let version = cache.get('MEDIA_VERSION');
  if (!version) {
    version = String(Date.now());
    cache.put('MEDIA_VERSION', version, 6 * 60 * 60);
  }
  return version;
}

function bumpMediaCache_() {
  CacheService.getScriptCache().put('MEDIA_VERSION', String(Date.now()), 6 * 60 * 60);
}

function handleGetMedia(params) {
  ensureDatabase_();
  const filterUnit = params.unit ? String(params.unit).trim() : '';
  const filterKategori = params.kategori ? String(params.kategori).trim() : '';
  const filterTaskId = params.task_id ? String(params.task_id).trim() : '';
  const filterStatus = params.status ? String(params.status).trim() : '';
  const includeDeleted = String(params.include_deleted || '') === 'true';
  const query = params.q ? String(params.q).trim().toLowerCase() : '';
  const dateFrom = params.date_from ? String(params.date_from).trim() : '';
  const dateTo = params.date_to ? String(params.date_to).trim() : '';
  const cache = CacheService.getScriptCache();
  const cacheKey = 'MEDIA:' + getMediaCacheVersion_() + ':' + [
    filterUnit, filterKategori, filterTaskId, filterStatus,
    includeDeleted ? '1' : '0', query, dateFrom, dateTo,
    params.limit || '', params.offset || ''
  ].join('|').slice(0, 180);
  const cached = cache.get(cacheKey);
  if (cached) {
    try { return responseJSON(JSON.parse(cached)); } catch (e) {}
  }

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const rows = sheet.getDataRange().getValues();
  const taskMap = getRundownMap_();
  const data = [];

  for (let i = 1; i < rows.length; i++) {
    if (!rows[i][0]) continue;

    const deletedAt = cell_(rows[i][18]).trim();
    const status = normalizeMediaStatus_(rows[i][14]);
    const taskId = cell_(rows[i][10]);
    const task = taskMap[taskId];

    if (!includeDeleted && deletedAt) continue;
    if (filterStatus && filterStatus !== 'all' && status !== filterStatus) continue;
    if (filterUnit && cell_(rows[i][2]).trim() !== filterUnit) continue;
    if (filterKategori && cell_(rows[i][4]).trim() !== filterKategori) continue;
    if (filterTaskId && taskId !== filterTaskId) continue;

    const item = {
      id: cell_(rows[i][0]),
      timestamp: cell_(rows[i][1]),
      unit: cell_(rows[i][2]),
      uploader: cell_(rows[i][3]),
      kategori: cell_(rows[i][4]),
      filename: cell_(rows[i][5]),
      filetype: cell_(rows[i][6]),
      drive_url: cell_(rows[i][7]),
      file_id: cell_(rows[i][8]),
      keterangan: cell_(rows[i][9]),
      task_id: taskId,
      storage_type: cell_(rows[i][11]).trim() || 'drive',
      batch_id: cell_(rows[i][12]).trim() || ('single-' + cell_(rows[i][0])),
      size_bytes: parseInt(cell_(rows[i][13]), 10) || 0,
      status: status,
      review_note: cell_(rows[i][15]).trim(),
      reviewed_by: cell_(rows[i][16]).trim(),
      reviewed_at: cell_(rows[i][17]).trim(),
      deleted_at: deletedAt,
      deleted_by: cell_(rows[i][19]).trim(),
      updated_at: cell_(rows[i][20]).trim(),
      poster_url: cell_(rows[i][21]).trim(),
      checksum: cell_(rows[i][22]).trim(),
      task_judul: task ? task.judul : '',
      task_schedule: task ? (task.tanggal + ' ' + task.jam) : ''
    };

    const itemDate = timestampDateKey_(item.timestamp);
    if (dateFrom && itemDate < dateFrom) continue;
    if (dateTo && itemDate > dateTo) continue;

    if (query) {
      const haystack = [item.filename, item.keterangan, item.uploader, item.unit, item.kategori]
        .join(' ').toLowerCase();
      if (haystack.indexOf(query) === -1) continue;
    }

    data.push(item);
  }

  data.reverse();

  const stats = {
    total: data.length,
    foto: data.filter(item => item.filetype !== 'video').length,
    video: data.filter(item => item.filetype === 'video').length,
    units: Array.from(new Set(data.map(item => item.unit).filter(Boolean))).length,
    published: data.filter(item => item.status === 'published').length,
    pending: data.filter(item => item.status === 'pending').length,
    storage_bytes: data.reduce((sum, item) => sum + (item.size_bytes || 0), 0)
  };

  const offset = Math.max(0, parseInt(params.offset, 10) || 0);
  const parsedLimit = parseInt(params.limit, 10);
  const limit = Number.isFinite(parsedLimit) && parsedLimit > 0 ? parsedLimit : 0;
  const page = limit ? data.slice(offset, offset + limit) : data.slice(offset);

  const response = {
    status: 'success',
    data: page,
    total: data.length,
    has_more: offset + page.length < data.length,
    stats: stats
  };
  cache.put(cacheKey, JSON.stringify(response), 60);
  return responseJSON(response);
}

function handleGetRundown() {
  return responseJSON({ status: 'success', data: getRundownTasks_() });
}

function handleAddRundown(data) {
  const tanggal = String(data.tanggal == null ? '' : data.tanggal).trim();
  const jam = String(data.jam == null ? '' : data.jam).trim();
  const judul = String(data.judul == null ? '' : data.judul).trim();
  const kategori = String(data.kategori == null ? '' : data.kategori).trim() || 'Candid_Lainnya';
  const lokasi = String(data.lokasi == null ? '' : data.lokasi).trim();
  const keterangan = String(data.keterangan == null ? '' : data.keterangan).trim();
  const assignedUnits = parseAssignedUnits_(data.assigned_units);

  if (!/^\d{4}-\d{2}-\d{2}$/.test(tanggal)) {
    return responseJSON({ status: 'error', message: 'Tanggal harus format YYYY-MM-DD.' });
  }
  if (!/^\d{2}:\d{2}$/.test(jam)) {
    return responseJSON({ status: 'error', message: 'Jam harus format HH:MM.' });
  }
  if (!judul) {
    return responseJSON({ status: 'error', message: 'Judul tugas wajib diisi.' });
  }

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Rundown');
  const id = 'RUN-' + Date.now() + '-' + Math.floor(Math.random() * 1000);
  const createdAt = nowText_();

  sheet.appendRow([id, tanggal, jam, judul, kategori, lokasi, keterangan, createdAt, createdAt, assignedUnits.join(', ')]);
  logAudit_('addRundown', 'rundown', id, judul, data._auth ? data._auth.u : 'admin', data._auth ? data._auth.r : 'admin');
  return responseJSON({
    status: 'success',
    message: 'Rundown berhasil ditambahkan',
    data: { id: id, tanggal: tanggal, jam: jam, judul: judul, kategori: kategori, lokasi: lokasi, keterangan: keterangan, assigned_units: assignedUnits }
  });
}

function handleUpdateRundown(data) {
  const id = String(data.id == null ? '' : data.id).trim();
  const tanggal = String(data.tanggal == null ? '' : data.tanggal).trim();
  const jam = String(data.jam == null ? '' : data.jam).trim();
  const judul = String(data.judul == null ? '' : data.judul).trim();
  const kategori = String(data.kategori == null ? '' : data.kategori).trim() || 'Candid_Lainnya';
  const lokasi = String(data.lokasi == null ? '' : data.lokasi).trim();
  const keterangan = String(data.keterangan == null ? '' : data.keterangan).trim();
  const assignedUnits = parseAssignedUnits_(data.assigned_units);

  if (!id) return responseJSON({ status: 'error', message: 'ID rundown tidak valid.' });
  if (!/^\d{4}-\d{2}-\d{2}$/.test(tanggal)) return responseJSON({ status: 'error', message: 'Tanggal harus format YYYY-MM-DD.' });
  if (!/^\d{2}:\d{2}$/.test(jam)) return responseJSON({ status: 'error', message: 'Jam harus format HH:MM.' });
  if (!judul) return responseJSON({ status: 'error', message: 'Judul tugas wajib diisi.' });

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Rundown');
  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]) !== id) continue;
    sheet.getRange(i + 1, 2).setValue(tanggal);
    sheet.getRange(i + 1, 3).setValue(jam);
    sheet.getRange(i + 1, 4).setValue(judul);
    sheet.getRange(i + 1, 5).setValue(kategori);
    sheet.getRange(i + 1, 6).setValue(lokasi);
    sheet.getRange(i + 1, 7).setValue(keterangan);
    sheet.getRange(i + 1, 9).setValue(nowText_());
    sheet.getRange(i + 1, 10).setValue(assignedUnits.join(', '));
    logAudit_('updateRundown', 'rundown', id, judul);
    return responseJSON({
      status: 'success',
      message: 'Rundown diperbarui',
      data: { id: id, tanggal: tanggal, jam: jam, judul: judul, kategori: kategori, lokasi: lokasi, keterangan: keterangan, assigned_units: assignedUnits }
    });
  }

  return responseJSON({ status: 'error', message: 'Rundown tidak ditemukan.' });
}

function parseAssignedUnits_(value) {
  if (Array.isArray(value)) {
    return value.map(item => String(item == null ? '' : item).trim()).filter(Boolean);
  }
  return String(value == null ? '' : value)
    .split(/[\n,]+/)
    .map(item => item.trim())
    .filter(Boolean);
}

function handleDeleteRundown(id) {
  const targetId = String(id == null ? '' : id).trim();
  if (!targetId) {
    return responseJSON({ status: 'error', message: 'ID rundown tidak valid.' });
  }

  const rundownSheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Rundown');
  const rundownRows = rundownSheet.getDataRange().getValues();
  let found = false;
  for (let i = rundownRows.length - 1; i >= 1; i--) {
    if (cell_(rundownRows[i][0]) === targetId) {
      rundownSheet.deleteRow(i + 1);
      found = true;
    }
  }
  if (!found) {
    return responseJSON({ status: 'error', message: 'Rundown tidak ditemukan.' });
  }

  const progressSheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('TaskProgress');
  const progressRows = progressSheet.getDataRange().getValues();
  for (let i = progressRows.length - 1; i >= 1; i--) {
    if (cell_(progressRows[i][0]) === targetId) {
      progressSheet.deleteRow(i + 1);
    }
  }

  logAudit_('deleteRundown', 'rundown', targetId, 'dihapus', 'admin', 'admin');
  return responseJSON({ status: 'success', message: 'Rundown dihapus' });
}

function handleGetMyProgress(token) {
  if (!verifyToken_(token, ['media', 'admin'])) {
    return responseJSON({ status: 'error', message: 'Tidak diizinkan.' });
  }

  const auth = verifyToken_(token, ['media', 'admin']);
  const progress = getProgressMapForUnit_(auth.un);
  const unit = auth.un;
  const tasks = getRundownTasks_()
    .filter(task => !task.assigned_units.length || task.assigned_units.indexOf(unit) !== -1)
    .map(task => {
      const row = progress[task.id];
      return Object.assign({}, task, {
        status: row ? row.status : 'Belum',
        completed_at: row ? row.completed_at : '',
        media_id: row ? row.media_id : ''
      });
    });

  const completed = tasks.filter(task => task.status === 'Selesai').length;
  const total = tasks.length;
  const percent = total ? Math.round((completed / total) * 100) : 0;

  return responseJSON({
    status: 'success',
    data: tasks,
    summary: { unit: auth.un, total: total, completed: completed, percent: percent }
  });
}

function handleGetTaskProgress(token) {
  if (!verifyToken_(token, ['admin'])) {
    return responseJSON({ status: 'error', message: 'Tidak diizinkan.' });
  }

  const tasks = getRundownTasks_();
  const units = getMediaUnits_();
  const progressRows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('TaskProgress').getDataRange().getValues();
  const completedMap = {};

  for (let i = 1; i < progressRows.length; i++) {
    const taskId = cell_(progressRows[i][0]).trim();
    const unit = cell_(progressRows[i][1]).trim();
    const status = cell_(progressRows[i][2]).trim();
    if (!taskId || status !== 'Selesai') continue;
    if (units.indexOf(unit) === -1) continue;
    if (!completedMap[taskId]) completedMap[taskId] = {};
    completedMap[taskId][unit] = true;
  }

  const data = tasks.map(task => {
    const assigned = (task.assigned_units.length ? task.assigned_units : units)
      .filter(unit => units.indexOf(unit) !== -1);
    const completedUnits = (completedMap[task.id] ? Object.keys(completedMap[task.id]) : [])
      .filter(unit => assigned.indexOf(unit) !== -1).length;
    const totalUnits = assigned.length;
    return Object.assign({}, task, {
      completed_units: completedUnits,
      total_units: totalUnits,
      percent: totalUnits ? Math.round((completedUnits / totalUnits) * 100) : 0
    });
  });

  const totalAssignments = data.reduce((sum, task) => sum + task.total_units, 0);
  const totalCompleted = data.reduce((sum, task) => sum + task.completed_units, 0);
  const percent = totalAssignments ? Math.round((totalCompleted / totalAssignments) * 100) : 0;

  return responseJSON({
    status: 'success',
    data: data,
    summary: {
      total_tasks: tasks.length,
      total_units: units.length,
      total_assignments: totalAssignments,
      total_completed: totalCompleted,
      percent: percent
    }
  });
}

function handleGetStats(token) {
  if (!verifyToken_(token, ['admin'])) {
    return responseJSON({ status: 'error', message: 'Tidak diizinkan.' });
  }

  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media').getDataRange().getValues();
  const items = [];
  const perDay = {};
  const perUnit = {};
  const perKategori = {};
  let storageDrive = 0;
  let storageR2 = 0;

  for (let i = 1; i < rows.length; i++) {
    if (!rows[i][0]) continue;
    if (cell_(rows[i][18]).trim()) continue;
    if (normalizeMediaStatus_(rows[i][14]) !== 'published') continue;

    const item = {
      timestamp: cell_(rows[i][1]),
      unit: cell_(rows[i][2]),
      kategori: cell_(rows[i][4]),
      filetype: cell_(rows[i][6]),
      storage_type: cell_(rows[i][11]).trim() || 'drive',
      size_bytes: parseInt(cell_(rows[i][13]), 10) || 0
    };
    items.push(item);

    const day = timestampDateKey_(item.timestamp);
    if (day) perDay[day] = (perDay[day] || 0) + 1;
    if (item.unit) perUnit[item.unit] = (perUnit[item.unit] || 0) + 1;
    if (item.kategori) perKategori[item.kategori] = (perKategori[item.kategori] || 0) + 1;
    if (item.storage_type === 'r2') storageR2 += item.size_bytes;
    else storageDrive += item.size_bytes;
  }

  return responseJSON({
    status: 'success',
    summary: {
      total: items.length,
      foto: items.filter(item => item.filetype !== 'video').length,
      video: items.filter(item => item.filetype === 'video').length,
      units: Object.keys(perUnit).length,
      storage_drive: storageDrive,
      storage_r2: storageR2
    },
    per_day: perDay,
    per_unit: perUnit,
    per_kategori: perKategori
  });
}

function handleBackfillMediaSizes(data) {
  const limit = Math.max(1, Math.min(parseInt(data.limit, 10) || 100, 500));
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const rows = sheet.getDataRange().getValues();
  let processed = 0;

  for (let i = 1; i < rows.length && processed < limit; i++) {
    if (!rows[i][0]) continue;
    if (parseInt(cell_(rows[i][13]), 10) > 0) continue;
    const storageType = cell_(rows[i][11]).trim() || 'drive';
    const fileId = cell_(rows[i][8]);
    let size = 0;

    try {
      if (storageType === 'r2') {
        const res = UrlFetchApp.fetch(cell_(rows[i][7]), {
          method: 'get',
          headers: { Range: 'bytes=0-0' },
          muteHttpExceptions: true,
          followRedirects: true
        });
        const range = res.getHeaders()['Content-Range'] || res.getHeaders()['content-range'] || '';
        const match = /\/(\d+)\s*$/.exec(String(range));
        size = match ? parseInt(match[1], 10) : 0;
      } else if (fileId) {
        size = DriveApp.getFileById(fileId).getSize();
      }
    } catch (e) {
      size = 0;
    }

    if (size > 0) {
      sheet.getRange(i + 1, 14).setValue(size);
      processed += 1;
    }
  }

  logAudit_('backfillMediaSizes', 'media', '', 'processed=' + processed, 'admin', 'admin');
  return responseJSON({ status: 'success', message: 'Backfill selesai.', processed: processed });
}

function handleGetAuditLog(params) {
  if (!verifyToken_(params.token, ['admin'])) {
    return responseJSON({ status: 'error', message: 'Tidak diizinkan.' });
  }

  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('AuditLog').getDataRange().getValues();
  const action = params.action ? String(params.action).trim().toLowerCase() : '';
  const actor = params.actor ? String(params.actor).trim().toLowerCase() : '';
  const limit = Math.max(1, Math.min(parseInt(params.limit, 10) || 200, 1000));
  const data = [];

  for (let i = rows.length - 1; i >= 1 && data.length < limit; i--) {
    const entry = {
      timestamp: cell_(rows[i][0]),
      actor: cell_(rows[i][1]),
      role: cell_(rows[i][2]),
      action: cell_(rows[i][3]),
      entity_type: cell_(rows[i][4]),
      entity_id: cell_(rows[i][5]),
      detail: cell_(rows[i][6])
    };
    if (action && entry.action.toLowerCase().indexOf(action) === -1) continue;
    if (actor && entry.actor.toLowerCase().indexOf(actor) === -1) continue;
    data.push(entry);
  }

  return responseJSON({ status: 'success', data: data });
}

function handleGetUsers(token) {
  if (!verifyToken_(token, ['admin'])) {
    return responseJSON({ status: 'error', message: 'Tidak diizinkan.' });
  }

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const rows = sheet.getDataRange().getValues();
  const users = [];
  for (let i = 1; i < rows.length; i++) {
    if (!rows[i][0]) continue;
    users.push({
      username: cell_(rows[i][0]),
      role: cell_(rows[i][2]),
      unit: cell_(rows[i][3]),
      nama: cell_(rows[i][4]),
      telepon: cell_(rows[i][5]),
      email: cell_(rows[i][6]),
      is_active: !/^(FALSE|0|NO)$/i.test(cell_(rows[i][7]).trim()),
      last_login_at: cell_(rows[i][14])
    });
  }
  return responseJSON({ status: 'success', users: users });
}

function handleAddUser(data) {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const username = String(data.username == null ? '' : data.username).trim();
  const password = String(data.password == null ? '' : data.password);
  const role = data.role === 'admin' ? 'admin' : 'media';
  const unit = String(data.unit == null ? '' : data.unit).trim();
  const nama = String(data.nama == null ? '' : data.nama).trim();
  const telepon = String(data.telepon == null ? '' : data.telepon).trim();
  const email = String(data.email == null ? '' : data.email).trim();

  if (!username || !password || !unit || !nama) {
    return responseJSON({ status: 'error', message: 'Username, password, unit, dan nama wajib diisi.' });
  }

  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]).toLowerCase() === username.toLowerCase()) {
      return responseJSON({ status: 'error', message: 'Username sudah digunakan.' });
    }
  }

  sheet.appendRow([
    username, '', role, unit, nama, telepon, email,
    'TRUE', '', '', '', 'FALSE', '0', '', '', '0', nowText_()
  ]);
  setUserPassword_(sheet, sheet.getLastRow() - 1, password);
  logAudit_('addUser', 'user', username, unit + ' / ' + nama, 'admin', 'admin');
  return responseJSON({ status: 'success', message: 'User berhasil ditambahkan' });
}

function findUserRow_(sheet, username) {
  const target = String(username == null ? '' : username).trim().toLowerCase();
  if (!target) return null;
  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]).trim().toLowerCase() === target) {
      return { row: i, values: rows[i] };
    }
  }
  return null;
}

function handleUpdateUser(data) {
  const auth = data._auth || {};
  const username = String(data.username == null ? '' : data.username).trim();
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const found = findUserRow_(sheet, username);
  if (!found) {
    return responseJSON({ status: 'error', message: 'User tidak ditemukan.' });
  }

  const role = data.role === 'admin' ? 'admin' : 'media';
  const unit = String(data.unit == null ? cell_(found.values[3]) : data.unit).trim();
  const nama = String(data.nama == null ? cell_(found.values[4]) : data.nama).trim();
  const telepon = String(data.telepon == null ? cell_(found.values[5]) : data.telepon).trim();
  const email = String(data.email == null ? cell_(found.values[6]) : data.email).trim();
  const active = data.is_active === undefined ? !/^(FALSE|0|NO)$/i.test(cell_(found.values[7]).trim()) : !!data.is_active;

  if (!unit || !nama) {
    return responseJSON({ status: 'error', message: 'Unit dan nama wajib diisi.' });
  }
  if (auth.u === username && !active) {
    return responseJSON({ status: 'error', message: 'Tidak dapat menonaktifkan akun sendiri.' });
  }

  sheet.getRange(found.row + 1, 3).setValue(role);
  sheet.getRange(found.row + 1, 4).setValue(unit);
  sheet.getRange(found.row + 1, 5).setValue(nama);
  sheet.getRange(found.row + 1, 6).setValue(telepon);
  sheet.getRange(found.row + 1, 7).setValue(email);
  sheet.getRange(found.row + 1, 8).setValue(active ? 'TRUE' : 'FALSE');

  logAudit_('updateUser', 'user', username, unit + ' / ' + nama, auth.u || 'admin', auth.r || 'admin');
  return responseJSON({ status: 'success', message: 'Akun diperbarui.' });
}

function handleResetUserPassword(data) {
  const auth = data._auth || {};
  const username = String(data.username == null ? '' : data.username).trim();
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const found = findUserRow_(sheet, username);
  if (!found) {
    return responseJSON({ status: 'error', message: 'User tidak ditemukan.' });
  }

  const tempPassword = 'persawi' + Math.floor(1000 + Math.random() * 9000);
  setUserPassword_(sheet, found.row, tempPassword);
  sheet.getRange(found.row + 1, 12).setValue('TRUE');
  sheet.getRange(found.row + 1, 16).setValue((parseInt(cell_(found.values[15]), 10) || 0) + 1);

  logAudit_('resetUserPassword', 'user', username, 'password sementara diterbitkan', auth.u || 'admin', auth.r || 'admin');
  return responseJSON({ status: 'success', message: 'Password sementara berhasil dibuat.', password: tempPassword });
}

function handleSetUserActive(data) {
  const auth = data._auth || {};
  const username = String(data.username == null ? '' : data.username).trim();
  const active = !!data.active;
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const found = findUserRow_(sheet, username);
  if (!found) {
    return responseJSON({ status: 'error', message: 'User tidak ditemukan.' });
  }
  if (auth.u === username && !active) {
    return responseJSON({ status: 'error', message: 'Tidak dapat menonaktifkan akun sendiri.' });
  }

  sheet.getRange(found.row + 1, 8).setValue(active ? 'TRUE' : 'FALSE');
  logAudit_('setUserActive', 'user', username, active ? 'aktif' : 'nonaktif', auth.u || 'admin', auth.r || 'admin');
  return responseJSON({ status: 'success', message: active ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.' });
}

function setUserPassword_(sheet, rowIndex, password) {
  const fields = buildPasswordFields_(password);
  sheet.getRange(rowIndex + 1, 2).setValue('');
  sheet.getRange(rowIndex + 1, 9).setValue(fields.salt);
  sheet.getRange(rowIndex + 1, 10).setValue(fields.hash);
  sheet.getRange(rowIndex + 1, 11).setValue(fields.algo);
}

function getAuthIterations_() {
  const config = getAppConfig();
  const value = parseInt(config.AUTH_ITERATIONS, 10);
  if (!Number.isFinite(value) || value < 1000) return 5000;
  return Math.min(value, 50000);
}

function buildPasswordFields_(password) {
  const iterations = getAuthIterations_();
  const salt = Utilities.getUuid().replace(/-/g, '');
  return {
    salt: salt,
    hash: hashPassword_(String(password || ''), salt, iterations),
    algo: 'pbkdf2-sha256:' + iterations
  };
}

function hashPassword_(password, salt, iterations) {
  const iter = Math.max(1, parseInt(iterations, 10) || 5000);
  const passwordBytes = utf8Bytes_(String(password || ''));
  const saltBytes = utf8Bytes_(String(salt || ''));
  let u = hmacSha256Bytes_(passwordBytes, concatBytes_(saltBytes, [0, 0, 0, 1]));
  let result = u.slice();
  for (let i = 1; i < iter; i++) {
    u = hmacSha256Bytes_(passwordBytes, u);
    result = xorBytes_(result, u);
  }
  return bytesToHex_(result);
}

function verifyPassword_(row, password) {
  const hash = cell_(row[9]).trim();
  const salt = cell_(row[8]).trim();
  if (hash && salt) {
    const algo = cell_(row[10]);
    const match = /:(\d+)$/.exec(algo);
    const iterations = match ? parseInt(match[1], 10) : getAuthIterations_();
    return constantTimeEqual_(hashPassword_(String(password || ''), salt, iterations), hash);
  }
  return cell_(row[1]) === String(password == null ? '' : password);
}

function constantTimeEqual_(a, b) {
  const x = String(a || '');
  const y = String(b || '');
  if (x.length !== y.length) return false;
  let diff = 0;
  for (let i = 0; i < x.length; i++) {
    diff |= x.charCodeAt(i) ^ y.charCodeAt(i);
  }
  return diff === 0;
}

function parseTextDate_(value) {
  const match = /^(\d{2})\/(\d{2})\/(\d{4})\s+(\d{2}):(\d{2}):(\d{2})$/.exec(String(value || '').trim());
  if (!match) return null;
  return new Date(
    parseInt(match[3], 10), parseInt(match[2], 10) - 1, parseInt(match[1], 10),
    parseInt(match[4], 10), parseInt(match[5], 10), parseInt(match[6], 10)
  );
}

function formatTextDate_(date) {
  return Utilities.formatDate(date, Session.getScriptTimeZone(), 'dd/MM/yyyy HH:mm:ss');
}

function checkAndSendReminders() {
  const config = getAppConfig();
  if (!/^true$/i.test(String(config.REMINDER_ENABLED || ''))) {
    return { sent: 0, skipped: 0, reason: 'REMINDER_ENABLED=false' };
  }

  const hoursBefore = parseInt(config.REMINDER_HOURS_BEFORE, 10) || 12;
  const now = new Date();
  const windowEnd = new Date(now.getTime() + hoursBefore * 60 * 60 * 1000);
  const tasks = getRundownTasks_();
  const units = getMediaUnits_();

  const progressRows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('TaskProgress').getDataRange().getValues();
  const progress = {};
  for (let i = 1; i < progressRows.length; i++) {
    const taskId = cell_(progressRows[i][0]).trim();
    const unit = cell_(progressRows[i][1]).trim();
    if (!taskId || !unit) continue;
    if (!progress[taskId]) progress[taskId] = {};
    progress[taskId][unit] = cell_(progressRows[i][2]).trim();
  }

  const userRows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users').getDataRange().getValues();
  const mediaUsers = [];
  const adminUsers = [];
  for (let i = 1; i < userRows.length; i++) {
    const role = cell_(userRows[i][2]).trim();
    const active = !/^(FALSE|0|NO)$/i.test(cell_(userRows[i][7]).trim());
    const email = cell_(userRows[i][6]).trim();
    if (!active || !email) continue;
    const entry = { unit: cell_(userRows[i][3]).trim(), nama: cell_(userRows[i][4]).trim(), email: email };
    if (role === 'media') mediaUsers.push(entry);
    if (role === 'admin') adminUsers.push(entry);
  }

  const reminderRows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('ReminderLog').getDataRange().getValues();
  const alreadySent = {};
  for (let i = 1; i < reminderRows.length; i++) {
    const taskId = cell_(reminderRows[i][0]).trim();
    const unit = cell_(reminderRows[i][1]).trim();
    if (taskId && unit) alreadySent[taskId + '|' + unit] = true;
  }

  let sent = 0;
  let skipped = 0;
  const adminSummary = [];

  tasks.forEach(task => {
    const due = parseTaskDate_(task.tanggal, task.jam);
    if (!due || due < now || due > windowEnd) return;

    const assigned = (task.assigned_units.length ? task.assigned_units : units)
      .filter(unit => units.indexOf(unit) !== -1);
    const incomplete = [];

    assigned.forEach(unit => {
      if (progress[task.id] && progress[task.id][unit] === 'Selesai') return;
      incomplete.push(unit);
      const key = task.id + '|' + unit;
      if (alreadySent[key]) {
        skipped += 1;
        return;
      }

      const recipients = mediaUsers.filter(user => user.unit === unit);
      if (!recipients.length) {
        skipped += 1;
        return;
      }

      recipients.forEach(user => {
        try {
          MailApp.sendEmail({
            to: user.email,
            subject: '[PERSAWI] Pengingat tugas media: ' + task.judul,
            body: 'Halo ' + user.nama + ',\n\n' +
              'Tugas media "' + task.judul + '" dijadwalkan pada ' + task.tanggal + ' ' + task.jam + '.\n' +
              'Unit: ' + unit + '\n' +
              'Segera unggah dokumentasi melalui media.html.\n\n' +
              'Terima kasih.'
          });
          SpreadsheetApp.getActiveSpreadsheet().getSheetByName('ReminderLog')
            .appendRow([task.id, unit, user.email, nowText_(), 'sent']);
          alreadySent[key] = true;
          sent += 1;
        } catch (e) {
          skipped += 1;
        }
      });
    });

    if (incomplete.length) {
      adminSummary.push(task.tanggal + ' ' + task.jam + ' - ' + task.judul + ': ' + incomplete.join(', '));
    }
  });

  if (adminSummary.length && adminUsers.length) {
    const body = 'Unit yang belum menyelesaikan tugas segera:\n\n' + adminSummary.join('\n');
    adminUsers.forEach(admin => {
      try {
        MailApp.sendEmail({
          to: admin.email,
          subject: '[PERSAWI] Ringkasan tugas media belum selesai',
          body: body
        });
      } catch (e) {}
    });
  }

  return { sent: sent, skipped: skipped, tasks: adminSummary.length };
}

function handleRunReminders(data) {
  const result = checkAndSendReminders();
  return responseJSON({ status: 'success', message: 'Reminder dijalankan.', result: result });
}

function installReminderTrigger() {
  uninstallReminderTrigger();
  ScriptApp.newTrigger('checkAndSendReminders').timeBased().everyHours(1).create();
  return 'Trigger reminder dipasang.';
}

function uninstallReminderTrigger() {
  ScriptApp.getProjectTriggers().forEach(trigger => {
    if (trigger.getHandlerFunction() === 'checkAndSendReminders') {
      ScriptApp.deleteTrigger(trigger);
    }
  });
  return 'Trigger reminder dilepas.';
}

function findMediaRow_(sheet, id) {
  const targetId = String(id == null ? '' : id).trim();
  if (!targetId) return null;
  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]) === targetId) {
      return { row: i, values: rows[i] };
    }
  }
  return null;
}

function handlePurgeMedia(id, fileId) {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const found = findMediaRow_(sheet, id);
  if (!found) {
    return responseJSON({ status: 'error', message: 'Data media tidak ditemukan.' });
  }

  const values = found.values;
  const storedFileId = cell_(values[8]);
  const taskId = cell_(values[10]).trim();
  const unit = cell_(values[2]).trim();
  const storageType = cell_(values[11]).trim() || 'drive';
  const filename = cell_(values[5]);

  if (storageType === 'r2' && storedFileId) {
    const del = deleteR2ObjectByKey_(storedFileId);
    if (del.status !== 'success') {
      return responseJSON({ status: 'error', message: del.message || 'Gagal menghapus file R2.' });
    }
  } else if (storedFileId) {
    try {
      DriveApp.getFileById(storedFileId).setTrashed(true);
    } catch (e) {}
  }

  sheet.deleteRow(found.row + 1);

  if (taskId) {
    recalculateTaskProgress_(taskId, unit);
  }

  bumpMediaCache_();
  logAudit_('purgeMedia', 'media', cell_(values[0]), unit + ' / ' + filename, 'system', 'admin');
  return responseJSON({ status: 'success', message: 'Data dihapus permanen' });
}

function handleDeleteMedia(id, fileId) {
  return handlePurgeMedia(id, fileId);
}

function handleSoftDeleteMedia(data) {
  const auth = data._auth || {};
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const found = findMediaRow_(sheet, data.id);
  if (!found) {
    return responseJSON({ status: 'error', message: 'Data media tidak ditemukan.' });
  }

  const values = found.values;
  const unit = cell_(values[2]).trim();
  if (auth.r !== 'admin' && auth.un !== unit) {
    return responseJSON({ status: 'error', message: 'Tidak diizinkan menghapus data unit lain.' });
  }

  const now = nowText_();
  sheet.getRange(found.row + 1, 19).setValue(now);
  sheet.getRange(found.row + 1, 20).setValue(auth.u || 'media');
  sheet.getRange(found.row + 1, 21).setValue(now);

  const taskId = cell_(values[10]).trim();
  if (taskId) recalculateTaskProgress_(taskId, unit);

  bumpMediaCache_();
  logAudit_('softDeleteMedia', 'media', cell_(values[0]), unit + ' / ' + cell_(values[5]), auth.u || '', auth.r || '');
  return responseJSON({ status: 'success', message: 'Dokumentasi dipindahkan ke Trash.' });
}

function handleRestoreMedia(data) {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const found = findMediaRow_(sheet, data.id);
  if (!found) {
    return responseJSON({ status: 'error', message: 'Data media tidak ditemukan.' });
  }

  const values = found.values;
  sheet.getRange(found.row + 1, 19).setValue('');
  sheet.getRange(found.row + 1, 20).setValue('');
  sheet.getRange(found.row + 1, 21).setValue(nowText_());

  const taskId = cell_(values[10]).trim();
  if (taskId) recalculateTaskProgress_(taskId, cell_(values[2]).trim());

  bumpMediaCache_();
  logAudit_('restoreMedia', 'media', cell_(values[0]), cell_(values[5]), 'admin', 'admin');
  return responseJSON({ status: 'success', message: 'Dokumentasi dipulihkan.' });
}

function handleUpdateMedia(data) {
  const auth = data._auth || {};
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const found = findMediaRow_(sheet, data.id);
  if (!found) {
    return responseJSON({ status: 'error', message: 'Data media tidak ditemukan.' });
  }

  const values = found.values;
  const unit = cell_(values[2]).trim();
  if (auth.r !== 'admin' && auth.un !== unit) {
    return responseJSON({ status: 'error', message: 'Tidak diizinkan mengubah data unit lain.' });
  }

  const oldTaskId = cell_(values[10]).trim();
  const oldKategori = cell_(values[4]).trim();
  const oldKeterangan = cell_(values[9]).trim();
  const status = normalizeMediaStatus_(values[14]);
  const deletedAt = cell_(values[18]).trim();
  const fileId = cell_(values[8]);
  const uploader = cell_(values[3]);

  const newKeterangan = String(data.keterangan == null ? oldKeterangan : data.keterangan).trim();
  const newKategori = String(data.kategori == null ? oldKategori : data.kategori).trim() || oldKategori;
  const newTaskId = String(data.task_id == null ? oldTaskId : data.task_id).trim();

  if (newTaskId) {
    const task = getTaskById_(newTaskId);
    if (!task) {
      return responseJSON({ status: 'error', message: 'Tugas rundown tidak ditemukan.' });
    }
  }

  sheet.getRange(found.row + 1, 5).setValue(newKategori);
  sheet.getRange(found.row + 1, 10).setValue(newKeterangan);
  sheet.getRange(found.row + 1, 11).setValue(newTaskId);
  sheet.getRange(found.row + 1, 21).setValue(nowText_());

  if (oldTaskId && oldTaskId !== newTaskId) {
    recalculateTaskProgress_(oldTaskId, unit);
  }
  if (newTaskId && newTaskId !== oldTaskId && !deletedAt && status === 'published') {
    markTaskComplete_(newTaskId, unit, uploader, fileId, newKeterangan);
  }

  bumpMediaCache_();
  logAudit_('updateMedia', 'media', cell_(values[0]), 'keterangan=' + newKeterangan + ', task=' + newTaskId, auth.u || '', auth.r || '');
  return responseJSON({ status: 'success', message: 'Dokumentasi diperbarui.' });
}

function handleSetMediaStatus(data) {
  const auth = data._auth || {};
  const status = normalizeMediaStatus_(data.status);
  const note = String(data.note == null ? '' : data.note).trim();
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const found = findMediaRow_(sheet, data.id);
  if (!found) {
    return responseJSON({ status: 'error', message: 'Data media tidak ditemukan.' });
  }

  const values = found.values;
  const now = nowText_();
  sheet.getRange(found.row + 1, 15).setValue(status);
  sheet.getRange(found.row + 1, 16).setValue(note);
  sheet.getRange(found.row + 1, 17).setValue(auth.u || 'admin');
  sheet.getRange(found.row + 1, 18).setValue(now);
  sheet.getRange(found.row + 1, 21).setValue(now);

  const taskId = cell_(values[10]).trim();
  const unit = cell_(values[2]).trim();
  if (taskId) {
    recalculateTaskProgress_(taskId, unit);
    if (status === 'published' && !cell_(values[18]).trim()) {
      markTaskComplete_(taskId, unit, cell_(values[3]), cell_(values[8]), cell_(values[9]));
    }
  }

  bumpMediaCache_();
  logAudit_('setMediaStatus', 'media', cell_(values[0]), status + (note ? ' - ' + note : ''), auth.u || 'admin', auth.r || 'admin');
  return responseJSON({ status: 'success', message: 'Status dokumentasi diperbarui: ' + status });
}

function normalizeMediaStatus_(value) {
  const status = String(value == null ? '' : value).trim().toLowerCase();
  return MEDIA_STATUSES.indexOf(status) !== -1 ? status : 'published';
}

function logAudit_(action, entityType, entityId, detail, actor, role) {
  try {
    const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('AuditLog');
    if (!sheet) return;
    sheet.appendRow([
      nowText_(),
      String(actor || ''),
      String(role || ''),
      String(action || ''),
      String(entityType || ''),
      String(entityId || ''),
      String(detail || '').slice(0, 500)
    ]);
  } catch (e) {}
}

function storageLabel_(type) {
  return String(type || 'drive').toUpperCase();
}

function normalizeVisitorId_(value) {
  const id = String(value == null ? '' : value).trim().slice(0, 64);
  return /^[A-Za-z0-9_-]+$/.test(id) ? id : '';
}

function getAlbumStatCounts_(batchId) {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('AlbumStats').getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]).trim() === batchId) {
      return {
        likes: parseInt(cell_(rows[i][1]), 10) || 0,
        comments: parseInt(cell_(rows[i][2]), 10) || 0,
        views: parseInt(cell_(rows[i][3]), 10) || 0
      };
    }
  }
  return { likes: 0, comments: 0, views: 0 };
}

function incrementAlbumStat_(batchId, field, delta) {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('AlbumStats');
  const rows = sheet.getDataRange().getValues();
  const now = nowText_();
  let rowIndex = -1;

  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]).trim() === batchId) {
      rowIndex = i;
      break;
    }
  }

  if (rowIndex === -1) {
    sheet.appendRow([batchId, 0, 0, 0, now]);
    rowIndex = sheet.getLastRow() - 1;
  }

  const column = field === 'likes' ? 2 : (field === 'comments' ? 3 : 4);
  const current = parseInt(sheet.getRange(rowIndex + 1, column).getValue(), 10) || 0;
  sheet.getRange(rowIndex + 1, column).setValue(Math.max(0, current + delta));
  sheet.getRange(rowIndex + 1, 5).setValue(now);
}

function findLikeRow_(sheet, batchId, visitorId) {
  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]).trim() === batchId && cell_(rows[i][1]).trim() === visitorId) {
      return i;
    }
  }
  return -1;
}

function findViewRow_(sheet, batchId, visitorId) {
  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]).trim() === batchId && cell_(rows[i][1]).trim() === visitorId) {
      return i;
    }
  }
  return -1;
}

function albumExists_(batchId) {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media').getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    const rowBatch = cell_(rows[i][12]).trim() || ('single-' + cell_(rows[i][0]));
    if (rowBatch === batchId) return true;
  }
  return false;
}

function handleGetAlbumStats(params) {
  ensureDatabase_();
  const visitorId = normalizeVisitorId_(params.visitor_id);
  const statsRows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('AlbumStats').getDataRange().getValues();
  const data = {};

  for (let i = 1; i < statsRows.length; i++) {
    const batchId = cell_(statsRows[i][0]).trim();
    if (!batchId) continue;
    data[batchId] = {
      likes: parseInt(cell_(statsRows[i][1]), 10) || 0,
      comments: parseInt(cell_(statsRows[i][2]), 10) || 0,
      views: parseInt(cell_(statsRows[i][3]), 10) || 0,
      liked: false,
      viewed: false
    };
  }

  if (visitorId) {
    const likeRows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Likes').getDataRange().getValues();
    for (let i = 1; i < likeRows.length; i++) {
      const batchId = cell_(likeRows[i][0]).trim();
      if (batchId && cell_(likeRows[i][1]).trim() === visitorId && data[batchId]) {
        data[batchId].liked = true;
      }
    }

    const viewRows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Views').getDataRange().getValues();
    for (let i = 1; i < viewRows.length; i++) {
      const batchId = cell_(viewRows[i][0]).trim();
      if (batchId && cell_(viewRows[i][1]).trim() === visitorId && data[batchId]) {
        data[batchId].viewed = true;
      }
    }
  }

  return responseJSON({ status: 'success', data: data });
}

function handleLikeAlbum(data) {
  const batchId = String(data.batch_id == null ? '' : data.batch_id).trim();
  const visitorId = normalizeVisitorId_(data.visitor_id);
  if (!batchId) return responseJSON({ status: 'error', message: 'Album tidak valid.' });
  if (!visitorId) return responseJSON({ status: 'error', message: 'Visitor tidak valid.' });
  if (!albumExists_(batchId)) return responseJSON({ status: 'error', message: 'Album tidak ditemukan.' });

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Likes');
  if (findLikeRow_(sheet, batchId, visitorId) === -1) {
    sheet.appendRow([batchId, visitorId, nowText_()]);
    incrementAlbumStat_(batchId, 'likes', 1);
  }

  const stats = getAlbumStatCounts_(batchId);
  return responseJSON({ status: 'success', likes: stats.likes, comments: stats.comments, views: stats.views, liked: true });
}

function handleUnlikeAlbum(data) {
  const batchId = String(data.batch_id == null ? '' : data.batch_id).trim();
  const visitorId = normalizeVisitorId_(data.visitor_id);
  if (!batchId) return responseJSON({ status: 'error', message: 'Album tidak valid.' });
  if (!visitorId) return responseJSON({ status: 'error', message: 'Visitor tidak valid.' });
  if (!albumExists_(batchId)) return responseJSON({ status: 'error', message: 'Album tidak ditemukan.' });

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Likes');
  const rowIndex = findLikeRow_(sheet, batchId, visitorId);
  if (rowIndex !== -1) {
    sheet.deleteRow(rowIndex + 1);
    incrementAlbumStat_(batchId, 'likes', -1);
  }

  const stats = getAlbumStatCounts_(batchId);
  return responseJSON({ status: 'success', likes: stats.likes, comments: stats.comments, views: stats.views, liked: false });
}

function handleAddComment(data) {
  const batchId = String(data.batch_id == null ? '' : data.batch_id).trim();
  const visitorId = normalizeVisitorId_(data.visitor_id);
  const name = String(data.name == null ? '' : data.name).trim().slice(0, 40);
  const text = String(data.text == null ? '' : data.text).trim().slice(0, 500);
  const itemId = String(data.item_id == null ? batchId : data.item_id).trim();

  if (!batchId) return responseJSON({ status: 'error', message: 'Album tidak valid.' });
  if (!visitorId) return responseJSON({ status: 'error', message: 'Visitor tidak valid.' });
  if (!albumExists_(batchId)) return responseJSON({ status: 'error', message: 'Album tidak ditemukan.' });
  if (name.length < 2) return responseJSON({ status: 'error', message: 'Nama minimal 2 karakter.' });
  if (text.length < 2) return responseJSON({ status: 'error', message: 'Komentar minimal 2 karakter.' });

  const commentSheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Comments');
  const commentRows = commentSheet.getDataRange().getValues();
  const nowMs = Date.now();
  for (let i = 1; i < commentRows.length; i++) {
    if (cell_(commentRows[i][3]).trim() !== visitorId) continue;
    const last = parseTextDate_(commentRows[i][6]);
    if (last && nowMs - last.getTime() < 30000) {
      return responseJSON({ status: 'error', message: 'Tunggu 30 detik sebelum mengirim komentar lagi.' });
    }
  }

  const id = 'CMT-' + Date.now() + '-' + Math.floor(Math.random() * 1000);
  const createdAt = nowText_();
  commentSheet.appendRow([id, batchId, itemId, visitorId, name, text, createdAt, 'published']);
  incrementAlbumStat_(batchId, 'comments', 1);

  const stats = getAlbumStatCounts_(batchId);
  return responseJSON({
    status: 'success',
    comment: { id: id, batch_id: batchId, item_id: itemId, name: name, text: text, created_at: createdAt, status: 'published' },
    likes: stats.likes,
    comments: stats.comments,
    views: stats.views
  });
}

function handleGetComments(params) {
  ensureDatabase_();
  const batchId = String(params.batch_id == null ? '' : params.batch_id).trim();
  const limit = Math.max(1, Math.min(parseInt(params.limit, 10) || 100, 500));
  const admin = verifyToken_(params.token, ['admin']);
  const all = !!admin && String(params.all || '') === 'true';
  if (!batchId && !all) return responseJSON({ status: 'success', data: [] });
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Comments').getDataRange().getValues();
  const data = [];

  for (let i = rows.length - 1; i >= 1 && data.length < limit; i--) {
    if (batchId && cell_(rows[i][1]).trim() !== batchId) continue;
    const status = cell_(rows[i][7]).trim() || 'published';
    if (!admin && status !== 'published') continue;
    data.push({
      id: cell_(rows[i][0]),
      batch_id: cell_(rows[i][1]),
      item_id: cell_(rows[i][2]),
      name: cell_(rows[i][4]),
      text: cell_(rows[i][5]),
      created_at: cell_(rows[i][6]),
      status: status
    });
  }

  return responseJSON({ status: 'success', data: data });
}

function handleTrackView(data) {
  const batchId = String(data.batch_id == null ? '' : data.batch_id).trim();
  const visitorId = normalizeVisitorId_(data.visitor_id);
  if (!batchId) return responseJSON({ status: 'error', message: 'Album tidak valid.' });
  if (!visitorId) return responseJSON({ status: 'error', message: 'Visitor tidak valid.' });
  if (!albumExists_(batchId)) return responseJSON({ status: 'error', message: 'Album tidak ditemukan.' });

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Views');
  if (findViewRow_(sheet, batchId, visitorId) === -1) {
    sheet.appendRow([batchId, visitorId, nowText_()]);
    incrementAlbumStat_(batchId, 'views', 1);
  }

  const stats = getAlbumStatCounts_(batchId);
  return responseJSON({ status: 'success', likes: stats.likes, comments: stats.comments, views: stats.views, viewed: true });
}

function handleDeleteComment(data) {
  const auth = data._auth || {};
  const id = String(data.id == null ? '' : data.id).trim();
  if (!id) return responseJSON({ status: 'error', message: 'ID komentar tidak valid.' });

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Comments');
  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]) !== id) continue;
    const batchId = cell_(rows[i][1]).trim();
    sheet.deleteRow(i + 1);
    if (batchId) incrementAlbumStat_(batchId, 'comments', -1);
    logAudit_('deleteComment', 'comment', id, batchId, auth.u || 'admin', auth.r || 'admin');
    return responseJSON({ status: 'success', message: 'Komentar dihapus.' });
  }

  return responseJSON({ status: 'error', message: 'Komentar tidak ditemukan.' });
}

function handleUpdateConfig(configs) {
  const input = configs || {};
  const updates = {};
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Config');

  CONFIG_KEYS.forEach(key => {
    if (Object.prototype.hasOwnProperty.call(input, key)) {
      updates[key] = String(input[key] == null ? '' : input[key]).trim();
    }
  });

  if (updates.FOLDER_ID === CONFIG_PLACEHOLDER) {
    return responseJSON({ status: 'error', message: 'FOLDER_ID belum diisi dengan ID folder yang benar.' });
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'MAX_FILE_MB')) {
    const maxMb = parseInt(updates.MAX_FILE_MB, 10);
    if (!maxMb || maxMb < 1 || maxMb > 25) {
      return responseJSON({ status: 'error', message: 'Maksimal ukuran harus antara 1 dan 25 MB.' });
    }
    updates.MAX_FILE_MB = String(maxMb);
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'MAX_R2_MB')) {
    const maxR2Mb = parseInt(updates.MAX_R2_MB, 10);
    if (!maxR2Mb || maxR2Mb < 1 || maxR2Mb > 5120) {
      return responseJSON({ status: 'error', message: 'Maksimal ukuran R2 harus antara 1 dan 5120 MB.' });
    }
    updates.MAX_R2_MB = String(maxR2Mb);
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'DEFAULT_MEDIA_STATUS')) {
    if (MEDIA_STATUSES.indexOf(updates.DEFAULT_MEDIA_STATUS) === -1) {
      return responseJSON({ status: 'error', message: 'Status default tidak valid.' });
    }
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'GALLERY_PAGE_SIZE')) {
    const pageSize = parseInt(updates.GALLERY_PAGE_SIZE, 10);
    if (!pageSize || pageSize < 1 || pageSize > 200) {
      return responseJSON({ status: 'error', message: 'Ukuran halaman galeri harus 1–200.' });
    }
    updates.GALLERY_PAGE_SIZE = String(pageSize);
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'REMINDER_HOURS_BEFORE')) {
    const hours = parseInt(updates.REMINDER_HOURS_BEFORE, 10);
    if (!hours || hours < 1 || hours > 72) {
      return responseJSON({ status: 'error', message: 'Reminder harus 1–72 jam sebelum tugas.' });
    }
    updates.REMINDER_HOURS_BEFORE = String(hours);
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'AUTH_ITERATIONS')) {
    const iterations = parseInt(updates.AUTH_ITERATIONS, 10);
    if (!iterations || iterations < 1000 || iterations > 50000) {
      return responseJSON({ status: 'error', message: 'AUTH_ITERATIONS harus 1000–50000.' });
    }
    updates.AUTH_ITERATIONS = String(iterations);
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'AUTH_MAX_ATTEMPTS')) {
    const attempts = parseInt(updates.AUTH_MAX_ATTEMPTS, 10);
    if (!attempts || attempts < 1 || attempts > 20) {
      return responseJSON({ status: 'error', message: 'AUTH_MAX_ATTEMPTS harus 1–20.' });
    }
    updates.AUTH_MAX_ATTEMPTS = String(attempts);
  }

  if (Object.prototype.hasOwnProperty.call(updates, 'AUTH_LOCK_MINUTES')) {
    const lockMinutes = parseInt(updates.AUTH_LOCK_MINUTES, 10);
    if (!lockMinutes || lockMinutes < 1 || lockMinutes > 1440) {
      return responseJSON({ status: 'error', message: 'AUTH_LOCK_MINUTES harus 1–1440.' });
    }
    updates.AUTH_LOCK_MINUTES = String(lockMinutes);
  }

  ['ENABLE_MODERATION', 'REMINDER_ENABLED', 'ENABLE_PWA', 'FORCE_R2_ALL'].forEach(key => {
    if (Object.prototype.hasOwnProperty.call(updates, key)) {
      const value = String(updates[key]).toLowerCase();
      if (['true', 'false'].indexOf(value) === -1) {
        throw new Error(key + ' harus true atau false.');
      }
    }
  });

  Object.keys(updates).forEach(key => setConfigValue_(sheet, key, updates[key]));
  logAudit_('updateConfig', 'config', '', Object.keys(updates).join(','), 'admin', 'admin');
  return responseJSON({ status: 'success', message: 'Konfigurasi diperbarui' });
}

function handleChangePassword(data) {
  const auth = data._auth;
  const oldPassword = String(data.oldPassword == null ? '' : data.oldPassword);
  const newPassword = String(data.newPassword == null ? '' : data.newPassword);

  if (newPassword.length < 6) {
    return responseJSON({ status: 'error', message: 'Password baru minimal 6 karakter.' });
  }

  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
  const found = findUserRow_(sheet, auth.u);
  if (!found) {
    return responseJSON({ status: 'error', message: 'User tidak ditemukan.' });
  }

  if (!verifyPassword_(found.values, oldPassword)) {
    return responseJSON({ status: 'error', message: 'Password lama salah.' });
  }

  const fields = buildPasswordFields_(newPassword);

  return withLock_(function () {
    sheet.getRange(found.row + 1, 2).setValue('');
    sheet.getRange(found.row + 1, 9).setValue(fields.salt);
    sheet.getRange(found.row + 1, 10).setValue(fields.hash);
    sheet.getRange(found.row + 1, 11).setValue(fields.algo);
    sheet.getRange(found.row + 1, 12).setValue('FALSE');
    sheet.getRange(found.row + 1, 16).setValue((parseInt(cell_(found.values[15]), 10) || 0) + 1);
    logAudit_('changePassword', 'user', auth.u, 'password diubah', auth.u, auth.r);
    return responseJSON({ status: 'success', message: 'Password berhasil diubah.' });
  });
}

function getRundownTasks_() {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Rundown').getDataRange().getValues();
  const tasks = [];
  for (let i = 1; i < rows.length; i++) {
    if (!rows[i][0]) continue;
    tasks.push({
      id: cell_(rows[i][0]),
      tanggal: cell_(rows[i][1]),
      jam: cell_(rows[i][2]),
      judul: cell_(rows[i][3]),
      kategori: cell_(rows[i][4]),
      lokasi: cell_(rows[i][5]),
      keterangan: cell_(rows[i][6]),
      created_at: cell_(rows[i][7]),
      updated_at: cell_(rows[i][8]),
      assigned_units: parseAssignedUnits_(rows[i][9])
    });
  }
  tasks.sort((a, b) => (a.tanggal + ' ' + a.jam).localeCompare(b.tanggal + ' ' + b.jam));
  return tasks;
}

function getRundownMap_() {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Rundown').getDataRange().getValues();
  const map = {};
  for (let i = 1; i < rows.length; i++) {
    if (!rows[i][0]) continue;
    map[cell_(rows[i][0])] = {
      id: cell_(rows[i][0]),
      tanggal: cell_(rows[i][1]),
      jam: cell_(rows[i][2]),
      judul: cell_(rows[i][3]),
      kategori: cell_(rows[i][4]),
      lokasi: cell_(rows[i][5]),
      keterangan: cell_(rows[i][6]),
      assigned_units: parseAssignedUnits_(rows[i][9])
    };
  }
  return map;
}

function getTaskById_(id) {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Rundown').getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]) === id) {
      return {
        id: cell_(rows[i][0]),
        tanggal: cell_(rows[i][1]),
        jam: cell_(rows[i][2]),
        judul: cell_(rows[i][3]),
        kategori: cell_(rows[i][4]),
        lokasi: cell_(rows[i][5]),
        keterangan: cell_(rows[i][6]),
        assigned_units: parseAssignedUnits_(rows[i][9])
      };
    }
  }
  return null;
}

function getProgressMapForUnit_(unit) {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('TaskProgress').getDataRange().getValues();
  const map = {};
  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][1]).trim() !== unit) continue;
    const taskId = cell_(rows[i][0]).trim();
    if (!taskId) continue;
    map[taskId] = {
      task_id: taskId,
      unit: cell_(rows[i][1]).trim(),
      status: cell_(rows[i][2]),
      completed_at: cell_(rows[i][3]),
      completed_by: cell_(rows[i][4]),
      media_id: cell_(rows[i][5]),
      keterangan: cell_(rows[i][6])
    };
  }
  return map;
}

function markTaskComplete_(taskId, unit, uploader, mediaId, keterangan) {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('TaskProgress');
  const rows = sheet.getDataRange().getValues();
  const completedAt = nowText_();

  for (let i = 1; i < rows.length; i++) {
    if (cell_(rows[i][0]) === taskId && cell_(rows[i][1]) === unit) {
      sheet.getRange(i + 1, 3).setValue('Selesai');
      sheet.getRange(i + 1, 4).setValue(completedAt);
      sheet.getRange(i + 1, 5).setValue(uploader);
      sheet.getRange(i + 1, 6).setValue(mediaId);
      sheet.getRange(i + 1, 7).setValue(keterangan);
      return;
    }
  }

  sheet.appendRow([taskId, unit, 'Selesai', completedAt, uploader, mediaId, keterangan]);
}

function recalculateTaskProgress_(taskId, unit) {
  const mediaSheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media');
  const mediaRows = mediaSheet.getDataRange().getValues();
  let latestMedia = null;

  for (let i = 1; i < mediaRows.length; i++) {
    if (cell_(mediaRows[i][10]).trim() !== taskId || cell_(mediaRows[i][2]).trim() !== unit) continue;
    if (cell_(mediaRows[i][18]).trim()) continue;
    if (normalizeMediaStatus_(mediaRows[i][14]) !== 'published') continue;
    if (cell_(mediaRows[i][8])) {
      latestMedia = {
        id: cell_(mediaRows[i][0]),
        fileId: cell_(mediaRows[i][8]),
        uploader: cell_(mediaRows[i][3]),
        keterangan: cell_(mediaRows[i][9])
      };
    }
  }

  const progressSheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('TaskProgress');
  const progressRows = progressSheet.getDataRange().getValues();

  for (let i = progressRows.length - 1; i >= 1; i--) {
    if (cell_(progressRows[i][0]).trim() !== taskId || cell_(progressRows[i][1]).trim() !== unit) continue;
    if (latestMedia) {
      progressSheet.getRange(i + 1, 6).setValue(latestMedia.fileId);
      progressSheet.getRange(i + 1, 5).setValue(latestMedia.uploader);
      progressSheet.getRange(i + 1, 7).setValue(latestMedia.keterangan);
    } else {
      progressSheet.deleteRow(i + 1);
    }
  }
}

function getMediaUnits_() {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users').getDataRange().getValues();
  const units = {};
  for (let i = 1; i < rows.length; i++) {
    const role = cell_(rows[i][2]).trim();
    const unit = cell_(rows[i][3]).trim();
    const active = cell_(rows[i][7]).trim().toUpperCase();
    if (active === 'FALSE' || active === '0' || active === 'NO') continue;
    if (role === 'media' && unit) units[unit] = true;
  }
  return Object.keys(units);
}

function getUnitStorageBytes_(unit) {
  const rows = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Media').getDataRange().getValues();
  let total = 0;
  for (let i = 1; i < rows.length; i++) {
    if (!rows[i][0]) continue;
    if (cell_(rows[i][2]).trim() !== unit) continue;
    if (cell_(rows[i][18]).trim()) continue;
    total += parseInt(cell_(rows[i][13]), 10) || 0;
  }
  return total;
}

function getAuthSecret_() {
  const props = PropertiesService.getScriptProperties();
  let secret = props.getProperty('AUTH_SECRET');
  if (!secret) {
    secret = Utilities.getUuid() + Utilities.getUuid();
    props.setProperty('AUTH_SECRET', secret);
  }
  return secret;
}

function createToken_(user, tokenVersion) {
  const payload = {
    u: user.username,
    r: user.role,
    un: user.unit,
    n: user.nama,
    tv: parseInt(tokenVersion, 10) || 0,
    exp: Date.now() + (SESSION_HOURS * 60 * 60 * 1000)
  };
  const body = base64UrlEncode_(JSON.stringify(payload));
  const signature = base64UrlEncode_(Utilities.computeHmacSha256Signature(getAuthSecret_(), body));
  return body + '.' + signature;
}

function verifyToken_(token, roles) {
  if (!token || typeof token !== 'string') return null;
  const parts = token.split('.');
  if (parts.length !== 2) return null;

  const expected = base64UrlEncode_(Utilities.computeHmacSha256Signature(getAuthSecret_(), parts[0]));
  if (expected !== parts[1]) return null;

  try {
    const payload = JSON.parse(base64UrlDecode_(parts[0]));
    if (!payload.exp || payload.exp < Date.now()) return null;
    if (roles && roles.indexOf(payload.r) === -1) return null;

    if (payload.tv !== undefined) {
      const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Users');
      if (!sheet) return null;
      const rows = sheet.getDataRange().getValues();
      let found = null;
      for (let i = 1; i < rows.length; i++) {
        if (cell_(rows[i][0]) === payload.u) {
          found = rows[i];
          break;
        }
      }
      if (!found) return null;
      if (/^(FALSE|0|NO)$/i.test(cell_(found[7]).trim())) return null;
      if ((parseInt(cell_(found[15]), 10) || 0) !== (parseInt(payload.tv, 10) || 0)) return null;
    }

    return payload;
  } catch (e) {
    return null;
  }
}

function base64UrlEncode_(value) {
  return Utilities.base64Encode(value)
    .replace(/\+/g, '-')
    .replace(/\//g, '_')
    .replace(/=+$/, '');
}

function base64UrlDecode_(value) {
  let base64 = value.replace(/-/g, '+').replace(/_/g, '/');
  while (base64.length % 4) base64 += '=';
  return Utilities.newBlob(Utilities.base64Decode(base64)).getDataAsString();
}

function getFolderId_(config) {
  const folderId = String((config && config.FOLDER_ID) || '').trim();
  if (!folderId || folderId === CONFIG_PLACEHOLDER) {
    throw new Error('FOLDER_ID belum diatur di sheet Config.');
  }
  return folderId;
}

function parseMaxMb_(value) {
  const maxMb = parseInt(value, 10);
  if (!Number.isFinite(maxMb) || maxMb < 1) return DEFAULT_MAX_MB;
  return Math.min(maxMb, DEFAULT_MAX_MB);
}

function parseMaxR2Mb_(value) {
  const maxMb = parseInt(value, 10);
  if (!Number.isFinite(maxMb) || maxMb < 1) return DEFAULT_MAX_R2_MB;
  return Math.min(maxMb, 5120);
}

function r2UnitSlug_(unit) {
  return String(unit || '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 60);
}

function getOrCreateUnitFolder_(mainFolder, unit) {
  const folders = mainFolder.getFoldersByName(unit);
  if (folders.hasNext()) return folders.next();
  return mainFolder.createFolder(unit);
}

function normalizePhone_(value) {
  const phone = String(value || '').replace(/[^0-9+]/g, '');
  if (/^\+?62/.test(phone)) {
    return '+' + phone.replace(/^\+/, '');
  }
  if (/^0/.test(phone)) {
    return '+62' + phone.slice(1);
  }
  return '';
}

function getNextUserId_() {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Config');
  const config = getAppConfig();
  const current = parseInt(config.USER_COUNTER, 10);
  const next = Number.isFinite(current) && current >= 0 ? current + 1 : 1;
  setConfigValue_(sheet, 'USER_COUNTER', String(next));
  return next;
}

function generateRegistrationUsername_(nama, id) {
  const firstName = String(nama || '').trim().split(/\s+/)[0] || 'USER';
  const slug = firstName.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 20) || 'USER';
  return slug + '_' + id;
}

function sanitizeFilename_(name) {
  const safe = String(name || 'file')
    .replace(/[\\/:*?"<>|\r\n]+/g, '_')
    .slice(0, 120)
    .trim();
  return safe || 'file';
}

function setConfigValue_(sheet, key, value) {
  CacheService.getScriptCache().remove('APP_CONFIG');
  const rows = sheet.getDataRange().getValues();
  for (let i = 1; i < rows.length; i++) {
    if (String(rows[i][0] == null ? '' : rows[i][0]).trim() === key) {
      sheet.getRange(i + 1, 2).setValue(value);
      return;
    }
  }
  sheet.appendRow([key, value]);
}

function nowText_() {
  return Utilities.formatDate(new Date(), Session.getScriptTimeZone(), 'dd/MM/yyyy HH:mm:ss');
}

function timestampDateKey_(value) {
  const text = String(value == null ? '' : value).trim();
  const dmy = /^(\d{2})\/(\d{2})\/(\d{4})/.exec(text);
  if (dmy) return dmy[3] + '-' + dmy[2] + '-' + dmy[1];
  const ymd = /^(\d{4})-(\d{2})-(\d{2})/.exec(text);
  if (ymd) return ymd[1] + '-' + ymd[2] + '-' + ymd[3];
  return '';
}

function parseTaskDate_(tanggal, jam) {
  const date = String(tanggal || '').trim();
  const time = String(jam || '00:00').trim();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return null;
  if (!/^\d{2}:\d{2}$/.test(time)) return null;
  const parsed = new Date(date + 'T' + time + ':00');
  return isNaN(parsed.getTime()) ? null : parsed;
}

function cell_(value) {
  return value == null ? '' : String(value);
}

function responseJSON(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj))
    .setMimeType(ContentService.MimeType.JSON);
}

/**
 * EXPORT UNTUK MIGRASI PHP + MARIADB
 * Jalankan dari editor Apps Script: exportAllSheets()
 * Output: JSON string berisi semua sheet (header + rows)
 *
 * Setelah migrasi selesai, hapus fungsi ini dari code.gs.
 */
function exportAllSheets() {
  const sheets = ['Config', 'Users', 'Media', 'Rundown', 'TaskProgress', 'AuditLog', 'ReminderLog', 'AlbumStats', 'Likes', 'Comments', 'Views'];
  const out = {};
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  sheets.forEach(function(name) {
    const sheet = ss.getSheetByName(name);
    if (sheet) {
      const range = sheet.getDataRange();
      const values = range.getValues();
      // Konversi ke array of arrays (baris = array kolom)
      out[name] = values.map(function(row) {
        return row.map(function(cell) {
          if (cell === null || cell === undefined) return '';
          if (cell instanceof Date) {
            return Utilities.formatDate(cell, Session.getScriptTimeZone(), 'dd/MM/yyyy HH:mm:ss');
          }
          return String(cell);
        });
      });
    } else {
      out[name] = [];
    }
  });
  const json = JSON.stringify(out);
  Logger.log('Exported %d sheets, total size: %d bytes', Object.keys(out).length, json.length);
  return json;
}