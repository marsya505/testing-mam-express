<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithAuth;
use Tests\Concerns\InteractsWithOrderFlow;
use Tests\TestCase;

/**
 * SC-E2E-01: siklus restock, dari stok rendah sampai stok hasil restock terpakai pesanan.
 * owner -> supplier A -> owner -> kasir -> petugas Processing, semua lewat request sungguhan.
 *
 * Jalankan: php artisan test tests/Feature/E2eRestockCycleTest.php
 */
class E2eRestockCycleTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth, InteractsWithOrderFlow;

    private ?string $orderKeyColumn = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeExternalServices();
    }

    // ================================================================ helper (disalin dari OwnerRestockTest)

    private function asOwner(): static
    {
        return $this->actingAs($this->owner());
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

    private function supplierAId(): int
    {
        $id = DB::table('supplier')
            ->where('id_user', $this->userByEmail('aroma@mamexpress.test')->getKey())
            ->value('id_supplier');

        $this->assertNotNull($id, 'aroma@mamexpress.test tidak punya baris di tabel supplier');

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

    private function minimum(int $materialId): float
    {
        return (float) DB::table('bahan_baku')->where('id_bahan', $materialId)->value('stok_minimum');
    }

    /** Total stok semua bahan berjenis freshener (StockService yang memilih merek mana dipotong). */
    private function freshenerGroupStock(): float
    {
        return (float) DB::table('bahan_baku')
            ->whereRaw('LOWER(nama_bahan) LIKE ?', ['%freshener%'])
            ->sum('stok_saat_ini');
    }

    private function freshenerGroupIds(): array
    {
        return DB::table('bahan_baku')
            ->whereRaw('LOWER(nama_bahan) LIKE ?', ['%freshener%'])
            ->pluck('id_bahan')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function latestRestock(): object
    {
        return DB::table('pemesanan_restock')->orderByDesc('id_restock')->first();
    }

    private function restockRow(object $order): object
    {
        return DB::table('pemesanan_restock')->where('id_restock', $order->id_restock)->first();
    }

    private function detailOf(object $order): object
    {
        $detail = DB::table('detail_restock')->where('id_restock', $order->id_restock)->first();

        $this->assertNotNull($detail, "Restock {$order->kode_restock} tidak punya baris di detail_restock");

        return $detail;
    }

    /** Kunci received[...]: id_detail atau id_bahan (ditentukan dari restock seeder, sama dengan OwnerRestockTest). */
    private function receivedKey(): string
    {
        $order = DB::table('pemesanan_restock')->where('kode_restock', 'RST-261009-020')->first();
        $this->assertNotNull($order, 'Seeder tidak memuat RST-261009-020');

        $detail = DB::table('detail_restock')->where('id_restock', $order->id_restock)->first();
        $this->assertNotNull($detail, 'Restock seeder RST-261009-020 tidak punya detail');

        if ((int) $detail->id_detail === 6) {
            return 'id_detail';
        }
        if ((int) $detail->id_bahan === 6) {
            return 'id_bahan';
        }

        $this->fail('received[6] tidak cocok dengan id_detail maupun id_bahan');
    }

    /** Nilai {order} di URL supplier: id_restock atau kode_restock. */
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

            $this->assertNotNull($this->orderKeyColumn, 'Supplier A tidak bisa membuka restock ' . $order->kode_restock);
        }

        return (string) $order->{$this->orderKeyColumn};
    }

    private function confirmPayload(): array
    {
        return [
            'estimated_delivery' => now()->addDays(2)->format('Y-m-d'),
            'confirmation_note'  => 'Siap dikirim',
            'agree'              => 1,
        ];
    }

    private function shipmentPayload(): array
    {
        return [
            'carrier'           => 'JNE',
            'courier_name'      => 'Budi Kurir',
            'courier_phone'     => '081255550001',
            'tracking_number'   => 'RESI-E2E-0001',
            'shipped_at'        => now()->format('Y-m-d H:i'),
            'estimated_arrival' => now()->addDays(3)->format('Y-m-d'),
            'shipping_note'     => 'Hati-hati',
            'handed_over'       => 1,
        ];
    }

    // ================================================================ SC-E2E-01

    public function test_e2e01_siklus_restock_dari_stok_rendah_sampai_stok_terpakai_lagi(): void
    {
        $material = $this->freshenerId();

        // ---- Langkah 1: owner membuka Inventory, freshener 2 liter di bawah minimum 5 (stok rendah)
        // Penanda visual "stok rendah" belum bisa dites otomatis (lihat catatan OwnerInventoryTest): cek manual.
        $this->asOwner()
            ->get('/owner/inventory')
            ->assertOk()
            ->assertSee('Premium air freshener');

        $this->assertEquals(2, $this->stock($material));
        $this->assertLessThan($this->minimum($material), $this->stock($material), 'Freshener tidak berada di bawah stok minimum');

        // ---- Langkah 2: owner mengajukan restock 10 liter ke Supplier A
        $store = $this->asOwner()->post('/owner/restock', [
            'id_supplier' => $this->supplierAId(),
            'items'       => [['id_bahan' => $material, 'jumlah' => 10]],
            'catatan'     => 'Restock E2E',
        ]);

        $order = $this->latestRestock();
        $this->assertSame('diajukan', $order->status, 'Langkah 2 gagal. ' . $this->describeResponse($store));
        $this->assertEquals(10, $this->detailOf($order)->jumlah);

        // ---- Langkah 3: Supplier A mengonfirmasi
        $key = $this->key($order);
        $confirm = $this->asSupplierA()->patch("/supplier/restock/{$key}/confirm", $this->confirmPayload());
        $this->assertSame('dikonfirmasi', $this->restockRow($order)->status, 'Langkah 3 gagal. ' . $this->describeResponse($confirm));

        // ---- Langkah 4: Supplier A mengisi pengiriman (waktu dimajukan agar tidak lebih awal dari konfirmasi)
        $this->travel(1)->hours();
        $ship = $this->asSupplierA()->patch("/supplier/shipments/{$key}", $this->shipmentPayload());
        $this->assertSame('dikirim', $this->restockRow($order)->status, 'Langkah 4 gagal. ' . $this->describeResponse($ship));

        // ---- Langkah 5: owner menerima 10 liter, stok menjadi 12 dan tidak lagi rendah
        $detail = $this->detailOf($order);
        $receive = $this->asOwner()->post("/owner/restock/{$order->kode_restock}/receive", [
            'received' => [$detail->{$this->receivedKey()} => 10],
        ]);

        $this->assertSame('diterima', $this->restockRow($order)->status, 'Langkah 5 gagal. ' . $this->describeResponse($receive));
        $this->assertEqualsWithDelta(12, $this->stock($material), 0.0001);
        $this->assertGreaterThan($this->minimum($material), $this->stock($material), 'Stok masih di bawah minimum setelah restock');

        $this->asOwner()->get('/owner/inventory')->assertOk()->assertSee('Premium air freshener');

        $this->travelBack();

        // ---- Langkah 6: kasir membuat pesanan dengan freshener, petugas memprosesnya
        $petugas = $this->createStaffAsGuest();
        $stokSebelum = $this->freshenerGroupStock();

        $pesanan = $this->placeOrderViaForm(['freshener' => '1']);
        $this->advanceOrder($petugas, $pesanan, 'antre_cuci');

        $this->assertSame(Order::STATUS_PROCESSED, $pesanan->fresh()->status);
        $this->assertLessThan($stokSebelum, $this->freshenerGroupStock(), 'Stok freshener tidak berkurang setelah pesanan diproses');

        // Tercatat di log stok. SESUAIKAN kalau kolom bahan di log_stok bukan id_bahan.
        $this->assertTrue(
            DB::table('log_stok')
                ->where('id_pesanan', $pesanan->id_pesanan)
                ->where('tipe', 'keluar')
                ->whereIn('id_bahan', $this->freshenerGroupIds())
                ->exists(),
            'Tidak ada baris log_stok bertipe keluar untuk freshener pada pesanan ini'
        );
    }
}