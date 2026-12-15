<?php

namespace Tests\Browser\Concerns;

use Laravel\Dusk\Browser;

/** Helper klik dan isi lewat JS untuk komponen berdesain khusus, plus laporan diagnosa kalau gagal. */
trait ClicksViaScript
{
    /** Isi field lewat JS. Tanggal diberikan "Y-m-d H:i" dan disesuaikan dengan tipe input. */
    protected function jsSet(Browser $browser, string $css, string $value, bool $onlyIfEmpty = false): void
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

    protected function jsClick(Browser $browser, string $css): void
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

    /** Klik tombol yang memunculkan confirm(): dijawab OK lewat JS sebelum klik. */
    protected function jsClickAndAccept(Browser $browser, string $css): void
    {
        $browser->script("
            window.confirm = function () { return true; };
            window.alert = function () {};
        ");

        $this->jsClick($browser, $css);
    }

    protected function elementExists(Browser $browser, string $css): bool
    {
        $selector = json_encode($css);
        $r = $browser->script("return !!document.querySelector({$selector});");

        return (bool) ($r[0] ?? false);
    }

    /** Kondisi form dan pesan error di halaman. */
    protected function diagnose(Browser $browser, string $formCss): string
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

    /** Peta halaman: semua form (action dan nama field), link, dan tombol. */
    protected function pageMap(Browser $browser): string
    {
        $info = $browser->script("
            return JSON.stringify({
                url: location.href,
                forms: [...document.forms].map(f => ({
                    action: f.getAttribute('action'),
                    method: f.getAttribute('method'),
                    fields: [...f.elements].map(e => e.name).filter(Boolean)
                })),
                buttons: [...document.querySelectorAll('button')]
                    .map(b => (b.innerText || '').trim()).filter(Boolean).slice(0, 20)
            });
        ");

        return (string) ($info[0] ?? 'tidak ada info');
    }
}