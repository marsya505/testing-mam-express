<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private const WRONG_LOGIN = 'The email/WhatsApp number or password is incorrect.';

    // ---------------------------------------------------------------- SC-AUT-01

    // Langkah 2 sampai 4: owner, kasir, supplier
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

    // Langkah 4 (petugas) dan langkah 5 (login pakai nomor WA)
    public function test_processing_staff_lands_on_processing_and_can_login_by_whatsapp_number(): void
    {
        $this->createActiveProcessingStaff();

        $this->assertSame('/processing',
            $this->landingPath($this->loginAs('petugas.baru@mamexpress.test', 'Password123')));
        $this->post('/logout');

        $this->assertSame('/processing',
            $this->landingPath($this->loginAs('081200000001', 'Password123')));
    }

    // Langkah 5: format nomor dinormalkan ke 08…
    public function test_whatsapp_number_in_international_format_is_normalized_on_login(): void
    {
        $this->createActiveProcessingStaff();

        $this->loginAs('+6281200000001', 'Password123');

        $this->assertAuthenticated();
    }

    // ---------------------------------------------------------------- SC-AUT-02

    // Langkah 1 dan 2
    public function test_failed_login_message_is_identical_for_wrong_password_and_unknown_email(): void
    {
        $this->loginAs('owner@mamexpress.test', 'salah-total')->assertRedirect();
        $this->assertGuest();
        $wrongPassword = $this->sessionMessages();

        $this->loginAs('tidak-ada@mamexpress.test', 'salah-total')->assertRedirect();
        $this->assertGuest();
        $unknownEmail = $this->sessionMessages();

        $this->assertContains(self::WRONG_LOGIN, $wrongPassword);
        $this->assertSame($wrongPassword, $unknownEmail);
    }

    // Langkah 3
    public function test_empty_login_fields_show_required_messages(): void
    {
        $this->post('/login', [])->assertSessionHasErrors();
        $this->assertGuest();

        $messages = $this->sessionMessages();
        $this->assertContains('Email or WhatsApp number is required.', $messages);
        $this->assertContains('Password is required.', $messages);
    }

    // ---------------------------------------------------------------- SC-AUT-03

    // Langkah 1 dan 2
    public function test_login_is_blocked_after_five_failed_attempts(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->loginAs('owner@mamexpress.test', 'salah');
            $this->assertContains(self::WRONG_LOGIN, $this->sessionMessages());
        }

        // Percobaan ke-6 dengan password BENAR tetap harus ditolak
        $this->loginAs('owner@mamexpress.test', 'password123');

        $this->assertGuest();
        $text = implode(' ', $this->sessionMessages());
        $this->assertStringContainsString('Too many login attempts', $text);
        $this->assertStringContainsString('try again in', $text);
    }

    // Langkah 3
    public function test_login_works_again_after_lockout_expires(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->loginAs('owner@mamexpress.test', 'salah');
        }

        $this->loginAs('owner@mamexpress.test', 'password123');
        $this->assertGuest();                    // masih terkunci

        $this->travel(5)->minutes();             // majukan waktu melewati hitung mundur

        $this->loginAs('owner@mamexpress.test', 'password123');
        $this->assertAuthenticated();

        $this->travelBack();
    }

    // ---------------------------------------------------------------- SC-AUT-04

    // Langkah 1 dan 2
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

    // Langkah 3: owner mengaktifkan lewat PATCH /owner/employees/{id}/status
    public function test_owner_can_approve_a_registered_account_which_can_then_login(): void
    {
        $staff = $this->registerProcessingStaff();

        $this->loginAs($staff->email, 'Password123');
        $this->assertGuest();

        $this->setEmployeeActive($staff, true);

        $this->assertSame('/processing',
            $this->landingPath($this->loginAs($staff->email, 'Password123')));
    }

    // ---------------------------------------------------------------- SC-AUT-05

    // Langkah 1
    public static function invalidWhatsappNumbers(): array
    {
        return [
            'terlalu pendek'      => ['12345'],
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

    // Langkah 2
    public function test_register_rejects_duplicate_whatsapp_number(): void
    {
        $this->post('/register', $this->registerPayload())->assertRedirect('/login');

        $this->post('/register', $this->registerPayload([
            'email' => 'lain@mamexpress.test',
            'no_hp' => '081200000001',
        ]))->assertSessionHasErrors('no_hp');

        $this->assertDatabaseMissing('users', ['email' => 'lain@mamexpress.test']);
    }

    public function test_register_rejects_duplicate_email_regardless_of_letter_case(): void
    {
        $this->post('/register', $this->registerPayload())->assertRedirect('/login');

        $this->post('/register', $this->registerPayload([
            'email' => 'PETUGAS.BARU@MAMEXPRESS.TEST',
            'no_hp' => '081200000002',
        ]))->assertSessionHasErrors('email');

        $this->assertStringContainsString('already registered', (string) $this->failureMessage());
        $this->assertSame(1, User::whereRaw('LOWER(email) = ?', ['petugas.baru@mamexpress.test'])->count());
    }

    // Langkah 3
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

    // Langkah 4
    public function test_register_requires_terms_to_be_accepted(): void
    {
        $payload = $this->registerPayload();
        unset($payload['terms']);

        $this->post('/register', $payload)->assertSessionHasErrors('terms');

        $this->assertStringContainsString('Terms of Use', (string) $this->failureMessage());
        $this->assertDatabaseMissing('users', ['email' => 'petugas.baru@mamexpress.test']);
    }

    // Langkah 5
    public function test_register_cannot_create_an_owner_account(): void
    {
        $this->post('/register', $this->registerPayload(['role' => 'owner_admin']))
            ->assertSessionHasErrors('role');

        $this->assertStringContainsString('valid role', (string) $this->failureMessage());
        $this->assertDatabaseMissing('users', ['email' => 'petugas.baru@mamexpress.test']);
    }

    // ---------------------------------------------------------------- SC-AUT-06

    // Langkah 1
    public function test_guests_are_redirected_to_login(): void
    {
        foreach (['/dashboard', '/cashier/orders', '/owner/dashboard'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }

    // Langkah 2
    public function test_logged_in_user_cannot_open_login_page(): void
    {
        $this->actingAs($this->userByEmail('kartiko@gmail.com'));

        $this->get('/login')->assertRedirect();
    }

    // Langkah 3 (bagian server: sesi mati). Tombol Back browser dicek manual.
    public function test_logout_ends_the_session(): void
    {
        $this->loginAs('kartiko@gmail.com');
        $this->post('/logout');

        $this->assertGuest();
        $this->get('/cashier/orders')->assertRedirect('/login');
    }

    // ---------------------------------------------------------------- SC-AUT-07

    // Langkah 1, 3 (nonaktif lewat database)
    public function test_deactivated_account_is_kicked_out_on_next_request(): void
    {
        $this->loginAs('rizky@mamexpress.test');
        $this->get('/cashier/orders')->assertOk();

        $this->userByEmail('rizky@mamexpress.test')->update(['status_aktif' => false]);
        $this->app['auth']->forgetGuards();

        $this->get('/cashier/orders')->assertRedirect('/login');
    }

    // Langkah 1, 2, 3 dengan aksi owner yang sebenarnya
    public function test_owner_deactivating_an_employee_kicks_them_out_immediately(): void
    {
        $rizky = $this->userByEmail('rizky@mamexpress.test');

        $this->loginAs($rizky->email);
        $this->get('/cashier/orders')->assertOk();

        $this->setEmployeeActive($rizky, false);

        $this->get('/cashier/orders')->assertRedirect('/login');
        $this->assertStringContainsString('has been deactivated', implode(' ', $this->sessionMessages()));
    }

    // Langkah 4
    public function test_seeded_inactive_cashier_cannot_login(): void
    {
        $this->loginAs('lia@mamexpress.test');

        $this->assertGuest();
    }
}