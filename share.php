<?php
$event = 'PERSAWI 2026';
$defaultImage = 'https://persawi.ypwilutim.com/og-cover.jpg';

function clip_text($value, $length) {
    return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
}

function esc_html($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$album = isset($_GET['album']) ? preg_replace('/[^A-Za-z0-9_-]/', '', (string) $_GET['album']) : '';
$file = isset($_GET['file']) ? max(0, (int) $_GET['file']) : 0;
$title = isset($_GET['title']) ? trim(clip_text((string) $_GET['title'], 120)) : 'Dokumentasi ' . $event;
$desc = isset($_GET['desc']) ? trim(clip_text((string) $_GET['desc'], 200)) : 'Dokumentasi foto dan video ' . $event . ' - YPWI Luwu Timur.';
$img = isset($_GET['img']) ? trim((string) $_GET['img']) : '';

if ($title === '') {
    $title = 'Dokumentasi ' . $event;
}
if ($desc === '') {
    $desc = 'Dokumentasi foto dan video ' . $event . ' - YPWI Luwu Timur.';
}

$validImage = false;
if ($img !== '' && filter_var($img, FILTER_VALIDATE_URL) && preg_match('#^https://#i', $img)) {
    $host = strtolower((string) parse_url($img, PHP_URL_HOST));
    if ($host === 'persawi.ypwilutim.com' || $host === 'drive.google.com' || $host === 'lh3.googleusercontent.com' || substr($host, -7) === '.r2.dev') {
        $validImage = true;
    }
}
if (!$validImage) {
    $img = $defaultImage;
}

$params = array();
if ($album !== '') {
    $params['album'] = $album;
}
if ($file > 0) {
    $params['file'] = (string) $file;
}
$target = 'https://persawi.ypwilutim.com/public.html' . (empty($params) ? '' : '?' . http_build_query($params));

$shareUrl = 'https://persawi.ypwilutim.com/share.php';
$query = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';
if ($query !== '') {
    $shareUrl .= '?' . $query;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo esc_html($title); ?> - <?php echo esc_html($event); ?></title>
  <meta name="description" content="<?php echo esc_html($desc); ?>">

  <meta property="og:type" content="article">
  <meta property="og:site_name" content="Media Center <?php echo esc_html($event); ?>">
  <meta property="og:title" content="<?php echo esc_html($title); ?>">
  <meta property="og:description" content="<?php echo esc_html($desc); ?>">
  <meta property="og:image" content="<?php echo esc_html($img); ?>">
  <meta property="og:image:secure_url" content="<?php echo esc_html($img); ?>">
  <meta property="og:url" content="<?php echo esc_html($shareUrl); ?>">

  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?php echo esc_html($title); ?>">
  <meta name="twitter:description" content="<?php echo esc_html($desc); ?>">
  <meta name="twitter:image" content="<?php echo esc_html($img); ?>">

  <link rel="canonical" href="<?php echo esc_html($target); ?>">
</head>
<body style="margin:0;background:#0f172a;color:#e2e8f0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;text-align:center">
  <div style="padding:32px;max-width:560px">
    <p style="font-size:12px;letter-spacing:.18em;text-transform:uppercase;color:#6ee7b7;font-weight:700">Media Center <?php echo esc_html($event); ?></p>
    <h1 style="font-size:28px;line-height:1.25;margin:12px 0"><?php echo esc_html($title); ?></h1>
    <p style="color:#94a3b8;font-size:14px"><?php echo esc_html($desc); ?></p>
    <p style="margin-top:24px"><a href="<?php echo esc_html($target); ?>" style="display:inline-block;background:#10b981;color:#0f172a;font-weight:700;padding:12px 22px;border-radius:10px;text-decoration:none">Buka Galeri</a></p>
    <p style="color:#64748b;font-size:12px;margin-top:18px">Jika tidak dialihkan otomatis, klik tombol di atas.</p>
  </div>
  <script>
    window.location.replace(<?php echo json_encode($target, JSON_UNESCAPED_SLASHES); ?>);
  </script>
</body>
</html>