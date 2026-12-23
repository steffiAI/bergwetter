<?php
// Hands the collected bulletins to the app and refreshes them when they are too old. Needs no scheduled job.
declare(strict_types=1);
require __DIR__ . '/collect.php';

$sets = ['alps' => ['file' => 'alps.json', 'collect' => 'collectAlps', 'empty' => '{"features":[]}'], 'history' => ['file' => 'history.json', 'collect' => 'collectHistory', 'empty' => '{"days":[]}']];
$name = $_GET['set'] ?? '';
if (!is_string($name) || !isset($sets[$name])) {
    http_response_code(404);
    exit;
}
$set = $sets[$name];
$store = defined('BERGWETTER_STORE') ? BERGWETTER_STORE : __DIR__ . '/store';
$fetch = defined('BERGWETTER_FETCH') ? BERGWETTER_FETCH : 'fetchAll';
$file = $store . '/' . $set['file'];
// First start: begin with the prepared data, marked as old so it is refreshed at once. Later uploads never overwrite collected data.
if (!is_file($file) && is_file(__DIR__ . '/seed/' . $set['file']) && @copy(__DIR__ . '/seed/' . $set['file'], $file)) {
    @touch($file, time() - 86400);
}
const FRESH = 2700;       // younger than 45 minutes: use as it is
const USABLE = 3 * 3600;  // up to 3 hours: answer at once, refresh afterwards
const PAUSE = 300;        // after an attempt, wait 5 minutes before the next one

// The bulletins change in the late afternoon: as soon as one has ended, the next visitor gets new data.
$due = function () use ($file, $name): bool {
    return $name === 'alps' && preg_match('/"next":(\d+)/', (string) @file_get_contents($file, false, null, 0, 200), $found) && (int) $found[1] <= time() && (int) $found[1] > time() - 86400;
};
$refresh = function () use ($store, $name, $set, $file, $fetch, $due): void {
    $lock = @fopen($store . '/' . $name . '.lock', 'c+');
    if (!$lock) {
        return;
    }
    $busy = !flock($lock, LOCK_EX | LOCK_NB);
    if ($busy && is_file($file)) {
        // Another visitor started the refresh: answer with the saved bulletins, so the server stays free.
        fclose($lock);
        return;
    }
    if ($busy) {
        // Nothing saved yet: wait for the other visitor's result instead of loading twice.
        flock($lock, LOCK_EX);
    }
    clearstatcache();
    $tried = (int) stream_get_contents($lock, -1, 0);
    $age = is_file($file) ? time() - filemtime($file) : PHP_INT_MAX;
    if (!$busy && ($age > FRESH || $due()) && time() - $tried > PAUSE) {
        ftruncate($lock, 0);
        rewind($lock);
        fwrite($lock, (string) time());
        fflush($lock);
        @set_time_limit(110);
        call_user_func($set['collect'], $store, $fetch, time());
    }
    flock($lock, LOCK_UN);
    fclose($lock);
};
$age = is_file($file) ? time() - filemtime($file) : PHP_INT_MAX;
if ($age > USABLE || $due()) {
    $refresh();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=600');
header('X-Content-Type-Options: nosniff');
$readable = is_file($file) ? $file : __DIR__ . '/seed/' . $set['file'];
$body = is_file($readable) ? (string) file_get_contents($readable) : $set['empty'];
if (strpos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false && function_exists('gzencode') && !ini_get('zlib.output_compression')) {
    $body = gzencode($body, 6);
    header('Content-Encoding: gzip');
    header('Vary: Accept-Encoding');
}
header('Content-Length: ' . strlen($body));
echo $body;
if ($age > FRESH && $age <= USABLE && function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
    $refresh();
} elseif ($age > FRESH && $age <= USABLE) {
    ignore_user_abort(true);
    flush();
    $refresh();
}
