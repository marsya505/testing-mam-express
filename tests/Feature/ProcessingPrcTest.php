<?php

namespace Tests\Feature;

use App\Http\Controllers\Processing\ProcessingController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\RawMaterial;
use App\Models\Service;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Tes otomatis untuk SC-PRC-01 sampai SC-PRC-04 (Rencana Pengujian Mam Express, modul Processing).
 * Tiap nama tes memuat ID skenario dan nomor langkah.
 *
 *  SC-PRC-01  Masuk sebagai petugas Processing, Processing Home, tombol Start Work (mulai shift)
 *  SC-PRC-02  Order List: antrean pesanan yang masih berjalan
 *  SC-PRC-03  Work Session: cek pesanan lalu ubah status (antre_cuci -> diproses -> dikemas_siap_diambil)
 *  SC-PRC-04  Finish Shift dan pembatasan akses modul Processing
 *
 * Catatan:
 *  - Berjalan di sqlite in-memory (phpunit.xml), seperti CashierKsrTest.
 *  - Seeder tidak punya akun petugas_processing, jadi dibuat di setUp().
 *  - Bus::fake() menahan job WhatsApp. Kegagalan WhatsApp memang tidak boleh membatalkan perubahan status
 *    (dibungkus try/catch di OrderStatusService), jadi tes status tetap valid.
 *
 * Jalankan: php artisan test tests/Feature/ProcessingPrcTest.php
 */
class ProcessingPrcTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private int $seq = 0;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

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

    // ---------------------------------------------------------------- helper

    private function kasir(): User
    {
        return $this->userByEmail('kartiko@gmail.com');
    }

    /** Request sebagai petugas dengan shift SUDAH dimulai. */
    private function onShift()
    {
        return $this->actingAs($this->petugas)
            ->withSession([ProcessingController::SHIFT_KEY => now()->toIso8601String()]);
    }

    /** Buat pesanan langsung di database dengan status tertentu. */
    private function makeOrder(string $status, ?string $code = null, float $kg = 3, ?\DateTimeInterface $placedAt = null): Order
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
            'id_layanan'        => (int) Service::where('nama_layanan', 'Laundry')->value('id_layanan'),
            'berat_kg'          => $kg,
            'total_harga'       => 24000,
            'status_pembayaran' => 'lunas',
            'status'            => $status,
            'token_tracking'    => Str::random(40),
            'waktu_pesanan'     => $placedAt ?? now(),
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

    private function stok(string $namaBahan): float
    {
        return (float) RawMaterial::where('nama_bahan', $namaBahan)->value('stok_saat_ini');
    }

    // ============================================================ SC-PRC-01
    // Masuk sebagai petugas Processing, Processing Home, Start Work

    public function test_prc01_langkah1_login_petugas_diarahkan_ke_processing_home(): void
    {
        $response = $this->loginAs('dewi@mamexpress.test');

        $this->assertSame('/processing', $this->landingPath($response));
        $this->assertAuthenticatedAs($this->petugas);
    }

    public function test_prc01_langkah2_dashboard_petugas_redirect_ke_processing_home(): void
    {
        $this->actingAs($this->petugas)
            ->get('/dashboard')
            ->assertRedirect(route('processing.home'));
    }

    public function test_prc01_langkah3_home_sebelum_shift_menampilkan_start_work_dan_alur_status(): void
    {
        $this->actingAs($this->petugas)
            ->get('/processing')
            ->assertOk()
            ->assertSee('Processing home')
            ->assertSee('Dewi')
            ->assertSee('Your shift has not started yet')
            ->assertSee('Start Work')
            // Alur status yang jadi jatah petugas: Antre Cuci -> Diproses -> Dikemas dan Siap Diambil
            ->assertSee('Antre Cuci')
            ->assertSee('Diproses')
            ->assertSee('Dikemas dan Siap Diambil');
    }

    public function test_prc01_langkah4_klik_start_work_memulai_shift_dan_membuka_work_session(): void
    {
        $this->actingAs($this->petugas)
            ->post('/processing/shift/start')
            ->assertRedirect(route('processing.work-session'));

        $this->assertNotNull(session(ProcessingController::SHIFT_KEY), 'Waktu mulai shift harus tersimpan di session');
    }

    public function test_prc01_langkah5_home_setelah_shift_dimulai_menampilkan_open_work_session(): void
    {
        $this->onShift()
            ->get('/processing')
            ->assertOk()
            ->assertSee('Shift in progress')
            ->assertSee('Open Work Session')
            ->assertDontSee('Ready to start');
    }

    public function test_prc01_langkah6_endpoint_json_ditolak_sebelum_shift_dimulai(): void
    {
        $order = $this->makeOrder(Order::STATUS_QUEUED);

        $this->actingAs($this->petugas)
            ->getJson('/processing/work-session/orders/' . $order->kode_pesanan)
            ->assertStatus(403)
            ->assertJson(['ok' => false, 'message' => 'Your shift has not started yet.']);

        $this->actingAs($this->petugas)
            ->postJson('/processing/work-session/update-status', ['order_id' => $order->kode_pesanan])
            ->assertStatus(403);

        $this->assertSame(Order::STATUS_QUEUED, $order->fresh()->status, 'Status tidak boleh berubah sebelum shift dimulai');
    }

    // ============================================================ SC-PRC-02
    // Order List: antrean pesanan yang masih berjalan

    public function test_prc02_langkah1_order_list_menampilkan_pesanan_berjalan_dan_menyembunyikan_selesai(): void
    {
        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0101');
        $this->makeOrder(Order::STATUS_PROCESSED, 'TST-0102');
        $this->makeOrder(Order::STATUS_PACKED, 'TST-0103');
        $this->makeOrder(Order::STATUS_DONE, 'TST-0104');

        $this->actingAs($this->petugas)
            ->get('/processing/orders')
            ->assertOk()
            ->assertSee('TST-0101')
            ->assertSee('TST-0102')
            ->assertSee('TST-0103')
            ->assertDontSee('TST-0104');
    }

    public function test_prc02_langkah2_urutan_antre_cuci_lalu_diproses_lalu_dikemas(): void
    {
        // Sengaja dibuat dalam urutan terbalik supaya yang diuji benar-benar pengurutannya
        $this->makeOrder(Order::STATUS_PACKED, 'TST-0203', placedAt: now()->subHours(3));
        $this->makeOrder(Order::STATUS_PROCESSED, 'TST-0202', placedAt: now()->subHours(2));
        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0201', placedAt: now()->subHours(1));

        $this->actingAs($this->petugas)
            ->get('/processing/orders')
            ->assertViewHas('orders', function (array $orders) {
                // Seeder sudah membuat pesanan bawaan, jadi hanya kode TST- yang dibandingkan
                $codes = array_values(array_filter(
                    array_column($orders, 'code'),
                    fn ($c) => str_starts_with($c, 'TST-02')
                ));

                return $codes === ['TST-0201', 'TST-0202', 'TST-0203'];
            });
    }

    public function test_prc02_langkah3_ringkasan_jumlah_per_status_benar(): void
    {
        // Seeder sudah membuat pesanan bawaan, jadi yang diuji adalah SELISIH terhadap kondisi awal
        $awal = $this->actingAs($this->petugas)->get('/processing/orders')->viewData('counts');

        $this->makeOrder(Order::STATUS_QUEUED);
        $this->makeOrder(Order::STATUS_QUEUED);
        $this->makeOrder(Order::STATUS_PROCESSED);
        $this->makeOrder(Order::STATUS_PACKED);
        $this->makeOrder(Order::STATUS_DONE); // tidak boleh dihitung

        $akhir = $this->actingAs($this->petugas)->get('/processing/orders')->viewData('counts');

        $this->assertSame(4, $akhir['all'] - $awal['all']);
        $this->assertSame(2, $akhir['queued'] - $awal['queued']);
        $this->assertSame(1, $akhir['processing'] - $awal['processing']);
        $this->assertSame(1, $akhir['ready'] - $awal['ready']);
    }

    public function test_prc02_langkah4_tombol_aksi_hanya_untuk_langkah_jatah_petugas(): void
    {
        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0401');
        $this->makeOrder(Order::STATUS_PROCESSED, 'TST-0402');
        $this->makeOrder(Order::STATUS_PACKED, 'TST-0403');

        $this->actingAs($this->petugas)
            ->get('/processing/orders')
            ->assertViewHas('orders', function (array $orders) {
                $byCode = collect($orders)->keyBy('code');

                return $byCode['TST-0401']['can_advance'] === true
                    && $byCode['TST-0402']['can_advance'] === true
                    && $byCode['TST-0403']['can_advance'] === false; // menunggu kasir
            });
    }

    public function test_prc02_langkah5_pesanan_lewat_estimasi_ditandai_terlambat(): void
    {
        $awal = $this->actingAs($this->petugas)->get('/processing/orders')->viewData('counts');

        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0501', placedAt: now()->subDays(30));
        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0502', placedAt: now());

        $response = $this->actingAs($this->petugas)->get('/processing/orders');

        $response->assertViewHas('orders', function (array $orders) {
            $byCode = collect($orders)->keyBy('code');

            return $byCode['TST-0501']['overdue'] === true
                && $byCode['TST-0502']['overdue'] === false;
        });

        $this->assertSame(1, $response->viewData('counts')['overdue'] - $awal['overdue']);
    }

    // ============================================================ SC-PRC-03
    // Work Session: cek pesanan lalu ubah status

    public function test_prc03_langkah1_work_session_menampilkan_kolom_order_id_saat_shift_berjalan(): void
    {
        $this->onShift()
            ->get('/processing/work-session')
            ->assertOk()
            ->assertSee('Order ID')
            ->assertSee('Scan a basket QR or type an order ID');
    }

    public function test_prc03_langkah2_lookup_pesanan_valid_menampilkan_status_dan_aksi_berikutnya(): void
    {
        $order = $this->makeOrder(Order::STATUS_QUEUED, 'TST-0301');

        $this->onShift()
            ->getJson('/processing/work-session/orders/TST-0301')
            ->assertOk()
            ->assertJson([
                'ok'           => true,
                'order_id'     => 'TST-0301',
                'customer'     => $order->customer->nama,
                'service'      => 'Laundry',
                'status'       => 'antre_cuci',
                'status_label' => 'Antre Cuci',
                'next_status'  => 'diproses',
                'next_label'   => 'Diproses',
                'can_advance'  => true,
            ]);
    }

    public function test_prc03_langkah2_lookup_tidak_peka_huruf_besar_kecil(): void
    {
        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0302');

        $this->onShift()
            ->getJson('/processing/work-session/orders/tst-0302')
            ->assertOk()
            ->assertJson(['order_id' => 'TST-0302']);
    }

    public function test_prc03_langkah3_lookup_format_id_salah_ditolak_422(): void
    {
        foreach (['ABC', '12345', 'TST-1', 'TOOLONGPREFIX-0001'] as $code) {
            $this->onShift()
                ->getJson('/processing/work-session/orders/' . $code)
                ->assertStatus(422)
                ->assertJson(['ok' => false, 'message' => 'Order ID not recognised. Check the label and try again.']);
        }
    }

    public function test_prc03_langkah3_lookup_pesanan_tidak_ada_ditolak_404(): void
    {
        $this->onShift()
            ->getJson('/processing/work-session/orders/TST-9999')
            ->assertStatus(404)
            ->assertJson(['ok' => false, 'message' => 'Order not found. Check the label and try again.']);
    }

    public function test_prc03_langkah4_lookup_pesanan_dikemas_tidak_boleh_dimajukan_petugas(): void
    {
        $this->makeOrder(Order::STATUS_PACKED, 'TST-0303');

        $this->onShift()
            ->getJson('/processing/work-session/orders/TST-0303')
            ->assertOk()
            ->assertJson(['can_advance' => false])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'cashier'));
    }

    public function test_prc03_langkah5_konfirmasi_antre_cuci_menjadi_diproses_tercatat_di_riwayat(): void
    {
        $order = $this->makeOrder(Order::STATUS_QUEUED, 'TST-0304');

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0304', 'from' => 'antre_cuci'])
            ->assertOk()
            ->assertJson([
                'ok'           => true,
                'order_id'     => 'TST-0304',
                'status'       => 'diproses',
                'status_label' => 'Diproses',
                'message'      => 'Order TST-0304 is now Diproses.',
            ]);

        $this->assertSame(Order::STATUS_PROCESSED, $order->fresh()->status);

        $this->assertDatabaseHas('riwayat_status_pesanan', [
            'id_pesanan'  => $order->id_pesanan,
            'id_user'     => $this->petugas->id_user,
            'status_lama' => 'antre_cuci',
            'status_baru' => 'diproses',
        ]);
    }

    public function test_prc03_langkah6_status_diproses_memotong_stok_deterjen_sesuai_berat(): void
    {
        // Seeder: Liquid detergent stok 18 liter, laju 10 ml/kg -> 3 kg = 0,03 liter
        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0305', kg: 3);
        $sebelum = $this->stok('Liquid detergent');

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0305', 'from' => 'antre_cuci'])
            ->assertOk();

        $this->assertEqualsWithDelta($sebelum - 0.03, $this->stok('Liquid detergent'), 0.0001);

        $this->assertDatabaseHas('log_stok', [
            'id_pesanan' => Order::where('kode_pesanan', 'TST-0305')->value('id_pesanan'),
            'tipe'       => 'keluar',
        ]);
    }

    public function test_prc03_langkah7_diproses_menjadi_dikemas_tidak_memotong_stok_lagi(): void
    {
        $this->makeOrder(Order::STATUS_QUEUED, 'TST-0306');

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0306', 'from' => 'antre_cuci'])
            ->assertOk();

        $stokSetelahDiproses = $this->stok('Liquid detergent');
        $jumlahLog = StockLog::where('tipe', 'keluar')->count();

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0306', 'from' => 'diproses'])
            ->assertOk()
            ->assertJson(['status' => 'dikemas_siap_diambil', 'status_label' => 'Dikemas dan Siap Diambil']);

        $this->assertEqualsWithDelta($stokSetelahDiproses, $this->stok('Liquid detergent'), 0.00001);
        $this->assertSame($jumlahLog, StockLog::where('tipe', 'keluar')->count(), 'Tidak boleh ada potong stok ganda');
    }

    public function test_prc03_langkah8_petugas_tidak_boleh_menyelesaikan_pesanan_dikemas(): void
    {
        $order = $this->makeOrder(Order::STATUS_PACKED, 'TST-0307');

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0307', 'from' => 'dikemas_siap_diambil'])
            ->assertStatus(409)
            ->assertJson(['ok' => false])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'cashier'));

        $this->assertSame(Order::STATUS_PACKED, $order->fresh()->status);
    }

    public function test_prc03_langkah9_pesanan_selesai_tidak_bisa_diubah_lagi(): void
    {
        $order = $this->makeOrder(Order::STATUS_DONE, 'TST-0308');

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0308'])
            ->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'already done'));

        $this->assertSame(Order::STATUS_DONE, $order->fresh()->status);
    }

    public function test_prc03_langkah10_status_di_layar_sudah_usang_ditolak_supaya_tidak_melompat(): void
    {
        // Petugas melihat "antre_cuci", tapi di database sudah "diproses" (diubah orang lain)
        $order = $this->makeOrder(Order::STATUS_PROCESSED, 'TST-0309');

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0309', 'from' => 'antre_cuci'])
            ->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'just updated'));

        $this->assertSame(Order::STATUS_PROCESSED, $order->fresh()->status);
    }

    public function test_prc03_langkah11_dobel_scan_tanpa_status_asal_ditahan_jeda_anti_dobel(): void
    {
        $order = $this->makeOrder(Order::STATUS_QUEUED, 'TST-0310');

        // Scan pertama lolos, scan kedua langsung setelahnya (tanpa "from") harus ditahan
        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0310'])
            ->assertOk()
            ->assertJson(['status' => 'diproses']);

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0310'])
            ->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Wait a moment'));

        $this->assertSame(Order::STATUS_PROCESSED, $order->fresh()->status, 'Status hanya boleh maju satu langkah');
    }

    public function test_prc03_langkah12_update_dengan_id_tidak_valid_atau_tidak_ada(): void
    {
        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'ngawur'])
            ->assertStatus(422);

        $this->onShift()
            ->postJson('/processing/work-session/update-status', [])
            ->assertStatus(422);

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-9999'])
            ->assertStatus(404);

        $this->onShift()
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0001', 'from' => 'status_asal_asalan'])
            ->assertStatus(422);
    }

    // ============================================================ SC-PRC-04
    // Finish Shift dan pembatasan akses

    public function test_prc04_langkah1_finish_shift_mengakhiri_sesi_dan_kembali_ke_home(): void
    {
        $this->onShift()
            ->post('/processing/shift/finish')
            ->assertRedirect(route('processing.home'));

        $this->assertNull(session(ProcessingController::SHIFT_KEY), 'Penanda shift harus terhapus');
    }

    public function test_prc04_langkah2_home_setelah_finish_kembali_ke_kondisi_belum_mulai(): void
    {
        // Mulai shift lalu selesaikan lewat request sungguhan
        $this->actingAs($this->petugas)->post('/processing/shift/start');
        $this->actingAs($this->petugas)->post('/processing/shift/finish');

        $this->actingAs($this->petugas)
            ->get('/processing')
            ->assertOk()
            ->assertSee('Start Work')
            ->assertSee('Your shift has not started yet');
    }

    public function test_prc04_langkah3_setelah_finish_shift_endpoint_json_kembali_ditolak(): void
    {
        $order = $this->makeOrder(Order::STATUS_QUEUED, 'TST-0401');

        $this->actingAs($this->petugas)->post('/processing/shift/start');
        $this->actingAs($this->petugas)->post('/processing/shift/finish');

        $this->actingAs($this->petugas)
            ->getJson('/processing/work-session/orders/TST-0401')
            ->assertStatus(403);

        $this->actingAs($this->petugas)
            ->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0401'])
            ->assertStatus(403);

        $this->assertSame(Order::STATUS_QUEUED, $order->fresh()->status);
    }

    public function test_prc04_langkah4_finish_shift_tanpa_start_tidak_error(): void
    {
        $this->actingAs($this->petugas)
            ->post('/processing/shift/finish')
            ->assertRedirect(route('processing.home'));
    }

    public function test_prc04_langkah5_pengunjung_belum_login_diarahkan_ke_login(): void
    {
        foreach (['/processing', '/processing/orders', '/processing/work-session'] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }

        $this->post('/processing/shift/start')->assertRedirect(route('login'));
        $this->post('/processing/shift/finish')->assertRedirect(route('login'));
        $this->getJson('/processing/work-session/orders/TST-0001')->assertStatus(401);
    }

    public function test_prc04_langkah6_role_lain_tidak_boleh_membuka_modul_processing(): void
    {
        foreach (['kartiko@gmail.com', 'owner@mamexpress.test', 'aroma@mamexpress.test'] as $email) {
            $user = $this->userByEmail($email);

            $this->actingAs($user)->get('/processing')->assertForbidden();
            $this->actingAs($user)->get('/processing/orders')->assertForbidden();
            $this->actingAs($user)->get('/processing/work-session')->assertForbidden();
            $this->actingAs($user)->post('/processing/shift/start')->assertForbidden();
            $this->actingAs($user)->getJson('/processing/work-session/orders/TST-0001')->assertForbidden();
            $this->actingAs($user)->postJson('/processing/work-session/update-status', ['order_id' => 'TST-0001'])->assertForbidden();
        }
    }

    public function test_prc04_langkah7_petugas_tidak_boleh_membuka_halaman_role_lain(): void
    {
        foreach (['/cashier/orders/create', '/cashier/orders', '/owner/dashboard', '/owner/inventory', '/supplier/restock'] as $url) {
            $this->actingAs($this->petugas)->get($url)->assertForbidden();
        }
    }

    public function test_prc04_langkah8_akun_petugas_nonaktif_langsung_dikeluarkan(): void
    {
        $this->petugas->update(['status_aktif' => false]);

        $this->actingAs($this->petugas)
            ->get('/processing')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_prc04_langkah9_logout_petugas_mengakhiri_sesi_login(): void
    {
        $this->onShift()
            ->post('/logout')
            ->assertRedirect();

        $this->assertGuest();
    }
}