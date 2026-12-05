<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * SC-OWN-03 (restock sampai diterima) dan SC-SUP-02 langkah 1 bagian "harga baru dipakai restock berikutnya".
 * Aturan dari RestockController: jumlah >= 0,01; harga diambil dari katalog supplier;
 * supplier nonaktif, bahan milik supplier lain, dan bahan berharga 0 ditolak.
 */
class OwnerRestockTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private const FOREIGN_CODE = 'RST-261002-017';       // milik CV Kemasan Jaya (supplier B)
    private const SEEDED_SENT_CODE = 'RST-261009-020';    // restock berstatus Sent di seeder

    private ?string $orderKeyColumn = null;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();                              // blokir HTTP keluar
        Queue::fake();                             // notifikasi WhatsApp tidak dijalankan
        config(['whatsapp.gap_seconds' => 0]);
    }

    // ================================================================ helper

    private function asOwner(): static
    {
        return $this->actingAs($this->userByEmail('owner@mamexpress.test'));
    }

    private function asSupplierA(): static
    {
        return $this->actingAs($this->userByEmail('aroma@mamexpress.test'));
    }

    private function describeResponse(TestResponse $response): string
    {
        return 'HTTP ' . $response->getStatusCode()
            . ', redirect: ' . $response->headers->get('Location')
            . ', pesan: ' . implode(' | ', $this->sessionMessages());
    }

    private function messages(): string
    {
        return implode(' ', $this->sessionMessages());
    }

    private function supplierAId(): int
    {
        $id = DB::table('supplier')
            ->where('id_user', $this->userByEmail('aroma@mamexpress.test')->getKey())
            ->value('id_supplier');

        $this->assertNotNull($id, 'aroma@mamexpress.test tidak punya baris di tabel supplier');

        return (int) $id;
    }

    private function foreignSupplierId(): int
    {
        $id = DB::table('pemesanan_restock')->where('kode_restock', self::FOREIGN_CODE)->value('id_supplier');

        $this->assertNotNull($id, 'Seeder tidak memuat ' . self::FOREIGN_CODE);
        $this->assertNotSame($this->supplierAId(), (int) $id, 'Supplier B ternyata sama dengan supplier A');

        return (int) $id;
    }

    private function freshenerId(): int
    {
        $id = DB::table('bahan_baku')
            ->where('nama_bahan', 'Premium air freshener')
            ->where('id_supplier', $this->supplierAId())
            ->value('id_bahan');

        $this->assertNotNull($id, 'Seeder tidak punya Premium air freshener milik PT Aroma Bersih');

        return (int) $id;
    }

    private function stock(int $materialId): float
    {
        return (float) DB::table('bahan_baku')->where('id_bahan', $materialId)->value('stok_saat_ini');
    }

    private function createMaterial(int $supplierId, string $name, int $price): int
    {
        return (int) DB::table('bahan_baku')->insertGetId([
            'nama_bahan' => $name,
            'satuan' => 'liters',
            'stok_saat_ini' => 0,
            'stok_minimum' => 0,
            'id_supplier' => $supplierId,
            'harga_satuan' => $price,
        ], 'id_bahan');
    }

    private function orderCount(): int
    {
        return DB::table('pemesanan_restock')->count();
    }

    private function latestOrder(): object
    {
        return DB::table('pemesanan_restock')->orderByDesc('id_restock')->first();
    }

    private function orderRow(object $order): object
    {
        return DB::table('pemesanan_restock')->where('id_restock', $order->id_restock)->first();
    }

    private function detailOf(object $order): object
    {
        $detail = DB::table('detail_restock')->where('id_restock', $order->id_restock)->first();

        $this->assertNotNull($detail, "Restock {$order->kode_restock} tidak punya baris di detail_restock");

        return $detail;
    }

    private function storePayload(array $overrides = []): array
    {
        return array_merge([
            'id_supplier' => $this->supplierAId(),
            'items' => [['id_bahan' => $this->freshenerId(), 'jumlah' => 5]],
            'catatan' => 'Restock uji',
        ], $overrides);
    }

    /** Restock buatan test (restock supplier A, satu bahan: Premium air freshener). */
    private function createOrder(string $status, float $quantity = 10): object
    {
        $material = $this->freshenerId();

        $id = DB::table('pemesanan_restock')->insertGetId([
            'kode_restock' => 'RST-261205-901',
            'id_supplier' => $this->supplierAId(),
            'id_user_owner' => $this->userByEmail('owner@mamexpress.test')->getKey(),
            'status' => $status,
            'tanggal_pengajuan' => now()->subDays(4),
            'tanggal_dikonfirmasi' => $status === 'diajukan' ? null : now()->subDays(3),
            'tanggal_dikirim' => in_array($status, ['dikirim', 'diterima'], true) ? now()->subDays(2) : null,
        ], 'id_restock');

        DB::table('detail_restock')->insert([
            'id_restock' => $id,
            'id_bahan' => $material,
            'jumlah' => $quantity,
            'harga_satuan' => DB::table('bahan_baku')->where('id_bahan', $material)->value('harga_satuan'),
            'status' => $status,
        ]);

        return DB::table('pemesanan_restock')->where('id_restock', $id)->first();
    }

    private function setOrderStatus(object $order, string $status): void
    {
        DB::table('pemesanan_restock')->where('id_restock', $order->id_restock)->update(['status' => $status]);
        DB::table('detail_restock')->where('id_restock', $order->id_restock)->update(['status' => $status]);
    }

    /** Kunci array received[...] (id_detail atau id_bahan), ditentukan dari restock seeder yang halamannya sudah terlihat: received[6]. */
    private function receivedKey(): string
    {
        $order = DB::table('pemesanan_restock')->where('kode_restock', self::SEEDED_SENT_CODE)->first();
        $this->assertNotNull($order, 'Seeder tidak memuat ' . self::SEEDED_SENT_CODE);

        $detail = DB::table('detail_restock')->where('id_restock', $order->id_restock)->first();
        $this->assertNotNull($detail, 'Restock seeder ' . self::SEEDED_SENT_CODE . ' tidak punya detail');

        if ((int) $detail->id_detail === 6) {
            return 'id_detail';
        }
        if ((int) $detail->id_bahan === 6) {
            return 'id_bahan';
        }

        $this->fail("received[6] tidak cocok dengan id_detail ({$detail->id_detail}) maupun id_bahan ({$detail->id_bahan}); kirim potongan HTML form penerimaan");
    }

    private function receive(object $order, mixed $quantity): TestResponse
    {
        $detail = $this->detailOf($order);

        return $this->asOwner()->post(
            "/owner/restock/{$order->kode_restock}/receive",
            ['received' => [$detail->{$this->receivedKey()} => $quantity]]
        );
    }

    /** Nilai {order} untuk rute supplier: id_restock atau kode_restock, ditentukan dari restock yang boleh dibuka supplier A. */
    private function key(object $order): string
    {
        if ($this->orderKeyColumn === null) {
            foreach (['id_restock', 'kode_restock'] as $column) {
                $status = $this->asSupplierA()->get('/supplier/restock/' . $order->{$column})->getStatusCode();
                if ($status === 200) {
                    $this->orderKeyColumn = $column;
                    break;
                }
            }

            $this->assertNotNull(
                $this->orderKeyColumn,
                'Supplier A tidak bisa membuka restock ' . $order->kode_restock . ' lewat id_restock maupun kode_restock'
            );
        }

        return (string) $order->{$this->orderKeyColumn};
    }

    private function confirmPayload(): array
    {
        return [
            'estimated_delivery' => now()->addDays(2)->format('Y-m-d'),
            'confirmation_note' => 'Siap dikirim',
            'agree' => 1,
        ];
    }

    private function shipmentPayload(): array
    {
        return [
            'carrier' => 'JNE',
            'courier_name' => 'Budi Kurir',
            'courier_phone' => '081255550001',
            'tracking_number' => 'RESI-UJI-0001',
            'shipped_at' => now()->format('Y-m-d H:i'),
            'estimated_arrival' => now()->addDays(3)->format('Y-m-d'),
            'shipping_note' => 'Hati-hati',
            'handed_over' => 1,
        ];
    }

    // ================================================================ pengaman data

    public function test_seed_supports_the_restock_tests(): void
    {
        $this->freshenerId();
        $this->foreignSupplierId();
        $this->receivedKey();

        $this->addToAssertionCount(1);
    }

    // ================================================================ langkah 1: buat restock

    public function test_owner_can_request_a_restock_and_the_catalog_price_is_used(): void
    {
        $material = $this->freshenerId();
        $catalogPrice = (float) DB::table('bahan_baku')->where('id_bahan', $material)->value('harga_satuan');
        $count = $this->orderCount();

        $response = $this->asOwner()->post('/owner/restock', $this->storePayload([
            'items' => [['id_bahan' => $material, 'jumlah' => 5, 'harga_satuan' => 1]],   // harga palsu dari form
        ]));

        $response->assertSessionHasNoErrors();
        $this->assertSame($count + 1, $this->orderCount(), 'Restock tidak tersimpan. ' . $this->describeResponse($response));

        $order = $this->latestOrder();
        $this->assertMatchesRegularExpression('/^RST-\d{6}-\d{3}$/', $order->kode_restock);
        $this->assertSame('diajukan', $order->status);
        $this->assertSame($this->supplierAId(), (int) $order->id_supplier);
        $this->assertSame((int) $this->userByEmail('owner@mamexpress.test')->getKey(), (int) $order->id_user_owner);

        $detail = $this->detailOf($order);
        $this->assertEquals(5, $detail->jumlah);
        $this->assertEquals($catalogPrice, $detail->harga_satuan, 'Harga kiriman form ikut dipakai, bukan harga katalog');

        $this->asOwner()->get('/owner/restock?order=' . $order->kode_restock)
            ->assertOk()
            ->assertSee($order->kode_restock);
    }

    // SC-SUP-02 langkah 1: harga baru dipakai restock berikutnya
    public function test_new_restock_uses_the_updated_supplier_price(): void
    {
        $material = $this->freshenerId();

        $this->asSupplierA()
            ->patch("/supplier/products/{$material}", ['harga_satuan' => 25000])
            ->assertSessionHasNoErrors();

        $this->asOwner()->post('/owner/restock', $this->storePayload())->assertSessionHasNoErrors();

        $this->assertEquals(25000, $this->detailOf($this->latestOrder())->harga_satuan);
    }

    // ================================================================ langkah 1 sampai 4: alur lengkap

    public function test_restock_goes_from_request_to_received_and_adds_stock(): void
    {
        $material = $this->freshenerId();
        $stockBefore = $this->stock($material);

        // 1. Owner membuat restock
        $store = $this->asOwner()->post('/owner/restock', $this->storePayload());
        $order = $this->latestOrder();
        $this->assertSame('diajukan', $order->status, 'Langkah 1 gagal. ' . $this->describeResponse($store));

        // 2. Supplier A mengonfirmasi
        $key = $this->key($order);
        $confirm = $this->asSupplierA()->patch("/supplier/restock/{$key}/confirm", $this->confirmPayload());
        $row = $this->orderRow($order);
        $this->assertSame('dikonfirmasi', $row->status, 'Langkah 2 gagal. ' . $this->describeResponse($confirm));
        $this->assertNotNull($row->tanggal_dikonfirmasi);
        $this->assertNotNull($row->perkiraan_kirim, 'Perkiraan kirim tidak tercatat');

        // 3. Supplier A mengisi pengiriman (waktu dimajukan agar tidak lebih awal dari konfirmasi)
        $this->travel(1)->hours();
        $ship = $this->asSupplierA()->patch("/supplier/shipments/{$key}", $this->shipmentPayload());
        $this->assertSame('dikirim', $this->orderRow($order)->status, 'Langkah 3 gagal. ' . $this->describeResponse($ship));

        // 4. Owner menerima barang sesuai jumlah
        $receive = $this->receive($order, 5);
        $row = $this->orderRow($order);
        $context = $this->describeResponse($receive);

        $this->assertSame('diterima', $row->status, 'Langkah 4 gagal: status bukan diterima. ' . $context);
        $this->assertNotNull($row->tanggal_diterima, $context);
        $this->assertEqualsWithDelta($stockBefore + 5, $this->stock($material), 0.0001, 'Stok tidak bertambah sebesar jumlah diterima. ' . $context);
        $this->assertEquals(5, $this->detailOf($order)->jumlah_diterima);

        $this->travelBack();
    }

    // ================================================================ langkah 5: jumlah berlebih dan penerimaan ganda

    public function test_receive_rejects_a_quantity_above_the_ordered_amount(): void
    {
        $order = $this->createOrder('dikirim', 10);
        $material = $this->detailOf($order)->id_bahan;
        $before = $this->stock($material);

        $over = $this->receive($order, 11);

        $this->assertSame('dikirim', $this->orderRow($order)->status, 'Jumlah melebihi pesanan diterima. ' . $this->describeResponse($over));
        $this->assertEqualsWithDelta($before, $this->stock($material), 0.0001, 'Stok bertambah padahal jumlah melebihi pesanan');
        $this->assertNotEmpty($this->sessionMessages(), 'Penolakan tanpa pesan apa pun');

        // Kontrol: jumlah yang sesuai diterima, jadi penolakan di atas bukan karena payload salah
        $ok = $this->receive($order, 10);
        $this->assertSame('diterima', $this->orderRow($order)->status, 'Kontrol gagal: penerimaan sah ditolak. ' . $this->describeResponse($ok));
        $this->assertEqualsWithDelta($before + 10, $this->stock($material), 0.0001);
    }

    public function test_receiving_twice_does_not_add_stock_twice(): void
    {
        $order = $this->createOrder('dikirim', 10);
        $material = $this->detailOf($order)->id_bahan;
        $before = $this->stock($material);

        $first = $this->receive($order, 10);
        $this->assertSame('diterima', $this->orderRow($order)->status, 'Kontrol gagal: penerimaan pertama ditolak. ' . $this->describeResponse($first));
        $this->assertEqualsWithDelta($before + 10, $this->stock($material), 0.0001);

        $second = $this->receive($order, 10);

        $this->assertEqualsWithDelta($before + 10, $this->stock($material), 0.0001, 'Stok bertambah dua kali. ' . $this->describeResponse($second));
        $this->assertNotEmpty($this->sessionMessages(), 'Penerimaan ulang ditolak tanpa pesan');
    }

    public static function notYetShippedStates(): array
    {
        return [
            'diajukan'     => ['diajukan'],
            'dikonfirmasi' => ['dikonfirmasi'],
        ];
    }

    #[DataProvider('notYetShippedStates')]
    public function test_receive_is_rejected_before_the_supplier_ships(string $state): void
    {
        $order = $this->createOrder($state, 10);
        $material = $this->detailOf($order)->id_bahan;
        $before = $this->stock($material);

        $response = $this->receive($order, 10);

        $this->assertSame($state, $this->orderRow($order)->status, "Barang diterima pada restock berstatus {$state}. " . $this->describeResponse($response));
        $this->assertEqualsWithDelta($before, $this->stock($material), 0.0001, 'Stok bertambah sebelum barang dikirim');

        // Kontrol: setelah dikirim, penerimaan yang sama diterima
        $this->setOrderStatus($order, 'dikirim');
        $ok = $this->receive($order, 10);
        $this->assertSame('diterima', $this->orderRow($order)->status, 'Kontrol gagal. ' . $this->describeResponse($ok));
    }

    public static function invalidReceivedValues(): array
    {
        return [
            'negatif' => [-1],
            'huruf'   => ['abc'],
            'kosong'  => [''],
        ];
    }

    #[DataProvider('invalidReceivedValues')]
    public function test_receive_rejects_invalid_quantities(mixed $quantity): void
    {
        $order = $this->createOrder('dikirim', 10);
        $material = $this->detailOf($order)->id_bahan;
        $before = $this->stock($material);
        $key = $this->detailOf($order)->{$this->receivedKey()};

        $this->receive($order, $quantity)->assertSessionHasErrors("received.{$key}");

        $this->assertSame('dikirim', $this->orderRow($order)->status);
        $this->assertEqualsWithDelta($before, $this->stock($material), 0.0001);
    }

    // Sesuai teks di form: stok bertambah sebesar jumlah yang benar-benar datang
    public function test_partial_receipt_adds_only_the_received_quantity(): void
    {
        $order = $this->createOrder('dikirim', 10);
        $material = $this->detailOf($order)->id_bahan;
        $before = $this->stock($material);

        $response = $this->receive($order, 6);

        $this->assertEqualsWithDelta($before + 6, $this->stock($material), 0.0001, 'Stok tidak bertambah sebesar 6. ' . $this->describeResponse($response));
        $this->assertEquals(6, $this->detailOf($order)->jumlah_diterima);
    }

    public function test_receive_on_an_unknown_code_returns_404(): void
    {
        $this->asOwner()
            ->post('/owner/restock/RST-999999-999/receive', ['received' => [1 => 1]])
            ->assertNotFound();
    }

    // ================================================================ hak akses

    public static function nonOwnerAccounts(): array
    {
        return [
            'supplier' => ['aroma@mamexpress.test'],
            'kasir'    => ['kartiko@gmail.com'],
        ];
    }

    #[DataProvider('nonOwnerAccounts')]
    public function test_only_the_owner_can_receive_or_request_a_restock(string $email): void
    {
        $order = $this->createOrder('dikirim', 10);
        $material = $this->detailOf($order)->id_bahan;
        $before = $this->stock($material);
        $count = $this->orderCount();

        $this->actingAs($this->userByEmail($email));

        $this->post("/owner/restock/{$order->kode_restock}/receive", [
            'received' => [$this->detailOf($order)->{$this->receivedKey()} => 10],
        ])->assertForbidden();
        $this->post('/owner/restock', $this->storePayload())->assertForbidden();

        $this->assertSame('dikirim', $this->orderRow($order)->status);
        $this->assertEqualsWithDelta($before, $this->stock($material), 0.0001);
        $this->assertSame($count, $this->orderCount());
    }

    public function test_guests_are_redirected_to_login_on_restock_routes(): void
    {
        $this->post('/owner/restock', $this->storePayload())->assertRedirect('/login');
        $this->post('/owner/restock/RST-261205-901/receive', ['received' => [1 => 1]])->assertRedirect('/login');
    }

    // ================================================================ validasi pembuatan restock

    public static function invalidQuantities(): array
    {
        return [
            'nol'              => [0],
            'negatif'          => [-1],
            'huruf'            => ['abc'],
            'kosong'           => [''],
            'di bawah minimum' => [0.001],
        ];
    }

    #[DataProvider('invalidQuantities')]
    public function test_store_rejects_an_invalid_quantity(mixed $quantity): void
    {
        $count = $this->orderCount();

        $this->asOwner()
            ->post('/owner/restock', $this->storePayload(['items' => [['id_bahan' => $this->freshenerId(), 'jumlah' => $quantity]]]))
            ->assertSessionHasErrors('items.0.jumlah');

        $this->assertSame($count, $this->orderCount());
    }

    public function test_store_accepts_the_smallest_quantity(): void
    {
        $count = $this->orderCount();

        $this->asOwner()
            ->post('/owner/restock', $this->storePayload(['items' => [['id_bahan' => $this->freshenerId(), 'jumlah' => 0.01]]]))
            ->assertSessionHasNoErrors();

        $this->assertSame($count + 1, $this->orderCount());
    }

    public static function invalidItemLists(): array
    {
        return [
            'array kosong' => [[]],
            'tanpa items'  => [null],
        ];
    }

    #[DataProvider('invalidItemLists')]
    public function test_store_requires_at_least_one_item(?array $items): void
    {
        $count = $this->orderCount();
        $payload = $this->storePayload();

        $items === null ? $payload['items'] = null : $payload['items'] = $items;
        if ($items === null) {
            unset($payload['items']);
        }

        $this->asOwner()->post('/owner/restock', $payload)->assertSessionHasErrors('items');

        $this->assertSame($count, $this->orderCount());
    }

    public function test_store_rejects_an_unknown_supplier(): void
    {
        $count = $this->orderCount();

        $this->asOwner()
            ->post('/owner/restock', $this->storePayload(['id_supplier' => 99999]))
            ->assertSessionHasErrors('id_supplier');

        $this->assertSame($count, $this->orderCount());
    }

    public function test_store_rejects_a_material_from_another_supplier(): void
    {
        $foreignMaterial = $this->createMaterial($this->foreignSupplierId(), 'Bahan Milik B', 10000);
        $count = $this->orderCount();

        $this->asOwner()
            ->post('/owner/restock', $this->storePayload(['items' => [['id_bahan' => $foreignMaterial, 'jumlah' => 1]]]))
            ->assertSessionHasErrors('items');

        $this->assertStringContainsString('All materials must come from the selected supplier', $this->messages());
        $this->assertSame($count, $this->orderCount());
    }

    public function test_store_rejects_a_material_without_a_price(): void
    {
        $unpriced = $this->createMaterial($this->supplierAId(), 'Bahan Tanpa Harga', 0);
        $count = $this->orderCount();

        $this->asOwner()
            ->post('/owner/restock', $this->storePayload(['items' => [['id_bahan' => $unpriced, 'jumlah' => 1]]]))
            ->assertSessionHasErrors('items');

        $this->assertStringContainsString('has no price yet', $this->messages());
        $this->assertSame($count, $this->orderCount());
    }

    // SC-OWN-04 langkah 3 (bagian restock): supplier nonaktif tidak bisa menerima restock baru
    public function test_store_rejects_an_inactive_supplier(): void
    {
        // Kontrol: restock ke supplier A yang aktif diterima
        $this->asOwner()->post('/owner/restock', $this->storePayload())->assertSessionHasNoErrors();
        $count = $this->orderCount();

        DB::table('users')
            ->where('id_user', $this->userByEmail('aroma@mamexpress.test')->getKey())
            ->update(['status_aktif' => false]);

        $this->asOwner()
            ->post('/owner/restock', $this->storePayload())
            ->assertSessionHasErrors('id_supplier');

        $this->assertStringContainsString('not active', $this->messages());
        $this->assertSame($count, $this->orderCount());
    }

    // ================================================================ catatan pesan error (SC-OWN-03 langkah 5)

    // SEMENTARA: mencetak pesan error asli untuk dicatat di laporan, lalu hapus method ini.
    // Jalankan: php artisan test --filter=record_receive_error_messages
    public function test_record_receive_error_messages(): void
    {
        $order = $this->createOrder('dikirim', 10);

        $this->receive($order, 11);
        fwrite(STDERR, "\n[PESAN jumlah melebihi pesanan] " . implode(' | ', $this->sessionMessages()) . "\n");

        $this->receive($order, 10);
        $this->receive($order, 10);
        fwrite(STDERR, "\n[PESAN penerimaan ulang] " . implode(' | ', $this->sessionMessages()) . "\n");

        $this->setOrderStatus($order, 'dikonfirmasi');
        $this->receive($order, 10);
        fwrite(STDERR, "\n[PESAN belum dikirim] " . implode(' | ', $this->sessionMessages()) . "\n");

        $this->addToAssertionCount(1);
    }
}