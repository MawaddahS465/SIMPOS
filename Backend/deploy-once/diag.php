<?php
// Diagnostik sementara (baca saja).
$token = 'e91d7c02b6a84f35';
if (($_GET['token'] ?? '') !== $token) { http_response_code(404); exit('Not found'); }

$envFile = __DIR__ . '/.env';
$out = ['envAda' => is_file($envFile)];
function ev($file, $key) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^' . preg_quote($key, '/') . '\s*=\s*(.*)$/', trim($line), $m)) {
            return trim($m[1], " \t\n\r\0\x0B'\"");
        }
    }
    return '';
}
if (! $envFile || ! is_file($envFile)) { echo json_encode($out); @unlink(__FILE__); exit; }
$db = new mysqli(ev($envFile, 'database.default.hostname'), ev($envFile, 'database.default.username'), ev($envFile, 'database.default.password'), ev($envFile, 'database.default.database'), 3306);
if ($db->connect_errno) { echo json_encode($out + ['koneksi' => $db->connect_error]); @unlink(__FILE__); exit; }
$out['database'] = ev($envFile, 'database.default.database');
$out['host'] = ev($envFile, 'database.default.hostname');
$rows = $db->query("SELECT id, username, status, password FROM users ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$out['jumlah_user'] = count($rows);
$cek = ['pemilik' => 'FzTwtWntFtEK2M2X', 'admin1' => 'X5GkKffe6G5wuj@5', 'kasir1' => 'hdYb6kZyXY9A6MzY'];
$detail = [];
foreach ($rows as $r) {
    $entry = ['id' => $r['id'], 'username' => $r['username'], 'status' => $r['status'], 'hash' => substr($r['password'], 0, 12)];
    if (isset($cek[$r['username']])) {
        $entry['cocok_baru'] = password_verify($cek[$r['username']], $r['password']);
        $entry['cocok_lama'] = password_verify('123', $r['password']);
    }
    $detail[] = $entry;
}
$out['user'] = $detail;
echo json_encode($out);
@unlink(__FILE__);
