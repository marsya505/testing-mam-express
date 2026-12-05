<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * SC-OWN-02: inventory dan stok minimum.
 * Penanda "stok rendah" di tampilan (langkah 1 dan 2) belum diuji: menunggu view atau controller inventory.
 */
class OwnerInventoryTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private ?string $field = null;

    // ================================================================ helper

    private function asOwner(): static
    {
        return $this->actingAs($this->userByEmail('owner@mamexpress.test'));
    }

    private function materialId(string $name): int
    {
        $id = DB::table('bahan_baku')->where('nama_bahan', $name)->orderBy('id_bahan')->value('id_bahan');

        $this->assertNotNull($id, "Seeder tidak punya bahan {$name}");

        return (int) $id;
    }

    private function row(int $id): object
    {
        return DB::table('bahan_baku')->where('id_bahan', $id)->first();
    }

    private function setMinimum(int $id, float $value): void
    {
        DB::table('bahan_baku')->where('id_bahan', $id)->update(['stok_minimum' => $value]);
    }

    /** Nama field form stok minimum: dicari dari kandidat, ditandai berhasil kalau nilai di database berubah. */
    private function minimumField(): string
    {
        if ($this->field !== null) {
            return $this->field;
        }

        $id = $this->materialId('Liquid detergent');
        $candidates = ['stok_minimum', 'minimum_stock', 'stock_minimum', 'min_stock', 'minimum', 'stok_min', 'minimum_stok'];

        foreach ($candidates as $candidate) {
            $this->setMinimum($id, 10);
            $this->asOwner()->patch("/owner/inventory/{$id}/minimum", [$candidate => 20]);

            if ((float) $this->row($id)->stok_minimum === 20.0) {
                $this->setMinimum($id, 10);

                return $this->field = $candidate;
            }
        }

        $this->setMinimum($id, 10);
        $this->fail('Nama field stok minimum tidak ketemu di: ' . implode(', ', $candidates) . '. Kirim isi controller inventory.');
    }

    // ================================================================ data awal dan halaman

    public function test_seed_matches_the_test_plan(): void
    {
        $freshener = $this->row($this->materialId('Premium air freshener'));
        $this->assertEquals(2, $freshener->stok_saat_ini, 'Stok Premium air freshener bukan 2');
        $this->assertEquals(5, $freshener->stok_minimum, 'Stok minimum Premium air freshener bukan 5');

        $this->assertEquals(18, $this->row($this->materialId('Liquid detergent'))->stok_saat_ini, 'Stok Liquid detergent bukan 18');
    }

    // Langkah 1 (bagian: halaman terbuka dan memuat bahan). Penanda stok rendah belum diuji.
    public function test_owner_inventory_page_lists_the_materials(): void
    {
        $html = $this->asOwner()->get('/owner/inventory')->assertOk()->getContent();

        $this->assertStringContainsString('Premium air freshener', $html);
        $this->assertStringContainsString('Liquid detergent', $html);
    }

    // ================================================================ langkah 2 dan 3: ubah stok minimum

    public function test_owner_can_change_the_minimum_stock_without_touching_current_stock(): void
    {
        $id = $this->materialId('Liquid detergent');
        $field = $this->minimumField();
        $this->setMinimum($id, 10);
        $stock = $this->row($id)->stok_saat_ini;

        $response = $this->asOwner()->patch("/owner/inventory/{$id}/minimum", [$field => 20]);

        $response->assertSessionHasNoErrors();
        $this->assertEquals(20, $this->row($id)->stok_minimum, 'Stok minimum tidak tersimpan');
        $this->assertEquals($stock, $this->row($id)->stok_saat_ini, 'Stok saat ini ikut berubah');
    }

    public static function invalidMinimums(): array
    {
        return [
            'negatif' => [-1],
            'huruf'   => ['abc'],
            'kosong'  => [''],
        ];
    }

    #[DataProvider('invalidMinimums')]
    public function test_minimum_stock_rejects_invalid_values(mixed $value): void
    {
        $id = $this->materialId('Liquid detergent');
        $field = $this->minimumField();        // kontrol: nama field terbukti benar lewat perubahan yang berhasil
        $this->setMinimum($id, 10);

        $this->asOwner()
            ->patch("/owner/inventory/{$id}/minimum", [$field => $value])
            ->assertSessionHasErrors($field);

        $this->assertEquals(10, $this->row($id)->stok_minimum, 'Nilai lama berubah');
    }

    // ================================================================ langkah 4: ID huruf

    // Catatan: 404 pada SQLite belum membuktikan perilaku PostgreSQL; cek manual satu kali.
    public function test_minimum_stock_route_returns_404_for_a_non_numeric_id(): void
    {
        $id = $this->materialId('Liquid detergent');

        // Kontrol: rute dengan ID valid ada (payload kosong menghasilkan validasi, bukan 404)
        $control = $this->asOwner()->patch("/owner/inventory/{$id}/minimum", []);
        $this->assertNotSame(404, $control->getStatusCode(), 'Kontrol gagal: PATCH /owner/inventory/{id}/minimum tidak ada (404)');

        $this->asOwner()->patch('/owner/inventory/abc/minimum', [])->assertNotFound();
    }

    // ================================================================ hak akses

    public static function nonOwnerAccounts(): array
    {
        return [
            'supplier' => ['aroma@mamexpress.test'],
            'kasir'    => ['kartiko@gmail.com'],
        ];
    }

    #[DataProvider('nonOwnerAccounts')]
    public function test_non_owner_cannot_use_inventory_routes(string $email): void
    {
        $id = $this->materialId('Liquid detergent');
        $this->setMinimum($id, 10);

        $this->actingAs($this->userByEmail($email));

        $this->get('/owner/inventory')->assertForbidden();
        $this->patch("/owner/inventory/{$id}/minimum", ['stok_minimum' => 99])->assertForbidden();

        $this->assertEquals(10, $this->row($id)->stok_minimum);
    }

    public function test_guests_are_redirected_to_login_on_inventory_routes(): void
    {
        $id = $this->materialId('Liquid detergent');

        $this->get('/owner/inventory')->assertRedirect('/login');
        $this->patch("/owner/inventory/{$id}/minimum", [])->assertRedirect('/login');
    }
}