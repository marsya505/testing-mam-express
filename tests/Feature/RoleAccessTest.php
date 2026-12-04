<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    public static function forbiddenPages(): array
    {
        return [
            'kasir -> owner dashboard'    => ['kartiko@gmail.com', '/owner/dashboard'],
            'kasir -> owner employees'    => ['kartiko@gmail.com', '/owner/employees'],
            'kasir -> supplier restock'   => ['kartiko@gmail.com', '/supplier/restock'],
            'kasir -> processing'         => ['kartiko@gmail.com', '/processing'],
            'supplier -> kasir order'     => ['aroma@mamexpress.test', '/cashier/orders/create'],
            'supplier -> owner reports'   => ['aroma@mamexpress.test', '/owner/reports'],
            'owner -> kasir order list'   => ['owner@mamexpress.test', '/cashier/orders'],
        ];
    }

    #[DataProvider('forbiddenPages')]
    public function test_role_cannot_open_other_roles_pages(string $email, string $url): void
    {
        $this->actingAs($this->userByEmail($email))
            ->get($url)
            ->assertForbidden();
    }

    public function test_cashier_cannot_update_pricing_by_manual_request(): void
    {
        $this->actingAs($this->userByEmail('kartiko@gmail.com'))
            ->patch('/owner/pricing/1', ['price' => 1])
            ->assertForbidden();
    }
}