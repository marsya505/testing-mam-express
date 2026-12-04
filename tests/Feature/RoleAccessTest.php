<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    public static function forbiddenPages(): array
    {
        return [
            'kasir -> owner dashboard'   => ['kartiko@gmail.com', '/owner/dashboard'],
            'kasir -> owner employees'   => ['kartiko@gmail.com', '/owner/employees'],
            'kasir -> supplier restock'  => ['kartiko@gmail.com', '/supplier/restock'],
            'kasir -> processing'        => ['kartiko@gmail.com', '/processing'],
            'supplier -> kasir order'    => ['aroma@mamexpress.test', '/cashier/orders/create'],
            'supplier -> owner reports'  => ['aroma@mamexpress.test', '/owner/reports'],
            'owner -> kasir order list'  => ['owner@mamexpress.test', '/cashier/orders'],
        ];
    }

    // Langkah 1, 2, 4
    #[DataProvider('forbiddenPages')]
    public function test_role_cannot_open_other_roles_pages(string $email, string $url): void
    {
        $this->actingAs($this->userByEmail($email))
            ->get($url)
            ->assertForbidden();
    }

    // Pesan di halaman 403 (langkah 1)
    public function test_forbidden_page_shows_access_message(): void
    {
        $this->actingAs($this->userByEmail('kartiko@gmail.com'))
            ->get('/owner/dashboard')
            ->assertForbidden()
            ->assertSee('You do not have access to this page.');
    }

    // Langkah 3
    public function test_processing_staff_cannot_open_other_roles_pages(): void
    {
        $this->actingAs($this->createActiveProcessingStaff());

        foreach (['/cashier/orders', '/owner/inventory'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    // Langkah 5: 403 dan harga tidak berubah
    public function test_cashier_cannot_update_pricing_by_manual_request(): void
    {
        $before = $this->priceSnapshot();
        $this->assertNotEmpty($before['jenis_layanan'], 'Seeder tidak mengisi jenis_layanan');

        $this->actingAs($this->userByEmail('kartiko@gmail.com'))
            ->patch('/owner/pricing/1', ['price' => 1, 'harga' => 1])
            ->assertForbidden();

        $this->assertEquals($before, $this->priceSnapshot());
    }

    private function priceSnapshot(): array
    {
        return [
            'jenis_layanan'    => DB::table('jenis_layanan')->get()->toArray(),
            'layanan_tambahan' => DB::table('layanan_tambahan')->get()->toArray(),
        ];
    }
}