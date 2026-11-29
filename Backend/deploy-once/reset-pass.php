<?php
// Helper sekali pakai: reset password tiga akun demo langsung di database.
$token = '7d3a91f0c5b248e6';
if (($_GET['token'] ?? '') !== $token) { http_response_code(404); exit('Not found'); }

$envFile = __DIR__ . '/.env';
if (! is_file($envFile)) { exit('ENV_TIDAK_ADA'); }
function ev($file, $key) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^' . preg_quote($key, '/') . '\s*=\s*(.*)$/', trim($line), $m)) {
            return trim($m[1], " \t\n\r\0\x0B'\"");
        }
    }
    return '';
}
$db = new mysqli(ev($envFile, 'database.default.hostname'), ev($envFile, 'database.default.username'), ev($envFile, 'database.default.password'), ev($envFile, 'database.default.database'), 3306);
if ($db->connect_errno) { exit('KONEKSI_GAGAL: ' . $db->connect_error); }

$passwords = [
    'pemilik' => 'Owner-Simpos-2026!',
    'admin1'  => 'Admin-Simpos-2026!',
    'kasir1'  => 'Kasir-Simpos-2026!',
];
$stmt = $db->prepare('UPDATE users SET password = ? WHERE username = ?');
$hasil = [];
foreach ($passwords as $username => $plain) {
    $hash = password_hash($plain, PASSWORD_DEFAULT);
    $stmt->bind_param('ss', $hash, $username);
    $stmt->execute();
    $hasil[] = ['username' => $username, 'updated' => $stmt->affectedRows, 'valid' => password_verify($plain, $hash)];
}
echo json_encode($hasil);
@unlink(__FILE__);
