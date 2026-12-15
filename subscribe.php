<?php
// KOTEKS Leather: prijava kupaca za obavijesti o sniženjima (uz njihov pristanak).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$NOTIFY = ['emin125464@gmail.com', 'info@koteks.ba'];
$FROM   = 'info@koteks.ba';
$SHOPNAME = 'KOTEKS Leather';

function out($ok, $extra = []) { echo json_encode(array_merge(['ok' => $ok], $extra), JSON_UNESCAPED_UNICODE); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); out(false); }
$raw = file_get_contents('php://input');
if (strlen($raw) > 2000) { http_response_code(413); out(false); }
$d = json_decode($raw, true);
if (!is_array($d)) { http_response_code(400); out(false); }
if (!empty($d['website'])) out(true);               // zamka za botove
if (empty($d['consent'])) { http_response_code(422); out(false, ['err' => 'consent']); }

$c = trim(mb_substr((string)($d['contact'] ?? ''), 0, 120));
$type = '';
if (strpos($c, '@') !== false) {
    if (!filter_var($c, FILTER_VALIDATE_EMAIL)) { http_response_code(422); out(false, ['err' => 'contact']); }
    $type = 'e-mail'; $c = strtolower($c);
} else {
    $digits = preg_replace('/\D/', '', $c);
    if (strlen($digits) < 8 || strlen($digits) > 15) { http_response_code(422); out(false, ['err' => 'contact']); }
    $type = 'telefon';
    if (strpos($digits, '00') === 0) $digits = substr($digits, 2);
    elseif (strpos($digits, '0') === 0) $digits = '387' . substr($digits, 1);
    $c = '+' . $digits;
}

$dir = dirname($_SERVER['DOCUMENT_ROOT'] ?? __DIR__) . '/shop-orders';
if (!is_dir($dir)) @mkdir($dir, 0750, true);
if (!is_dir($dir) || !is_writable($dir)) { http_response_code(500); out(false, ['err' => 'storage']); }

// ograničenje: najviše 5 prijava u 10 minuta s iste IP adrese
$ip = $_SERVER['REMOTE_ADDR'] ?? '0'; $rl = $dir . '/rl-sub.json'; $now = time(); $hist = [];
if (is_file($rl)) $hist = json_decode(@file_get_contents($rl), true) ?: [];
foreach ($hist as $k => $arr) { $hist[$k] = array_values(array_filter($arr, fn($t) => $t > $now - 600)); if (!$hist[$k]) unset($hist[$k]); }
$key = md5($ip);
if (count($hist[$key] ?? []) >= 5) { http_response_code(429); out(false, ['err' => 'rate']); }
$hist[$key][] = $now;
@file_put_contents($rl, json_encode($hist), LOCK_EX);

$csv = $dir . '/pretplate.csv';
$exists = false;
if (is_file($csv)) {
    $h = fopen($csv, 'r');
    while (($row = fgetcsv($h)) !== false) { if (isset($row[1]) && $row[1] === $c) { $exists = true; break; } }
    fclose($h);
}
if ($exists) out(true, ['dup' => true]);

$new = !is_file($csv);
$f = fopen($csv, 'a');
if (!$f) { http_response_code(500); out(false, ['err' => 'storage']); }
flock($f, LOCK_EX);
if ($new) { fwrite($f, "\xEF\xBB\xBF"); fputcsv($f, ['Datum', 'Kontakt', 'Vrsta', 'Pristanak']); }
fputcsv($f, [date('d.m.Y H:i'), $c, $type, 'DA']);
flock($f, LOCK_UN); fclose($f);

$subject = "=?UTF-8?B?" . base64_encode("Nova prijava za obavijesti: $c") . "?=";
$body = "Nova prijava za obavijesti o sniženjima ($SHOPNAME)\n\nKontakt: $c ($type)\nDatum: " . date('d.m.Y H:i') . "\nPristanak: DA\n";
$headers = "From: $SHOPNAME <$FROM>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
foreach ($NOTIFY as $to) { @mail($to, $subject, $body, $headers, '-f' . $FROM); }
out(true);
