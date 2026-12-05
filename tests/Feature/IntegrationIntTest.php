<?php

namespace Tests\Feature;

use App\Http\Controllers\Processing\ProcessingController;
use App\Models\Order;
use App\Models\RawMaterial;
use App\Models\Service;
use App\Models\User;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Tes otomatis untuk SC-INT-01 (Rencana Pengujian Mam Express, pengujian integrasi lintas peran).
 *
 * ASUMSI isi skenario (sesuaikan kalau skenario di dokumenmu berbeda):
 *   SC-INT-01 = alur pesanan dari ujung ke ujung:
 *   Kasir membuat pesanan -> Petugas Processing mulai shift lalu memproses -> stok bahan baku terpotong
 *   -> petugas mengemas -> kasir menandai diambil (Selesai) -> riwayat, stok, dan notifikasi konsisten.
 *
 * Berbeda dari tes per modul, di sini SEMUA langkah memakai request sungguhan (tanpa membuat pesanan lewat
 * database), supaya yang diuji adalah sambungan antar modul.
 *
 * Jalankan: php artisan test tests/Feature/IntegrationIntTest.php
 */
class IntegrationIntTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        // Job WhatsApp tidak dijalankan sungguhan (aturan CHECK notifikasi_wa di sqlite masih versi lama)
        Bus::fake();

        $this->petugas = User::create([
            'nama'         => 'Dewi Processing',
            'username'     => 'dewi-processing',
            'email'        => 'dewi@mamexpress.test',
            'no_hp'        => '081300000099',
            'role'         => 'petugas_processing',
            'password'     => Hash::make('password123'),
            'status_aktif' => true,
        ]);
    }

    private function kasir(): User
    {
        return $this->userByEmail('kartiko@gmail.com');
    }

    private function stok(string $namaBahan): float
    {
        return (float) RawMaterial::where('nama_bahan', $namaBahan)->value('stok_saat_ini');
    }

    public function test_int01_alur_pesanan_dari_kasir_sampai_selesai(): void
    {
        // Status WhatsApp dipalsukan (tipe "status_pelanggan" ditolak CHECK sqlite). Harus diminta tepat 3 kali:
        // diproses, dikemas, selesai. sendInvoice tetap asli.
        $this->partialMock(WhatsAppService::class, function (MockInterface $mock) {
            $mock->shouldReceive('sendStatusUpdate')->times(3)->andReturnNull();
        });

        $stokAwal = $this->stok('Liquid detergent');

        // ---- Langkah 1: kasir membuat pesanan lewat form New Order
        $this->actingAs($this->kasir())
            ->post('/cashier/orders', [
                'whatsapp'      => '081234567890',
                'customer_name' => 'Budi Integrasi',
                'weight'        => '3',
                'service'       => (int) Service::where('nama_layanan', 'Laundry')->value('id_layanan'),
                'payment'       => 'cash_paid',
            ])
            ->assertRedirect(route('cashier.orders.success'));

        $order = Order::orderByDesc('id_pesanan')->firstOrFail();
        $kode = $order->kode_pesanan;

        $this->assertSame(Order::STATUS_QUEUED, $order->status);

        // ---- Langkah 2: pesanan baru langsung muncul di Order List kasir
        $this->get('/cashier/orders')->assertOk()->assertSee($kode);

        // ---- Langkah 3: petugas masuk, antrean Processing memuat pesanan itu dan boleh dimajukan
        $this->actingAs($this->petugas)
            ->get('/processing/orders')
            ->assertOk()
            ->assertViewHas('orders', function (array $orders) use ($kode) {
                $row = collect($orders)->firstWhere('code', $kode);

                return $row !== null && $row['status'] === 'antre_cuci' && $row['can_advance'] === true;
            });

        // ---- Langkah 4: petugas mulai shift, lookup memakai kode yang dibuat kasir
        $this->actingAs($this->petugas)->post('/processing/shift/start')
            ->assertRedirect(route('processing.work-session'));

        $this->actingAs($this->petugas)
            ->getJson("/processing/work-session/orders/{$kode}")
            ->assertOk()
            ->assertJson([
                'order_id'    => $kode,
                'customer'    => 'Budi Integrasi',
                'status'      => 'antre_cuci',
                'can_advance' => true,
            ]);

        // ---- Langkah 5: antre_cuci -> diproses, stok deterjen terpotong 3 kg x 10 ml = 0,03 liter
        $this->actingAs($this->petugas)
            ->postJson('/processing/work-session/update-status', ['order_id' => $kode, 'from' => 'antre_cuci'])
            ->assertOk()
            ->assertJson(['status' => 'diproses']);

        $this->assertEqualsWithDelta($stokAwal - 0.03, $this->stok('Liquid detergent'), 0.0001);

        // ---- Langkah 6: diproses -> dikemas_siap_diambil, stok tidak terpotong lagi
        $this->actingAs($this->petugas)
            ->postJson('/processing/work-session/update-status', ['order_id' => $kode, 'from' => 'diproses'])
            ->assertOk()
            ->assertJson(['status' => 'dikemas_siap_diambil']);

        $this->assertEqualsWithDelta($stokAwal - 0.03, $this->stok('Liquid detergent'), 0.0001);

        // ---- Langkah 7: petugas TIDAK bisa menyelesaikan; itu jatah kasir
        $this->actingAs($this->petugas)
            ->postJson('/processing/work-session/update-status', ['order_id' => $kode, 'from' => 'dikemas_siap_diambil'])
            ->assertStatus(409);

        $this->assertSame(Order::STATUS_PACKED, $order->fresh()->status);

        // ---- Langkah 8: kasir melihat status Dikemas dan menandai diambil
        $this->actingAs($this->kasir())
            ->get("/cashier/orders/{$kode}")
            ->assertOk()
            ->assertViewHas('order', fn (array $o) => $o['can_complete'] === true);

        $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$kode}/complete", ['from' => 'dikemas_siap_diambil'])
            ->assertSessionHas('status', "Order {$kode} marked as picked up.");

        $akhir = $order->fresh();
        $this->assertSame(Order::STATUS_DONE, $akhir->status);
        $this->assertNotNull($akhir->waktu_selesai);

        // ---- Langkah 9: riwayat lengkap, berurutan, dan mencatat pelaku yang benar di tiap langkah
        $riwayat = $akhir->histories()->orderBy('id_riwayat')->get();
        $this->assertSame(
            [null, 'antre_cuci', 'diproses', 'dikemas_siap_diambil'],
            $riwayat->pluck('status_lama')->all()
        );
        $this->assertSame(
            ['antre_cuci', 'diproses', 'dikemas_siap_diambil', 'selesai'],
            $riwayat->pluck('status_baru')->all()
        );
        $this->assertSame(
            [$this->kasir()->id_user, $this->petugas->id_user, $this->petugas->id_user, $this->kasir()->id_user],
            $riwayat->pluck('id_user')->map(fn ($id) => (int) $id)->all()
        );

        // ---- Langkah 10: linimasa di detail pesanan kasir lengkap, dengan nama petugas
        $timeline = $this->actingAs($this->kasir())
            ->get("/cashier/orders/{$kode}")
            ->assertOk()
            ->viewData('timeline');

        $this->assertSame([true, true, true, true], array_column($timeline, 'reached'));
        $this->assertSame('Dewi Processing', $timeline[1]['by']);
        $this->assertSame('Dewi Processing', $timeline[2]['by']);
        $this->assertSame('Kartiko', $timeline[3]['by']);

        // ---- Langkah 11: pesanan selesai hilang dari antrean Processing
        $this->actingAs($this->petugas)
            ->get('/processing/orders')
            ->assertOk()
            ->assertDontSee($kode);

        // ---- Langkah 12: owner melihat stok baru di Inventory
        $this->actingAs($this->userByEmail('owner@mamexpress.test'))
            ->get('/owner/inventory')
            ->assertOk()
            ->assertSee('Liquid detergent');
    }

    public function test_int01_pesanan_tidak_bisa_melompati_tahap_lintas_peran(): void
    {
        $this->partialMock(WhatsAppService::class);

        $this->actingAs($this->kasir())
            ->post('/cashier/orders', [
                'whatsapp'      => '081234567891',
                'customer_name' => 'Sari Lompat',
                'weight'        => '2',
                'service'       => (int) Service::where('nama_layanan', 'Laundry')->value('id_layanan'),
                'payment'       => 'cash_paid',
            ]);

        $kode = Order::orderByDesc('id_pesanan')->value('kode_pesanan');

        // Kasir mencoba menyelesaikan pesanan yang masih antre cuci: ditolak
        $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$kode}/complete", ['from' => 'antre_cuci']);

        $this->assertSame(Order::STATUS_QUEUED, Order::where('kode_pesanan', $kode)->value('status'));

        // Petugas tanpa memulai shift tidak bisa mengubah status
        $this->actingAs($this->petugas)
            ->postJson('/processing/work-session/update-status', ['order_id' => $kode])
            ->assertStatus(403);

        $this->assertSame(Order::STATUS_QUEUED, Order::where('kode_pesanan', $kode)->value('status'));
    }
}