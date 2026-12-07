<?php
/**
 * db.php - Koneksi PDO ke MariaDB
 * Dibuat untuk PERSAWI 2026 Backend Migration (Apps Script -> PHP + MariaDB)
 *
 * Kredensial dibaca dari environment variable yang di-set oleh:
 * - /etc/persawi/backend.env (produksi)
 * - php -d variables_order=EGPCS (development)
 *
 * @see /etc/persawi/backend.env untuk format file env
 */

declare(strict_types=1);

// -------------------------------------------------------------------
// Load .env dari /etc/persawi/backend.env atau local .env jika ada
// -------------------------------------------------------------------
$envFiles = ['/etc/persawi/backend.env', __DIR__ . '/.env'];
foreach ($envFiles as $envFile) {
    if (is_readable($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = substr($line, 0, $pos);
            $val = substr($line, $pos + 1);
            // Strip surrounding quotes
            if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false) {
                putenv("$key=$val");
            }
        }
    }
}

// -------------------------------------------------------------------
// Kredensial DB
// -------------------------------------------------------------------
$host = getenv('DB_HOST') ?: 'localhost';
$name = getenv('DB_NAME') ?: 'persawi_db';
$user = getenv('DB_USER') ?: 'persawi';
$pass = getenv('DB_PASS') ?: '';
$port = getenv('DB_PORT') ?: '3306';
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;port=$port;dbname=$name;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
    // Pastikan timezone konsisten (Asia/Makassar = WITA = UTC+8)
    PDO::ATTR_TIMEOUT            => 10,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    // Set timezone MariaDB ke Asia/Makassar (UTC+8)
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    // Jangan leak kredensial ke user; log ke error_log
    error_log("DB connection failed: " . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'message' => 'Database connection failed.']);
    exit;
}

/**
 * Helper: siapkan statement PDO
 */
function db_prepare(string $sql): PDOStatement
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    return $stmt;
}

/**
 * Helper: eksekusi query dan return assoc array
 */
function db_query(string $sql, array $params = []): array
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Helper: eksekusi query dan return single row
 */
function db_query_one(string $sql, array $params = []): ?array
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Helper: INSERT dan return last insert id
 */
function db_insert(string $sql, array $params = []): int
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $pdo->lastInsertId();
}

/**
 * Helper: UPDATE/DELETE dan return affected rows
 */
function db_execute(string $sql, array $params = []): int
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

/**
 * Helper: BEGIN transaction
 */
function db_begin(): void
{
    global $pdo;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
    }
}

/**
 * Helper: COMMIT
 */
function db_commit(): void
{
    global $pdo;
    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
}

/**
 * Helper: ROLLBACK
 */
function db_rollback(): void
{
    global $pdo;
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

/**
 * Helper: SELECT ... FOR UPDATE (row lock)
 * Gunakan di dalam transaction untuk mengunci baris
 */
function db_select_for_update(string $sql, array $params = []): ?array
{
    global $pdo;
    $stmt = $pdo->prepare($sql . ' FOR UPDATE');
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}