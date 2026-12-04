<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Service;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Tes otomatis untuk SC-KSR-01 sampai SC-KSR-07 (Rencana Pengujian Mam Express).
 * Tiap nama tes memuat ID skenario dan nomor langkah dari Peta Langkah.
 *
 * Catatan:
 *  - Tes ini berjalan di sqlite in-memory (phpunit.xml). Hal yang bergantung pada PostgreSQL
 *    (mis. overflow kolom decimal) harus dicek manual di database sungguhan.
 *  - Tes berlabel #[Group('temuan')] sengaja menguji perilaku yang SEHARUSNYA; kalau gagal,
 *    itu temuan (bug/celah) untuk dicatat di log hasil, bukan kesalahan tes.
 *    Jalankan tanpa temuan: php artisan test --exclude-group=temuan
 */
class CashierKsrTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Job WhatsApp tidak dijalankan sungguhan: di sqlite, aturan CHECK tabel notifikasi_wa masih versi lama
        // (migrasi 2026_10_27_000021 hanya melonggarkannya di PostgreSQL), jadi status "simulasi" dan
        // tipe "status_pelanggan" ditolak. Yang diuji di sini cukup: pesan dicatat dan job dikirim ke antrean.
        Bus::fake();
    }

    // ---------------------------------------------------------------- helper

    private function kasir(): User
    {
        return $this->userByEmail('kartiko@gmail.com');
    }

    private function serviceId(string $name = 'Laundry'): int
    {
        return (int) Service::where('nama_layanan', $name)->value('id_layanan');
    }

    /** Data form New Order yang valid; $override menimpa field tertentu. */
    private function payload(array $override = []): array
    {
        return array_merge([
            'whatsapp'      => '081234567890',
            'customer_name' => 'Budi',
            'weight'        => '3',
            'service'       => $this->serviceId('Laundry'),
            'payment'       => 'cash_paid',
        ], $override);
    }

    /** Buat pesanan langsung di database dengan status tertentu (tanpa lewat form). */
    private function makeOrder(string $status, ?string $code = null): Order
    {
        $this->seq++;

        $customer = Customer::create([
            'nama'       => 'Pelanggan ' . $this->seq,
            'no_telepon' => '08999' . str_pad((string) $this->seq, 6, '0', STR_PAD_LEFT),
        ]);

        $order = Order::create([
            'kode_pesanan'      => $code ?? 'TST-' . str_pad((string) $this->seq, 4, '0', STR_PAD_LEFT),
            'id_pelanggan'      => $customer->id_pelanggan,
            'id_user_kasir'     => $this->kasir()->id_user,
            'id_layanan'        => $this->serviceId('Laundry'),
            'berat_kg'          => 3,
            'total_harga'       => 24000,
            'status_pembayaran' => 'lunas',
            'status'            => $status,
            'token_tracking'    => Str::random(40),
            'waktu_pesanan'     => now(),
        ]);

        OrderStatusHistory::create([
            'id_pesanan'      => $order->id_pesanan,
            'id_user'         => $this->kasir()->id_user,
            'status_lama'     => null,
            'status_baru'     => Order::STATUS_QUEUED,
            'waktu_perubahan' => now(),
        ]);

        return $order;
    }

    /** Simpan pesanan lewat form dan kembalikan Order yang terbentuk. */
    private function placeOrder(array $override = []): Order
    {
        $this->actingAs($this->kasir())
            ->post('/cashier/orders', $this->payload($override))
            ->assertRedirect(route('cashier.orders.success'));

        return Order::orderByDesc('id_pesanan')->firstOrFail();
    }

    // ============================================================ SC-KSR-01

    public function test_ksr01_langkah1_form_new_order_menampilkan_layanan_dan_harga_freshener(): void
    {
        $this->actingAs($this->kasir())
            ->get('/cashier/orders/create')
            ->assertOk()
            ->assertSee('Laundry')
            ->assertSee('Laundry + Iron')
            ->assertSee('Just Iron')
            ->assertSee('Premium air freshener')
            ->assertSee('Rp5.000');
    }

    public function test_ksr01_langkah3_simpan_pesanan_valid_tersimpan_benar(): void
    {
        $kasir = $this->kasir();

        $order = $this->placeOrder();

        $this->assertMatchesRegularExpression('/^BNG-' . now()->format('ymd') . '-\d{4}$/', $order->kode_pesanan);
        $this->assertSame(Order::STATUS_QUEUED, $order->status);
        $this->assertEquals(3.0, $order->berat_kg);
        $this->assertEquals(24000.0, $order->total_harga);
        $this->assertSame('lunas', $order->status_pembayaran);
        $this->assertEquals($kasir->id_user, $order->id_user_kasir);
        $this->assertSame('081234567890', $order->customer->no_telepon);
        $this->assertSame('Budi', $order->customer->nama);

        // Riwayat status awal tercatat
        $this->assertDatabaseHas('riwayat_status_pesanan', [
            'id_pesanan' => $order->id_pesanan,
            'status_lama' => null,
            'status_baru' => 'antre_cuci',
        ]);
    }

    public function test_ksr01_langkah3_halaman_sukses_menampilkan_ringkasan_dan_qr(): void
    {
        $order = $this->placeOrder();

        $this->get(route('cashier.orders.success'))
            ->assertOk()
            ->assertSee($order->kode_pesanan)
            ->assertSee('Posted by Kartiko')
            ->assertSee('Budi')
            ->assertSee('Rp24.000')
            ->assertSee('Estimated completion')
            ->assertSee(now()->addDays(3)->format('F j, Y'))   // ETA Laundry = 3 hari
            ->assertSee('class="qr"', false);                  // QR (svg) tampil
    }

    public function test_ksr01_langkah4_order_list_menampilkan_pesanan_baru_paling_atas(): void
    {
        $order = $this->placeOrder();

        $response = $this->get('/cashier/orders')->assertOk();

        $first = $response->viewData('orders')[0];
        $this->assertSame($order->kode_pesanan, $first['code']);
        $this->assertSame('Budi', $first['name']);
        $this->assertSame('3', $first['weight']);
        $this->assertSame('antre_cuci', $first['status']);
    }

    public function test_ksr01_langkah5_riwayat_wa_invoice_tercatat_di_detail_pesanan(): void
    {
        $order = $this->placeOrder();

        $wa = WhatsappMessage::where('id_pesanan', $order->id_pesanan)
            ->where('tipe', WhatsappMessage::TIPE_INVOICE_PELANGGAN)
            ->first();

        $this->assertNotNull($wa, 'Baris invoice WhatsApp tidak tercatat.');
        // Job sengaja tidak dijalankan (Bus::fake), jadi baris masih "pending" dan job dikirim ke antrean.
        // Status "simulasi" (driver log) hanya bisa dibuktikan manual/di PostgreSQL.
        $this->assertSame(WhatsappMessage::PENDING, $wa->status_kirim);
        Bus::assertDispatched(SendWhatsAppMessage::class);

        $this->get('/cashier/orders/' . $order->kode_pesanan)
            ->assertOk()
            ->assertSee('Invoice');
    }

    public function test_ksr01_nomor_wa_dinormalkan_ke_format_08(): void
    {
        $order = $this->placeOrder(['whatsapp' => '+62 812-3456-7890']);

        $this->assertSame('081234567890', $order->customer->no_telepon);
    }

    // ============================================================ SC-KSR-02

    public function test_ksr02_koma_desimal_diterima_dan_total_laundry_iron_plus_freshener(): void
    {
        $order = $this->placeOrder([
            'weight'    => '4,5',
            'service'   => $this->serviceId('Laundry + Iron'),
            'freshener' => '1',
        ]);

        $this->assertEquals(4.5, $order->berat_kg);
        // 4,5 kg x Rp8.000 = Rp36.000, ditambah freshener Rp5.000
        $this->assertEquals(41000.0, $order->total_harga);
        $this->assertEquals(5000.0, (float) $order->additionalServices->first()->pivot->harga_saat_ini);

        $this->get(route('cashier.orders.success'))
            ->assertOk()
            ->assertSee('4,5 kg')
            ->assertSee('Rp36.000')
            ->assertSee('Rp5.000')
            ->assertSee('Rp41.000');

        // Detail pesanan konsisten dengan halaman sukses
        $this->get('/cashier/orders/' . $order->kode_pesanan)
            ->assertOk()
            ->assertSee('4,5 kg')
            ->assertSee('Rp36.000')
            ->assertSee('Rp5.000')
            ->assertSee('Rp41.000');
    }

    public function test_ksr02_langkah2_freshener_adalah_harga_datar_per_pesanan_bukan_per_kg(): void
    {
        // Jawaban untuk "catat apakah freshener datar atau per kg": bandingkan 2 berat berbeda
        $kecil = $this->placeOrder(['weight' => '2', 'freshener' => '1', 'whatsapp' => '081111111111']);
        $besar = $this->placeOrder(['weight' => '10', 'freshener' => '1', 'whatsapp' => '082222222222']);

        $this->assertEquals(2 * 8000 + 5000, $kecil->total_harga);
        $this->assertEquals(10 * 8000 + 5000, $besar->total_harga);
    }

    public function test_ksr02_langkah4_wa_yang_sama_tidak_membuat_pelanggan_ganda(): void
    {
        $pertama = $this->placeOrder(['customer_name' => 'Budi']);
        $kedua = $this->placeOrder(['customer_name' => 'Budi Santoso']);

        $this->assertSame(1, Customer::where('no_telepon', '081234567890')->count());
        $this->assertEquals($pertama->id_pelanggan, $kedua->id_pelanggan);
        $this->assertSame(2, $pertama->customer->orders()->count());
    }

    // ============================================================ SC-KSR-03

    public static function invalidFields(): array
    {
        return [
            'berat 0'              => ['weight', '0'],
            'berat negatif'        => ['weight', '-2'],
            'berat huruf'          => ['weight', 'abc'],
            'berat kosong'         => ['weight', ''],
            'wa huruf'             => ['whatsapp', 'abc'],
            'wa terlalu pendek'    => ['whatsapp', '123'],
            'wa lebih dari 20'     => ['whatsapp', str_repeat('1', 21)],
            'wa kosong'            => ['whatsapp', ''],
            'nama kosong'          => ['customer_name', ''],
            'nama lebih dari 100'  => ['customer_name', str_repeat('a', 101)],
            'layanan tidak ada'    => ['service', '999999'],
            'layanan kosong'       => ['service', ''],
            'payment bitcoin'      => ['payment', 'bitcoin'],
            'payment kosong'       => ['payment', ''],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_ksr03_langkah1_sampai_4_input_tidak_valid_ditolak_dan_tidak_menyimpan(string $field, string $value): void
    {
        $orders = Order::count();
        $customers = Customer::count();

        $this->actingAs($this->kasir())
            ->post('/cashier/orders', $this->payload([$field => $value]))
            ->assertSessionHasErrors($field);

        $this->assertSame($orders, Order::count(), 'Pesanan tersimpan padahal input tidak valid.');
        $this->assertSame($customers, Customer::count(), 'Pelanggan terbentuk padahal input tidak valid.');
    }

    public function test_ksr03_langkah4_layanan_nonaktif_ditolak(): void
    {
        $nonaktif = Service::create([
            'nama_layanan' => 'Dry Clean',
            'harga_per_kg' => 10000,
            'estimasi_hari' => 2,
            'status_aktif' => false,
        ]);
        $orders = Order::count();

        $this->actingAs($this->kasir())
            ->post('/cashier/orders', $this->payload(['service' => $nonaktif->id_layanan]))
            ->assertSessionHasErrors('service');

        $this->assertSame($orders, Order::count());
    }

    public function test_ksr03_langkah4_cash_paid_dan_transfer_sama_sama_diterima(): void
    {
        $sebelum = Order::count();

        $this->placeOrder(['payment' => 'cash_paid', 'whatsapp' => '081111111111']);
        $this->placeOrder(['payment' => 'transfer', 'whatsapp' => '082222222222']);

        $this->assertSame($sebelum + 2, Order::count());
    }

    /**
     * TEMUAN (diduga): validasi hanya `gt:0`, tanpa batas atas. Kolom `berat_kg` adalah decimal(5,2)
     * (maks 999,99), jadi di PostgreSQL berat besar bisa memicu error 500 (numeric overflow) alih-alih
     * pesan validasi. Tes ini menuntut penolakan yang rapi; gagal = temuan untuk dicatat.
     * Sqlite tidak meniru overflow, jadi cek juga manual di PostgreSQL.
     */
    #[Group('temuan')]
    #[DataProvider('beratMelebihiKolom')]
    public function test_ksr03_langkah5_berat_melebihi_batas_kolom_harus_ditolak_validasi(string $berat): void
    {
        $this->actingAs($this->kasir())
            ->post('/cashier/orders', $this->payload(['weight' => $berat]))
            ->assertSessionHasErrors('weight');
    }

    public static function beratMelebihiKolom(): array
    {
        return [
            '1000 kg'  => ['1000'],
            '99999 kg' => ['99999'],
        ];
    }

    // ============================================================ SC-KSR-04

    public function test_ksr04_langkah1_halaman_sukses_tanpa_pesanan_baru_kembali_ke_form(): void
    {
        $this->actingAs($this->kasir())
            ->get('/cashier/orders/success')
            ->assertRedirect(route('cashier.orders.create'));
    }

    public function test_ksr04_langkah2_refresh_halaman_sukses_tidak_membuat_pesanan_ganda(): void
    {
        $this->placeOrder();
        $jumlah = Order::count();

        $this->get(route('cashier.orders.success'))->assertOk();
        $this->get(route('cashier.orders.success'))->assertOk();   // "refresh"

        $this->assertSame($jumlah, Order::count(), 'Refresh halaman sukses membuat pesanan ganda.');
    }

    // ============================================================ SC-KSR-05

    public function test_ksr05_langkah1_hitungan_per_status_cocok_dengan_data_seeder(): void
    {
        // Seeder: antre 1, diproses 2, siap diambil 2, selesai 3 (total 8)
        $counts = $this->actingAs($this->kasir())
            ->get('/cashier/orders')
            ->assertOk()
            ->viewData('counts');

        $this->assertSame(8, $counts['all']);
        $this->assertSame(1, $counts['queued']);
        $this->assertSame(2, $counts['processing']);
        $this->assertSame(2, $counts['ready']);
        $this->assertSame(3, $counts['done']);
    }

    public function test_ksr05_langkah1_order_list_dibatasi_100_pesanan_terbaru(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $this->makeOrder(Order::STATUS_QUEUED);
        }

        $response = $this->actingAs($this->kasir())->get('/cashier/orders')->assertOk();

        $this->assertCount(100, $response->viewData('orders'));
        $counts = $response->viewData('counts');
        $this->assertSame(100, $counts['all']);
        $this->assertSame(100, $counts['queued'] + $counts['processing'] + $counts['ready'] + $counts['done']);
    }

    public function test_ksr05_langkah2_detail_pesanan_seeder_tanpa_riwayat_menandai_status_yang_sudah_lewat(): void
    {
        // BNG-261007-0425 = dikemas_siap_diambil, dari seeder (tanpa baris riwayat)
        $timeline = $this->actingAs($this->kasir())
            ->get('/cashier/orders/BNG-261007-0425')
            ->assertOk()
            ->viewData('timeline');

        $this->assertSame([true, true, true, false], array_column($timeline, 'reached'));
        $this->assertSame([false, false, true, false], array_column($timeline, 'current'));
    }

    public function test_ksr05_langkah3_kode_huruf_kecil_tetap_ditemukan(): void
    {
        $this->actingAs($this->kasir())
            ->get('/cashier/orders/bng-261009-0428')
            ->assertOk();
    }

    public static function kodeTidakValid(): array
    {
        return [
            'kode tidak ada'          => ['/cashier/orders/ZZZ-0000'],
            'path traversal'          => ['/cashier/orders/..%2Fetc%2Fpasswd'],
            'karakter aneh'           => ['/cashier/orders/a.b%24'],
        ];
    }

    #[DataProvider('kodeTidakValid')]
    public function test_ksr05_langkah4_kode_tidak_ada_atau_aneh_menghasilkan_404(string $url): void
    {
        $this->actingAs($this->kasir())->get($url)->assertNotFound();
    }

    // ============================================================ SC-KSR-06

    public function test_ksr06_langkah1_pesanan_antre_cuci_tidak_bisa_langsung_selesai(): void
    {
        $order = $this->makeOrder(Order::STATUS_QUEUED);

        $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$order->kode_pesanan}/complete", ['from' => 'antre_cuci'])
            ->assertSessionHas('error', 'Your role is not allowed to update this status.');

        $this->assertSame('antre_cuci', $order->fresh()->status);
    }

    public function test_ksr06_langkah2_mark_as_picked_up_mengubah_status_menjadi_selesai(): void
    {
        $order = $this->makeOrder(Order::STATUS_PACKED);

        // Kabar status ke pelanggan harus diminta tepat sekali. WhatsAppService dipalsukan karena tipe
        // "status_pelanggan" ditolak aturan CHECK tabel di sqlite (lihat catatan di setUp).
        $this->mock(WhatsAppService::class, function (MockInterface $mock) {
            $mock->shouldReceive('sendStatusUpdate')->once();
        });

        $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$order->kode_pesanan}/complete", ['from' => 'dikemas_siap_diambil'])
            ->assertSessionHas('status', "Order {$order->kode_pesanan} marked as picked up.");

        $fresh = $order->fresh();
        $this->assertSame('selesai', $fresh->status);
        $this->assertNotNull($fresh->waktu_selesai);

        $this->assertDatabaseHas('riwayat_status_pesanan', [
            'id_pesanan'  => $order->id_pesanan,
            'id_user'     => $this->kasir()->id_user,
            'status_lama' => 'dikemas_siap_diambil',
            'status_baru' => 'selesai',
        ]);
    }

    public function test_ksr06_langkah3_tekan_lagi_pada_pesanan_selesai_ditolak(): void
    {
        $order = $this->makeOrder(Order::STATUS_PACKED);
        $url = "/cashier/orders/{$order->kode_pesanan}/complete";

        $this->actingAs($this->kasir())->post($url, ['from' => 'dikemas_siap_diambil']);
        $waktuSelesai = $order->fresh()->waktu_selesai;

        $this->post($url, ['from' => 'selesai'])
            ->assertSessionHas('error', 'This order is already done.');

        $this->assertSame('selesai', $order->fresh()->status);
        $this->assertEquals($waktuSelesai, $order->fresh()->waktu_selesai);
    }

    public function test_ksr06_langkah4_status_asal_yang_basi_ditolak(): void
    {
        $order = $this->makeOrder(Order::STATUS_PACKED);

        $response = $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$order->kode_pesanan}/complete", ['from' => 'diproses']);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('just updated', session('error'));
        $this->assertStringContainsString('Reload the page', session('error'));
        $this->assertSame('dikemas_siap_diambil', $order->fresh()->status);
    }

    public function test_ksr06_langkah5_detail_menampilkan_linimasa_lengkap_dengan_pelaku_dan_waktu(): void
    {
        $order = $this->makeOrder(Order::STATUS_PACKED);
        $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$order->kode_pesanan}/complete", ['from' => 'dikemas_siap_diambil']);

        $response = $this->get("/cashier/orders/{$order->kode_pesanan}")
            ->assertOk()
            ->assertSee('Picked up');

        $timeline = $response->viewData('timeline');
        $this->assertSame([true, true, true, true], array_column($timeline, 'reached'));
        $this->assertSame('Kartiko', $timeline[3]['by']);
        $this->assertNotNull($timeline[3]['time']);
    }

    public function test_ksr06_tanpa_field_from_ditolak_validasi(): void
    {
        $order = $this->makeOrder(Order::STATUS_PACKED);

        $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$order->kode_pesanan}/complete", [])
            ->assertSessionHasErrors('from');

        $this->assertSame('dikemas_siap_diambil', $order->fresh()->status);
    }

    public function test_ksr06_kode_tidak_ada_memberi_pesan_order_not_found(): void
    {
        $this->actingAs($this->kasir())
            ->post('/cashier/orders/ZZZ-0000/complete', ['from' => 'dikemas_siap_diambil'])
            ->assertSessionHas('error', 'Order not found.');
    }

    // ============================================================ SC-KSR-07

    public function test_ksr07_langkah1_tambah_pelanggan_baru_muncul_di_daftar(): void
    {
        $this->actingAs($this->kasir())
            ->post('/cashier/customers', ['full_name' => 'Siti Baru', 'whatsapp' => '0812 3456 7891'])
            ->assertRedirect(route('cashier.customers.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('pelanggan', ['nama' => 'Siti Baru', 'no_telepon' => '081234567891']);

        $this->get('/cashier/customers')->assertOk()->assertSee('Siti Baru');
    }

    public function test_ksr07_langkah1_nomor_ganda_dan_tidak_valid_ditolak(): void
    {
        $this->actingAs($this->kasir());
        $jumlah = Customer::count();

        // Nomor seeder (Siti Rahma) sudah terdaftar, dalam format berbeda sekalipun
        $this->post('/cashier/customers', ['full_name' => 'Duplikat', 'whatsapp' => '+62 857-2000-0001'])
            ->assertSessionHasErrors('whatsapp');

        $this->post('/cashier/customers', ['full_name' => 'Salah', 'whatsapp' => '12345'])
            ->assertSessionHasErrors('whatsapp');

        $this->assertSame($jumlah, Customer::count());
    }

    public function test_ksr07_langkah2_lookup_nomor_terdaftar_mengisi_nama_otomatis(): void
    {
        $this->actingAs($this->kasir())
            ->getJson('/cashier/customers/lookup?phone=' . urlencode('0857 2000 0001'))
            ->assertOk()
            ->assertJson(['found' => true, 'name' => 'Siti Rahma'])
            ->assertJsonPath('meta', fn ($meta) => str_contains($meta, '1 order'));
    }

    public function test_ksr07_langkah2_lookup_nomor_belum_terdaftar_atau_tidak_valid(): void
    {
        $this->actingAs($this->kasir());

        $this->getJson('/cashier/customers/lookup?phone=081299999999')->assertOk()->assertJson(['found' => false]);
        $this->getJson('/cashier/customers/lookup?phone=abc')->assertOk()->assertJson(['found' => false]);
    }

    public function test_ksr07_langkah3_lookup_dibatasi_60_permintaan_per_menit(): void
    {
        $this->actingAs($this->kasir());

        for ($i = 1; $i <= 60; $i++) {
            $this->getJson('/cashier/customers/lookup?phone=081299999999')->assertOk();
        }

        $this->getJson('/cashier/customers/lookup?phone=081299999999')->assertStatus(429);
    }

    public function test_ksr07_langkah4_riwayat_pelanggan_menampilkan_ringkasan_dan_pesanan(): void
    {
        $siti = Customer::where('no_telepon', '085720000001')->firstOrFail();

        $response = $this->actingAs($this->kasir())
            ->get("/cashier/customers/{$siti->id_pelanggan}/history")
            ->assertOk()
            ->assertSee('Siti Rahma');

        $summary = $response->viewData('summary');
        $this->assertSame(1, $summary['orders']);
        $this->assertSame('Rp41.000', $summary['spent']);
        $this->assertSame(1, $summary['active']);       // antre_cuci belum selesai
        $this->assertCount(1, $response->viewData('orders'));
    }

    public static function idPelangganTidakValid(): array
    {
        return [
            'id tidak ada' => ['/cashier/customers/999999/history'],
            'id huruf'     => ['/cashier/customers/abc/history'],
        ];
    }

    #[DataProvider('idPelangganTidakValid')]
    public function test_ksr07_langkah4_id_pelanggan_tidak_valid_menghasilkan_404(string $url): void
    {
        $this->actingAs($this->kasir())->get($url)->assertNotFound();
    }
}