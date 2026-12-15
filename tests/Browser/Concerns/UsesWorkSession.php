<?php

namespace Tests\Browser\Concerns;

use Laravel\Dusk\Browser;

/** Alur layar Work Session petugas: mulai shift, scan (ketik) Order ID, lalu Update Status. */
trait UsesWorkSession
{
    protected function startShift(Browser $browser): void
    {
        $browser->script("
            const b = document.querySelector('form[action$=\"/shift/start\"] button[type=\"submit\"]');
            if (b) { b.click(); }
        ");

        $browser->waitUsing(10, 250, function () use ($browser) {
            return str_contains($browser->driver->getCurrentURL(), 'work-session');
        }, 'Tidak masuk Work Session setelah menekan Start Work');

        $browser->waitFor('#order-id', 10)->pause(800);
    }

    /** Ketik Order ID, Enter, lihat konfirmasi, tekan Update Status, tunggu banner sukses. */
    protected function scanAndUpdate(Browser $browser, string $kode): void
    {
        $browser->waitFor('#order-id', 10);
        $this->slowType($browser, '#order-id', strtoupper($kode));
        $browser->keys('#order-id', ['{enter}']);

        $browser->waitFor('#confirm-block', 10)->pause(1200);
        $this->proof($browser, 'ws-konfirmasi-' . strtolower($kode));

        $browser->click('#update-btn');

        $browser->waitFor('#ws-banner', 15);
        $browser->assertSeeIn('#banner-title', 'Order ' . strtoupper($kode) . ' is now');
        $browser->pause(800);
        $this->proof($browser, 'ws-selesai-' . strtolower($kode));
    }
}