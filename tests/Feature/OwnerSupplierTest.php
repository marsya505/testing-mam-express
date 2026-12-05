<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * SC-OWN-04: kelola supplier. Bagian tambah dan ubah supplier menunggu SupplierController
 * (nama field belum diketahui), jadi belum ada di file ini.
 */
class OwnerSupplierTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Queue::fake();
        config(['whatsapp.gap_seconds' => 0]);
    }

    // ================================================================ helper

    private function asOwner(): static
    {
        return $this->actingAs($this->userByEmail('owner@mamexpress.test'));
    }

    private function describeResponse(TestResponse $response): string
    {
        return 'HTTP ' . $response->getStatusCode()
            . ', redirect: ' . $response->headers->get('Location')
            . ', pesan: ' . implode(' | ', $this->sessionMessages());
    }

    private function supplierUserId(): int
    {
        return (int) $this->userByEmail('aroma@mamexpress.test')->getKey();
    }

    private function supplierAId(): int
    {
        $id = DB::table('supplier')->where('id_user', $this->supplierUserId())->value('id_supplier');

        $this->assertNotNull($id, 'aroma@mamexpress.test tidak punya baris di tabel supplier');

        return (int) $id;
    }

    private function freshenerId(): int
    {
        $id = DB::table('bahan_baku')
            ->where('nama_bahan', 'Premium air freshener')
            ->where('id_supplier', $this->supplierAId())
            ->value('id_bahan');

        $this->assertNotNull($id, 'Seeder tidak punya Premium air freshener milik PT Aroma Bersih');

        return (int) $id;
    }

    /** Owner mem-toggle status supplier lewat PATCH /owner/suppliers/{id}/status. */
    private function toggleSupplier(int $id): void
    {
        $response = $this->asOwner()->patch("/owner/suppliers/{$id}/status");

        $this->assertNotSame(
            404,
            $response->getStatusCode(),
            "PATCH /owner/suppliers/{$id}/status tidak ditemukan. " . $this->describeResponse($response)
        );

        $this->app['auth']->forgetGuards();   // lepaskan "browser owner"
    }

    /** Apakah supplier A bisa login sekarang? (selalu logout sesudahnya) */
    private function supplierCanLogin(): bool
    {
        $this->loginAs('aroma@mamexpress.test');
        $works = auth()->check();
        $this->post('/logout');

        return $works;
    }

    // ================================================================ halaman dasar

    public function test_owner_can_open_the_supplier_pages(): void
    {
        $id = $this->supplierAId();

        $list = $this->asOwner()->get('/owner/suppliers')->assertOk()->getContent();
        $this->assertStringContainsString('PT Aroma Bersih', $list);
        $this->assertStringContainsString('CV Kemasan Jaya', $list);

        $this->asOwner()->get('/owner/suppliers/create')->assertOk();
        $this->asOwner()->get("/owner/suppliers/{$id}/edit")->assertOk()->assertSee('PT Aroma Bersih');
    }

    // ================================================================ langkah 3: nonaktifkan

    public function test_deactivated_supplier_cannot_login_and_can_login_again_when_reactivated(): void
    {
        $id = $this->supplierAId();

        $this->assertTrue($this->supplierCanLogin(), 'Kontrol gagal: supplier aktif tidak bisa login');

        $this->toggleSupplier($id);
        $this->assertFalse($this->supplierCanLogin(), 'Supplier nonaktif masih bisa login');

        $this->toggleSupplier($id);
        $this->assertTrue($this->supplierCanLogin(), 'Supplier tidak bisa login setelah diaktifkan kembali');
    }

    public function test_supplier_deactivated_from_the_supplier_page_cannot_receive_new_restocks(): void
    {
        $id = $this->supplierAId();
        $payload = [
            'id_supplier' => $id,
            'items' => [['id_bahan' => $this->freshenerId(), 'jumlah' => 1]],
        ];

        // Kontrol: supplier aktif menerima restock
        $this->asOwner()->post('/owner/restock', $payload)->assertSessionHasNoErrors();
        $count = DB::table('pemesanan_restock')->count();

        $this->toggleSupplier($id);

        $this->asOwner()->post('/owner/restock', $payload)->assertSessionHasErrors('id_supplier');
        $this->assertSame($count, DB::table('pemesanan_restock')->count());
    }

    // ================================================================ langkah 4: hapus supplier berriwayat

    // Perilaku yang diharapkan dokumen: ditolak dengan pesan jelas, bukan error 500.
    public function test_deleting_a_supplier_with_history_is_rejected_without_a_server_error(): void
    {
        $id = $this->supplierAId();
        $this->assertTrue(DB::table('pemesanan_restock')->where('id_supplier', $id)->exists(), 'Supplier A tidak punya restock di seeder');

        $restocks = DB::table('pemesanan_restock')->count();
        $materials = DB::table('bahan_baku')->count();

        $response = $this->asOwner()->delete("/owner/suppliers/{$id}");
        $context = $this->describeResponse($response);

        $this->assertLessThan(500, $response->getStatusCode(), 'Server error saat menghapus supplier yang punya riwayat. ' . $context);
        $this->assertTrue(DB::table('supplier')->where('id_supplier', $id)->exists(), 'Supplier dengan riwayat terhapus. ' . $context);
        $this->assertSame($restocks, DB::table('pemesanan_restock')->count(), 'Data restock berubah');
        $this->assertSame($materials, DB::table('bahan_baku')->count(), 'Data bahan baku berubah');
        $this->assertNotEmpty($this->sessionMessages(), 'Penolakan tanpa pesan apa pun. ' . $context);
    }

    // SEMENTARA: mencetak pesan penolakan untuk dicatat di laporan, lalu hapus method ini.
    // Jalankan: php artisan test --filter=record_supplier_delete_message
    public function test_record_supplier_delete_message(): void
    {
        $response = $this->asOwner()->delete('/owner/suppliers/' . $this->supplierAId());
        fwrite(STDERR, "\n[HTTP " . $response->getStatusCode() . '] [PESAN hapus supplier berriwayat] '
            . implode(' | ', $this->sessionMessages()) . "\n");

        $this->addToAssertionCount(1);
    }

    // ================================================================ hak akses

    public static function supplierRoutes(): array
    {
        return [
            'daftar'      => ['get',    '/owner/suppliers'],
            'form tambah' => ['get',    '/owner/suppliers/create'],
            'simpan baru' => ['post',   '/owner/suppliers'],
            'form ubah'   => ['get',    '/owner/suppliers/{id}/edit'],
            'ubah'        => ['patch',  '/owner/suppliers/{id}'],
            'ubah status' => ['patch',  '/owner/suppliers/{id}/status'],
            'hapus'       => ['delete', '/owner/suppliers/{id}'],
        ];
    }

    #[DataProvider('supplierRoutes')]
    public function test_non_owner_cannot_use_supplier_management_routes(string $method, string $url): void
    {
        $url = str_replace('{id}', (string) $this->supplierAId(), $url);
        $suppliers = DB::table('supplier')->count();
        $activeFlag = DB::table('users')->where('id_user', $this->supplierUserId())->value('status_aktif');

        foreach (['aroma@mamexpress.test', 'kartiko@gmail.com'] as $email) {
            $this->actingAs($this->userByEmail($email))->{$method}($url)->assertForbidden();
        }

        $this->assertSame($suppliers, DB::table('supplier')->count());
        $this->assertEquals($activeFlag, DB::table('users')->where('id_user', $this->supplierUserId())->value('status_aktif'));
    }

    #[DataProvider('supplierRoutes')]
    public function test_guests_are_redirected_to_login_on_supplier_management_routes(string $method, string $url): void
    {
        $url = str_replace('{id}', (string) $this->supplierAId(), $url);

        $this->{$method}($url)->assertRedirect('/login');
    }
}