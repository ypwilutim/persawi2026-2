/**
 * PERSAWI 2026 - Konfigurasi Frontend
 *
 * Dual-run: Backend lama (Google Apps Script) dan backend baru (PHP + MariaDB)
 * berjalan paralel. Saat cutover, ubah API_URL ke backend PHP.
 *
 * Versi: 2026-11-17 (dual-run ready)
 *
 * API URL Saat Ini: Google Apps Script (produksi live)
 * API URL Backend Baru (PHP): https://persawi.ypwilutim.com/api.php
 *                               atau https://staging.ypwilutim.com/api.php (staging)
 *
 * Cara cutover:
 * 1. Deploy backend PHP ke hosting (lihat README.md)
 * 2. Import data dari Google Sheets (lihat migrate/import_from_gs.php)
 * 3. Ubah API_URL di bawah ke URL backend PHP
 * 4. Increment ?v= di semua HTML (config.js?v=YYYYMMDD)
 * 5. Hard refresh browser
 */

// -------------------------------------------------------------------
// API URL - UBAH SAAT CUTOVER
// -------------------------------------------------------------------
// Produksi saat ini (Google Apps Script):
const API_URL = "https://persawi.ypwilutim.com/api.php";

// Backend PHP (aktifkan setelah migrasi):
// const API_URL = "https://script.google.com/macros/s/AKfycbznAQWpPSUL3onec84BOVxflR1l_UQh9hrbW4XJQSsURkMpL4B9fdtzyajchqTxxlri/exec"; // Old Google Apps Script

// Staging PHP (untuk testing sebelum cutover):
// const API_URL = "https://staging.ypwilutim.com/api.php";

// -------------------------------------------------------------------
// Helper: API Get
// -------------------------------------------------------------------
async function apiGet(action, params) {
  const url = new URL(API_URL);
  url.searchParams.set('action', action);
  Object.entries(params || {}).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') {
      url.searchParams.set(key, value);
    }
  });
  const res = await fetch(url.toString());
  return res.json();
}

// -------------------------------------------------------------------
// Helper: API Post
// -------------------------------------------------------------------
async function apiPost(payload) {
  const res = await fetch(API_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'text/plain' },
    body: JSON.stringify(payload)
  });
  return res.json();
}

// -------------------------------------------------------------------
// Session helpers (localStorage)
// -------------------------------------------------------------------
function getStoredUser() {
  try {
    return JSON.parse(localStorage.getItem('persawi_user') || 'null');
  } catch (e) {
    return null;
  }
}

function getStoredToken() {
  return localStorage.getItem('persawi_token') || '';
}

function saveSession(user, token) {
  localStorage.setItem('persawi_user', JSON.stringify(user));
  localStorage.setItem('persawi_token', token || '');
}

function clearSession() {
  localStorage.removeItem('persawi_user');
  localStorage.removeItem('persawi_token');
}

// -------------------------------------------------------------------
// Default site config (fallback jika API tidak reachable)
// -------------------------------------------------------------------
const DEFAULT_SITE_CONFIG = {
  EVENT_NAME: "PERSAWI 2026",
  EVENT_SUBTITLE: "Perkemahan Santri Wahdah Islamiyah",
  EVENT_SLOGAN: "Tunas Muda Berjiwa Rabbani Menuju Luwu Timur Juara",
  SEKOLAH: "SDIT Insan Rabbani Malili",
  MAX_FILE_MB: "25",
  MAX_R2_MB: "2048",
  FORCE_R2_ALL: "true"
};

// -------------------------------------------------------------------
// Load site config dari API
// -------------------------------------------------------------------
async function loadSiteConfig() {
  let config = {};
  try {
    const result = await apiGet('getConfig');
    if (result.status === 'success') {
      config = result.config || {};
    }
  } catch (e) {
    console.error("Gagal memuat config:", e);
  }

  const merged = Object.assign({}, DEFAULT_SITE_CONFIG, config);
  const maxMb = parseInt(merged.MAX_FILE_MB, 10);
  merged.MAX_FILE_MB = String(Math.min(Number.isFinite(maxMb) && maxMb > 0 ? maxMb : 25, 25));
  const maxR2Mb = parseInt(merged.MAX_R2_MB, 10);
  merged.MAX_R2_MB = String(Math.min(Number.isFinite(maxR2Mb) && maxR2Mb > 0 ? maxR2Mb : 2048, 5120));
  return merged;
}

// -------------------------------------------------------------------
// Helper: parse sekolah dari comma-separated string
// -------------------------------------------------------------------
function parseSekolah(value) {
  return String(value == null ? '' : value)
    .split(/[\n,]+/)
    .map(item => item.trim())
    .filter(Boolean);
}

// -------------------------------------------------------------------
// Helper: escape HTML
// -------------------------------------------------------------------
function escapeHtml(value) {
  return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
    return {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    }[char];
  });
}

// -------------------------------------------------------------------
// Helper: safe URL (hanya HTTPS)
// -------------------------------------------------------------------
function safeUrl(value) {
  const url = String(value || '');
  return /^https:\/\//i.test(url) ? url : '#';
}

// -------------------------------------------------------------------
// Helper: format tanggal Indonesia
// -------------------------------------------------------------------
const HARI_ID = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
const BULAN_ID = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

function formatTanggalID(tanggal) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(tanggal || ''));
  if (!match) return tanggal || '-';
  const date = new Date(String(tanggal) + 'T00:00:00Z');
  return HARI_ID[date.getUTCDay()] + ', ' + Number(match[3]) + ' ' + BULAN_ID[Number(match[2]) - 1] + ' ' + match[1];
}

function formatJam(jam) {
  return jam ? String(jam) + ' WITA' : '-';
}

function isTaskOverdue(tanggal, jam) {
  if (!tanggal || !jam) return false;
  const due = new Date(String(tanggal) + 'T' + String(jam) + ':00');
  return due.getTime() < Date.now();
}

// -------------------------------------------------------------------
// Service Worker registration (PWA)
// -------------------------------------------------------------------
if (typeof window !== 'undefined' && 'serviceWorker' in navigator) {
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('sw.js').catch(function () {});
  });
}

// -------------------------------------------------------------------
// Offline indicator
// -------------------------------------------------------------------
if (typeof window !== 'undefined') {
  function updateOnlineStatus() {
    const existing = document.getElementById('offlineBanner');
    if (!navigator.onLine) {
      if (!existing) {
        const banner = document.createElement('div');
        banner.id = 'offlineBanner';
        banner.style.cssText = 'position:fixed;top:0;left:0;right:0;background:#dc2626;color:#fff;text-align:center;padding:8px;font-size:13px;font-weight:600;z-index:9999;';
        banner.textContent = '⚠️ Offline - data akan disimpan lokal dan disinkronkan saat online';
        document.body.prepend(banner);
      }
    } else {
      if (existing) existing.remove();
    }
  }
  window.addEventListener('online', updateOnlineStatus);
  window.addEventListener('offline', updateOnlineStatus);
  document.addEventListener('DOMContentLoaded', updateOnlineStatus);
}

// -------------------------------------------------------------------
// Helper: download file
// -------------------------------------------------------------------
function triggerDownload(href, filename) {
  const link = document.createElement('a');
  link.href = href;
  link.download = filename || '';
  link.target = '_blank';
  link.rel = 'noopener';
  document.body.appendChild(link);
  link.click();
  link.remove();
}

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  triggerDownload(url, filename || 'download');
  setTimeout(() => URL.revokeObjectURL(url), 30000);
}

function downloadDriveFile(fileId, filename) {
  if (!fileId) return;
  const url = 'https://drive.google.com/uc?export=download&id=' + encodeURIComponent(fileId);
  triggerDownload(url, filename || (fileId + '.bin'));
}

function downloadR2File(url, filename) {
  const target = safeUrl(url);
  if (target === '#') return;
  fetch(target)
    .then(res => {
      if (!res.ok) throw new Error('HTTP ' + res.status);
      return res.blob();
    })
    .then(blob => downloadBlob(blob, filename))
    .catch(() => window.open(target, '_blank', 'noopener'));
}

// -------------------------------------------------------------------
// Helper: load script once (untuk JSZip)
// -------------------------------------------------------------------
function loadScriptOnce(src) {
  return new Promise((resolve, reject) => {
    if (document.querySelector('script[data-src="' + src + '"]')) return resolve();
    const script = document.createElement('script');
    script.src = src;
    script.async = true;
    script.dataset.src = src;
    script.onload = () => resolve();
    script.onerror = () => reject(new Error('Gagal memuat ' + src));
    document.head.appendChild(script);
  });
}

// -------------------------------------------------------------------
// Helper: download R2 files as ZIP
// -------------------------------------------------------------------
async function downloadR2FilesZip(items, batchId, onProgress) {
  const r2Items = (items || []).filter(item => item.storage_type === 'r2' && item.drive_url);
  const driveItems = (items || []).filter(item => item.storage_type !== 'r2');
  if (!r2Items.length) return { zip: null, driveItems: driveItems };

  await loadScriptOnce('https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js');
  const zip = new JSZip();
  let done = 0;

  for (const item of r2Items) {
    if (onProgress) onProgress(done, r2Items.length, item.filename);
    const res = await fetch(item.drive_url);
    if (!res.ok) throw new Error('Gagal mengunduh ' + item.filename + ' (HTTP ' + res.status + ')');
    const blob = await res.blob();
    zip.file(item.filename || ('file-' + done + '.bin'), blob);
    done += 1;
  }
  if (onProgress) onProgress(done, r2Items.length, '');

  const archive = await zip.generateAsync({ type: 'blob' });
  downloadBlob(archive, 'album-' + (batchId || Date.now()) + '.zip');
  return { zip: archive, driveItems: driveItems };
}

async function downloadAlbum(items, batchId, onProgress) {
  return downloadR2FilesZip(items, batchId, onProgress);
}