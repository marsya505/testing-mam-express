<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

trait InteractsWithAuth
{
    // Seeder berjalan otomatis sebelum tiap test (butuh RefreshDatabase)
    protected bool $seed = true;

    // Sesuaikan dengan atribut name="" di form login (lihat resources/views)
    protected string $loginField = 'login';

    protected function loginAs(string $email, string $password = 'password123'): TestResponse
    {
        return $this->post('/login', [
            $this->loginField => $email,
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

    /** Pesan galat pertama di session, di mana pun aplikasi menyimpannya. */
    protected function failureMessage(): ?string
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

        return $strings[0] ?? null;
    }
}