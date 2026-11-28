<?php
// Helper sekali pakai: menambah kolom `foto` pada tabel `barang` di hosting.
// File ini menghapus dirinya sendiri setelah dijalankan.

$token = 'a7f3d91c4e8b2a65';
if (($_GET['token'] ?? '') !== $token) {
    http_response_code(404);
    exit('Not found');
}

$envFile = __DIR__ . '/.env';
if (! is_file($envFile)) {
    exit('ENV_TIDAK_ADA');
}

function envValue(string $file, string $key): string
{
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^' . preg_quote($key, '/') . '\s*=\s*(.*)$/', trim($line), $m)) {
            return trim($m[1], " \t\n\r\0\x0B'\"");
        }
    }
    return '';
}

$host = envValue($envFile, 'database.default.hostname');
$name = envValue($envFile, 'database.default.database');
$user = envValue($envFile, 'database.default.username');
$pass = envValue($envFile, 'database.default.password');

$db = new mysqli($host, $user, $pass, $name, 3306);
if ($db->connect_errno) {
    exit('KONEKSI_GAGAL: ' . $db->connect_error);
}

$cek = $db->query("SHOW COLUMNS FROM `barang` LIKE 'foto'");
if ($cek && $cek->num_rows > 0) {
    echo 'KOLOM_SUDAH_ADA';
} elseif ($db->query("ALTER TABLE `barang` ADD COLUMN `foto` VARCHAR(255) NULL AFTER `merek`")) {
    echo 'KOLOM_DITAMBAHKAN';
} else {
    echo 'GAGAL: ' . $db->error;
}

@unlink(__FILE__);
