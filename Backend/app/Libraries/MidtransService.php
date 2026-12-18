<?php

namespace App\Libraries;

use Config\Midtrans as MidtransConfig;
use RuntimeException;

/**
 * Pembungkus tipis API Midtrans (Snap + Core status).
 *
 * Sengaja tanpa SDK: hosting gratis tidak punya Composer, dan hanya dua
 * endpoint yang dipakai.
 */
class MidtransService
{
    private MidtransConfig $config;

    public function __construct(?MidtransConfig $config = null)
    {
        $this->config = $config ?? config('Midtrans');
    }

    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    public function clientKey(): string
    {
        return $this->config->clientKey;
    }

    public function snapBaseUrl(): string
    {
        return $this->config->snapBaseUrl();
    }

    public function snapJsUrl(): string
    {
        return $this->config->snapJsUrl();
    }

    /**
     * Batas waktu pembayaran (menit) yang diminta ke Midtrans.
     */
    public function expiryMinutes(): int
    {
        return $this->config->expiryMinutes;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{token: string, redirect_url: string}
     */
    public function createSnapTransaction(array $payload): array
    {
        $result = $this->request('POST', $this->config->snapBaseUrl() . '/snap/v1/transactions', $payload);

        $token    = (string) ($result['token'] ?? '');
        $redirect = (string) ($result['redirect_url'] ?? '');

        if ($token === '' || $redirect === '') {
            throw new RuntimeException('Midtrans tidak mengembalikan token pembayaran.');
        }

        return ['token' => $token, 'redirect_url' => $redirect];
    }

    /**
     * Buat transaksi Core API (QRIS / VA) supaya kode bayar bisa
     * ditampilkan di dalam aplikasi tanpa halaman Snap.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function charge(array $payload): array
    {
        return $this->request('POST', $this->config->apiBaseUrl() . '/v2/charge', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function transactionStatus(string $orderId): array
    {
        return $this->request(
            'GET',
            $this->config->apiBaseUrl() . '/v2/' . rawurlencode($orderId) . '/status'
        );
    }

    /**
     * @param array<string, mixed>|null $payload
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, ?array $payload = null): array
    {
        if (! $this->config->isConfigured()) {
            throw new RuntimeException('Server Key Midtrans belum diatur di .env.');
        }

        $curl    = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => $this->config->serverKey . ':',
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST]       = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        curl_setopt_array($curl, $options);

        $raw        = curl_exec($curl);
        $curlError  = curl_error($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException('Gagal menghubungi Midtrans: ' . $curlError);
        }

        $decoded = json_decode((string) $raw, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Respons Midtrans tidak dapat dibaca.');
        }

        // Midtrans bisa membalas HTTP 200 dengan status_code error di body.
        $apiCode   = (int) ($decoded['status_code'] ?? 0);
        $errorCode = $statusCode >= 400 ? $statusCode : $apiCode;

        if ($errorCode >= 400) {
            $message = $decoded['status_message']
                ?? $decoded['error_messages'][0]
                ?? $decoded['error']
                ?? 'Permintaan ditolak Midtrans.';

            // 403 dari Core API berarti akun belum diizinkan charge, bukan salah payload.
            if ($errorCode === 403) {
                $message = 'Akun Midtrans menolak pembuatan kode bayar (Access denied). '
                    . 'Aktifkan Core API / kanal pembayaran di dashboard Midtrans Sandbox.';
            }

            // 402: kanal bayar belum diaktifkan di akun merchant.
            if ($errorCode === 402) {
                $message = 'Metode pembayaran ini belum aktif di akun Midtrans. '
                    . 'Aktifkan kanalnya di dashboard Midtrans, atau pilih metode lain.';
            }

            throw new MidtransException((string) $message, $errorCode);
        }

        return $decoded;
    }
}
