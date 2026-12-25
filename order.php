<?php
// KOTEKS Leather: prijem narudžbe s web shopa.
// Sprema narudžbu u CSV (izvan javnog foldera) i šalje e-mail vlasniku.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// ====== POSTAVKE ======
$NOTIFY   = ['emin125464@gmail.com', 'info@koteks.ba']; // ko dobija obavijest o narudžbi
$FROM     = 'info@koteks.ba';                          // pošiljalac e-maila (mora biti adresa na koteks.ba)
$SHOPNAME = 'KOTEKS Leather';
$WA       = '387603252424';                            // WhatsApp broj (za link "javi kupcu")
// Torba Una: prodaje se samo uz mantil. Za novu seriju upisati novi broj i novi datum serije.
$TORBA = ['naziv' => 'Torba Una', 'uz' => 'Klasik mantil dugi', 'zaliha' => 2, 'serija' => '2026-12-25'];
// =======================

function out($ok, $extra = []) { echo json_encode(array_merge(['ok' => $ok], $extra), JSON_UNESCAPED_UNICODE); exit; }
function clean($s, $max = 300) {
    $s = is_string($s) ? $s : '';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return mb_substr($s, 0, $max);
}

// prodane torbe iz trenutne serije
function prodano($sadrzaj, $serija) { $j = json_decode((string)$sadrzaj, true); return is_array($j) && ($j['serija'] ?? '') === $serija ? (int)$j['prodano'] : 0; }
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['zaliha'])) {
    $tp = dirname($_SERVER['DOCUMENT_ROOT'] ?? __DIR__) . '/shop-orders/torba.json';
    out(true, ['torba' => max(0, $TORBA['zaliha'] - prodano(is_file($tp) ? @file_get_contents($tp) : '', $TORBA['serija']))]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); out(false, ['err' => 'method']); }
$raw = file_get_contents('php://input');
if (strlen($raw) > 20000) { http_response_code(413); out(false, ['err' => 'size']); }
$d = json_decode($raw, true);
if (!is_array($d)) { http_response_code(400); out(false, ['err' => 'json']); }

// zamka za botove: skriveno polje mora biti prazno
if (!empty($d['website'])) { out(true, ['order' => 'KL-0']); }

$name  = clean($d['name'] ?? '', 80);
$phone = clean($d['phone'] ?? '', 30);
$phone2 = clean($d['phone2'] ?? '', 30);
$addr  = clean($d['address'] ?? '', 200);
$note  = clean($d['note'] ?? '', 300);
if ($name === '' || $addr === '' || strlen(preg_replace('/\D/', '', $phone)) < 6) { http_response_code(422); out(false, ['err' => 'fields']); }

$items = [];
$total = 0; $totalOk = true;
foreach ((is_array($d['items'] ?? null) ? $d['items'] : []) as $it) {
    if (count($items) >= 20) break;
    $q = max(1, min(10, (int)($it['q'] ?? 1)));
    $p = isset($it['price']) && is_numeric($it['price']) ? round((float)$it['price'], 2) : null;
    $items[] = ['name' => clean($it['name'] ?? '', 80), 'color' => clean($it['color'] ?? '', 40),
                'size' => clean($it['size'] ?? '', 10), 'q' => $q, 'price' => $p];
    if ($p === null) $totalOk = false; else $total += $p * $q;
}
if (!$items) { http_response_code(422); out(false, ['err' => 'items']); }

// mjesto za spremanje (izvan javnog foldera)
$dir = dirname($_SERVER['DOCUMENT_ROOT'] ?? __DIR__) . '/shop-orders';
if (!is_dir($dir)) @mkdir($dir, 0750, true);
if (!is_dir($dir) || !is_writable($dir)) { http_response_code(500); out(false, ['err' => 'storage']); }

// ograničenje: najviše 6 narudžbi u 10 minuta s iste IP adrese
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$rl = $dir . '/rl.json'; $now = time(); $hist = [];
if (is_file($rl)) $hist = json_decode(@file_get_contents($rl), true) ?: [];
foreach ($hist as $k => $arr) { $hist[$k] = array_values(array_filter($arr, fn($t) => $t > $now - 600)); if (!$hist[$k]) unset($hist[$k]); }
$key = md5($ip);
if (count($hist[$key] ?? []) >= 6) { http_response_code(429); out(false, ['err' => 'rate']); }
$hist[$key][] = $now;
@file_put_contents($rl, json_encode($hist), LOCK_EX);

// torba: samo uz mantil i samo dok je ima (fajl ostaje zaključan dok se narudžba ne spremi)
$trazi = 0; $mant = 0; $th = null;
foreach ($items as $it) { if ($it['name'] === $TORBA['naziv']) $trazi += $it['q']; if ($it['name'] === $TORBA['uz']) $mant += $it['q']; }
if ($trazi) {
    $th = fopen($dir . '/torba.json', 'c+');
    if (!$th) { http_response_code(500); out(false, ['err' => 'storage']); }
    flock($th, LOCK_EX);
    $prod = prodano(stream_get_contents($th), $TORBA['serija']);
    $ima = max(0, $TORBA['zaliha'] - $prod);
    if ($trazi > $ima || $trazi > $mant) { http_response_code(409); out(false, ['err' => 'torba', 'torba' => $ima]); }
}

// broj narudžbe
$cf = $dir . '/counter.txt';
$fh = fopen($cf, 'c+'); flock($fh, LOCK_EX);
$n = (int)trim(stream_get_contents($fh)) + 1;
ftruncate($fh, 0); rewind($fh); fwrite($fh, (string)$n); fflush($fh); flock($fh, LOCK_UN); fclose($fh);
$order = 'KL-' . date('ymd') . '-' . str_pad((string)$n, 3, '0', STR_PAD_LEFT);

// tekst
$lines = [];
foreach ($items as $it) {
    $lines[] = '• ' . $it['name'] . ' (' . $it['color'] . ', vel. ' . $it['size'] . ') x ' . $it['q'] . ' - ' .
               ($it['price'] !== null ? number_format($it['price'], 2, ',', '.') . ' KM' : 'cijena na upit');
}
$totTxt = $totalOk ? number_format($total, 2, ',', '.') . ' KM' : 'po potvrdi';
$summary = implode("\n", $lines);

// spremi CSV (ovo je glavna sigurnost: narudžba se ne gubi čak ni ako e-mail ne prođe)
$csv = $dir . '/narudzbe.csv';
$new = !is_file($csv);
$f = fopen($csv, 'a');
if (!$f) { http_response_code(500); out(false, ['err' => 'storage']); }
flock($f, LOCK_EX);
if ($new) { fwrite($f, "\xEF\xBB\xBF"); fputcsv($f, ['Broj', 'Datum', 'Ime i prezime', 'Telefon', 'Drugi telefon', 'Adresa', 'Artikli', 'Za naplatu (KM)', 'Napomena', 'Status']); }
fputcsv($f, [$order, date('d.m.Y H:i'), $name, $phone, $phone2, $addr, str_replace("\n", ' | ', $summary), $totalOk ? number_format($total, 2, '.', '') : '', $note, 'Nova']);
flock($f, LOCK_UN); fclose($f);
if ($th) { ftruncate($th, 0); rewind($th); fwrite($th, json_encode(['serija' => $TORBA['serija'], 'prodano' => $prod + $trazi])); fflush($th); flock($th, LOCK_UN); fclose($th); }

// e-mail vlasniku
$digits = preg_replace('/\D/', '', $phone);
if (strpos($digits, '00') === 0) $digits = substr($digits, 2);
elseif (strpos($digits, '0') === 0) $digits = '387' . substr($digits, 1);
$waCust = 'https://wa.me/' . $digits . '?text=' . rawurlencode(
    "Pozdrav $name, hvala na narudžbi $order u $SHOPNAME. Vaša narudžba je zaprimljena, očekivana isporuka je za 3-4 dana. Plaćate pouzećem pri preuzimanju (" . $totTxt . "). Za sva pitanja slobodno nam pišite.");
$body = "NOVA NARUDŽBA $order\n\n$summary\n\nZA NAPLATU (pouzećem): $totTxt\n\n" .
        "--- Podaci za BH Poštu (najava) ---\nPrimalac: $name\nTelefon: $phone\n" . ($phone2 ? "Drugi telefon: $phone2\n" : '') .
        "Adresa: $addr\nOtkupnina: $totTxt\nNapomena: " . ($note ?: '-') . "\n\n" .
        "Javi kupcu na WhatsApp (jedan klik, tekst je već ispisan):\n$waCust\n";
$subject = "=?UTF-8?B?" . base64_encode("Nova narudžba $order - $name") . "?=";
$headers = "From: $SHOPNAME <$FROM>\r\nReply-To: $FROM\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
foreach ($NOTIFY as $to) { @mail($to, $subject, $body, $headers, '-f' . $FROM); }

out(true, ['order' => $order, 'total' => $totalOk ? round($total, 2) : null]);
