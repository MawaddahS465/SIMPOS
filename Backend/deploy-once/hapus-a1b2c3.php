<?php
// Hapus file diagnostik sekali pakai, lalu hapus dirinya sendiri.
$token = '7f3k9q2m5x8z';
if (($_GET['token'] ?? '') !== $token) {
    http_response_code(404);
    exit('Not found');
}
@unlink(__DIR__ . '/cek-status-a1b2c3.php');
echo @unlink(__FILE__) ? 'DIHAPUS' : 'GAGAL_HAPUS_SENDIRI';
