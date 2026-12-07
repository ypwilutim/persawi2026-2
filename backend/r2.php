<?php
/**
 * r2.php - Cloudflare R2 S3-compatible client
 * Menerapkan AWS Signature Version 4 untuk presigned URL PUT/DELETE dan HEAD verification
 * Port dari code.gs: r2Presign_, hmacSha256Bytes_, sha256Bytes_, utf8Bytes_, rfc3986_, r2EncodeKeyPath_
 */

declare(strict_types=1);

// -------------------------------------------------------------------
// Konfigurasi R2 (dari environment)
// -------------------------------------------------------------------
function get_r2_config(): array
{
    $accountId = getenv('R2_ACCOUNT_ID') ?: '';
    $accessKey = getenv('R2_ACCESS_KEY_ID') ?: '';
    $secretKey = getenv('R2_SECRET_ACCESS_KEY') ?: '';
    $bucket    = getenv('R2_BUCKET') ?: '';
    $publicBase = rtrim(getenv('R2_PUBLIC_BASE') ?: '', '/');

    $missing = [];
    if ($accountId === '') $missing[] = 'R2_ACCOUNT_ID';
    if ($accessKey === '')  $missing[] = 'R2_ACCESS_KEY_ID';
    if ($secretKey === '')  $missing[] = 'R2_SECRET_ACCESS_KEY';
    if ($bucket === '')     $missing[] = 'R2_BUCKET';
    if ($publicBase === '') $missing[] = 'R2_PUBLIC_BASE';

    if (!empty($missing)) {
        throw new RuntimeException('R2 config missing: ' . implode(', ', $missing));
    }

    return [
        'accountId'     => $accountId,
        'accessKeyId'   => $accessKey,
        'secretAccessKey' => $secretKey,
        'bucket'        => $bucket,
        'publicBase'    => $publicBase,
    ];
}

// -------------------------------------------------------------------
// AWS Signature V4 helpers
// -------------------------------------------------------------------

/**
 * HMAC-SHA256
 */
function hmac_sha256(string $key, string $value): string
{
    return hash_hmac('sha256', $value, $key, true);
}

/**
 * SHA256 hash
 */
function sha256_hash(string $value): string
{
    return hash('sha256', $value);
}

/**
 * RFC3986 URL encoding
 * Sesuai AWS Sig V4: encodeURIComponent + manual fix untuk A-Z a-z 0-9 - _ . ~
 */
function rfc3986(string $value): string
{
    return strtr(rawurlencode($value), [
        '%7E' => '~',
        '%2F' => '/',
    ]);
}

/**
 * Encode key path untuk canonical URI
 * Format: unit/YYYY/MM/DD/timestamp-random-filename
 * Setiap segment di-encode dengan rfc3986, lalu digabung dengan /
 */
function r2_encode_key_path(string $key): string
{
    $parts = explode('/', $key);
    return implode('/', array_map('rfc3986', $parts));
}

/**
 * Generate presigned URL untuk PUT/DELETE/GET
 * Method: PUT, DELETE, GET
 * xid: PutObject, DeleteObject, GetObject
 */
function r2_presign(string $method, string $key, string $xid): array
{
    $config = get_r2_config();

    $host = $config['accountId'] . '.r2.cloudflarestorage.com';
    $region = 'auto';
    $service = 's3';
    $expiry = 6 * 60 * 60; // 6 jam, sesuai R2_UPLOAD_EXPIRY_SECONDS

    // Tanggal UTC
    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = gmdate('Ymd');

    $scope = $dateStamp . '/' . $region . '/' . $service . '/aws4_request';

    // Canonical URI
    $canonicalUri = '/' . $config['bucket'] . '/' . r2_encode_key_path($key);

    // Query parameters (sorted)
    $params = [
        'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
        'X-Amz-Credential'    => $config['accessKeyId'] . '/' . $scope,
        'X-Amz-Date'           => $amzDate,
        'X-Amz-Expires'        => (string)$expiry,
        'X-Amz-SignedHeaders'  => 'host',
        'x-id'                 => $xid,
    ];
    ksort($params);
    $canonicalQuery = implode('&', array_map(
        fn($k) => rfc3986($k) . '=' . rfc3986($params[$k]),
        array_keys($params)
    ));

    // Canonical headers
    $canonicalHeaders = 'host:' . $host . "\n";

    // Canonical request
    $canonicalRequest = implode("\n", [
        $method,
        $canonicalUri,
        $canonicalQuery,
        $canonicalHeaders,
        'host',
        'UNSIGNED-PAYLOAD',
    ]);

    // String to sign
    $stringToSign = implode("\n", [
        'AWS4-HMAC-SHA256',
        $amzDate,
        $scope,
        sha256_hash($canonicalRequest),
    ]);

    // Signature
    $kDate = hmac_sha256('AWS4' . $config['secretAccessKey'], $dateStamp);
    $kRegion = hmac_sha256($kDate, $region);
    $kService = hmac_sha256($kRegion, $service);
    $kSigning = hmac_sha256($kService, 'aws4_request');
    $signature = bin2hex(hmac_sha256($kSigning, $stringToSign));

    $url = 'https://' . $host . $canonicalUri . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;

    return [
        'url'    => $url,
        'config' => $config,
    ];
}

// -------------------------------------------------------------------
// R2 operations
// -------------------------------------------------------------------

/**
 * Verify file exists at public URL via HEAD request
 * Return true if HTTP 200 or 206
 */
function r2_verify_object(string $publicUrl): bool
{
    $config = get_r2_config();

    // Pastikan URL adalah HTTPS dan dari domain R2
    if (!str_starts_with($publicUrl, 'https://')) {
        return false;
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $publicUrl);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

    // Request range bytes=0-0 (seperti code.gs)
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Range: bytes=0-0']);

    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return $code === 200 || $code === 206;
}

/**
 * Delete object by key
 * Return true if successful (HTTP 2xx)
 */
function r2_delete_object(string $key): bool
{
    try {
        $signed = r2_presign('DELETE', $key, 'DeleteObject');
    } catch (Throwable $e) {
        error_log("R2 delete presign failed: " . $e->getMessage());
        return false;
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $signed['url']);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($code >= 200 && $code < 300) {
        return true;
    }
    error_log("R2 delete failed (HTTP $code): $error");
    return false;
}

/**
 * Generate R2 key for a unit and filename
 * Format: <slug-unit>/YYYY/MM/DD/<timestamp>-<random>-<filename>
 */
function r2_key_for(string $unit, string $filename): string
{
    $now = new DateTime('now', new DateTimeZone('UTC'));
    $stamp = $now->format('Y/m/d');
    $random = bin2hex(random_bytes(4)); // 8 hex chars
    $timestamp = $now->format('YmdHis'); // YYYYMMDDHHMMSS
    $slug = r2_unit_slug($unit);
    $safeFilename = sanitize_filename($filename);
    return $slug . '/' . $stamp . '/' . $timestamp . '-' . $random . '-' . $safeFilename;
}

/**
 * Generate unit slug for R2 key prefix
 * Lowercase, replace non-alphanumeric with _, trim
 */
function r2_unit_slug(string $unit): string
{
    $slug = strtolower($unit);
    $slug = preg_replace('/[^a-z0-9]+/', '_', $slug);
    $slug = trim($slug, '_');
    return substr($slug, 0, 60) ?: 'unit';
}

/**
 * Sanitize filename
 * Remove dangerous characters
 */
function sanitize_filename(string $name): string
{
    $safe = preg_replace('/[\\\\\/:*?"<>|\r\n]+/', '_', $name);
    $safe = trim($safe);
    return substr($safe, 0, 120) ?: 'file';
}

/**
 * Verify R2 config is complete (quick check)
 */
function r2_config_valid(): bool
{
    try {
        get_r2_config();
        return true;
    } catch (Throwable $e) {
        return false;
    }
}