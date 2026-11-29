<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Identitas toko untuk semua peran yang sudah login.
 * Tidak mengubah data; hanya membaca tabel app_settings.
 */
class TokoApi extends BaseController
{
    public function settings(): ResponseInterface
    {
        if (! session()->get('user_id')) {
            return $this->failure(401, 'Sesi tidak valid.');
        }

        $rows   = db_connect()->table('app_settings')->get()->getResultArray();
        $values = array_column($rows, 'setting_value', 'setting_key');

        return $this->success([
            'storeName'    => $values['storeName'] ?? '',
            'storePhone'   => $values['storePhone'] ?? '',
            'storeAddress' => $values['storeAddress'] ?? '',
            'storeEmail'   => $values['storeEmail'] ?? '',
        ]);
    }
}
