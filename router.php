<?php
/**
 * Router script for PHP built-in server
 * Handles routing for API endpoints and static files
 */

$requestUri = $_SERVER['REQUEST_URI'];
$path = parse_url($requestUri, PHP_URL_PATH);
$query = parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);

// API routes
if (str_starts_with($path, '/api.php')) {
    require_once __DIR__ . '/backend/api.php';
    exit;
}

// Static files
$filePath = __DIR__ . $path;
if (is_file($filePath)) {
    // Serve static files directly
    return false; // Let PHP built-in server handle it
}

// SPA fallback - serve index.html for SPA routes
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!str_starts_with($path, '/api.php') && !is_file(__DIR__ . $path)) {
    // For SPA routes, serve index.html
    require_once __DIR__ . '/index.html';
    exit;
}

// Default: let PHP built-in server handle it
return false;
