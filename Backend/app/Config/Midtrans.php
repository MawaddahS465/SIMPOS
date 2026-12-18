<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Kredensial payment gateway Midtrans.
 *
 * Server Key hanya boleh dibaca di server; jangan pernah dikirim ke frontend.
 */
class Midtrans extends BaseConfig
{
    public bool $isProduction = false;

    public string $clientKey = '';

    public string $serverKey = '';

    /** Batas waktu pembayaran (menit) yang diminta ke Midtrans. */
    public int $expiryMinutes = 10;

    public function __construct()
    {
        parent::__construct();

        $this->isProduction  = filter_var(env('midtrans.isProduction', false), FILTER_VALIDATE_BOOLEAN);
        $this->clientKey     = trim((string) env('midtrans.clientKey', ''));
        $this->serverKey     = trim((string) env('midtrans.serverKey', ''));
        $this->expiryMinutes = max(1, (int) env('midtrans.expiryMinutes', 10));
    }

    public function isConfigured(): bool
    {
        return $this->serverKey !== '';
    }

    /**
     * Host halaman pembayaran (Snap).
     */
    public function snapBaseUrl(): string
    {
        return $this->isProduction
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';
    }

    /**
     * Host API untuk cek status transaksi.
     */
    public function apiBaseUrl(): string
    {
        return $this->isProduction
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';
    }

    /**
     * URL snap.js, nanti dipakai kalau frontend memilih popup alih-alih redirect.
     */
    public function snapJsUrl(): string
    {
        return $this->snapBaseUrl() . '/snap/snap.js';
    }
}
