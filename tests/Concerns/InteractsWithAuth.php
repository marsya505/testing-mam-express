<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;

trait InteractsWithAuth
{
    // Seeder berjalan otomatis sebelum tiap test (butuh RefreshDatabase)
    protected bool $seed = true;

    protected string $loginField = 'login';

    protected function loginAs(string $identifier, string $password = 'password123'): TestResponse
    {
        return $this->post('/login', [
            $this->loginField => $identifier,
            'password' => $password,
        ]);
    }

    protected function userByEmail(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    /** Ikuti redirect berantai dan kembalikan path halaman tujuan akhir. */
    protected function landingPath(TestResponse $response): ?string
    {
        $path = null;
        $hops = 0;

        while ($response->isRedirect() && $hops++ < 5) {
            $path = parse_url($response->headers->get('Location'), PHP_URL_PATH);
            $response = $this->get($path);
        }

        return $path;
    }

    /** Semua pesan teks di session (error validasi maupun flash). */
    protected function sessionMessages(): array
    {
        $strings = [];

        $collect = function ($value) use (&$collect, &$strings) {
            if ($value instanceof ViewErrorBag) {
                $value = $value->getBags();
            }
            if ($value instanceof MessageBag) {
                $value = $value->getMessages();
            }

            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    // Lewati data internal Laravel (_token, _flash, _previous)
                    if (is_string($key) && str_starts_with($key, '_')) {
                        continue;
                    }
                    $collect($item);
                }
            } elseif (is_string($value) && $value !== '' && $value !== ':message') {
                $strings[] = $value;
            }
        };

        $collect(session()->all());

        return array_values(array_unique($strings));
    }

    protected function failureMessage(): ?string
    {
        return $this->sessionMessages()[0] ?? null;
    }

    /** Data form register yang valid (nama field sesuai form asli). */
    protected function registerPayload(array $overrides = []): array
    {
        return array_merge([
            'nama' => 'Petugas Baru',
            'email' => 'petugas.baru@mamexpress.test',
            'no_hp' => '081200000001',
            'role' => 'petugas_processing',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'terms' => '1',
        ], $overrides);
    }

    /** Daftar lewat form register; akun hasilnya nonaktif. */
    protected function registerProcessingStaff(array $overrides = []): User
    {
        $payload = $this->registerPayload($overrides);

        $this->post('/register', $payload)->assertRedirect('/login');

        return $this->userByEmail($payload['email']);
    }

    /** Petugas Processing yang sudah aktif (seeder tidak punya akunnya). */
    protected function createActiveProcessingStaff(): User
    {
        $user = $this->registerProcessingStaff();
        $user->update(['status_aktif' => true]);

        return $user;
    }

    /** Owner mem-toggle status pegawai lewat PATCH /owner/employees/{user}/status. */
    protected function setEmployeeActive(User $employee, bool $active): void
    {
        // Rute ini toggle: hanya panggil dari kondisi yang berlawanan dengan tujuan
        $this->assertSame(
            !$active,
            (bool) $employee->fresh()->status_aktif,
            'Kondisi awal pegawai sudah sama dengan tujuan, toggle akan membalik ke arah salah'
        );

        $url = '/owner/employees/' . $employee->getRouteKey() . '/status';

        $response = $this->actingAs($this->userByEmail('owner@mamexpress.test'))
            ->patch($url);

        $httpStatus = $response->getStatusCode();
        $location = $response->headers->get('Location');
        $messages = implode(' | ', $this->sessionMessages());

        // Lepaskan "browser owner" supaya request berikutnya memakai sesi user lain
        $this->app['auth']->forgetGuards();

        $this->assertSame(
            $active,
            (bool) $employee->fresh()->status_aktif,
            "PATCH {$url} tidak mengubah status_aktif. HTTP {$httpStatus}, redirect: {$location}, pesan: {$messages}"
        );
    }
}