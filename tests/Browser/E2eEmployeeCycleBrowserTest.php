<?php

namespace Tests\Browser;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\Browser\Concerns\ClicksViaScript;
use Tests\Browser\Concerns\ShowsSteps;
use Tests\Browser\Concerns\UsesWorkSession;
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
    use ShowsSteps, ClicksViaScript, UsesWorkSession;

    private const EMAIL = 'petugas.dusk@mamexpress.test';
    private const PASSWORD = 'Password123';
    private const KODE = 'DUSK-0001';

    /** Prasyarat P0: satu pesanan antre_cuci (sama dengan makeOrder di ProcessingPrcTest). */
    private function createQueuedOrder(): Order
    {
        $kasir = User::where('email', 'kartiko@gmail.com')->firstOrFail();

        $customer = Customer::create(['nama' => 'Pelanggan Dusk', 'no_telepon' => '089990000001']);

        $order = Order::create([
            'kode_pesanan'      => self::KODE,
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

    /**
     * Owner menekan Activate/Deactivate di baris pegawai pada halaman Employees.
     * Deactivate memunculkan dialog buatan aplikasi (#confirm-dialog) yang harus disetujui.
     */
    private function toggleEmployee(Browser $owner, User $staff, bool $withDialog): void
    {
        $owner->visit('/owner/employees?q=' . urlencode($staff->email))->pause(1000);

        $form = 'form[action$="/owner/employees/' . $staff->getRouteKey() . '/status"]';

        if (! $this->elementExists($owner, $form . ' button')) {
            $this->fail("Tombol Activate/Deactivate tidak ditemukan ({$form}). Halaman sekarang: " . $this->pageMap($owner));
        }

        $owner->pause(600);
        $this->proof($owner, 'e2e02-owner-baris-pegawai');

        $this->jsClick($owner, $form . ' button');

        if ($withDialog) {
            $owner->waitFor('#confirm-dialog[open]', 5)->pause(1500);
            $this->proof($owner, 'e2e02-dialog-deaktivasi');
            $owner->click('#confirm-dialog-ok');
        }

        $owner->pause(1200);
    }

    private function waitForActive(User $staff, bool $expected, int $seconds = 10): bool
    {
        for ($i = 0; $i < $seconds * 2; $i++) {
            if ((bool) User::where('id_user', $staff->id_user)->value('status_aktif') === $expected) {
                return true;
            }
            usleep(500000);
        }

        return false;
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

            // ---- Langkah 3: owner mengaktifkan akun lewat halaman Employees
            $this->login($owner, 'owner@mamexpress.test', 'password123');
            $owner->waitForLocation('/owner/dashboard');
            $staff = User::where('email', self::EMAIL)->firstOrFail();
            $this->step($owner, 3, 'Owner membuka daftar pegawai dan menekan Activate', 'OWNER');

            $this->toggleEmployee($owner, $staff, false);
            $this->assertTrue($this->waitForActive($staff, true), 'Akun petugas tidak menjadi aktif setelah owner menekan Activate');
            $this->proof($owner, 'e2e02-langkah3-aktif');

            // ---- Langkah 4: petugas login dan mulai shift
            $this->login($petugas, self::EMAIL, self::PASSWORD);
            $petugas->waitForLocation('/processing');
            $this->step($petugas, 4, 'Petugas masuk dan menekan Start Work', 'PETUGAS');

            $this->startShift($petugas);
            $this->proof($petugas, 'e2e02-langkah4-shift');

            // ---- Langkah 5: petugas memproses pesanan lewat Work Session
            $this->step($petugas, 5, 'Petugas memasukkan ' . self::KODE . ' dan menekan Update Status', 'PETUGAS');
            $this->scanAndUpdate($petugas, self::KODE);

            $pesanan = Order::where('kode_pesanan', self::KODE)->firstOrFail();
            $this->assertSame(Order::STATUS_PROCESSED, $pesanan->status, 'Pesanan tidak menjadi diproses');
            $this->assertDatabaseHas('riwayat_status_pesanan', [
                'id_pesanan'  => $pesanan->id_pesanan,
                'id_user'     => $staff->id_user,
                'status_lama' => 'antre_cuci',
                'status_baru' => 'diproses',
            ]);

            // ---- Langkah 6: owner menonaktifkan, petugas memuat ulang dan dikeluarkan
            $this->step($owner, 6, 'Owner menekan Deactivate dan menyetujui dialog', 'OWNER');
            $this->toggleEmployee($owner, $staff, true);
            $this->assertTrue($this->waitForActive($staff, false), 'Akun petugas tidak menjadi nonaktif setelah owner menyetujui dialog');
            $this->proof($owner, 'e2e02-langkah6-nonaktif');

            $petugas->visit('/processing');
            $this->step($petugas, 6, 'Petugas dikeluarkan ke halaman login', 'PETUGAS');
            $petugas->assertPathIs('/login');
            $this->proof($petugas, 'e2e02-langkah6-dikeluarkan');
        });
    }
}