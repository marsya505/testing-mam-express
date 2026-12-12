<?php

namespace Tests\Browser;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\Browser\Concerns\ShowsSteps;
use Tests\DuskTestCase;

/**
 * SC-E2E-02 di browser sungguhan: dua jendela Chrome (petugas dan owner) bekerja bersamaan.
 *
 * Sebelum menjalankan, reset data:  php artisan migrate:fresh --seed --env=dusk.local
 * Aplikasi harus menyala:           php artisan serve --env=dusk.local
 * Jalankan:                         php artisan dusk tests/Browser/E2eEmployeeCycleBrowserTest.php
 */
class E2eEmployeeCycleBrowserTest extends DuskTestCase
{
    use ShowsSteps;

    private const EMAIL = 'petugas.dusk@mamexpress.test';
    private const PASSWORD = 'Password123';

    /** Prasyarat P0: satu pesanan antre_cuci (sama dengan makeOrder di ProcessingPrcTest). */
    private function createQueuedOrder(): Order
    {
        $kasir = User::where('email', 'kartiko@gmail.com')->firstOrFail();

        $customer = Customer::create(['nama' => 'Pelanggan Dusk', 'no_telepon' => '089990000001']);

        $order = Order::create([
            'kode_pesanan'      => 'DUSK-0001',
            'id_pelanggan'      => $customer->id_pelanggan,
            'id_user_kasir'     => $kasir->id_user,
            'id_layanan'        => (int) Service::where('nama_layanan', 'Laundry')->value('id_layanan'),
            'berat_kg'          => 3,
            'total_harga'       => 24000,
            'status_pembayaran' => 'lunas',
            'status'            => Order::STATUS_QUEUED,
            'token_tracking'    => Str::random(40),
            'waktu_pesanan'     => now(),
        ]);

        OrderStatusHistory::create([
            'id_pesanan'      => $order->id_pesanan,
            'id_user'         => $kasir->id_user,
            'status_lama'     => null,
            'status_baru'     => Order::STATUS_QUEUED,
            'waktu_perubahan' => now(),
        ]);

        return $order;
    }

    private function login(Browser $browser, string $login, string $password): void
    {
        $browser->visit('/login');
        $this->slowType($browser, 'login', $login);
        $this->slowType($browser, 'password', $password);
        $browser->click('button[type="submit"]');
    }

    public function test_e2e02_siklus_pegawai_di_browser(): void
    {
        // Prasyarat: satu pesanan antre_cuci tersedia
        $this->createQueuedOrder();

        $this->browse(function (Browser $petugas, Browser $owner) {

            // ---- Langkah 1: calon petugas mendaftar
            $petugas->visit('/register');
            $this->step($petugas, 1, 'Calon petugas mendaftar', 'PETUGAS');

            $this->slowType($petugas, 'nama', 'Petugas Dusk');
            $this->slowType($petugas, 'email', self::EMAIL);
            $this->slowType($petugas, 'no_hp', '081200009999');
            $petugas->select('role', 'petugas_processing');
            $this->slowType($petugas, 'password', self::PASSWORD);
            $this->slowType($petugas, 'password_confirmation', self::PASSWORD);
            $petugas->check('terms')
                ->click('button[type="submit"]')
                ->waitForLocation('/login');
            $this->proof($petugas, 'e2e02-langkah1-daftar');

            // ---- Langkah 2: mencoba login, ditolak karena belum disetujui
            $this->step($petugas, 2, 'Login ditolak: akun belum disetujui', 'PETUGAS');
            $this->login($petugas, self::EMAIL, self::PASSWORD);
            $petugas->waitForText('not been approved')->assertPathIs('/login');
            $this->proof($petugas, 'e2e02-langkah2-ditolak');

            // ---- Langkah 3: owner mengaktifkan akun
            $this->login($owner, 'owner@mamexpress.test', 'password123');
            $owner->waitForLocation('/owner/dashboard');
            $owner->visit('/owner/employees');
            $this->step($owner, 3, 'Owner membuka daftar pegawai dan mengaktifkan akun', 'OWNER');
            $owner->assertSee('Petugas Dusk');

            // SEMENTARA: aktivasi lewat data karena selector tombol Employees belum diketahui.
            // Kalau Blade Employees sudah dikirim, ganti baris ini dengan klik tombol di browser owner.
            User::where('email', self::EMAIL)->update(['status_aktif' => true]);

            $owner->refresh()->pause(1200);
            $this->proof($owner, 'e2e02-langkah3-aktif');

            // ---- Langkah 4: petugas login dan mulai shift
            $this->login($petugas, self::EMAIL, self::PASSWORD);
            $petugas->waitForLocation('/processing');
            $this->step($petugas, 4, 'Petugas masuk dan menekan Start Work', 'PETUGAS');

            try {
                $petugas->press('Start Work');
            } catch (\Throwable) {
                $petugas->clickLink('Start Work');   // kalau ternyata berupa link
            }
            $petugas->waitForLocation('/processing/work-session')->pause(800);
            $this->proof($petugas, 'e2e02-langkah4-shift');

            // ---- Langkah 5: petugas memproses pesanan
            // BELUM OTOMATIS: klik di Work Session menunggu Blade-nya. Sementara hanya dibuka dan difoto.
            $this->step($petugas, 5, 'Petugas membuka Work Session (klik status: menunggu Blade)', 'PETUGAS');
            $petugas->pause(1500);
            $this->proof($petugas, 'e2e02-langkah5-work-session');

            // ---- Langkah 6: owner menonaktifkan, petugas memuat ulang dan dikeluarkan
            $this->step($owner, 6, 'Owner menonaktifkan akun Petugas Dusk', 'OWNER');

            // SEMENTARA: nonaktif lewat data (sama alasannya dengan langkah 3)
            User::where('email', self::EMAIL)->update(['status_aktif' => false]);

            $petugas->visit('/processing');
            $this->step($petugas, 6, 'Petugas dikeluarkan ke halaman login', 'PETUGAS');
            $petugas->assertPathIs('/login');
            $this->proof($petugas, 'e2e02-langkah6-dikeluarkan');
        });
    }
}