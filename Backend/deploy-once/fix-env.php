<?php
// Helper sekali pakai: salin .env lama ke folder /main dan perbarui baseURL.
// Tambahkan &bersih=1 untuk menghapus file lama di root htdocs setelah /main terverifikasi.
$token = 'b6e4a1d9c7f20538';
if (($_GET['token'] ?? '') !== $token) { http_response_code(404); exit('Not found'); }

$root = realpath(__DIR__ . '/..');
$sumber = $root . '/.env';
$tujuan = __DIR__ . '/.env';

if (! is_file($sumber)) { exit('ENV_LAMA_TIDAK_ADA'); }
$isi = file_get_contents($sumber);
$baru = "app.baseURL = 'https://simposoptik.great-site.net/main/'";
$isi = preg_replace("/^app\.baseURL\s*=.*$/m", $baru, $isi, 1);
if (file_put_contents($tujuan, $isi) === false) { exit('GAGAL_MENULIS_ENV'); }
echo 'ENV_BARU_OK';

if (isset($_GET['bersih'])) {
    $whitelist = ['main', '.well-known'];
    $dihapus = 0;
    foreach (scandir($root) as $item) {
        if ($item === '.' || $item === '..' || in_array($item, $whitelist, true)) continue;
        $path = $root . '/' . $item;
        if (is_dir($path) && ! is_link($path)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
        $dihapus++;
    }
    echo ' | ROOT_DIBERSIHKAN:' . $dihapus;
    @unlink(__FILE__);
}
