<?php
// Installs Bergwetter in this folder, then deletes itself.
declare(strict_types=1);
const VERSION = '{{VERSION}}';
const FILES = [
/*{{FILES}}*/
];
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$checks = [
    [PHP_VERSION_ID >= 70400, 'PHP ' . PHP_VERSION, 'PHP is older than 7.4. Choose a newer version in Hetzner konsoleH, under PHP.'],
    [function_exists('curl_multi_init') && function_exists('gzdecode'), 'The server can load the bulletins', 'PHP is missing curl or zlib.'],
    [preg_match('/^(www\.)?bergwetter\.eu(:\d+)?$/i', $_SERVER['HTTP_HOST'] ?? '') === 1, 'This is bergwetter.eu', 'This is not bergwetter.eu. Open https://bergwetter.eu/install.php instead.'],
    [!is_dir(__DIR__ . '/count') && !is_dir(__DIR__ . '/voice'), 'The folder belongs to Bergwetter only', 'This is the folder of your personal website. Nothing was changed. bergwetter.eu needs its own folder: send Claude a screenshot.'],
    [is_writable(__DIR__), 'This folder can be written', 'This folder cannot be written.'],
    [$secure, 'The secure connection works', 'The secure connection (https) is missing. Turn it on in Hetzner konsoleH: click bergwetter.eu, then SSL/HTTPS. Or wait a few minutes.'],
];
$ready = !in_array(false, array_column($checks, 0), true);
$done = false;
$problems = [];
if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    foreach (FILES as $name => $data) {
        $target = __DIR__ . '/' . $name;
        $body = gzdecode(base64_decode($data));
        if (!is_dir(dirname($target))) {
            @mkdir(dirname($target), 0755, true);
        }
        if ($body === false || @file_put_contents($target . '.new', $body) !== strlen($body) || !@rename($target . '.new', $target)) {
            $problems[] = $name;
        }
    }
    if (!is_dir(__DIR__ . '/data/store')) {
        @mkdir(__DIR__ . '/data/store', 0755, true);
    }
    if (!is_writable(__DIR__ . '/data/store')) {
        $problems[] = 'data/store';
    }
    $done = !$problems;
    if ($done) {
        @unlink(__FILE__);
    }
}
$safe = function (string $text): string { return htmlspecialchars($text, ENT_QUOTES); };
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Install Bergwetter</title>
<style>body{margin:0;background:#F6F1E7;color:#1B2A4A;font:18px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}main{max-width:520px;margin:0 auto;padding:40px 22px}h1{font-weight:300;font-size:38px;line-height:1.15;margin:0 0 8px}ul{list-style:none;padding:0}li{padding:10px 0;border-top:1px solid #D5CDBB}a,button{display:inline-flex;align-items:center;min-height:54px;padding:0 28px;border:0;border-radius:99px;background:#1B2A4A;color:#F6F1E7;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}.bad{border-left:4px solid #E8762B;padding-left:12px;font-weight:600}</style></head><body><main>
<?php if ($done) { ?>
<h1>Bergwetter is live</h1><p>✓ <?= count(FILES) ?> files installed. The installer has <?= is_file(__FILE__) ? 'not been deleted: please delete install.php in WebFTP.' : 'deleted itself.' ?></p><p><a href="./">Open Bergwetter</a></p>
<?php } else { ?>
<h1>Install Bergwetter</h1><p>Version from <b><?= $safe(VERSION) ?></b></p><ul>
<?php foreach ($checks as [$ok, $good, $bad]) { ?><li<?= $ok ? '' : ' class="bad"' ?>><?= $ok ? '✓ ' . $safe($good) : $safe($bad) ?></li>
<?php } if ($problems) { ?><li class="bad">Could not write: <?= $safe(implode(', ', $problems)) ?>. Send Claude a screenshot.</li><?php } ?></ul>
<?php if ($ready) { ?><form method="post"><button>Install now</button></form><?php } else { ?><p>Fix the marked line, then reload this page.</p><?php } } ?>
</main></body></html>
