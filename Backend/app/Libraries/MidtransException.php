<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Kegagalan API Midtrans yang membawa kode HTTP aslinya.
 *
 * Dipakai untuk membedakan "akun belum boleh Core API" (403) dari
 * kesalahan lain, sehingga kasir masih bisa memakai jalur Snap.
 */
class MidtransException extends RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode = 0)
    {
        parent::__construct($message);
    }
}
