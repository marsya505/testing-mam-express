<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    // SC-AUT-01: tiap role mendarat di home-nya
    public function test_each_role_lands_on_its_own_home(): void
    {
        $this->get('/login')->assertOk();

        $this->assertSame('/owner/dashboard',
            $this->landingPath($this->loginAs('owner@mamexpress.test')));
        $this->post('/logout');

        $this->assertSame('/cashier/orders/create',
            $this->landingPath($this->loginAs('kartiko@gmail.com')));
        $this->post('/logout');

        $this->assertSame('/supplier/restock',
            $this->landingPath($this->loginAs('aroma@mamexpress.test')));
    }

    // SC-AUT-02: login gagal tidak membocorkan akun mana yang ada
    public function test_failed_login_message_is_identical_for_wrong_password_and_unknown_email(): void
    {
        $this->loginAs('owner@mamexpress.test', 'salah-total')->assertRedirect();
        $this->assertGuest();
        $wrongPassword = $this->failureMessage();

        $this->loginAs('tidak-ada@mamexpress.test', 'salah-total')->assertRedirect();
        $this->assertGuest();
        $unknownEmail = $this->failureMessage();

        $this->assertNotEmpty($wrongPassword);
        $this->assertSame($wrongPassword, $unknownEmail);
    }

    public function test_empty_login_fields_are_rejected(): void
    {
        $this->post('/login', [])->assertSessionHasErrors();
        $this->assertGuest();
    }

    // SC-AUT-03: batas 5 percobaan per menit
    public function test_login_is_blocked_after_five_failed_attempts(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->loginAs('owner@mamexpress.test', 'salah');
            $this->assertStringNotContainsString('Too many', (string) $this->failureMessage());
        }

        // Percobaan ke-6 dengan password BENAR tetap harus ditolak
        $this->loginAs('owner@mamexpress.test', 'password123');

        $this->assertGuest();
        $this->assertStringContainsString('Too many login attempts', (string) $this->failureMessage());
    }

    // SC-AUT-04: register membuat akun nonaktif sampai disetujui
    public function test_registered_account_is_inactive_until_owner_approves(): void
    {
        $this->post('/register', $this->registerPayload())->assertRedirect('/login');

        $this->assertDatabaseHas('users', [
            'email' => 'petugas.baru@mamexpress.test',
            'status_aktif' => false,
        ]);

        $this->loginAs('petugas.baru@mamexpress.test', 'Password123');

        $this->assertGuest();
        $this->assertStringContainsString('not been approved', (string) $this->failureMessage());
    }

    // SC-AUT-05 langkah 1: format nomor WA
    public static function invalidWhatsappNumbers(): array
    {
        return [
            'terlalu pendek'     => ['12345'],
            'diawali 07 bukan 08' => ['0712345678'],
        ];
    }

    #[DataProvider('invalidWhatsappNumbers')]
    public function test_register_rejects_invalid_whatsapp_number(string $number): void
    {
        $this->post('/register', $this->registerPayload(['no_hp' => $number]))
            ->assertSessionHasErrors('no_hp');

        $this->assertStringContainsString('valid WhatsApp number', (string) $this->failureMessage());
        $this->assertDatabaseMissing('users', ['email' => 'petugas.baru@mamexpress.test']);
    }

    // SC-AUT-05 langkah 2: email atau no WA yang sudah terdaftar
    public function test_register_rejects_duplicate_whatsapp_number(): void
    {
        $this->post('/register', $this->registerPayload())->assertRedirect('/login');

        $this->post('/register', $this->registerPayload([
            'email' => 'lain@mamexpress.test',
            'no_hp' => '081200000001', // sama dengan akun pertama
        ]))->assertSessionHasErrors('no_hp');

        $this->assertDatabaseMissing('users', ['email' => 'lain@mamexpress.test']);
    }

    public function test_register_rejects_duplicate_email_regardless_of_letter_case(): void
    {
        $this->post('/register', $this->registerPayload())->assertRedirect('/login');

        $this->post('/register', $this->registerPayload([
            'email' => 'PETUGAS.BARU@MAMEXPRESS.TEST', // huruf besar
            'no_hp' => '081200000002',
        ]))->assertSessionHasErrors('email');

        $this->assertStringContainsString('already registered', (string) $this->failureMessage());
        $this->assertSame(1, User::whereRaw('LOWER(email) = ?', ['petugas.baru@mamexpress.test'])->count());
    }

    // SC-AUT-05 langkah 3: aturan password
    public static function invalidPasswords(): array
    {
        return [
            'kurang dari 8 karakter' => ['abc123', 'abc123'],
            'tanpa angka'            => ['abcdefgh', 'abcdefgh'],
            'konfirmasi berbeda'     => ['Password123', 'Password124'],
        ];
    }

    #[DataProvider('invalidPasswords')]
    public function test_register_rejects_invalid_password(string $password, string $confirmation): void
    {
        $this->post('/register', $this->registerPayload([
            'password' => $password,
            'password_confirmation' => $confirmation,
        ]))->assertSessionHasErrors();

        $this->assertDatabaseMissing('users', ['email' => 'petugas.baru@mamexpress.test']);
    }

    // SC-AUT-05 langkah 4: terms tidak dicentang
    public function test_register_requires_terms_to_be_accepted(): void
    {
        $payload = $this->registerPayload();
        unset($payload['terms']); // checkbox yang tidak dicentang tidak ikut terkirim

        $this->post('/register', $payload)->assertSessionHasErrors('terms');

        $this->assertStringContainsString('Terms of Use', (string) $this->failureMessage());
        $this->assertDatabaseMissing('users', ['email' => 'petugas.baru@mamexpress.test']);
    }

    // SC-AUT-05 langkah 5: role owner_admin lewat request manual
    public function test_register_cannot_create_an_owner_account(): void
    {
        $this->post('/register', $this->registerPayload(['role' => 'owner_admin']))
            ->assertSessionHasErrors('role');

        $this->assertStringContainsString('valid role', (string) $this->failureMessage());
        $this->assertDatabaseMissing('users', ['email' => 'petugas.baru@mamexpress.test']);
    }

    // SC-AUT-06: tamu ditolak, logout mematikan sesi
    public function test_guests_are_redirected_to_login(): void
    {
        foreach (['/dashboard', '/cashier/orders', '/owner/dashboard'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }

    public function test_logged_in_user_cannot_open_login_page(): void
    {
        $this->actingAs($this->userByEmail('kartiko@gmail.com'));

        $this->get('/login')->assertRedirect();
    }

    public function test_logout_ends_the_session(): void
    {
        $this->loginAs('kartiko@gmail.com');
        $this->post('/logout');

        $this->assertGuest();
        $this->get('/cashier/orders')->assertRedirect('/login');
    }

    // SC-AUT-07: akun yang dinonaktifkan langsung dikeluarkan
    public function test_deactivated_account_is_kicked_out_on_next_request(): void
    {
        $this->loginAs('rizky@mamexpress.test');
        $this->get('/cashier/orders')->assertOk();

        // Meniru aksi owner "nonaktifkan" lewat database
        $this->userByEmail('rizky@mamexpress.test')->update(['status_aktif' => false]);

        // Buang user yang tersimpan di memori, supaya request berikutnya ambil dari DB
        $this->app['auth']->forgetGuards();

        $this->get('/cashier/orders')->assertRedirect('/login');
    }

    public function test_seeded_inactive_cashier_cannot_login(): void
    {
        $this->loginAs('lia@mamexpress.test');

        $this->assertGuest();
    }

    /** Nama field sesuai form register yang asli */
    private function registerPayload(array $overrides = []): array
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
}