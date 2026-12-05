<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * SC-SUP-02: produk dan harga satuan.
 * Aturan dari ProductController: harga_satuan integer 1..999.999.999,
 * satuan salah satu [liters, kg, pcs, sheets, packs], produk milik supplier lain dijawab 404.
 */
class SupplierProductTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private const FOREIGN_CODE = 'RST-261002-017';   // restock milik CV Kemasan Jaya (supplier B)

    // ================================================================ helper

    private function asSupplierA(): static
    {
        return $this->actingAs($this->userByEmail('aroma@mamexpress.test'));
    }

    private function describeResponse(TestResponse $response): string
    {
        return 'HTTP ' . $response->getStatusCode()
            . ', redirect: ' . $response->headers->get('Location')
            . ', pesan: ' . implode(' | ', $this->sessionMessages());
    }

    private function supplierAId(): int
    {
        $id = DB::table('supplier')
            ->where('id_user', $this->userByEmail('aroma@mamexpress.test')->getKey())
            ->value('id_supplier');

        $this->assertNotNull($id, 'aroma@mamexpress.test tidak punya baris di tabel supplier');

        return (int) $id;
    }

    /** Supplier B diambil dari pemilik restock RST-261002-017. */
    private function foreignSupplierId(): int
    {
        $id = DB::table('pemesanan_restock')->where('kode_restock', self::FOREIGN_CODE)->value('id_supplier');

        $this->assertNotNull($id, 'Seeder tidak memuat ' . self::FOREIGN_CODE);
        $this->assertNotSame($this->supplierAId(), (int) $id, 'Supplier B ternyata sama dengan supplier A');

        return (int) $id;
    }

    private function createProduct(int $supplierId, string $name, array $overrides = []): int
    {
        return (int) DB::table('bahan_baku')->insertGetId(array_merge([
            'nama_bahan' => $name,
            'satuan' => 'kg',
            'stok_saat_ini' => 0,
            'stok_minimum' => 0,
            'id_supplier' => $supplierId,
            'harga_satuan' => 10000,
        ], $overrides), 'id_bahan');
    }

    private function price(int $id): float
    {
        return (float) DB::table('bahan_baku')->where('id_bahan', $id)->value('harga_satuan');
    }

    private function productExists(int $id): bool
    {
        return DB::table('bahan_baku')->where('id_bahan', $id)->exists();
    }

    private function messages(): string
    {
        return implode(' ', $this->sessionMessages());
    }

    private function productPayload(array $overrides = []): array
    {
        return array_merge([
            'nama_bahan' => 'Produk Uji Baru',
            'satuan' => 'kg',
            'harga_satuan' => 5000,
        ], $overrides);
    }

    /** Produk milik A yang sudah dipakai di detail_restock (dari seeder). */
    private function usedProductId(): int
    {
        $ids = DB::table('bahan_baku')->where('id_supplier', $this->supplierAId())->pluck('id_bahan');
        $used = DB::table('detail_restock')->whereIn('id_bahan', $ids)->value('id_bahan');

        $this->assertNotNull($used, 'Seeder tidak punya produk supplier A yang dipakai di detail_restock');

        return (int) $used;
    }

    private function restockDetailSnapshot(): array
    {
        return DB::table('detail_restock')->get()->toArray();
    }

    // ================================================================ daftar produk

    public function test_product_list_shows_only_own_products(): void
    {
        $this->createProduct($this->supplierAId(), 'Produk Khusus A');
        $this->createProduct($this->foreignSupplierId(), 'Produk Khusus B');

        $html = $this->asSupplierA()->get('/supplier/products')->assertOk()->getContent();

        $this->assertStringContainsString('Produk Khusus A', $html);
        $this->assertStringNotContainsString('Produk Khusus B', $html);
    }

    // ================================================================ langkah 1: ubah harga milik sendiri

    public function test_supplier_can_update_the_price_of_their_own_product(): void
    {
        $id = $this->createProduct($this->supplierAId(), 'Produk Ubah Harga');

        $response = $this->asSupplierA()->patch("/supplier/products/{$id}", ['harga_satuan' => 12500]);

        $response->assertSessionHasNoErrors();
        $this->assertEquals(12500, $this->price($id), 'Harga tidak tersimpan. ' . $this->describeResponse($response));
        $this->assertStringContainsString('is now Rp12.500', $this->messages());
    }

    // Harga baru tidak boleh mengubah restock yang sudah dibuat (detail_restock menyimpan harga saat diajukan)
    public function test_price_change_does_not_alter_existing_restock_details(): void
    {
        $id = $this->usedProductId();
        $before = $this->restockDetailSnapshot();

        $response = $this->asSupplierA()->patch("/supplier/products/{$id}", ['harga_satuan' => 77777]);

        $this->assertEquals(77777, $this->price($id), 'Kontrol gagal: harga tidak berubah. ' . $this->describeResponse($response));
        $this->assertEquals($before, $this->restockDetailSnapshot(), 'Detail restock lama ikut berubah');
    }

    // ================================================================ langkah 2: produk milik supplier lain

    public static function foreignWriteMethods(): array
    {
        return [
            'ubah harga' => ['patch'],
            'hapus'      => ['delete'],
        ];
    }

    #[DataProvider('foreignWriteMethods')]
    public function test_supplier_cannot_change_or_delete_another_suppliers_product(string $method): void
    {
        // Kontrol: A bisa mengubah dan menghapus produk miliknya lewat pola URL yang sama
        $own = $this->createProduct($this->supplierAId(), 'Produk Kontrol');
        $control = $method === 'patch'
            ? $this->asSupplierA()->patch("/supplier/products/{$own}", ['harga_satuan' => 11111])
            : $this->asSupplierA()->delete("/supplier/products/{$own}");

        $controlWorked = $method === 'patch' ? $this->price($own) === 11111.0 : ! $this->productExists($own);
        $this->assertTrue($controlWorked, 'Kontrol gagal: A tidak bisa mengubah atau menghapus produknya sendiri. ' . $this->describeResponse($control));

        // Target: produk supplier B
        $foreign = $this->createProduct($this->foreignSupplierId(), 'Produk Milik B', ['harga_satuan' => 10000]);

        $response = $method === 'patch'
            ? $this->asSupplierA()->patch("/supplier/products/{$foreign}", ['harga_satuan' => 1])
            : $this->asSupplierA()->delete("/supplier/products/{$foreign}");

        $this->assertContains($response->getStatusCode(), [403, 404], 'Produk supplier B tidak ditolak. ' . $this->describeResponse($response));
        $this->assertTrue($this->productExists($foreign), 'Produk supplier B terhapus');
        $this->assertEquals(10000, $this->price($foreign), 'Harga produk supplier B berubah');
    }

    // ================================================================ langkah 3: validasi harga

    public static function invalidPrices(): array
    {
        return [
            'nol'                  => [0],
            'negatif'              => [-1],
            'huruf'                => ['abc'],
            'kosong'               => [''],
            'desimal'              => ['1000.5'],
            'melebihi batas atas'  => [1000000000],
        ];
    }

    #[DataProvider('invalidPrices')]
    public function test_store_rejects_an_invalid_unit_price(mixed $price): void
    {
        $count = DB::table('bahan_baku')->count();

        $this->asSupplierA()
            ->post('/supplier/products', $this->productPayload(['harga_satuan' => $price]))
            ->assertSessionHasErrors('harga_satuan');

        $this->assertSame($count, DB::table('bahan_baku')->count());
    }

    #[DataProvider('invalidPrices')]
    public function test_update_rejects_an_invalid_unit_price(mixed $price): void
    {
        $id = $this->createProduct($this->supplierAId(), 'Produk Validasi', ['harga_satuan' => 10000]);

        $this->asSupplierA()
            ->patch("/supplier/products/{$id}", ['harga_satuan' => $price])
            ->assertSessionHasErrors('harga_satuan');

        $this->assertEquals(10000, $this->price($id));
    }

    public static function acceptedPrices(): array
    {
        return [
            'batas bawah' => [1],
            'batas atas'  => [999999999],
        ];
    }

    #[DataProvider('acceptedPrices')]
    public function test_store_accepts_unit_price_boundaries(int $price): void
    {
        $this->asSupplierA()
            ->post('/supplier/products', $this->productPayload(['harga_satuan' => $price]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('bahan_baku', ['nama_bahan' => 'Produk Uji Baru', 'harga_satuan' => $price]);
    }

    // ================================================================ tambah produk

    public function test_supplier_can_add_a_product_owned_by_them_with_zero_stock(): void
    {
        $response = $this->asSupplierA()->post('/supplier/products', $this->productPayload());

        $response->assertSessionHasNoErrors();

        $row = DB::table('bahan_baku')->where('nama_bahan', 'Produk Uji Baru')->first();
        $this->assertNotNull($row, 'Produk tidak tersimpan. ' . $this->describeResponse($response));
        $this->assertSame($this->supplierAId(), (int) $row->id_supplier);
        $this->assertEquals(0, $row->stok_saat_ini);
        $this->assertEquals(0, $row->stok_minimum);
        $this->assertEquals(5000, $row->harga_satuan);
        $this->assertStringContainsString('was added at Rp5.000', $this->messages());
    }

    // Pemilik produk ditentukan server, bukan dari isi form
    public function test_product_owner_and_stock_cannot_be_set_from_the_request(): void
    {
        $this->asSupplierA()->post('/supplier/products', $this->productPayload([
            'id_supplier' => $this->foreignSupplierId(),
            'stok_saat_ini' => 999,
        ]));

        $row = DB::table('bahan_baku')->where('nama_bahan', 'Produk Uji Baru')->first();
        $this->assertNotNull($row, 'Produk tidak tersimpan, test ini tidak bermakna');
        $this->assertSame($this->supplierAId(), (int) $row->id_supplier, 'Produk tersimpan atas nama supplier lain');
        $this->assertEquals(0, $row->stok_saat_ini, 'Stok awal bisa diatur dari form');
    }

    public function test_product_name_must_be_unique_per_supplier_only(): void
    {
        $this->createProduct($this->supplierAId(), 'Nama Kembar');
        $this->createProduct($this->foreignSupplierId(), 'Nama Milik B');

        // Nama yang sama pada supplier yang sama ditolak
        $this->asSupplierA()
            ->post('/supplier/products', $this->productPayload(['nama_bahan' => 'Nama Kembar']))
            ->assertSessionHasErrors('nama_bahan');

        // Nama yang sama dengan produk supplier lain diperbolehkan
        $this->asSupplierA()
            ->post('/supplier/products', $this->productPayload(['nama_bahan' => 'Nama Milik B']))
            ->assertSessionHasNoErrors();

        $this->assertSame(
            1,
            DB::table('bahan_baku')->where('nama_bahan', 'Nama Milik B')->where('id_supplier', $this->supplierAId())->count()
        );
    }

    public static function validUnits(): array
    {
        return [['liters'], ['kg'], ['pcs'], ['sheets'], ['packs']];
    }

    #[DataProvider('validUnits')]
    public function test_store_accepts_each_allowed_unit(string $unit): void
    {
        $this->asSupplierA()
            ->post('/supplier/products', $this->productPayload(['satuan' => $unit]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('bahan_baku', ['nama_bahan' => 'Produk Uji Baru', 'satuan' => $unit]);
    }

    public static function invalidUnits(): array
    {
        return [
            'tidak terdaftar'  => ['liter'],
            'satuan lain'      => ['gram'],
            'kosong'           => [''],
        ];
    }

    #[DataProvider('invalidUnits')]
    public function test_store_rejects_a_unit_outside_the_allowed_list(string $unit): void
    {
        $count = DB::table('bahan_baku')->count();

        $this->asSupplierA()
            ->post('/supplier/products', $this->productPayload(['satuan' => $unit]))
            ->assertSessionHasErrors('satuan');

        $this->assertSame($count, DB::table('bahan_baku')->count());
    }

    // ================================================================ langkah 4: hapus produk

    public function test_supplier_can_delete_an_unused_product(): void
    {
        $id = $this->createProduct($this->supplierAId(), 'Produk Tanpa Riwayat');

        $response = $this->asSupplierA()->delete("/supplier/products/{$id}");

        $this->assertFalse($this->productExists($id), 'Produk tanpa riwayat tidak terhapus. ' . $this->describeResponse($response));
        $this->assertStringContainsString('was deleted', $this->messages());
    }

    // Perilaku aktual yang dicatat: produk dengan riwayat restock tidak terhapus dan data lama tetap utuh
    public function test_product_used_by_a_restock_cannot_be_deleted(): void
    {
        $id = $this->usedProductId();
        $before = $this->restockDetailSnapshot();

        $response = $this->asSupplierA()->delete("/supplier/products/{$id}");

        $this->assertTrue($this->productExists($id), 'Produk dengan riwayat restock terhapus. ' . $this->describeResponse($response));
        $this->assertEquals($before, $this->restockDetailSnapshot(), 'Detail restock berubah');
        $this->assertStringContainsString('cannot be deleted', $this->messages());
    }

    public function test_product_with_stock_cannot_be_deleted(): void
    {
        $id = $this->createProduct($this->supplierAId(), 'Produk Bersaldo', ['stok_saat_ini' => 5]);

        $response = $this->asSupplierA()->delete("/supplier/products/{$id}");

        $this->assertTrue($this->productExists($id), 'Produk yang masih bersaldo terhapus. ' . $this->describeResponse($response));
        $this->assertStringContainsString('cannot be deleted', $this->messages());
    }

    // ================================================================ role lain

    public static function nonSupplierAccounts(): array
    {
        return [
            'owner' => ['owner@mamexpress.test'],
            'kasir' => ['kartiko@gmail.com'],
        ];
    }

    #[DataProvider('nonSupplierAccounts')]
    public function test_other_roles_cannot_use_supplier_product_routes(string $email): void
    {
        $id = $this->createProduct($this->supplierAId(), 'Produk Dilindungi', ['harga_satuan' => 10000]);
        $count = DB::table('bahan_baku')->count();

        $this->actingAs($this->userByEmail($email));

        $this->get('/supplier/products')->assertForbidden();
        $this->post('/supplier/products', $this->productPayload())->assertForbidden();
        $this->patch("/supplier/products/{$id}", ['harga_satuan' => 1])->assertForbidden();
        $this->delete("/supplier/products/{$id}")->assertForbidden();

        $this->assertSame($count, DB::table('bahan_baku')->count());
        $this->assertEquals(10000, $this->price($id));
    }

    public function test_guests_are_redirected_to_login_on_supplier_product_routes(): void
    {
        $this->get('/supplier/products')->assertRedirect('/login');
        $this->post('/supplier/products', $this->productPayload())->assertRedirect('/login');
    }
}