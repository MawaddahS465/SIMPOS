<?php
// Helper sekali pakai: salin .env dari folder /main ke akar htdocs.
// Tambahkan &bersih=1 untuk menghapus folder /main setelah akar terverifikasi.
$token = 'f3a7c1d9b2e58460';
if (($_GET['token'] ?? '') !== $token) { http_response_code(404); exit('Not found'); }

$sumber = __DIR__ . '/main/.env';
$tujuan = __DIR__ . '/.env';
if (! is_file($sumber)) { exit('ENV_MAIN_TIDAK_ADA'); }

$isi = file_get_contents($sumber);
$isi = preg_replace(
    "/^app\.baseURL\s*=.*$/m",
    "app.baseURL = 'https://simposoptik.great-site.net/'",
    $isi,
    1
);
if (file_put_contents($tujuan, $isi) === false) { exit('GAGAL_MENULIS_ENV'); }
echo 'ENV_AKAR_OK';

if (isset($_GET['bersih'])) {
    $folder = __DIR__ . '/main';
    if (is_dir($folder)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($folder);
        echo ' | MAIN_DIHAPUS';
    }
    @unlink(__FILE__);
}
