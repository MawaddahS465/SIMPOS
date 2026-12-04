<?php
// Pemeriksaan sekali pakai: baca .env, tes database, cek folder tulis, tail log.
// Hanya menampilkan informasi status (tidak mengubah data). Hapus setelah dipakai.
$token = '7f3k9q2m5x8z';
if (($_GET['token'] ?? '') !== $token) {
    http_response_code(404);
    exit('Not found');
}
header('Content-Type: text/plain; charset=utf-8');

function envv(string $key): ?string
{
    $file = __DIR__ . '/.env';
    if (! is_file($file)) {
        return null;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        if (trim($k) !== $key) {
            continue;
        }
        $v = trim($v);
        if (strlen($v) > 1
            && (($v[0] === "'" && substr($v, -1) === "'") || ($v[0] === '"' && substr($v, -1) === '"'))) {
            $v = substr($v, 1, -1);
        }
        return $v;
    }
    return null;
}

$out   = [];
$out[] = 'PHP ' . PHP_VERSION;
$out[] = 'EXT mysqli: ' . (extension_loaded('mysqli') ? 'ada' : 'TIDAK ADA');
$out[] = 'ENV ada: ' . (is_file(__DIR__ . '/.env') ? 'ya' : 'TIDAK');
$out[] = 'baseURL: ' . (envv('app.baseURL') ?? '-');

$host = envv('database.default.hostname');
$name = envv('database.default.database');
$user = envv('database.default.username');
$pass = envv('database.default.password');

$out[] = 'DB host: ' . ($host ?? '-');
$out[] = 'DB name: ' . ($name ?? '-');
$out[] = 'DB user: ' . ($user ?? '-');
$out[] = 'DB pass terisi: ' . (($pass !== null && $pass !== '') ? 'ya' : 'TIDAK');

foreach (['writable', 'writable/cache', 'writable/session', 'writable/logs', 'uploads', 'app'] as $dir) {
    $path = __DIR__ . '/' . $dir;
    $out[] = 'folder ' . $dir . ': '
        . (is_dir($path) ? (is_writable($path) ? 'OK' : 'TIDAK BISA TULIS') : 'TIDAK ADA');
}

foreach (['cache', 'session'] as $sub) {
    $probe = __DIR__ . '/writable/' . $sub . '/probe_' . bin2hex(random_bytes(4)) . '.tmp';
    $ok    = @file_put_contents($probe, 'x');
    $out[] = 'tes tulis ' . $sub . ': ' . ($ok === 1 ? 'OK' : 'GAGAL');
    if ($ok === 1) {
        @unlink($probe);
    }
}

$free = @disk_free_space(__DIR__);
$out[] = 'disk bebas: ' . ($free === false ? '-' : number_format((float) $free, 0, ',', '.'));

if ($host && $name && $user) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $start = microtime(true);
    $db    = @new mysqli($host, (string) $user, (string) $pass, (string) $name, 3306);
    $ms    = (int) round((microtime(true) - $start) * 1000);

    if ($db->connect_errno) {
        $out[] = 'DB connect: GAGAL (' . $ms . ' ms) errno=' . $db->connect_errno . ' ' . $db->connect_error;
    } else {
        $out[] = 'DB connect: OK (' . $ms . ' ms)';

        foreach (['users', 'transaksi', 'barang', 'stok_cabang'] as $table) {
            $res = @$db->query('SELECT COUNT(*) AS c FROM `' . $table . '`');
            if (! $res) {
                $out[] = 'tabel ' . $table . ': GAGAL ' . $db->error;
                continue;
            }
            $row   = $res->fetch_assoc();
            $out[] = 'tabel ' . $table . ': OK jumlah=' . $row['c'];
        }
        $db->close();
    }
} else {
    $out[] = 'DB connect: dilewati (env tidak lengkap)';
}

$logs = glob(__DIR__ . '/writable/logs/log-*.php') ?: [];
if ($logs !== []) {
    sort($logs);
    $last  = end($logs);
    $out[] = 'log terakhir: ' . basename($last);
    $out[] = '--- 80 baris terakhir ---';
    $lines = file($last) ?: [];
    foreach (array_slice($lines, -80) as $line) {
        $out[] = rtrim($line);
    }
} else {
    $out[] = 'log: tidak ada';
}

echo implode("\n", $out);
