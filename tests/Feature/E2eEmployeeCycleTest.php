<?php

namespace Tests\Feature;

use App\Http\Controllers\Processing\ProcessingController;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithAuth;
use Tests\Concerns\InteractsWithOrderFlow;
use Tests\TestCase;

/**
 * SC-E2E-02: siklus pegawai, dari daftar sampai dinonaktifkan.
 * Calon petugas mendaftar -> ditolak login -> owner menyetujui -> petugas bekerja -> owner menonaktifkan.
 *
 * Langkah 6 ("dua browser") dibuktikan lewat sesi petugas yang tetap hidup sementara owner bertindak
 * (pola sama dengan SC-AUT-07 di AuthTest). Bukti tampilan dua browser sungguhan: manual.
 *
 * Jalankan: php artisan test tests/Feature/E2eEmployeeCycleTest.php
 */
class E2eEmployeeCycleTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth, InteractsWithOrderFlow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeExternalServices();
    }

    public function test_e2e02_siklus_pegawai_dari_daftar_sampai_dinonaktifkan(): void
    {
        // Prasyarat: satu pesanan berstatus antre_cuci, dibuat kasir lewat form
        $order = $this->placeOrderViaForm();
        $this->assertSame(Order::STATUS_QUEUED, $order->status);

        $this->app['auth']->forgetGuards();   // kasir keluar; berikutnya bertindak sebagai tamu

        // ---- Langkah 1: calon petugas mendaftar, akun nonaktif (menunggu persetujuan)
        $staff = $this->registerProcessingStaff();

        $this->assertDatabaseHas('users', [
            'email'        => 'petugas.baru@mamexpress.test',
            'status_aktif' => false,
        ]);

        // ---- Langkah 2: mencoba login, ditolak karena belum disetujui
        $this->loginAs($staff->email, 'Password123');

        $this->assertGuest();
        $this->assertStringContainsString('not been approved', (string) $this->failureMessage());

        // ---- Langkah 3: owner mengaktifkan akun
        $this->setEmployeeActive($staff, true);
        $this->assertTrue((bool) $staff->fresh()->status_aktif);

        // ---- Langkah 4: petugas login dan mulai shift
        $response = $this->loginAs($staff->email, 'Password123');

        $this->assertSame('/processing', $this->landingPath($response));
        $this->assertAuthenticatedAs($staff);

        $this->post('/processing/shift/start')->assertRedirect(route('processing.work-session'));
        $this->assertNotNull(session(ProcessingController::SHIFT_KEY), 'Shift tidak aktif setelah Start Work');

        // ---- Langkah 5: petugas memproses pesanan, nama petugas tercatat di riwayat
        $this->postJson('/processing/work-session/update-status', [
            'order_id' => $order->kode_pesanan,
            'from'     => 'antre_cuci',
        ])->assertOk()->assertJson(['status' => 'diproses']);

        $this->assertSame(Order::STATUS_PROCESSED, $order->fresh()->status);
        $this->assertDatabaseHas('riwayat_status_pesanan', [
            'id_pesanan'  => $order->id_pesanan,
            'id_user'     => $staff->id_user,
            'status_lama' => 'antre_cuci',
            'status_baru' => 'diproses',
        ]);

        // ---- Langkah 6: owner menonaktifkan akun, petugas memuat ulang dan dikeluarkan
        $this->setEmployeeActive($staff, false);

        $this->get('/processing')->assertRedirect('/login');
        $this->assertStringContainsString('has been deactivated', implode(' ', $this->sessionMessages()));

        // Akun nonaktif juga tidak bisa login lagi
        $this->app['auth']->forgetGuards();
        $this->loginAs($staff->email, 'Password123');
        $this->assertGuest();

        // Pekerjaan yang sudah dilakukan tetap tercatat dengan nama petugas
        $timeline = $this->actingAs($this->kasir())
            ->get("/cashier/orders/{$order->kode_pesanan}")
            ->assertOk()
            ->viewData('timeline');

        $this->assertSame('Petugas Baru', $timeline[1]['by']);
        $this->assertSame(Order::STATUS_PROCESSED, $order->fresh()->status);
    }
}