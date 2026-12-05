<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

class OwnerEmployeeTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private function owner(): User
    {
        return $this->userByEmail('owner@mamexpress.test');
    }

    private function describeResponse(TestResponse $response): string
    {
        return 'HTTP ' . $response->getStatusCode()
            . ', redirect: ' . $response->headers->get('Location')
            . ', pesan: ' . implode(' | ', $this->sessionMessages());
    }

    /** Jumlah akun yang memakai nomor tertentu (tidak bergantung nama kolom). */
    private function countUsersWithPhone(string $number): int
    {
        return DB::table('users')->get()
            ->filter(fn ($row) => in_array($number, (array) $row, true))
            ->count();
    }

    /** ⚠ Tebakan: samakan dengan form Add Employee dan validasi EmployeeController::store */
    private function employeePayload(array $overrides = []): array
    {
        return array_merge([
            'nama' => 'Pegawai Uji',
            'email' => 'pegawai.uji@mamexpress.test',
            'no_hp' => '081277770001',
            'role' => 'kasir',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ], $overrides);
    }

    // ------------------------------------------------------------ langkah 1

    public function test_employee_list_shows_a_self_registered_account_as_inactive(): void
    {
        $staff = $this->registerProcessingStaff();
        $this->assertFalse((bool) $staff->status_aktif);

        $this->actingAs($this->owner())
            ->get('/owner/employees')
            ->assertOk()
            ->assertSee('Petugas Baru');
    }

    // ------------------------------------------------------------ langkah 2

    public function test_owner_can_add_an_employee_and_login_follows_the_active_status(): void
    {
        $response = $this->actingAs($this->owner())
            ->post('/owner/employees', $this->employeePayload());

        $created = User::where('email', 'pegawai.uji@mamexpress.test')->first();
        $this->assertNotNull($created, 'Pegawai tidak tersimpan. ' . $this->describeResponse($response));

        $this->app['auth']->forgetGuards();   // keluar dari "browser owner"

        $active = (bool) $created->status_aktif;
        $this->loginAs($created->email, 'Password123');

        $active ? $this->assertAuthenticated() : $this->assertGuest();
    }

    public function test_adding_an_employee_with_an_existing_email_is_rejected(): void
    {
        $count = User::count();

        $this->actingAs($this->owner())
            ->post('/owner/employees', $this->employeePayload(['email' => 'rizky@mamexpress.test']))
            ->assertSessionHasErrors('email');

        $this->assertSame($count, User::count());
    }

    // ------------------------------------------------------------ langkah 3

    public function test_owner_can_update_an_employee(): void
    {
        $employee = $this->userByEmail('rizky@mamexpress.test');

        $response = $this->actingAs($this->owner())
            ->patch("/owner/employees/{$employee->getRouteKey()}", [
                'nama' => 'Rizky Diubah',
                'email' => $employee->email,
                'no_hp' => '081277770002',
                'role' => 'kasir',
            ]);

        $list = $this->actingAs($this->owner())->get('/owner/employees');

        $this->assertStringContainsString(
            'Rizky Diubah',
            $list->getContent(),
            'Perubahan tidak tampil di daftar. ' . $this->describeResponse($response)
        );
    }

    // Pembeda: apakah nomor yang UNIK bisa disimpan lewat endpoint update?
public function test_update_saves_a_new_unique_whatsapp_number(): void
{
    $employee = $this->userByEmail('rizky@mamexpress.test');
    $before = (array) DB::table('users')->where('email', $employee->email)->first();

    $response = $this->actingAs($this->owner())
        ->patch("/owner/employees/{$employee->getRouteKey()}", [
            'nama' => 'Rizky Nomor Baru',
            'email' => $employee->email,
            'no_hp' => '081288880001',
            'role' => 'kasir',
        ]);

    $after = (array) DB::table('users')->where('email', $employee->email)->first();
    $changed = implode(', ', array_keys(array_diff_assoc($after, $before)));

    $this->assertSame(
        1,
        $this->countUsersWithPhone('081288880001'),
        'Nomor unik tidak tersimpan lewat update. Kolom yang berubah: [' . $changed . ']. '
            . $this->describeResponse($response)
    );
}

    public function test_adding_an_employee_with_an_existing_whatsapp_number_is_rejected(): void
    {
        $this->registerProcessingStaff();   // memakai no_hp 081200000001

        $response = $this->actingAs($this->owner())
            ->post('/owner/employees', $this->employeePayload(['no_hp' => '081200000001']));

        $this->assertSame(
            1,
            $this->countUsersWithPhone('081200000001'),
            'Pegawai baru tersimpan dengan nomor yang sudah dipakai. ' . $this->describeResponse($response)
        );
    }

    // ------------------------------------------------------------ langkah 4

    public function test_status_toggle_flips_back_and_forth(): void
    {
        $employee = $this->userByEmail('rizky@mamexpress.test');
        $original = (bool) $employee->status_aktif;
        $url = "/owner/employees/{$employee->getRouteKey()}/status";

        $this->actingAs($this->owner())->patch($url);
        $this->assertSame(!$original, (bool) $employee->fresh()->status_aktif);

        $this->actingAs($this->owner())->patch($url);
        $this->assertSame($original, (bool) $employee->fresh()->status_aktif);
    }

    public function test_non_owner_cannot_toggle_an_employee_status(): void
    {
        $employee = $this->userByEmail('rizky@mamexpress.test');
        $before = (bool) $employee->status_aktif;

        $this->actingAs($this->userByEmail('kartiko@gmail.com'))
            ->patch("/owner/employees/{$employee->getRouteKey()}/status")
            ->assertForbidden();

        $this->assertSame($before, (bool) $employee->fresh()->status_aktif);
    }

    public function test_guest_cannot_toggle_an_employee_status(): void
    {
        $employee = $this->userByEmail('rizky@mamexpress.test');

        $this->patch("/owner/employees/{$employee->getRouteKey()}/status")
            ->assertRedirect('/login');
    }

    // ------------------------------------------------------------ langkah 5

    // Perilaku yang diharapkan: owner tidak bisa mengunci dirinya sendiri.
    // Kalau test ini merah, itu temuan nyata (catat sebagai observasi/cacat), jangan dilonggarkan.
    public function test_owner_cannot_deactivate_their_own_account(): void
    {
        $owner = $this->owner();

        $response = $this->actingAs($owner)
            ->patch("/owner/employees/{$owner->getRouteKey()}/status");

        $this->assertTrue(
            (bool) $owner->fresh()->status_aktif,
            'Owner berhasil menonaktifkan akunnya sendiri. ' . $this->describeResponse($response)
        );
    }

    // ------------------------------------------------------------ ID tidak valid

    public static function unknownEmployeeIds(): array
    {
        return [
            'huruf'         => ['abc'],
            'tidak ada'     => ['999999'],
        ];
    }

    #[DataProvider('unknownEmployeeIds')]
    public function test_unknown_employee_id_returns_404(string $id): void
    {
        $this->actingAs($this->owner());

        $this->patch("/owner/employees/{$id}")->assertNotFound();
        $this->patch("/owner/employees/{$id}/status")->assertNotFound();
    }
}