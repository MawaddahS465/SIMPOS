<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Libraries\MidtransException;
use App\Libraries\MidtransService;
use App\Models\BarangModel;
use App\Models\DetailTransaksiModel;
use App\Models\PembayaranModel;
use App\Models\PelangganModel;
use App\Models\PemesananPoModel;
use App\Models\PoTimelineModel;
use App\Models\ResepModel;
use App\Models\TransaksiModel;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class KasirApi extends BaseController
{
    private const PAYMENT_METHODS = [
        'Tunai',
        'Transfer Bank',
        'Kartu Debit/Kredit',
        'QRIS',
        'E-Wallet',
    ];

    /** Bank yang bisa menampilkan nomor VA langsung di aplikasi (Core API). */
    private const BANK_TRANSFERS = [
        'bca'     => 'BCA',
        'bni'     => 'BNI',
        'bri'     => 'BRI',
        'permata' => 'Permata',
    ];

    private function success(mixed $data, int $status = 200): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setJSON([
            'success'   => true,
            'data'      => $data,
            'csrfToken' => service('security')->getHash(),
        ]);
    }

    private function failure(int $status, string $message): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setJSON([
            'success'   => false,
            'message'   => $message,
            'csrfToken' => service('security')->getHash(),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function input(): ?array
    {
        $data = $this->request->getJSON(true);

        return is_array($data) ? $data : null;
    }

    private function stringField(array $data, string $key, string $default = ''): ?string
    {
        if (! array_key_exists($key, $data)) {
            return $default;
        }

        return is_string($data[$key]) ? $data[$key] : null;
    }

    private function branchId(): int
    {
        return (int) session()->get('cabang_id');
    }

    private function userId(): int
    {
        return (int) session()->get('user_id');
    }

    private function recordStockOut(
        $db,
        int $productId,
        int $quantity,
        string $productName,
        string $source,
        string $reference,
        string $eventKey,
        string $date
    ): void {
        $stock = $db->query(
            'SELECT jumlah_stok FROM stok_cabang WHERE cabang_id = ? AND barang_id = ? FOR UPDATE',
            [$this->branchId(), $productId]
        )->getRowArray();
        $before = (int) ($stock['jumlah_stok'] ?? 0);
        if ($quantity < 1 || $stock === null || $before < $quantity) {
            throw new \RuntimeException('Stok ' . $productName . ' tidak mencukupi.');
        }

        $after = $before - $quantity;
        $db->table('stok_cabang')
            ->where('cabang_id', $this->branchId())
            ->where('barang_id', $productId)
            ->where('jumlah_stok >=', $quantity)
            ->set('jumlah_stok', 'jumlah_stok - ' . $quantity, false)
            ->update();
        if ($db->affectedRows() !== 1) {
            throw new \RuntimeException('Stok ' . $productName . ' berubah saat transaksi diproses.');
        }

        if (! $db->table('mutasi_stok')->insert([
            'cabang_id'     => $this->branchId(),
            'barang_id'     => $productId,
            'pengguna_id'   => $this->userId(),
            'arah'          => 'OUT',
            'sumber'        => $source,
            'jumlah'        => $quantity,
            'saldo_sebelum' => $before,
            'saldo_sesudah' => $after,
            'referensi'     => $reference,
            'event_key'     => $eventKey,
            'created_at'    => $date,
        ])) {
            throw new \RuntimeException('Riwayat mutasi stok gagal disimpan.');
        }
    }

    /**
     * @return array{items: array<int, int>, pelanggan_id: int|null, metode: string}
     */
    private function cartData(): array
    {
        $cart = session()->get('kasir_cart');
        if (! is_array($cart)) {
            $cart = [];
        }

        $items = [];
        foreach (($cart['items'] ?? []) as $id => $qty) {
            if (filter_var($id, FILTER_VALIDATE_INT) && filter_var($qty, FILTER_VALIDATE_INT) && (int) $qty > 0) {
                $items[(int) $id] = (int) $qty;
            }
        }

        return [
            'items'        => $items,
            'pelanggan_id' => isset($cart['pelanggan_id']) ? (int) $cart['pelanggan_id'] : null,
            'metode'       => (string) ($cart['metode'] ?? 'Tunai'),
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, count: int, subtotal: float, pajak: float, total: float}
     */
    private function cartSummary(): array
    {
        $cart = $this->cartData();
        $rows = [];

        if ($cart['items'] !== []) {
            $products = db_connect()->table('barang b')
                ->select('b.id, b.kode_barang, b.nama_barang, b.merek, b.jenis, b.harga_jual, COALESCE(s.jumlah_stok, 0) AS stok')
                ->join('stok_cabang s', 's.barang_id = b.id AND s.cabang_id = ' . $this->branchId(), 'left')
                ->where('b.status', 'aktif')
                ->whereIn('b.id', array_keys($cart['items']))
                ->get()
                ->getResultArray();

            $byId = [];
            foreach ($products as $product) {
                $byId[(int) $product['id']] = $product;
            }

            foreach ($cart['items'] as $id => $qty) {
                if (! isset($byId[$id])) {
                    continue;
                }

                $row            = $byId[$id];
                $row['qty']     = $qty;
                $row['subtotal'] = (float) $row['harga_jual'] * $qty;
                $rows[]         = $row;
            }
        }

        $count    = array_sum(array_column($rows, 'qty'));
        $subtotal = array_sum(array_column($rows, 'subtotal'));

        return [
            'rows'     => $rows,
            'count'    => $count,
            'subtotal' => $subtotal,
            'pajak'    => 0.0,
            'total'    => $subtotal,
        ];
    }

    public function catalog(): ResponseInterface
    {
        $query = trim((string) $this->request->getGet('q'));
        $type  = trim((string) $this->request->getGet('type'));
        $brand = trim((string) $this->request->getGet('brand'));
        $sort  = (string) $this->request->getGet('sort');

        $rows = (new BarangModel())->katalogCabang($this->branchId());
        $rows = array_values(array_filter($rows, static function (array $row) use ($query, $type, $brand): bool {
            if ($type !== '' && $type !== 'Semua' && $row['jenis'] !== $type) {
                return false;
            }
            if ($brand !== '' && $brand !== 'all' && $row['merek'] !== $brand) {
                return false;
            }
            if ($query !== '') {
                $searchable = mb_strtolower(implode(' ', [
                    $row['kode_barang'],
                    $row['nama_barang'],
                    $row['merek'] ?? '',
                    $row['jenis'],
                ]));
                if (! str_contains($searchable, mb_strtolower($query))) {
                    return false;
                }
            }

            return true;
        }));

        usort($rows, static function (array $left, array $right) use ($sort): int {
            if ($sort === 'murah') {
                return (float) $left['harga_jual'] <=> (float) $right['harga_jual'];
            }
            if ($sort === 'mahal') {
                return (float) $right['harga_jual'] <=> (float) $left['harga_jual'];
            }

            return strcmp((string) $left['nama_barang'], (string) $right['nama_barang']);
        });

        return $this->success($rows);
    }

    public function customers(): ResponseInterface
    {
        $query = mb_strtolower(trim((string) $this->request->getGet('q')));
        $rows  = (new PelangganModel())->denganRingkasan();

        if ($query !== '') {
            $rows = array_values(array_filter($rows, static function (array $row) use ($query): bool {
                return str_contains(mb_strtolower(implode(' ', [
                    $row['nama_pelanggan'],
                    $row['no_hp'] ?? '',
                    $row['alamat'] ?? '',
                    'PLG-' . str_pad((string) $row['id_pelanggan'], 4, '0', STR_PAD_LEFT),
                ])), $query);
            }));
        }

        return $this->success($rows);
    }

    public function createCustomer(): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $name    = trim($this->stringField($data, 'name') ?? '');
        $phone   = trim($this->stringField($data, 'phone') ?? '');
        $address = trim($this->stringField($data, 'address') ?? '');
        if ($this->stringField($data, 'name') === null
            || $this->stringField($data, 'phone') === null
            || $this->stringField($data, 'address') === null) {
            return $this->failure(422, 'Nama, nomor telepon, dan alamat harus berupa teks.');
        }

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            return $this->failure(422, 'Nama pelanggan harus terdiri dari 2 sampai 100 karakter.');
        }
        if (mb_strlen($phone) > 30 || mb_strlen($address) > 500) {
            return $this->failure(422, 'Nomor telepon atau alamat terlalu panjang.');
        }

        $model = new PelangganModel();
        $id    = $model->insert([
            'nama_pelanggan' => $name,
            'no_hp'          => $phone !== '' ? $phone : null,
            'alamat'         => $address !== '' ? $address : null,
        ], true);

        if (! $id) {
            return $this->failure(500, 'Pelanggan gagal disimpan.');
        }

        return $this->success($model->find((int) $id), 201);
    }

    public function updateCustomer(int $id): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $model = new PelangganModel();
        if ($model->find($id) === null) {
            return $this->failure(404, 'Pelanggan tidak ditemukan.');
        }

        $name    = trim($this->stringField($data, 'name') ?? '');
        $phone   = trim($this->stringField($data, 'phone') ?? '');
        $address = trim($this->stringField($data, 'address') ?? '');
        if ($this->stringField($data, 'name') === null
            || $this->stringField($data, 'phone') === null
            || $this->stringField($data, 'address') === null) {
            return $this->failure(422, 'Nama, nomor telepon, dan alamat harus berupa teks.');
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            return $this->failure(422, 'Nama pelanggan harus terdiri dari 2 sampai 100 karakter.');
        }
        if (mb_strlen($phone) > 30 || mb_strlen($address) > 500) {
            return $this->failure(422, 'Nomor telepon atau alamat terlalu panjang.');
        }

        if (! $model->update($id, [
            'nama_pelanggan' => $name,
            'no_hp'          => $phone !== '' ? $phone : null,
            'alamat'         => $address !== '' ? $address : null,
        ])) {
            return $this->failure(500, 'Data pelanggan gagal diperbarui.');
        }

        return $this->success($model->find($id));
    }

    public function recipes(): ResponseInterface
    {
        $customerId = (int) $this->request->getGet('customerId');
        $status      = trim((string) $this->request->getGet('status'));
        if (! in_array($status, ['', 'aktif', 'expired', 'kedaluwarsa'], true)) {
            return $this->failure(422, 'Filter status resep tidak valid.');
        }

        $builder    = db_connect()->table('resep r')
            ->select('r.*, p.nama_pelanggan, p.no_hp')
            ->join('pelanggan p', 'p.id_pelanggan = r.fk_id_pelanggan');

        if ($customerId > 0) {
            $builder->where('r.fk_id_pelanggan', $customerId);
        }
        if ($status !== '') {
            $builder->where('r.status', $status);
        }

        return $this->success($builder
            ->orderBy('r.tanggal_resep', 'DESC')
            ->orderBy('r.id_resep', 'DESC')
            ->get()
            ->getResultArray());
    }

    public function createRecipe(): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $customerId = filter_var($data['customerId'] ?? null, FILTER_VALIDATE_INT);
        $date       = $this->stringField($data, 'date');
        if ($date === null) {
            return $this->failure(422, 'Tanggal resep harus berupa teks dengan format YYYY-MM-DD.');
        }
        $dateObject = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $customerId || (new PelangganModel())->find($customerId) === null) {
            return $this->failure(422, 'Pelanggan tidak ditemukan.');
        }
        if ($dateObject === false || $dateObject->format('Y-m-d') !== $date) {
            return $this->failure(422, 'Tanggal resep tidak valid.');
        }

        $fields = [
            'od_sph'    => 'odSph',
            'od_cyl'    => 'odCyl',
            'od_axis'   => 'odAxis',
            'os_sph'    => 'osSph',
            'os_cyl'    => 'osCyl',
            'os_axis'   => 'osAxis',
            'pd'        => 'pd',
            'add_power' => 'addPower',
            'catatan'   => 'notes',
        ];
        $recipe = [
            'fk_id_pelanggan' => (int) $customerId,
            'tanggal_resep'   => $date,
            'status'          => 'aktif',
        ];
        foreach ($fields as $column => $key) {
            $rawValue = $this->stringField($data, $key);
            if ($rawValue === null) {
                return $this->failure(422, 'Nilai resep dan catatan harus berupa teks.');
            }
            $value = trim($rawValue);
            if (mb_strlen($value) > 100) {
                return $this->failure(422, 'Nilai resep atau catatan terlalu panjang.');
            }
            $recipe[$column] = $value !== '' ? $value : null;
        }

        $model = new ResepModel();
        $id    = $model->insert($recipe, true);
        if (! $id) {
            return $this->failure(500, 'Resep gagal disimpan.');
        }

        return $this->success($model->find((int) $id), 201);
    }

    public function updateRecipe(int $id): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $model = new ResepModel();
        if ($model->find($id) === null) {
            return $this->failure(404, 'Resep tidak ditemukan.');
        }

        $date = $this->stringField($data, 'date');
        if ($date === null) {
            return $this->failure(422, 'Tanggal resep harus berupa teks dengan format YYYY-MM-DD.');
        }
        $dateObject = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dateObject === false || $dateObject->format('Y-m-d') !== $date) {
            return $this->failure(422, 'Tanggal resep tidak valid.');
        }

        $fields = [
            'od_sph'    => 'odSph',
            'od_cyl'    => 'odCyl',
            'od_axis'   => 'odAxis',
            'os_sph'    => 'osSph',
            'os_cyl'    => 'osCyl',
            'os_axis'   => 'osAxis',
            'pd'        => 'pd',
            'add_power' => 'addPower',
            'catatan'   => 'notes',
        ];
        $recipe = ['tanggal_resep' => $date];
        foreach ($fields as $column => $key) {
            $rawValue = $this->stringField($data, $key);
            if ($rawValue === null) {
                return $this->failure(422, 'Nilai resep dan catatan harus berupa teks.');
            }
            $value = trim($rawValue);
            if (mb_strlen($value) > 100) {
                return $this->failure(422, 'Nilai resep atau catatan terlalu panjang.');
            }
            $recipe[$column] = $value !== '' ? $value : null;
        }

        if (! $model->update($id, $recipe)) {
            return $this->failure(500, 'Resep gagal diperbarui.');
        }

        return $this->success($model->find($id));
    }

    public function cart(): ResponseInterface
    {
        return $this->success([
            'cart'    => $this->cartData(),
            'summary' => $this->cartSummary(),
        ]);
    }

    public function setCartItem(): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $productId = filter_var($data['productId'] ?? null, FILTER_VALIDATE_INT);
        $quantity  = filter_var($data['quantity'] ?? null, FILTER_VALIDATE_INT);
        if (! $productId || $quantity === false || $quantity < 0) {
            return $this->failure(422, 'ID produk atau jumlah tidak valid.');
        }

        $product = (new BarangModel())->find($productId);
        if ($product === null || $product['status'] !== 'aktif') {
            return $this->failure(404, 'Produk tidak ditemukan atau tidak aktif.');
        }

        $stock = db_connect()->table('stok_cabang')
            ->select('jumlah_stok')
            ->where('cabang_id', $this->branchId())
            ->where('barang_id', $productId)
            ->get()
            ->getRowArray();
        $available = (int) ($stock['jumlah_stok'] ?? 0);
        if ($quantity > $available) {
            return $this->failure(409, 'Jumlah melebihi stok tersedia (' . $available . ' unit).');
        }

        $cart = $this->cartData();
        if ($quantity === 0) {
            unset($cart['items'][$productId]);
        } else {
            $cart['items'][$productId] = $quantity;
        }
        session()->set('kasir_cart', $cart);

        return $this->cart();
    }

    public function selectCartCustomer(): ResponseInterface
    {
        $data       = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }
        $customerId = filter_var($data['customerId'] ?? null, FILTER_VALIDATE_INT);
        if (! $customerId || (new PelangganModel())->find($customerId) === null) {
            return $this->failure(404, 'Pelanggan tidak ditemukan.');
        }

        $cart                 = $this->cartData();
        $cart['pelanggan_id'] = (int) $customerId;
        session()->set('kasir_cart', $cart);

        return $this->cart();
    }

    public function clearCart(): ResponseInterface
    {
        session()->remove('kasir_cart');

        return $this->cart();
    }

    public function checkout(): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        // Kunci unik sekali pakai: mencegah transaksi dobel bila klien mengirim ulang.
        $idem = $data['idempotencyKey'] ?? '';
        if (! is_string($idem) || preg_match('/^[A-Za-z0-9_-]{16,100}$/', $idem) !== 1) {
            return $this->failure(422, 'Kunci idempotensi tidak valid.');
        }
        $db = db_connect();
        $existing = $db->table('transaksi')
            ->select('id_transaksi')
            ->where('idempotency_key', $idem)
            ->get()
            ->getRowArray();
        if ($existing !== null) {
            $transactionId = (int) $existing['id_transaksi'];
            return $this->success([
                'transaction' => (new TransaksiModel())->riwayatSatuCabang($this->branchId(), $transactionId),
                'items'       => (new TransaksiModel())->detail($transactionId),
                'replayed'    => true,
            ], 200);
        }

        $cart    = $this->cartData();
        $summary = $this->cartSummary();
        if ($summary['rows'] === []) {
            return $this->failure(422, 'Keranjang masih kosong.');
        }

        $discount = filter_var($data['discountAmount'] ?? 0, FILTER_VALIDATE_INT);
        if ($discount === false || $discount < 0 || $discount > $summary['subtotal']) {
            return $this->failure(422, 'Nominal diskon tidak valid.');
        }

        $summary['subtotal'] -= $discount;
        $summary['pajak']     = 0.0;
        $summary['total']     = $summary['subtotal'];

        $customerId = filter_var($data['customerId'] ?? $cart['pelanggan_id'], FILTER_VALIDATE_INT);
        if (! $customerId || (new PelangganModel())->find($customerId) === null) {
            return $this->failure(422, 'Pilih pelanggan yang valid terlebih dahulu.');
        }

        $method = $this->stringField($data, 'paymentMethod', 'Tunai');
        if ($method === null || ! in_array($method, self::PAYMENT_METHODS, true)) {
            return $this->failure(422, 'Metode pembayaran tidak valid.');
        }

        $amount = $summary['total'];
        if ($method === 'Tunai') {
            $amount = filter_var($data['amountPaid'] ?? null, FILTER_VALIDATE_INT);
            if ($amount === false || $amount < $summary['total']) {
                return $this->failure(422, 'Pembayaran tunai harus berupa rupiah utuh dan tidak kurang dari total.');
            }
        }

        foreach ($summary['rows'] as $row) {
            if ((int) $row['qty'] > (int) $row['stok']) {
                return $this->failure(409, 'Stok ' . $row['nama_barang'] . ' tidak mencukupi.');
            }
        }

        $db      = db_connect();
        $date    = date('Y-m-d H:i:s');
        $db->transBegin();

        try {
            $transactionModel = new TransaksiModel();
            $transactionId    = (int) $transactionModel->insert([
                'kode_transaksi'    => 'TMP-' . bin2hex(random_bytes(8)),
                'idempotency_key'   => $idem,
                'pelanggan_id'      => (int) $customerId,
                'cabang_id'         => $this->branchId(),
                'pengguna_id'       => $this->userId(),
                'jenis'             => 'pembelian',
                'tanggal_transaksi' => $date,
                'total'             => $summary['total'],
                'diskon'            => $discount,
                'pajak'             => 0,
                'status'            => 'selesai',
            ], true);

            if ($transactionId <= 0) {
                throw new \RuntimeException('Gagal membuat transaksi.');
            }

            $code = 'TRX-' . date('Ymd') . '-' . str_pad((string) $transactionId, 3, '0', STR_PAD_LEFT);
            if (! $transactionModel->update($transactionId, ['kode_transaksi' => $code])) {
                throw new \RuntimeException('Nomor transaksi gagal disimpan.');
            }

            foreach ($summary['rows'] as $row) {
                if (! $db->table('detail_transaksi')->insert([
                    'transaksi_id' => $transactionId,
                    'barang_id'    => (int) $row['id'],
                    'jumlah'       => (int) $row['qty'],
                    'harga'        => (float) $row['harga_jual'],
                    'subtotal'     => (float) $row['subtotal'],
                ])) {
                    throw new \RuntimeException('Rincian transaksi gagal disimpan.');
                }

                $this->recordStockOut(
                    $db,
                    (int) $row['id'],
                    (int) $row['qty'],
                    (string) $row['nama_barang'],
                    'Penjualan',
                    $code,
                    'sale-' . $transactionId . '-' . (int) $row['id'],
                    $date
                );
            }

            if (! (new PembayaranModel())->insert([
                'transaksi_id'       => $transactionId,
                'tanggal_pembayaran' => $date,
                'metode_pembayaran'  => $method,
                'jumlah_bayar'       => $amount,
                'status'             => 'lunas',
            ])) {
                throw new \RuntimeException('Pembayaran gagal disimpan.');
            }

            if (! $db->transCommit()) {
                throw new \RuntimeException('Transaksi gagal diselesaikan.');
            }
        } catch (Throwable $error) {
            $db->transRollback();
            log_message('error', 'Gagal menyimpan transaksi Kasir: {message}', ['message' => $error->getMessage()]);

            return $this->failure(409, 'Transaksi gagal diproses. Pastikan stok dan data pembayaran valid, lalu coba lagi.');
        }

        session()->remove('kasir_cart');
        $transaction = (new TransaksiModel())->riwayatSatuCabang($this->branchId(), $transactionId);

        return $this->success([
            'transaction' => $transaction,
            'items'       => (new TransaksiModel())->detail($transactionId),
        ], 201);
    }

    /**
     * Membuat tagihan Midtrans (Snap) untuk isi keranjang saat ini.
     *
     * Stok belum dipotong di sini: transaksi berstatus pending sampai
     * pembayaran dikonfirmasi lewat midtransStatus().
     */
    public function createMidtransPayment(): ResponseInterface
    {
        $gateway = new MidtransService();
        if (! $gateway->isConfigured()) {
            return $this->failure(503, 'Payment gateway belum dikonfigurasi.');
        }

        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $idem = $data['idempotencyKey'] ?? '';
        if (! is_string($idem) || preg_match('/^[A-Za-z0-9_-]{16,100}$/', $idem) !== 1) {
            return $this->failure(422, 'Kunci idempotensi tidak valid.');
        }

        $db       = db_connect();
        $existing = $db->table('transaksi')
            ->select('id_transaksi, midtrans_order_id, midtrans_redirect, midtrans_token, total, status')
            ->where('idempotency_key', $idem)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            if (($existing['midtrans_redirect'] ?? null) === null) {
                return $this->failure(409, 'Kunci transaksi sudah dipakai pembayaran lain.');
            }

            $channel = $this->channelFromRedirect((string) $existing['midtrans_redirect']);

            return $this->success([
                'orderId'     => (string) $existing['midtrans_order_id'],
                'redirectUrl' => $channel === null ? (string) $existing['midtrans_redirect'] : null,
                'snapToken'   => $channel === null ? (string) ($existing['midtrans_token'] ?? '') : null,
                'channel'     => $channel,
                'total'       => (float) $existing['total'],
                'status'      => (string) $existing['status'],
                'replayed'    => true,
            ]);
        }

        $summary = $this->cartSummary();
        if ($summary['rows'] === []) {
            return $this->failure(422, 'Keranjang masih kosong.');
        }

        $method = $this->stringField($data, 'paymentMethod', 'QRIS');
        if ($method === null || ! in_array($method, self::PAYMENT_METHODS, true) || $method === 'Tunai') {
            return $this->failure(422, 'Metode pembayaran gateway tidak valid.');
        }

        $coreChannel = $method === 'QRIS' || $method === 'Transfer Bank';
        $bank        = strtolower(trim((string) ($data['bank'] ?? '')));
        if ($method === 'Transfer Bank' && ! isset(self::BANK_TRANSFERS[$bank])) {
            return $this->failure(422, 'Pilih bank tujuan transfer terlebih dahulu.');
        }

        $discount = filter_var($data['discountAmount'] ?? 0, FILTER_VALIDATE_INT);
        if ($discount === false || $discount < 0 || $discount > $summary['subtotal']) {
            return $this->failure(422, 'Nominal diskon tidak valid.');
        }

        $total = (int) round($summary['subtotal'] - $discount);
        if ($total < 1) {
            return $this->failure(422, 'Total pembayaran tidak valid.');
        }

        $cart       = $this->cartData();
        $customerId = filter_var($data['customerId'] ?? $cart['pelanggan_id'], FILTER_VALIDATE_INT);
        $customer   = $customerId ? (new PelangganModel())->find((int) $customerId) : null;
        if ($customer === null) {
            return $this->failure(422, 'Pilih pelanggan yang valid terlebih dahulu.');
        }

        foreach ($summary['rows'] as $row) {
            if ((int) $row['qty'] > (int) $row['stok']) {
                return $this->failure(409, 'Stok ' . $row['nama_barang'] . ' tidak mencukupi.');
            }
        }

        $orderId = 'SIMPOS-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $date    = date('Y-m-d H:i:s');

        $db->transBegin();

        try {
            $transactionModel = new TransaksiModel();
            $transactionId    = (int) $transactionModel->insert([
                'kode_transaksi'    => 'TMP-' . substr($orderId, -8),
                'idempotency_key'   => $idem,
                'pelanggan_id'      => (int) $customerId,
                'cabang_id'         => $this->branchId(),
                'pengguna_id'       => $this->userId(),
                'jenis'             => 'pembelian',
                'tanggal_transaksi' => $date,
                'total'             => $total,
                'diskon'            => (int) $discount,
                'pajak'             => 0,
                'status'            => 'pending',
                'midtrans_order_id' => $orderId,
                'midtrans_status'   => 'pending',
            ], true);

            if ($transactionId <= 0) {
                throw new \RuntimeException('Gagal membuat transaksi.');
            }

            foreach ($summary['rows'] as $row) {
                if (! $db->table('detail_transaksi')->insert([
                    'transaksi_id' => $transactionId,
                    'barang_id'    => (int) $row['id'],
                    'jumlah'       => (int) $row['qty'],
                    'harga'        => (float) $row['harga_jual'],
                    'subtotal'     => (float) $row['subtotal'],
                ])) {
                    throw new \RuntimeException('Rincian transaksi gagal disimpan.');
                }
            }

            if (! $db->transCommit()) {
                throw new \RuntimeException('Transaksi gagal disimpan.');
            }
        } catch (Throwable $error) {
            $db->transRollback();
            log_message('error', 'Gagal menyiapkan transaksi Midtrans: {message}', ['message' => $error->getMessage()]);

            return $this->failure(409, 'Transaksi gagal disiapkan. Silakan coba lagi.');
        }

        $items = [];
        foreach ($summary['rows'] as $row) {
            $items[] = [
                'id'       => (string) $row['id'],
                'price'    => (int) round((float) $row['harga_jual']),
                'quantity' => (int) $row['qty'],
                'name'     => mb_substr((string) $row['nama_barang'], 0, 50),
            ];
        }
        if ($discount > 0) {
            $items[] = [
                'id'       => 'DISCOUNT',
                'price'    => -(int) $discount,
                'quantity' => 1,
                'name'     => 'Diskon',
            ];
        }

        $customerDetails = [
            'first_name' => mb_substr((string) ($customer['nama_pelanggan'] ?? 'Pelanggan'), 0, 50),
        ];
        $phone = preg_replace('/[^0-9+]/', '', (string) ($customer['no_hp'] ?? ''));
        if ($phone !== '') {
            $customerDetails['phone'] = mb_substr($phone, 0, 20);
        }

        $payload = [
            'transaction_details' => [
                'order_id'     => $orderId,
                'gross_amount' => $total,
            ],
            'item_details'     => $items,
            'customer_details' => $customerDetails,
            // Masa berlaku tagihan (menit). Parameter `expiry` dipakai QRIS/Snap.
            'expiry'           => [
                'unit'     => 'minutes',
                'duration' => $gateway->expiryMinutes(),
            ],
        ];

        if ($method === 'QRIS') {
            $payload['payment_type'] = 'qris';
            $payload['qris']         = ['acquirer' => 'gopay'];
        } elseif ($method === 'Transfer Bank') {
            $payload['payment_type']  = 'bank_transfer';
            $payload['bank_transfer'] = ['bank' => $bank];
        } else {
            // Kartu dan e-wallet tetap lewat halaman Snap (butuh 3DS / aplikasi pihak ketiga).
            $payload['callbacks'] = ['finish' => base_url('app/checkout')];
        }

        if ($coreChannel) {
            // Virtual account/QRIS di Core API memakai nama parameter `custom_expiry`.
            $payload['custom_expiry'] = [
                'expiry_duration' => $gateway->expiryMinutes(),
                'unit'            => 'minute',
            ];
        }

        $snapToken = null;

        try {
            if ($coreChannel) {
                try {
                    $charge  = $gateway->charge($payload);
                    $channel = $this->channelFromCharge($charge, $method, $bank);
                    $token   = (string) ($charge['transaction_id'] ?? '');
                    $store   = json_encode($channel, JSON_UNESCAPED_SLASHES);
                } catch (MidtransException $denied) {
                    // Akun Sandbox yang belum diizinkan Core API tetap bisa dibayar
                    // lewat panel Snap tertanam; kanal dibatasi ke metode pilihan kasir.
                    if ($denied->statusCode !== 403) {
                        throw $denied;
                    }

                    unset($payload['payment_type'], $payload['qris'], $payload['bank_transfer'], $payload['custom_expiry']);
                    $payload['enabled_payments'] = $method === 'QRIS' ? ['other_qris'] : [$bank . '_va'];
                    $payload['callbacks']        = ['finish' => base_url('app/checkout')];

                    $snap      = $gateway->createSnapTransaction($payload);
                    $channel   = null;
                    $token     = $snap['token'];
                    $snapToken = $snap['token'];
                    $store     = $snap['redirect_url'];
                }
            } else {
                $snap      = $gateway->createSnapTransaction($payload);
                $channel   = null;
                $token     = $snap['token'];
                $snapToken = $snap['token'];
                $store     = $snap['redirect_url'];
            }
        } catch (Throwable $error) {
            $db->table('detail_transaksi')->where('transaksi_id', $transactionId)->delete();
            $db->table('transaksi')->where('id_transaksi', $transactionId)->delete();
            log_message('error', 'Midtrans menolak transaksi: {message}', ['message' => $error->getMessage()]);

            // Kanal belum aktif (402): beri pesan jelas, bukan error gateway umum.
            if ($error instanceof MidtransException && $error->statusCode === 402) {
                return $this->failure(422, $error->getMessage());
            }

            return $this->failure(502, 'Gagal membuat tagihan ke Midtrans: ' . $error->getMessage());
        }

        $db->table('transaksi')->where('id_transaksi', $transactionId)->update([
            'midtrans_token'    => $token,
            'midtrans_redirect' => $store,
        ]);

        return $this->success([
            'orderId'     => $orderId,
            'redirectUrl' => $channel !== null ? null : $store,
            'snapToken'   => $snapToken,
            'channel'     => $channel,
            'total'       => (float) $total,
            'status'      => 'pending',
        ], 201);
    }

    /**
     * Kunci publik Snap untuk menampilkan panel pembayaran di dalam aplikasi.
     *
     * Client Key aman dikirim ke browser; Server Key tidak pernah ikut.
     */
    public function midtransConfig(): ResponseInterface
    {
        $gateway = new MidtransService();

        return $this->success([
            'configured' => $gateway->isConfigured(),
            'clientKey'  => $gateway->clientKey(),
            'snapJsUrl'  => $gateway->snapJsUrl(),
        ]);
    }

    /**
     * Ambil kode bayar dari respons Core API agar bisa ditampilkan di kasir.
     *
     * @param array<string, mixed> $charge
     *
     * @return array<string, string>
     */
    private function channelFromCharge(array $charge, string $method, string $bank): array
    {
        $expiry = (string) ($charge['expiry_time'] ?? '');

        if ($method === 'QRIS') {
            $qr = (string) ($charge['qr_string'] ?? '');
            if ($qr === '') {
                throw new \RuntimeException('Midtrans tidak mengembalikan kode QRIS.');
            }

            $qrUrl = '';
            foreach ((array) ($charge['actions'] ?? []) as $action) {
                if (($action['name'] ?? '') === 'qr-code' && ($action['url'] ?? '') !== '') {
                    $qrUrl = (string) $action['url'];
                    break;
                }
            }

            return ['type' => 'qris', 'qrString' => $qr, 'qrUrl' => $qrUrl, 'expiry' => $expiry];
        }

        $number   = '';
        $bankCode = $bank;
        $va       = $charge['va_numbers'][0] ?? null;
        if (is_array($va)) {
            $number   = (string) ($va['va_number'] ?? '');
            $bankCode = (string) ($va['bank'] ?? $bank);
        } elseif (isset($charge['permata_va_number'])) {
            $number   = (string) $charge['permata_va_number'];
            $bankCode = 'permata';
        }

        if ($number === '') {
            throw new \RuntimeException('Midtrans tidak mengembalikan nomor virtual account.');
        }

        return [
            'type'     => 'va',
            'bank'     => strtoupper($bankCode),
            'vaNumber' => $number,
            'expiry'   => $expiry,
        ];
    }

    /**
     * Data kanal (QRIS/VA) yang disimpan sebagai JSON di kolom midtrans_redirect.
     *
     * @return array<string, string>|null
     */
    private function channelFromRedirect(?string $payload): ?array
    {
        if (! is_string($payload) || $payload === '' || $payload[0] !== '{') {
            return null;
        }

        $decoded = json_decode($payload, true);

        return is_array($decoded) && in_array($decoded['type'] ?? '', ['qris', 'va'], true) ? $decoded : null;
    }

    /**
     * Polling status pembayaran. Dipakai karena hosting gratis menolak webhook.
     */
    public function midtransStatus(string $orderId): ResponseInterface
    {
        $orderId = trim($orderId);
        if ($orderId === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderId) !== 1) {
            return $this->failure(422, 'Nomor tagihan tidak valid.');
        }

        $db  = db_connect();
        $row = $db->table('transaksi')
            ->select('id_transaksi, status, midtrans_status, midtrans_redirect, total')
            ->where('midtrans_order_id', $orderId)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return $this->failure(404, 'Tagihan tidak ditemukan.');
        }

        $transactionId = (int) $row['id_transaksi'];
        $channel       = $this->channelFromRedirect($row['midtrans_redirect'] ?? null);
        $stored        = (string) ($row['midtrans_redirect'] ?? '');
        // Tagihan Snap menyimpan URL halaman bayar; dipakai kalau panel tertanam ditutup.
        $redirectUrl   = $channel === null && $stored !== '' ? $stored : null;

        if ($row['status'] === 'selesai') {
            return $this->success([
                'orderId'     => $orderId,
                'status'      => 'lunas',
                'midtrans'    => (string) ($row['midtrans_status'] ?? 'settlement'),
                'channel'     => $channel,
                'transaction' => (new TransaksiModel())->riwayatSatuCabang($this->branchId(), $transactionId),
            ]);
        }

        if ($row['status'] === 'dibatalkan') {
            return $this->success([
                'orderId'  => $orderId,
                'status'   => 'gagal',
                'midtrans' => (string) ($row['midtrans_status'] ?? 'expire'),
                'channel'  => $channel,
            ]);
        }

        try {
            $status = (new MidtransService())->transactionStatus($orderId);
        } catch (Throwable $error) {
            // Midtrans baru membuat transaksi setelah pembeli memilih metode bayar.
            if (stripos($error->getMessage(), "doesn't exist") !== false) {
                return $this->success([
                    'orderId'     => $orderId,
                    'status'      => 'pending',
                    'midtrans'    => 'not_created',
                    'channel'     => $channel,
                    'redirectUrl' => $redirectUrl,
                ]);
            }

            log_message('error', 'Gagal cek status Midtrans: {message}', ['message' => $error->getMessage()]);

            return $this->failure(502, 'Status pembayaran belum dapat diperiksa.');
        }

        $transactionStatus = (string) ($status['transaction_status'] ?? '');
        $fraudStatus       = (string) ($status['fraud_status'] ?? '');

        if ($transactionStatus === 'settlement' || ($transactionStatus === 'capture' && $fraudStatus === 'accept')) {
            try {
                $this->finalizeMidtrans($transactionId, $orderId, $status);
            } catch (Throwable $error) {
                return $this->failure(409, 'Pembayaran diterima, tetapi transaksi gagal diselesaikan: ' . $error->getMessage());
            }

            return $this->success([
                'orderId'     => $orderId,
                'status'      => 'lunas',
                'midtrans'    => $transactionStatus,
                'channel'     => $channel,
                'transaction' => (new TransaksiModel())->riwayatSatuCabang($this->branchId(), $transactionId),
            ]);
        }

        if (in_array($transactionStatus, ['expire', 'cancel', 'deny', 'failure'], true)) {
            $db->table('transaksi')->where('id_transaksi', $transactionId)->update([
                'status'          => 'dibatalkan',
                'midtrans_status' => $transactionStatus,
            ]);

            return $this->success([
                'orderId'  => $orderId,
                'status'   => 'gagal',
                'midtrans' => $transactionStatus,
                'channel'  => $channel,
            ]);
        }

        $db->table('transaksi')->where('id_transaksi', $transactionId)->update([
            'midtrans_status' => $transactionStatus !== '' ? $transactionStatus : 'pending',
        ]);

        return $this->success([
            'orderId'     => $orderId,
            'status'      => 'pending',
            'midtrans'    => $transactionStatus !== '' ? $transactionStatus : 'pending',
            'channel'     => $channel,
            'redirectUrl' => $redirectUrl,
        ]);
    }

    /**
     * Ubah transaksi pending menjadi penjualan lunas: potong stok + catat pembayaran.
     *
     * @param array<string, mixed> $status Respons status dari Midtrans
     */
    private function finalizeMidtrans(int $transactionId, string $orderId, array $status): void
    {
        $db = db_connect();
        $db->transBegin();

        try {
            $row = $db->table('transaksi')->where('id_transaksi', $transactionId)->get()->getRowArray();
            if ($row === null) {
                throw new \RuntimeException('Transaksi tidak ditemukan.');
            }

            if ($row['status'] === 'selesai') {
                $db->transCommit();

                return;
            }

            $items = $db->table('detail_transaksi d')
                ->select('d.barang_id, d.jumlah, d.harga, b.nama_barang')
                ->join('barang b', 'b.id = d.barang_id', 'left')
                ->where('d.transaksi_id', $transactionId)
                ->get()
                ->getResultArray();

            $date = date('Y-m-d H:i:s');
            $code = 'TRX-' . date('Ymd') . '-' . str_pad((string) $transactionId, 3, '0', STR_PAD_LEFT);

            $db->table('transaksi')->where('id_transaksi', $transactionId)->update([
                'kode_transaksi'    => $code,
                'tanggal_transaksi' => $date,
                'status'            => 'selesai',
                'midtrans_status'   => (string) ($status['transaction_status'] ?? 'settlement'),
            ]);

            foreach ($items as $item) {
                $this->recordStockOut(
                    $db,
                    (int) $item['barang_id'],
                    (int) $item['jumlah'],
                    (string) ($item['nama_barang'] ?? 'Produk'),
                    'Penjualan',
                    $code,
                    'sale-' . $transactionId . '-' . (int) $item['barang_id'],
                    $date
                );
            }

            $db->table('pembayaran')->where('transaksi_id', $transactionId)->delete();
            if (! $db->table('pembayaran')->insert([
                'transaksi_id'       => $transactionId,
                'tanggal_pembayaran' => $date,
                'metode_pembayaran'  => $this->midtransMethod($status),
                'jumlah_bayar'       => (float) $row['total'],
                'referensi'          => $orderId,
                'status'             => 'lunas',
                'created_at'         => $date,
                'updated_at'         => $date,
            ])) {
                throw new \RuntimeException('Pembayaran gagal disimpan.');
            }

            if (! $db->transCommit()) {
                throw new \RuntimeException('Transaksi gagal diselesaikan.');
            }
        } catch (Throwable $error) {
            $db->transRollback();
            log_message('error', 'Gagal menyelesaikan pembayaran Midtrans: {message}', ['message' => $error->getMessage()]);

            throw $error;
        }
    }

    /**
     * Terjemahkan payment_type Midtrans ke metode pembayaran aplikasi.
     *
     * @param array<string, mixed> $status
     */
    private function midtransMethod(array $status): string
    {
        $type = strtolower((string) ($status['payment_type'] ?? ''));

        return match ($type) {
            'qris'                                    => 'QRIS',
            'credit_card'                             => 'Kartu Debit/Kredit',
            'bank_transfer', 'echannel', 'cakrawala'  => 'Transfer Bank',
            'cstore'                                  => 'Tunai',
            ''                                        => 'QRIS',
            default                                   => 'E-Wallet',
        };
    }

    public function transactions(): ResponseInterface
    {
        $status = trim((string) $this->request->getGet('status'));
        $query  = trim((string) $this->request->getGet('q'));
        $allowedStatuses = ['', 'selesai', 'pending', 'dibatalkan'];
        if (! in_array($status, $allowedStatuses, true)) {
            return $this->failure(422, 'Filter status transaksi tidak valid.');
        }

        return $this->success((new TransaksiModel())->riwayatCabang($this->branchId(), $status, $query));
    }

    public function transaction(int $id): ResponseInterface
    {
        $model = new TransaksiModel();
        $row   = $model->riwayatSatuCabang($this->branchId(), $id);
        if ($row === null) {
            return $this->failure(404, 'Transaksi tidak ditemukan.');
        }

        return $this->success([
            'transaction' => $row,
            'items'       => $model->detail($id),
            'payment'     => db_connect()->table('pembayaran')
                ->where('transaksi_id', $id)
                ->get()
                ->getResultArray(),
            'linkedPo'    => db_connect()->table('pemesanan_po')
                ->select('id_po, kode_po')
                ->where('transaksi_id', $id)
                ->where('cabang_id', $this->branchId())
                ->get()
                ->getRowArray(),
        ]);
    }

    public function orders(): ResponseInterface
    {
        $status = trim((string) $this->request->getGet('status'));
        $query  = trim((string) $this->request->getGet('q'));
        $allowedStatuses = ['', 'dipesan', 'menunggu', 'diproses', 'sudah_datang', 'selesai', 'dibatalkan'];
        if (! in_array($status, $allowedStatuses, true)) {
            return $this->failure(422, 'Filter status PO tidak valid.');
        }

        return $this->success((new PemesananPoModel())->daftarCabang($this->branchId(), $status, $query));
    }

    public function createOrder(): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $customerId = filter_var($data['customerId'] ?? null, FILTER_VALIDATE_INT);
        $customer   = $customerId ? (new PelangganModel())->find($customerId) : null;

        if ($customer === null) {
            return $this->failure(422, 'Pelanggan tidak ditemukan.');
        }

        $requestedItems = $data['items'] ?? null;
        if (! is_array($requestedItems)) {
            $requestedItems = [[
                'productId' => $data['productId'] ?? null,
                'quantity'  => $data['quantity'] ?? null,
            ]];
        }
        if ($requestedItems === [] || count($requestedItems) > 50) {
            return $this->failure(422, 'PO harus berisi antara 1 dan 50 jenis produk.');
        }

        $products = [];
        $hasLens = false;
        foreach ($requestedItems as $requestedItem) {
            if (! is_array($requestedItem)) {
                return $this->failure(422, 'Rincian produk PO tidak valid.');
            }
            $productId = filter_var($requestedItem['productId'] ?? null, FILTER_VALIDATE_INT);
            $quantity  = filter_var($requestedItem['quantity'] ?? null, FILTER_VALIDATE_INT);
            $product   = $productId ? (new BarangModel())->find($productId) : null;

            if ($product === null || $product['status'] !== 'aktif' || $product['jenis'] === 'Aksesoris') {
                return $this->failure(422, 'Pilih produk frame atau lensa yang aktif.');
            }
            if ($quantity === false || $quantity < 1 || $quantity > 1000) {
                return $this->failure(422, 'Jumlah setiap produk harus bilangan bulat antara 1 dan 1000.');
            }

            $product['requested_quantity'] = (int) $quantity;
            $products[] = $product;
            $hasLens = $hasLens || $product['jenis'] === 'Lensa';
        }

        $notes = $this->stringField($data, 'notes');
        if ($notes === null || mb_strlen($notes) > 2000) {
            return $this->failure(422, 'Catatan PO harus berupa teks maksimal 2000 karakter.');
        }

        $recipeId = null;
        if (isset($data['recipeId']) && $data['recipeId'] !== '') {
            $recipeId = filter_var($data['recipeId'], FILTER_VALIDATE_INT);
            $recipe   = $recipeId ? (new ResepModel())->find($recipeId) : null;
            if ($recipe === null || (int) $recipe['fk_id_pelanggan'] !== (int) $customerId || $recipe['status'] !== 'aktif') {
                return $this->failure(422, 'Resep tidak ditemukan untuk pelanggan yang dipilih.');
            }
        } elseif ($hasLens) {
            $recipe = (new ResepModel())->terakhirPelanggan((int) $customerId);
            $recipeId = $recipe ? (int) $recipe['id_resep'] : null;
            if ($recipeId === null) {
                return $this->failure(422, 'Pelanggan belum memiliki resep aktif untuk pesanan lensa.');
            }
        }

        $total = array_sum(array_map(
            static fn (array $product): float => (float) $product['harga_jual'] * (int) $product['requested_quantity'],
            $products
        ));
        $date  = date('Y-m-d H:i:s');
        $db    = db_connect();
        $db->transBegin();

        try {
            $model = new PemesananPoModel();
            $id    = (int) $model->insert([
                'kode_po'                  => 'TMP-' . bin2hex(random_bytes(8)),
                'pelanggan_id'             => (int) $customerId,
                'cabang_id'                => $this->branchId(),
                'pengguna_id'              => $this->userId(),
                'resep_id'                 => $recipeId,
                'tanggal_po'               => $date,
                'tanggal_estimasi_selesai' => date('Y-m-d', strtotime('+7 days')),
                'total'                    => $total,
                'status'                   => 'dipesan',
                'catatan'                  => trim($notes) ?: null,
            ], true);

            if ($id <= 0) {
                throw new \RuntimeException('PO gagal disimpan.');
            }

            $code = 'PO-' . date('Y') . '-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
            if (! $model->update($id, ['kode_po' => $code])) {
                throw new \RuntimeException('Nomor PO gagal disimpan.');
            }
            foreach ($products as $product) {
                $price = (float) $product['harga_jual'];
                $quantity = (int) $product['requested_quantity'];
                if (! $db->table('detail_po')->insert([
                    'po_id'     => $id,
                    'barang_id' => (int) $product['id'],
                    'jumlah'    => $quantity,
                    'harga'     => $price,
                    'subtotal'  => $price * $quantity,
                    'catatan'   => trim($notes) ?: null,
                ])) {
                    throw new \RuntimeException('Rincian produk PO gagal disimpan.');
                }
            }
            if (! (new PoTimelineModel())->catat($id, null, 'dipesan', trim($notes) ?: null, $this->userId())
                || ! $db->transStatus()
                || ! $db->transCommit()) {
                throw new \RuntimeException('Rincian PO gagal disimpan.');
            }
        } catch (Throwable $error) {
            $db->transRollback();
            log_message('error', 'Gagal menyimpan PO Kasir: {message}', ['message' => $error->getMessage()]);

            return $this->failure(500, 'PO gagal disimpan. Periksa data dan coba lagi.');
        }

        return $this->success([
            'order' => $model->satu($id),
            'items' => $model->detail($id, $this->branchId()),
            'timeline' => (new PoTimelineModel())->forPo($id),
        ], 201);
    }

    public function order(int $id): ResponseInterface
    {
        $model = new PemesananPoModel();
        $order = $model->satu($id);
        if ($order === null || (int) $order['cabang_id'] !== $this->branchId()) {
            return $this->failure(404, 'PO tidak ditemukan.');
        }

        return $this->success([
            'order' => $order,
            'items' => $model->detail($id, $this->branchId()),
            'timeline' => (new PoTimelineModel())->forPo($id),
        ]);
    }

    public function completeOrder(int $id): ResponseInterface
    {
        $data = $this->input();
        if ($data === null) {
            return $this->failure(400, 'Body JSON tidak valid.');
        }

        $method = $this->stringField($data, 'paymentMethod');
        if ($method === null || ! in_array($method, self::PAYMENT_METHODS, true)) {
            return $this->failure(422, 'Metode pembayaran tidak valid.');
        }

        $db     = db_connect();
        $model  = new PemesananPoModel();
        $date   = date('Y-m-d H:i:s');
        $db->transBegin();

        try {
            $lockedOrder = $db->query(
                'SELECT id_po, kode_po, pelanggan_id, cabang_id, status FROM pemesanan_po WHERE id_po = ? AND cabang_id = ? FOR UPDATE',
                [$id, $this->branchId()]
            )->getRowArray();

            if ($lockedOrder === null) {
                $db->transRollback();

                return $this->failure(404, 'PO tidak ditemukan.');
            }
            if ($lockedOrder['status'] !== 'sudah_datang') {
                $db->transRollback();

                return $this->failure(409, 'Pengambilan hanya dapat diproses satu kali untuk PO berstatus sudah datang.');
            }

            $items = $model->detail($id, $this->branchId());
            if ($items === []) {
                $db->transRollback();

                return $this->failure(422, 'PO ini belum memiliki produk untuk diproses.');
            }

            $total = array_sum(array_map(static fn (array $item): float => (float) $item['subtotal'], $items));
            $amount = $total;
            if ($method === 'Tunai') {
                $amount = filter_var($data['amountPaid'] ?? null, FILTER_VALIDATE_INT);
                if ($amount === false || $amount < $total) {
                    $db->transRollback();

                    return $this->failure(422, 'Pembayaran tunai harus berupa rupiah utuh dan tidak kurang dari total.');
                }
            }

            $transactionModel = new TransaksiModel();
            $transactionId    = (int) $transactionModel->insert([
                'kode_transaksi'    => 'TMP-' . bin2hex(random_bytes(8)),
                'pelanggan_id'      => (int) $lockedOrder['pelanggan_id'],
                'cabang_id'         => $this->branchId(),
                'pengguna_id'       => $this->userId(),
                'jenis'             => 'pembelian',
                'tanggal_transaksi' => $date,
                'total'             => $total,
                'diskon'            => 0,
                'pajak'             => 0,
                'status'            => 'selesai',
            ], true);
            if ($transactionId <= 0) {
                throw new \RuntimeException('Transaksi pengambilan gagal disimpan.');
            }

            $transactionCode = 'TRX-' . date('Ymd') . '-' . str_pad((string) $transactionId, 3, '0', STR_PAD_LEFT);
            if (! $transactionModel->update($transactionId, ['kode_transaksi' => $transactionCode])) {
                throw new \RuntimeException('Nomor transaksi gagal disimpan.');
            }

            foreach ($items as $item) {
                $quantity = (int) $item['jumlah'];
                $this->recordStockOut(
                    $db,
                    (int) $item['barang_id'],
                    $quantity,
                    (string) $item['nama_barang'],
                    'Pengambilan PO',
                    $transactionCode,
                    'po-pickup-' . $transactionId . '-' . (int) $item['barang_id'],
                    $date
                );

                if (! (new DetailTransaksiModel())->insert([
                    'transaksi_id' => $transactionId,
                    'barang_id'    => (int) $item['barang_id'],
                    'jumlah'       => $quantity,
                    'harga'        => (float) $item['harga'],
                    'subtotal'     => (float) $item['subtotal'],
                ])) {
                    throw new \RuntimeException('Rincian transaksi pengambilan gagal disimpan.');
                }
            }

            if (! (new PembayaranModel())->insert([
                'transaksi_id'       => $transactionId,
                'tanggal_pembayaran' => $date,
                'metode_pembayaran'  => $method,
                'jumlah_bayar'       => $amount,
                'status'             => 'lunas',
            ]) || ! $model->update($id, ['status' => 'selesai', 'transaksi_id' => $transactionId])
                || ! (new PoTimelineModel())->catat($id, 'sudah_datang', 'selesai', 'PO diselesaikan melalui pengambilan pelanggan.', $this->userId())
                || ! $db->transCommit()) {
                throw new \RuntimeException('Pengambilan PO gagal diselesaikan.');
            }
        } catch (Throwable $error) {
            $db->transRollback();
            log_message('error', 'Gagal menyelesaikan PO {po}: {message}', [
                'po'      => $id,
                'message' => $error->getMessage(),
            ]);

            return $this->failure(409, 'Pengambilan gagal diproses. Pastikan stok tersedia lalu coba lagi.');
        }

        return $this->success([
            'order'       => $model->satu($id),
            'transaction' => (new TransaksiModel())->riwayatSatuCabang($this->branchId(), $transactionId),
            'items'       => $model->detail($id, $this->branchId()),
        ]);
    }

    public function payments(): ResponseInterface
    {
        return $this->success((new PembayaranModel())->daftarCabang($this->branchId()));
    }
}
