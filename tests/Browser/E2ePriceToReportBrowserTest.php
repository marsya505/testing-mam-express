<?php

namespace Tests\Browser;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Dusk\Browser;
use Tests\Browser\Concerns\ClicksViaScript;
use Tests\Browser\Concerns\ShowsSteps;
use Tests\Browser\Concerns\UsesWorkSession;
use Tests\DuskTestCase;

/**
 * SC-E2E-03 di browser sungguhan: Kasir, Owner, dan Petugas bekerja di tiga jendela Chrome.
 *
 * Sebelum menjalankan, reset data:  php artisan migrate:fresh --seed --env=dusk.local
 * Aplikasi harus menyala:           php artisan serve --env=dusk.local
 * Jalankan:                         php artisan dusk tests/Browser/E2ePriceToReportBrowserTest.php
 *
 * Akun: owner@mamexpress.test, kartiko@gmail.com, dewi@mamexpress.test (petugas, dibuat tes), semua password123.
 */
class E2ePriceToReportBrowserTest extends DuskTestCase
{
    use ShowsSteps, ClicksViaScript, UsesWorkSession;

    private function login(Browser $browser, string $login, string $password): void
    {
        $browser->visit('/login');
        $this->slowType($browser, 'login', $login);
        $this->slowType($browser, 'password', $password);
        $browser->click('button[type="submit"]');

        // Tunggu sampai benar-benar keluar dari halaman login
        $browser->waitUsing(15, 200, function () use ($browser) {
            return ! str_contains($browser->driver->getCurrentURL(), '/login');
        }, 'Login tidak berhasil: masih di halaman login');
    }

    /** Field "service" dan "payment" adalah radio berdesain khusus (tertutup ikon), jadi diklik lewat JS. */
    private function choose(Browser $browser, string $name, string $value): void
    {
        $selector = json_encode(sprintf('input[name="%s"][value="%s"]', $name, $value));

        $clicked = $browser->script("
            const el = document.querySelector({$selector});
            if (!el) { return false; }
            el.scrollIntoView({block: 'center'});
            el.click();
            return true;
        ");

        // Kalau ternyata bukan radio, pakai select biasa
        if (! ($clicked[0] ?? false)) {
            $browser->select($name, $value);
        }

        $browser->pause(500);
    }

    private function createProcessingStaff(): User
    {
        return User::updateOrCreate(
            ['email' => 'dewi@mamexpress.test'],
            [
                'nama'         => 'Dewi Processing',
                'username'     => 'dewi-processing',
                'no_hp'        => '081300000099',
                'role'         => 'petugas_processing',
                'password'     => Hash::make('password123'),
                'status_aktif' => true,
            ]
        );
    }

    /** Tunggu sampai status pesanan di database berubah (maksimal $seconds detik). */
    private function waitForOrderStatus(int $orderId, string $status, int $seconds = 10): bool
    {
        for ($i = 0; $i < $seconds * 2; $i++) {
            if (Order::where('id_pesanan', $orderId)->value('status') === $status) {
                return true;
            }
            usleep(500000);
        }

        return false;
    }

    private function waitForPrice(int $serviceId, int $price, int $seconds = 10): bool
    {
        for ($i = 0; $i < $seconds * 2; $i++) {
            if ((int) DB::table('jenis_layanan')->where('id_layanan', $serviceId)->value('harga_per_kg') === $price) {
                return true;
            }
            usleep(500000);
        }

        return false;
    }

    public function test_e2e03_perubahan_harga_sampai_masuk_laporan_di_browser(): void
    {
        $this->createProcessingStaff();

        $this->browse(function (Browser $kasir, Browser $owner, Browser $petugas) {

            // ---- Persiapan: semua pengguna login, angka awal laporan dicatat
            $this->login($owner, 'owner@mamexpress.test', 'password123');
            $this->login($kasir, 'kartiko@gmail.com', 'password123');
            $this->login($petugas, 'dewi@mamexpress.test', 'password123');

            $owner->visit('/owner/reports');
            $this->step($owner, 0, 'Owner mencatat tampilan laporan sebelum perubahan', 'OWNER');
            $laporanAwal = $owner->driver->getPageSource();
            $this->proof($owner, 'e2e03-langkah0-laporan-awal');

            // ---- Langkah 1: owner mengubah harga Laundry 8.000 -> 9.000 di halaman Service Pricing
            $owner->visit('/owner/pricing?edit=1')->pause(1000);
            $this->step($owner, 1, 'Owner mengubah harga Laundry menjadi Rp9.000/kg', 'OWNER');

            $form = 'form[action$="/owner/pricing/1"]';
            if (! $this->elementExists($owner, $form)) {
                $this->fail("Form ubah harga tidak ditemukan ({$form}). Halaman sekarang: " . $this->pageMap($owner));
            }

            // Yang diketik adalah kolom tampilan "Rp8.000"; kolom tersembunyi harga_per_kg ikut terisi oleh JS halaman
            $this->slowType($owner, '#price-display', '9000');
            $owner->pause(800);
            $this->proof($owner, 'e2e03-langkah1-form-harga');

            $this->jsClick($owner, "{$form} button[type=\"submit\"]");
            $owner->pause(1500);

            $this->assertTrue(
                $this->waitForPrice(1, 9000),
                "Harga Laundry tidak berubah menjadi 9.000 setelah owner menekan Apply Price.\nKondisi form: "
                . $this->diagnose($owner, $form)
            );
            $this->proof($owner, 'e2e03-langkah1-harga');

            // ---- Langkah 2: kasir membuat pesanan 2 kg, total harus Rp18.000
            $kasir->visit('/cashier/orders/create')->waitFor('input[name="whatsapp"]', 10);
            $this->step($kasir, 2, 'Kasir mengisi form New Order: Laundry 2 kg', 'KASIR');

            $this->slowType($kasir, 'whatsapp', '081234567890');
            $this->slowType($kasir, 'customer_name', 'Pelanggan Dusk');
            $this->slowType($kasir, 'weight', '2');
            $this->choose($kasir, 'service', '1');          // 1 = Laundry
            $this->choose($kasir, 'payment', 'cash_paid');
            $kasir->pause(800);
            $this->proof($kasir, 'e2e03-langkah2-form');

            $kasir->click('form[action$="/cashier/orders"] button[type="submit"]')
                ->waitForText('Rp18.000');
            $this->proof($kasir, 'e2e03-langkah2-sukses-rp18000');

            $order = Order::orderByDesc('id_pesanan')->firstOrFail();
            $kode = $order->kode_pesanan;

            // ---- Langkah 3: petugas memproses sampai Dikemas dan Siap Diambil (dua kali Update Status)
            $petugas->visit('/processing')->waitForLocation('/processing');
            $this->step($petugas, 3, "Petugas memproses pesanan {$kode} sampai siap diambil", 'PETUGAS');

            $this->startShift($petugas);
            $this->scanAndUpdate($petugas, $kode);   // antre_cuci -> diproses
            $this->scanAndUpdate($petugas, $kode);   // diproses -> dikemas_siap_diambil

            $this->assertTrue(
                $this->waitForOrderStatus($order->id_pesanan, Order::STATUS_PACKED),
                "Pesanan {$kode} tidak mencapai status siap diambil setelah dua kali Update Status"
            );

            // ---- Langkah 4: kasir menandai diambil
            $kasir->visit("/cashier/orders/{$kode}")->pause(800);
            $this->step($kasir, 4, 'Kasir menekan Mark as picked up', 'KASIR');
            $this->proof($kasir, 'e2e03-langkah4-sebelum-selesai');

            $this->jsClickAndAccept($kasir, 'form[action$="/complete"] button[type="submit"]');
            $kasir->pause(1500);
            $this->proof($kasir, 'e2e03-langkah4-selesai');

            $this->assertTrue(
                $this->waitForOrderStatus($order->id_pesanan, Order::STATUS_DONE),
                "Pesanan {$kode} tidak berubah menjadi selesai setelah Mark as picked up"
            );

            // ---- Langkah 5: owner membuka laporan, pendapatan memuat Rp18.000
            $owner->visit('/owner/reports');
            $this->step($owner, 5, 'Owner membuka laporan: pendapatan memuat Rp18.000', 'OWNER');
            $owner->waitForText('18.000');

            $this->assertNotSame($laporanAwal, $owner->driver->getPageSource(), 'Laporan tidak berubah');
            $this->proof($owner, 'e2e03-langkah5-laporan');
        });
    }
}