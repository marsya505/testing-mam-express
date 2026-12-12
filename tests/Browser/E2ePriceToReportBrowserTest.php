<?php

namespace Tests\Browser;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Browser\Concerns\ShowsSteps;
use Tests\DuskTestCase;

/**
 * SC-E2E-03 di browser sungguhan: Kasir dan Owner bekerja di dua jendela Chrome.
 *
 * Sebelum menjalankan, reset data:  php artisan migrate:fresh --seed --env=dusk.local
 * Aplikasi harus menyala:           php artisan serve --env=dusk.local
 * Jalankan:                         php artisan dusk tests/Browser/E2ePriceToReportBrowserTest.php
 *
 * Akun: owner@mamexpress.test dan kartiko@gmail.com, password keduanya password123.
 */
class E2ePriceToReportBrowserTest extends DuskTestCase
{
    use ShowsSteps;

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

    public function test_e2e03_perubahan_harga_sampai_masuk_laporan_di_browser(): void
    {
        $this->browse(function (Browser $kasir, Browser $owner) {

            // ---- Persiapan: kedua pengguna login, angka awal laporan dicatat
            $this->login($owner, 'owner@mamexpress.test', 'password123');
            $this->login($kasir, 'kartiko@gmail.com', 'password123');

            $owner->visit('/owner/reports');
            $this->step($owner, 0, 'Owner mencatat tampilan laporan sebelum perubahan', 'OWNER');
            $laporanAwal = $owner->driver->getPageSource();
            $this->proof($owner, 'e2e03-langkah0-laporan-awal');

            // ---- Langkah 1: owner mengubah harga Laundry 8.000 -> 9.000
            // SEMENTARA: lewat data. Ganti dengan klik di Service Pricing setelah Blade-nya saya lihat.
            $this->step($owner, 1, 'Owner mengubah harga Laundry menjadi Rp9.000/kg', 'OWNER');
            DB::table('jenis_layanan')->where('id_layanan', 1)->update(['harga_per_kg' => 9000]);
            $owner->visit('/owner/pricing')->pause(1000);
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

            // ---- Langkah 3: petugas memproses sampai siap diambil
            // SEMENTARA: lewat data. Ganti dengan klik di Work Session setelah Blade-nya saya lihat.
            $this->step($kasir, 3, "Pesanan {$kode} diproses petugas sampai Dikemas dan Siap Diambil", 'KASIR');
            $order->update(['status' => Order::STATUS_PACKED]);

            // ---- Langkah 4: kasir menandai diambil
            $kasir->visit("/cashier/orders/{$kode}")->pause(800);
            $this->step($kasir, 4, 'Kasir menekan Mark as picked up', 'KASIR');
            $this->proof($kasir, 'e2e03-langkah4-sebelum-selesai');

            $kasir->click('form[action$="/complete"] button[type="submit"]');

            // Kalau ada dialog konfirmasi, setujui
            try {
                $kasir->acceptDialog();
            } catch (\Throwable) {
            }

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