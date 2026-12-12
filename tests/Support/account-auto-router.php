<?php

// Only the explicit isolated fixture may expose this local, read-only preview.
require __DIR__.'/account-auto-fixture-support.php';
try { $root = accountAutoFixtureRoot(); } catch (RuntimeException $error) { http_response_code(403); exit; }
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$readOnly = in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true);
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || (!str_starts_with($path, '/app/v3/account-auto/')
        && !($readOnly && (in_array($path, ['/fixture', '/fixture.json'], true) || str_starts_with($path, '/fixture-media/'))))) {
    http_response_code(403); exit;
}
if (str_starts_with($path, '/fixture-media/')) {
    $public = realpath($root.'/storage/app/public');
    $file = realpath($root.'/storage/app/public/'.rawurldecode(substr($path, strlen('/fixture-media/'))));
    if (!$public || !$file || !is_file($file) || !str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $public).'/')
        || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'png') { http_response_code(404); exit; }
    header('Content-Type: image/png'); header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=60'); header('Content-Length: '.filesize($file));
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') readfile($file);
    exit;
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->useStoragePath($root.'/storage');
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
accountAutoFixtureConfig($root);
if (in_array($path, ['/fixture', '/fixture.json'], true)) {
    header('Cache-Control: no-store'); $report = accountAutoFixtureReport();
    if ($path === '/fixture.json') {
        header('Content-Type: application/json'); echo json_encode($report, JSON_UNESCAPED_SLASHES); exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    $esc = static fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><meta charset="utf-8"><title>Local capture QA</title><style>body{font:16px system-ui;background:#111;color:#eee;margin:24px}article{margin:24px 0;border:1px solid #555;padding:16px}img{max-width:100%;height:auto;display:block;margin:12px 0}a{color:#8cf}table{border-collapse:collapse}td,th{border:1px solid #555;padding:8px}</style><h1>Local capture QA</h1><p>SQLite và ảnh test riêng trên máy. Tin bán dùng chung bảng nicks và gallery media của đăng thủ công.</p><p>Đã đăng: '.$report['nickCount'].' · Tổng media: '.$report['mediaCount'].' · <a href="/fixture.json">JSON kiểm tra</a></p><table><tr><th>Job</th><th>Kiểu chụp</th><th>Trạng thái</th><th>Giai đoạn</th><th>Lỗi</th></tr>';
    foreach ($report['jobs'] as $job) echo '<tr><td>'.$job->id.'</td><td>'.$esc($job->capture_type).'</td><td>'.$esc($job->status).'</td><td>'.$esc($job->phase).'</td><td>'.$esc($job->error_code).'</td></tr>';
    echo '</table>';
    foreach ($report['cards'] as $card) {
        echo '<article><h2>Nick #'.$card['id'].' · '.$esc(number_format((float) $card['price'])).' đ</h2><p>Danh mục #'.$card['categoryId'].' · '.count($card['images']).' ảnh</p>';
        foreach ($card['images'] as $image) echo '<p>'.$esc($image['order'].'. '.$image['name']).'</p><a href="'.$esc($image['url']).'"><img alt="'.$esc($image['name']).'" src="'.$esc($image['url']).'"></a>';
        echo '</article>';
    }
    exit;
}
$app->handleRequest(Illuminate\Http\Request::capture());