<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddTransaksiIdempotencyKey extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('idempotency_key', 'transaksi')) {
            $this->forge->addColumn('transaksi', [
                'idempotency_key' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 64,
                    'null'       => true,
                ],
            ]);
        }

        $index = $this->db->query(
            "SHOW INDEX FROM `transaksi` WHERE Key_name = 'uniq_transaksi_idempotency'"
        )->getResultArray();

        if ($index === []) {
            $this->db->query(
                'ALTER TABLE `transaksi` ADD UNIQUE KEY `uniq_transaksi_idempotency` (`idempotency_key`)'
            );
        }
    }

    public function down(): void
    {
        $index = $this->db->query(
            "SHOW INDEX FROM `transaksi` WHERE Key_name = 'uniq_transaksi_idempotency'"
        )->getResultArray();

        if ($index !== []) {
            $this->db->query('ALTER TABLE `transaksi` DROP INDEX `uniq_transaksi_idempotency`');
        }
        if ($this->db->fieldExists('idempotency_key', 'transaksi')) {
            $this->forge->dropColumn('transaksi', 'idempotency_key');
        }
    }
}
