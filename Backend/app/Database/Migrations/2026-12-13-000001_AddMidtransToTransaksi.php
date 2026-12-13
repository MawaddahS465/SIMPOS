<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddMidtransToTransaksi extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('midtrans_order_id', 'transaksi')) {
            $this->forge->addColumn('transaksi', [
                'midtrans_order_id' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 64,
                    'null'       => true,
                ],
                'midtrans_status' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 30,
                    'null'       => true,
                ],
                'midtrans_token' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 255,
                    'null'       => true,
                ],
                'midtrans_redirect' => [
                    'type' => 'TEXT',
                    'null' => true,
                ],
            ]);
        }

        $index = $this->db->query(
            "SHOW INDEX FROM `transaksi` WHERE Key_name = 'uniq_transaksi_midtrans_order'"
        )->getResultArray();

        if ($index === []) {
            $this->db->query(
                'ALTER TABLE `transaksi` ADD UNIQUE KEY `uniq_transaksi_midtrans_order` (`midtrans_order_id`)'
            );
        }
    }

    public function down(): void
    {
        $index = $this->db->query(
            "SHOW INDEX FROM `transaksi` WHERE Key_name = 'uniq_transaksi_midtrans_order'"
        )->getResultArray();

        if ($index !== []) {
            $this->db->query('ALTER TABLE `transaksi` DROP INDEX `uniq_transaksi_midtrans_order`');
        }

        foreach (['midtrans_redirect', 'midtrans_token', 'midtrans_status', 'midtrans_order_id'] as $field) {
            if ($this->db->fieldExists($field, 'transaksi')) {
                $this->forge->dropColumn('transaksi', $field);
            }
        }
    }
}
