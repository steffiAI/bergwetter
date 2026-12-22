<?php
// Short self-check after an upload: open /data/check.php in the browser.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
$store = __DIR__ . '/store';
$probe = $store . '/probe.tmp';
$writable = @file_put_contents($probe, 'x') !== false;
@unlink($probe);
$line = function (bool $ok, string $text): void { echo ($ok ? 'OK       ' : 'PROBLEM  ') . $text . "\n"; };
$line(PHP_VERSION_ID >= 70400, 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' (needs 7.4 or newer)');
$line(function_exists('curl_multi_init'), 'PHP can load data from other servers (curl)');
$line($writable, 'The folder data/store can be written');
foreach (['alps' => 'Bulletins outside Switzerland', 'history' => 'Past days in Switzerland'] as $name => $label) {
    $data = json_decode((string) @file_get_contents($store . '/' . $name . '.json'), true);
    $time = is_array($data) && !empty($data['updated']) ? strtotime($data['updated']) : 0;
    $line($time > time() - 86400, $label . ': ' . ($time ? 'updated ' . gmdate('d.m.Y H:i', $time) . ' UTC' : 'not loaded yet, open the app once and reload this page'));
}
