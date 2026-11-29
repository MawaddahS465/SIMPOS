<?php
// Helper sekali pakai: menambah kolom idempotency_key pada tabel transaksi.
// File ini menghapus dirinya sendiri setelah dijalankan.

$token = 'c4b8e17a9d2f6350';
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

$db = new mysqli(
    envValue($envFile, 'database.default.hostname'),
    envValue($envFile, 'database.default.username'),
    envValue($envFile, 'database.default.password'),
    envValue($envFile, 'database.default.database'),
    3306
);
if ($db->connect_errno) {
    exit('KONEKSI_GAGAL: ' . $db->connect_error);
}

$kolom = $db->query("SHOW COLUMNS FROM `transaksi` LIKE 'idempotency_key'");
$adaKolom = $kolom && $kolom->num_rows > 0;
$index = $db->query("SHOW INDEX FROM `transaksi` WHERE Key_name = 'uniq_transaksi_idempotency'");
$adaIndex = $index && $index->num_rows > 0;

if ($adaKolom && $adaIndex) {
    echo 'SUDAH_ADA';
} else {
    $sql = 'ALTER TABLE `transaksi`';
    $parts = [];
    if (! $adaKolom) {
        $parts[] = 'ADD COLUMN `idempotency_key` VARCHAR(64) NULL AFTER `status`';
    }
    if (! $adaIndex) {
        $parts[] = 'ADD UNIQUE KEY `uniq_transaksi_idempotency` (`idempotency_key`)';
    }
    echo $db->query($sql . ' ' . implode(', ', $parts)) ? 'KOLOM_DITAMBAHKAN' : 'GAGAL: ' . $db->error;
}

@unlink(__FILE__);
