<?php

namespace Tests\Browser;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Dusk\Browser;
use Tests\Browser\Concerns\ShowsSteps;
use Tests\DuskTestCase;

class E2eRestockCycleBrowserTest extends DuskTestCase
{
    use ShowsSteps;

    // ================================================================ helper tampilan

    private function login(Browser $browser, string $login, string $password): void
    {
        $browser->visit('/login');
        $this->slowType($browser, 'login', $login);
        $this->slowType($browser, 'password', $password);
        $browser->click('button[type="submit"]');

        $browser->waitUsing(15, 200, function () use ($browser) {
            return ! str_contains($browser->driver->getCurrentURL(), '/login');
        }, 'Login tidak berhasil: masih di halaman login');
    }

    /**
     * Isi field lewat JS (untuk komponen berdesain khusus). Kalau $onlyIfEmpty, jangan timpa isi bawaan.
     * Nilai tanggal diberikan dalam format "Y-m-d H:i"; formatnya disesuaikan otomatis dengan tipe input
     * (date, datetime-local, atau teks biasa).
     */
    private function jsSet(Browser $browser, string $css, string $value, bool $onlyIfEmpty = false): void
    {
        $selector = json_encode($css);
        $val = json_encode($value);
        $guard = $onlyIfEmpty ? 'true' : 'false';

        $ok = $browser->script("
            const el = document.querySelector({$selector});
            if (!el) { return false; }
            if ({$guard} && el.value) { return true; }
            el.scrollIntoView({block: 'center'});

            let v = {$val};
            if (el.type === 'datetime-local') {
                v = v.replace(' ', 'T');
                if (v.length === 10) { v += 'T09:00'; }
            } else if (el.type === 'date') {
                v = v.substring(0, 10);
            }

            el.value = v;
            el.dispatchEvent(new Event('input', {bubbles: true}));
            el.dispatchEvent(new Event('change', {bubbles: true}));
            return true;
        ");

        $this->assertTrue((bool) ($ok[0] ?? false), "Elemen {$css} tidak ditemukan di halaman");
    }

    /** Klik lewat JS (radio, atau tombol yang tertutup ikon). */
    private function jsClick(Browser $browser, string $css): void
    {
        $selector = json_encode($css);

        $ok = $browser->script("
            const el = document.querySelector({$selector});
            if (!el) { return false; }
            el.scrollIntoView({block: 'center'});
            el.click();
            return true;
        ");

        $this->assertTrue((bool) ($ok[0] ?? false), "Elemen {$css} tidak ditemukan di halaman");
    }

    /** Pastikan checkbox tercentang (tidak membalik kalau sudah tercentang). */
    private function jsCheck(Browser $browser, string $css): void
    {
        $selector = json_encode($css);

        $ok = $browser->script("
            const el = document.querySelector({$selector});
            if (!el) { return false; }
            el.scrollIntoView({block: 'center'});
            if (!el.checked) { el.click(); }
            return true;
        ");

        $this->assertTrue((bool) ($ok[0] ?? false), "Elemen {$css} tidak ditemukan di halaman");
    }

    /** Klik tombol yang memunculkan dialog konfirmasi browser, lalu setujui dialognya. */
    private function jsClickAndAccept(Browser $browser, string $css): void
    {
        $browser->script("
            window.confirm = function () { return true; };
            window.alert = function () {};
        ");

        $this->jsClick($browser, $css);
    }

    /** Pilih nilai field: radio dengan value tersebut, atau select biasa. */
    private function pick(Browser $browser, string $name, string $value): void
    {
        $radio = json_encode(sprintf('input[name="%s"][value="%s"]', $name, $value));

        $isRadio = $browser->script("return !!document.querySelector({$radio});");

        if ($isRadio[0] ?? false) {
            $this->jsClick($browser, sprintf('input[name="%s"][value="%s"]', $name, $value));
        } else {
            $this->jsSet($browser, sprintf('[name="%s"]', $name), $value);
        }

        $browser->pause(400);
    }

    /** Ringkasan kondisi form dan pesan error di halaman, untuk membaca sebab kegagalan. */
    private function diagnose(Browser $browser, string $formCss): string
    {
        $selector = json_encode($formCss);

        $info = $browser->script("
            const f = document.querySelector({$selector});
            const errs = [...document.querySelectorAll('.error, .invalid-feedback, .text-red-500, .text-danger, [role=alert], .alert, .toast')]
                .map(e => e.innerText.trim()).filter(Boolean);
            return JSON.stringify({
                url: location.href,
                errors: errs,
                formFound: !!f,
                fields: f ? [...f.elements].map(e => ({name: e.name, type: e.type, value: e.value, checked: e.checked})) : [],
                buttons: f ? [...f.querySelectorAll('button')].map(b => ({type: b.type, text: b.innerText.trim(), disabled: b.disabled})) : []
            });
        ");

        return (string) ($info[0] ?? 'tidak ada info');
    }

    /** Peta halaman: semua form (action dan nama field), link, dan tombol. Untuk membaca struktur halaman. */
    private function pageMap(Browser $browser): string
    {
        $info = $browser->script("
            return JSON.stringify({
                url: location.href,
                title: document.title,
                forms: [...document.forms].map(f => ({
                    action: f.getAttribute('action'),
                    method: f.getAttribute('method'),
                    fields: [...f.elements].map(e => e.name).filter(Boolean)
                })),
                links: [...document.querySelectorAll('main a, .content a, a.btn, a[href*=\"supplier\"]')]
                    .map(a => (a.innerText || '').trim() + ' -> ' + a.getAttribute('href'))
                    .filter(t => t.length > 6).slice(0, 25),
                buttons: [...document.querySelectorAll('button')]
                    .map(b => (b.innerText || '').trim()).filter(Boolean).slice(0, 20)
            });
        ");

        return (string) ($info[0] ?? 'tidak ada info');
    }

    /** Cari halaman yang memuat form pengiriman (field "carrier") dan kembalikan selector form-nya. */
    private function findShipmentForm(Browser $supplier, string $key): string
    {
        $candidates = [
            "/supplier/restock/{$key}",
            "/supplier/shipments/{$key}",
            "/supplier/shipments/{$key}/edit",
            '/supplier/shipments',
        ];

        $maps = [];

        foreach ($candidates as $path) {
            $supplier->visit($path)->pause(1000);

            $action = $supplier->script("
                const field = document.querySelector('[name=\"carrier\"]');
                const form = field ? field.closest('form') : null;
                return form ? form.getAttribute('action') : null;
            ");

            if (! empty($action[0])) {
                return 'form[action="' . $action[0] . '"]';
            }

            $maps[] = $path . ' => ' . $this->pageMap($supplier);
        }

        $this->fail("Form pengiriman (field carrier) tidak ditemukan di halaman mana pun.\n" . implode("\n", $maps));
    }

    // ================================================================ helper data

    private function supplierAId(): int
    {
        return (int) DB::table('supplier')
            ->where('id_user', User::where('email', 'aroma@mamexpress.test')->value('id_user'))
            ->value('id_supplier');
    }

    private function freshenerId(): int
    {
        return (int) DB::table('bahan_baku')
            ->where('nama_bahan', 'Premium air freshener')
            ->where('id_supplier', $this->supplierAId())
            ->value('id_bahan');
    }

    private function stock(int $materialId): float
    {
        return (float) DB::table('bahan_baku')->where('id_bahan', $materialId)->value('stok_saat_ini');
    }

    private function freshenerGroupStock(): float
    {
        return (float) DB::table('bahan_baku')
            ->whereRaw('LOWER(nama_bahan) LIKE ?', ['%freshener%'])
            ->sum('stok_saat_ini');
    }

    private function restockStatus(int $restockId): ?string
    {
        return DB::table('pemesanan_restock')->where('id_restock', $restockId)->value('status');
    }

    /** Tunggu sampai restock berstatus tertentu (maksimal $seconds detik). */
    private function waitForRestockStatus(int $restockId, string $status, int $seconds = 10): bool
    {
        for ($i = 0; $i < $seconds * 2; $i++) {
            if ($this->restockStatus($restockId) === $status) {
                return true;
            }
            usleep(500000);
        }

        return false;
    }

    /** Buka halaman restock milik supplier: {order} bisa id_restock atau kode_restock. */
    private function openSupplierRestock(Browser $supplier, object $restock): string
    {
        foreach (['id_restock', 'kode_restock'] as $column) {
            $key = (string) $restock->{$column};
            $supplier->visit('/supplier/restock/' . $key)->pause(800);

            if ($supplier->element('form[action$="/confirm"]') !== null) {
                return $key;
            }
        }

        $this->fail('Halaman restock supplier tidak memuat form konfirmasi. Kirim Blade supplier/restock.');
    }

    private function createProcessingStaff(): User
    {
        return User::create([
            'nama'         => 'Dewi Processing',
            'username'     => 'dewi-processing',
            'email'        => 'dewi@mamexpress.test',
            'no_hp'        => '081300000099',
            'role'         => 'petugas_processing',
            'password'     => Hash::make('password123'),
            'status_aktif' => true,
        ]);
    }

    // ================================================================ SC-E2E-01

    public function test_e2e01_siklus_restock_di_browser(): void
    {
        $this->createProcessingStaff();
        $material = $this->freshenerId();

        $this->browse(function (Browser $owner, Browser $supplier, Browser $kasir) use ($material) {

            $this->login($owner, 'owner@mamexpress.test', 'password123');
            $this->login($supplier, 'aroma@mamexpress.test', 'password123');
            $this->login($kasir, 'kartiko@gmail.com', 'password123');

            // ---- Langkah 1: owner membuka Inventory, freshener 2 liter (di bawah minimum 5)
            $owner->visit('/owner/inventory')->waitForText('Premium air freshener');
            $this->step($owner, 1, 'Owner membuka Inventory: Premium air freshener stok rendah (2 liter)', 'OWNER');
            $this->assertEquals(2, $this->stock($material));
            $this->proof($owner, 'e2e01-langkah1-inventory-rendah');

            // ---- Langkah 2: owner mengajukan restock 10 liter ke Supplier A
            $owner->visit('/owner/restock')->pause(1000);
            if ($owner->element('form[action$="/owner/restock"]') === null) {
                $owner->visit('/owner/restock/create')->pause(1000);
            }
            $this->step($owner, 2, 'Owner mengajukan restock Premium air freshener 10 liter', 'OWNER');

            $this->pick($owner, 'id_supplier', (string) $this->supplierAId());
            $this->jsSet($owner, '[name="items[0][id_bahan]"]', (string) $material);
            $this->jsSet($owner, '[name="items[0][jumlah]"]', '10');
            $owner->pause(800);
            $this->proof($owner, 'e2e01-langkah2-form-restock');

            $this->jsClick($owner, 'form[action$="/owner/restock"] button[type="submit"]');
            $owner->pause(1500);

            $restock = DB::table('pemesanan_restock')->orderByDesc('id_restock')->first();
            $this->assertNotNull($restock, 'Restock tidak tersimpan');
            $this->assertSame('diajukan', $restock->status);
            $this->proof($owner, 'e2e01-langkah2-diajukan');

            // ---- Langkah 3: Supplier A mengonfirmasi
            $key = $this->openSupplierRestock($supplier, $restock);
            $this->step($supplier, 3, "Supplier A mengonfirmasi restock {$restock->kode_restock}", 'SUPPLIER');

            $this->jsSet($supplier, 'form[action$="/confirm"] [name="estimated_delivery"]', now()->addDays(2)->format('Y-m-d H:i'));
            $this->jsSet($supplier, 'form[action$="/confirm"] [name="confirmation_note"]', 'Siap dikirim');
            $this->jsCheck($supplier, 'form[action$="/confirm"] [name="agree"]');
            $supplier->pause(800);
            $this->proof($supplier, 'e2e01-langkah3-form-konfirmasi');

            $this->jsClick($supplier, 'form[action$="/confirm"] button[type="submit"]');
            $supplier->pause(1500);
            $this->proof($supplier, 'e2e01-langkah3-setelah-klik');

            $this->assertTrue(
                $this->waitForRestockStatus($restock->id_restock, 'dikonfirmasi'),
                "Restock tidak berstatus dikonfirmasi setelah supplier menekan Confirm.\n"
                . 'Kondisi halaman sesudah klik: ' . $this->diagnose($supplier, 'form[action$="/confirm"]')
            );
            $this->proof($supplier, 'e2e01-langkah3-dikonfirmasi');

            // SEMENTARA: mundurkan tanggal konfirmasi supaya shipped_at (waktu sekarang) lebih baru darinya
            DB::table('pemesanan_restock')->where('id_restock', $restock->id_restock)
                ->update(['tanggal_dikonfirmasi' => now()->subDay()]);

            // ---- Langkah 4: Supplier A mengisi pengiriman
            $form = $this->findShipmentForm($supplier, $key);
            $this->step($supplier, 4, 'Supplier A mengisi data pengiriman', 'SUPPLIER');

            $this->jsSet($supplier, "{$form} [name=\"carrier\"]", 'JNE');
            $this->jsSet($supplier, "{$form} [name=\"courier_name\"]", 'Budi Kurir');
            $this->jsSet($supplier, "{$form} [name=\"courier_phone\"]", '081255550001');
            $this->jsSet($supplier, "{$form} [name=\"tracking_number\"]", 'RESI-DUSK-0001');
            $this->jsSet($supplier, "{$form} [name=\"shipped_at\"]", now()->format('Y-m-d H:i'));
            $this->jsSet($supplier, "{$form} [name=\"estimated_arrival\"]", now()->addDays(3)->format('Y-m-d H:i'));
            $this->jsSet($supplier, "{$form} [name=\"shipping_note\"]", 'Hati-hati');
            $this->jsCheck($supplier, "{$form} [name=\"handed_over\"]");
            $supplier->pause(800);
            $this->proof($supplier, 'e2e01-langkah4-form-pengiriman');

            $this->jsClick($supplier, "{$form} button[type=\"submit\"]");
            $supplier->pause(1500);
            $this->proof($supplier, 'e2e01-langkah4-setelah-klik');

            $this->assertTrue(
                $this->waitForRestockStatus($restock->id_restock, 'dikirim'),
                "Restock tidak berstatus dikirim setelah data pengiriman disimpan.\n"
                . 'Kondisi halaman sesudah klik: ' . $this->diagnose($supplier, $form)
            );
            $this->proof($supplier, 'e2e01-langkah4-dikirim');

            // ---- Langkah 5: owner menerima 10 liter, stok menjadi 12
            $owner->visit('/owner/restock?order=' . $restock->kode_restock)->pause(1000);
            $this->step($owner, 5, 'Owner menerima barang 10 liter', 'OWNER');

            $this->jsSet($owner, 'form[action$="/receive"] input[name^="received"]', '10');
            $owner->pause(800);
            $this->proof($owner, 'e2e01-langkah5-form-terima');

            $this->jsClickAndAccept($owner, 'form[action$="/receive"] button[type="submit"]');
            $owner->pause(1500);

            $this->assertTrue(
                $this->waitForRestockStatus($restock->id_restock, 'diterima'),
                "Restock tidak berstatus diterima setelah owner menerima barang.\n"
                . 'Kondisi halaman sesudah klik: ' . $this->diagnose($owner, 'form[action$="/receive"]')
            );
            $this->assertEqualsWithDelta(12, $this->stock($material), 0.0001, 'Stok freshener bukan 12 setelah restock');

            $owner->visit('/owner/inventory')->waitForText('Premium air freshener');
            $this->proof($owner, 'e2e01-langkah5-stok-12');

            // ---- Langkah 6: kasir membuat pesanan dengan freshener
            $stokSebelum = $this->freshenerGroupStock();

            $kasir->visit('/cashier/orders/create')->waitFor('input[name="whatsapp"]', 10);
            $this->step($kasir, 6, 'Kasir membuat pesanan Laundry 3 kg + freshener', 'KASIR');

            $this->slowType($kasir, 'whatsapp', '081234567890');
            $this->slowType($kasir, 'customer_name', 'Pelanggan Dusk');
            $this->slowType($kasir, 'weight', '3');
            $this->pick($kasir, 'service', '1');
            $this->jsCheck($kasir, 'input[name="freshener"]');
            $this->pick($kasir, 'payment', 'cash_paid');
            $kasir->pause(800);
            $this->proof($kasir, 'e2e01-langkah6-form-pesanan');

            $kasir->click('form[action$="/cashier/orders"] button[type="submit"]')->waitForText('Rp');
            $pesanan = Order::orderByDesc('id_pesanan')->firstOrFail();
            $this->proof($kasir, 'e2e01-langkah6-pesanan-dibuat');

            // ---- Langkah 6 (lanjutan): petugas memproses pesanan
            // Jendela supplier dipakai ulang sebagai petugas: hapus cookie, login sebagai Dewi
            $supplier->driver->manage()->deleteAllCookies();
            $this->login($supplier, 'dewi@mamexpress.test', 'password123');
            $supplier->visit('/processing')->pause(800);
            $this->step($supplier, 6, 'Petugas mulai shift lalu memproses pesanan', 'PETUGAS');

            $adaForm = $supplier->script("return !!document.querySelector('form[action$=\"/shift/start\"] button[type=\"submit\"]');");
            if (! ($adaForm[0] ?? false)) {
                $this->fail('Form Start Work tidak ditemukan. Halaman sekarang: ' . $this->pageMap($supplier));
            }

            $this->jsClickAndAccept($supplier, 'form[action$="/shift/start"] button[type="submit"]');

            try {
                $supplier->waitUsing(10, 250, function () use ($supplier) {
                    return str_contains($supplier->driver->getCurrentURL(), 'work-session');
                });
            } catch (\Throwable) {
                $this->fail('Tidak masuk Work Session setelah Start Work. Halaman sekarang: ' . $this->pageMap($supplier));
            }

            $supplier->pause(800);

            // SEMENTARA: ubah status lewat permintaan dari browser petugas (menunggu Blade Work Session)
            $supplier->driver->manage()->timeouts()->setScriptTimeout(15);
            $supplier->driver->executeAsyncScript("
                const done = arguments[arguments.length - 1];
                const token = (document.querySelector('meta[name=\"csrf-token\"]') || {}).content
                    || (document.querySelector('input[name=\"_token\"]') || {}).value;
                fetch('/processing/work-session/update-status', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token},
                    body: JSON.stringify({order_id: '{$pesanan->kode_pesanan}', from: 'antre_cuci'})
                }).then(r => r.json()).then(done);
            ");
            $this->proof($supplier, 'e2e01-langkah6-petugas');

            $this->assertSame(Order::STATUS_PROCESSED, $pesanan->fresh()->status, 'Pesanan tidak menjadi diproses');
            $this->assertLessThan($stokSebelum, $this->freshenerGroupStock(), 'Stok freshener tidak berkurang');

            $this->assertTrue(
                DB::table('log_stok')
                    ->where('id_pesanan', $pesanan->id_pesanan)
                    ->where('tipe', 'keluar')
                    ->exists(),
                'Tidak ada baris log_stok bertipe keluar untuk pesanan ini'
            );
        });
    }
}