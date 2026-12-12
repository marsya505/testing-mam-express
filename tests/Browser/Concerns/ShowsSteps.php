<?php

namespace Tests\Browser\Concerns;

use Laravel\Dusk\Browser;

trait ShowsSteps
{
    private ?float $startedAt = null;

    /** Banner di atas layar: nomor langkah, teks, dan waktu berjalan. Panggil lagi setelah pindah halaman. */
    protected function step(Browser $browser, int $no, string $text, string $label = 'E2E'): void
    {
        $this->startedAt ??= microtime(true);
        $elapsed = round(microtime(true) - $this->startedAt, 1);

        $message = json_encode(sprintf('[%s] Langkah %d: %s  (%.1f dtk)', $label, $no, $text, $elapsed));

        $browser->script("
            let b = document.getElementById('e2e-banner');
            if (!b) {
                b = document.createElement('div');
                b.id = 'e2e-banner';
                b.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:99999;padding:8px 14px;'
                    + 'background:#111;color:#fff;font:600 15px sans-serif;text-align:center';
                document.body.appendChild(b);
            }
            b.textContent = {$message};
        ");

        fwrite(STDERR, sprintf("[%5.1fs] %s | Langkah %d: %s\n", $elapsed, $label, $no, $text));

        $browser->pause(800);
    }

    /** Mengetik huruf demi huruf supaya terlihat diketik. */
    protected function slowType(Browser $browser, string $field, string $text, int $ms = 40): void
    {
        $browser->clear($field);

        foreach (mb_str_split($text) as $char) {
            $browser->append($field, $char)->pause($ms);
        }
    }

    protected function proof(Browser $browser, string $name): void
    {
        $browser->screenshot($name);
    }
}