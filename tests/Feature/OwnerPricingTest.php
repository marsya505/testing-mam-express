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
 * SC-OWN-06: Service Pricing memengaruhi form kasir.
 * Aturan dari ServicePricingController: harga integer 0..1.000.000,
 * estimasi_hari 1..30, update mewajibkan semua field.
 */
class OwnerPricingTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();                              // blokir HTTP client keluar
        Queue::fake();                             // job WhatsApp tidak pernah dijalankan
        config(['whatsapp.gap_seconds' => 0]);     // hindari sleep antar pesan
    }

    // ================================================================ helper

    private function asOwner(): static
    {
        return $this->actingAs($this->userByEmail('owner@mamexpress.test'));
    }

    private function asCashier(): static
    {
        return $this->actingAs($this->userByEmail('kartiko@gmail.com'));
    }

    private function describeResponse(TestResponse $response): string
    {
        return 'HTTP ' . $response->getStatusCode()
            . ', redirect: ' . $response->headers->get('Location')
            . ', pesan: ' . implode(' | ', $this->sessionMessages());
    }

    /** Payload lengkap (update mewajibkan semua field); default = Laundry dengan harga 9.000. */
    private function servicePayload(array $overrides = []): array
    {
        return array_merge([
            'nama_layanan' => 'Laundry',
            'harga_per_kg' => 9000,
            'estimasi_hari' => 3,
            'status_aktif' => 1,
        ], $overrides);
    }

    /** Kasir membuat pesanan lewat form (payload sesuai OrderController::store). */
    private function placeOrder(array $overrides = []): TestResponse
    {
        return $this->asCashier()->post('/cashier/orders', array_merge([
            'whatsapp' => '081234567890',
            'customer_name' => 'Pelanggan Uji',
            'weight' => 2,
            'service' => 1,
            'payment' => 'cash_paid',
        ], $overrides));
    }

    /** Baris pesanan sebagai JSON, tidak bergantung nama kolom. */
    private function orderRows(): array
    {
        return DB::table('pesanan')->get()->map(fn ($row) => json_encode($row))->all();
    }

    private function newOrderRows(array $before): array
    {
        return array_values(array_diff($this->orderRows(), $before));
    }

    private function rowHasNumber(string $jsonRow, float $number): bool
    {
        foreach (json_decode($jsonRow, true) as $value) {
            if (is_numeric($value) && (float) $value === $number) {
                return true;
            }
        }

        return false;
    }

    /** Jumlah baris pivot freshener yang mencatat harga tertentu. */
    private function pivotCount(int $price): int
    {
        return DB::table('pesanan_tambahan')->where('harga_saat_ini', $price)->count();
    }

    private function priceSnapshot(): array
    {
        return [
            'jenis_layanan'    => DB::table('jenis_layanan')->get()->toArray(),
            'layanan_tambahan' => DB::table('layanan_tambahan')->get()->toArray(),
        ];
    }

    // ================================================================ data awal

    public function test_seeded_prices_match_the_test_plan(): void
    {
        $this->assertDatabaseHas('jenis_layanan', ['id_layanan' => 1, 'nama_layanan' => 'Laundry', 'harga_per_kg' => 8000]);
        $this->assertDatabaseHas('jenis_layanan', ['id_layanan' => 3, 'nama_layanan' => 'Just Iron', 'harga_per_kg' => 6000]);
        $this->assertDatabaseHas('layanan_tambahan', ['id_tambahan' => 1, 'nama_tambahan' => 'Premium air freshener', 'harga' => 5000]);
    }

    // ================================================================ langkah 1 dan 2

    public function test_new_price_applies_to_new_orders_only(): void
    {
        // Pesanan lama pada harga lama: 2 kg x 8.000 = 16.000
        $before = $this->orderRows();
        $first = $this->placeOrder();
        $firstRows = $this->newOrderRows($before);
        $this->assertCount(1, $firstRows, 'Pesanan pertama tidak tersimpan. ' . $this->describeResponse($first));
        $this->assertTrue($this->rowHasNumber($firstRows[0], 16000.0), 'Total pesanan lama bukan 16.000: ' . $firstRows[0]);

        // Langkah 1: ubah harga Laundry 8.000 -> 9.000
        $update = $this->asOwner()->patch('/owner/pricing/1', $this->servicePayload());
        $update->assertSessionHasNoErrors();
        $this->assertStringContainsString('has been applied to new orders', implode(' ', $this->sessionMessages()));
        $this->assertDatabaseHas('jenis_layanan', ['id_layanan' => 1, 'harga_per_kg' => 9000]);

        // Langkah 2: pesanan baru memakai harga baru: 2 kg x 9.000 = 18.000
        $beforeSecond = $this->orderRows();
        $second = $this->placeOrder();
        $secondRows = $this->newOrderRows($beforeSecond);
        $this->assertCount(1, $secondRows, 'Pesanan kedua tidak tersimpan. ' . $this->describeResponse($second));
        $this->assertTrue($this->rowHasNumber($secondRows[0], 18000.0), 'Total pesanan baru bukan 18.000: ' . $secondRows[0]);

        // Pesanan lama tidak ikut berubah
        $this->assertContains($firstRows[0], $this->orderRows());
    }

    // ================================================================ langkah 3

    public function test_freshener_price_change_applies_to_new_orders_only(): void
    {
        $oldPrice = $this->pivotCount(5000);

        $this->placeOrder(['freshener' => 1]);
        $this->assertSame($oldPrice + 1, $this->pivotCount(5000), 'Pesanan dengan freshener tidak tercatat di pesanan_tambahan');

        $response = $this->asOwner()->patch('/owner/pricing/additional', ['prices' => [1 => 7000]]);
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('layanan_tambahan', ['id_tambahan' => 1, 'harga' => 7000]);

        $newPrice = $this->pivotCount(7000);
        $this->placeOrder(['freshener' => 1]);

        $this->assertSame($newPrice + 1, $this->pivotCount(7000), 'Pesanan baru tidak memakai harga freshener baru');
        $this->assertSame($oldPrice + 1, $this->pivotCount(5000), 'Harga freshener pada pesanan lama ikut berubah');
    }

    // Observasi: id yang tidak ada dilewati diam-diam. Yang diuji di sini integritas datanya.
    public function test_additional_price_update_ignores_unknown_ids_without_creating_rows(): void
    {
        $count = DB::table('layanan_tambahan')->count();

        $this->asOwner()->patch('/owner/pricing/additional', ['prices' => [999 => 7000]]);

        $this->assertSame($count, DB::table('layanan_tambahan')->count());
        $this->assertDatabaseHas('layanan_tambahan', ['id_tambahan' => 1, 'harga' => 5000]);
    }

    // ================================================================ langkah 4

    public function test_new_service_appears_on_the_cashier_form_until_it_is_deactivated(): void
    {
        $store = $this->asOwner()->post('/owner/pricing', $this->servicePayload([
            'nama_layanan' => 'Layanan Uji Baru',
            'harga_per_kg' => 7000,
            'estimasi_hari' => 2,
        ]));

        $id = DB::table('jenis_layanan')->where('nama_layanan', 'Layanan Uji Baru')->value('id_layanan');
        $this->assertNotNull($id, 'Layanan baru tidak tersimpan. ' . $this->describeResponse($store));

        // Aktif: tampil di form kasir
        $this->asCashier()->get('/cashier/orders/create')->assertOk()->assertSee('Layanan Uji Baru');

        // Nonaktifkan
        $this->asOwner()->patch("/owner/pricing/{$id}", $this->servicePayload([
            'nama_layanan' => 'Layanan Uji Baru',
            'harga_per_kg' => 7000,
            'estimasi_hari' => 2,
            'status_aktif' => 0,
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('jenis_layanan', ['id_layanan' => $id, 'status_aktif' => 0]);

        // Nonaktif: hilang dari form kasir
        $this->asCashier()->get('/cashier/orders/create')->assertOk()->assertDontSee('Layanan Uji Baru');

        // Dan ditolak jika dikirim manual
        $before = $this->orderRows();
        $this->placeOrder(['service' => $id])->assertSessionHasErrors('service');
        $this->assertSame($before, $this->orderRows());
    }

    public function test_new_service_cannot_reuse_an_existing_name(): void
    {
        $count = DB::table('jenis_layanan')->count();

        $this->asOwner()
            ->post('/owner/pricing', $this->servicePayload(['nama_layanan' => 'Laundry']))
            ->assertSessionHasErrors('nama_layanan');

        $this->assertSame($count, DB::table('jenis_layanan')->count());
    }

    // ================================================================ langkah 5

    public static function invalidPrices(): array
    {
        return [
            'negatif'             => [-1],
            'huruf'               => ['abc'],
            'kosong'              => [''],
            'melebihi batas atas' => [1000001],
            'desimal'             => ['8000.5'],
        ];
    }

    #[DataProvider('invalidPrices')]
    public function test_update_rejects_an_invalid_service_price(mixed $price): void
    {
        $this->asOwner()
            ->patch('/owner/pricing/1', $this->servicePayload(['harga_per_kg' => $price]))
            ->assertSessionHasErrors('harga_per_kg');

        $this->assertDatabaseHas('jenis_layanan', ['id_layanan' => 1, 'harga_per_kg' => 8000]);
    }

    #[DataProvider('invalidPrices')]
    public function test_store_rejects_an_invalid_service_price(mixed $price): void
    {
        $count = DB::table('jenis_layanan')->count();

        $this->asOwner()
            ->post('/owner/pricing', $this->servicePayload(['nama_layanan' => 'Layanan Uji Harga', 'harga_per_kg' => $price]))
            ->assertSessionHasErrors('harga_per_kg');

        $this->assertSame($count, DB::table('jenis_layanan')->count());
    }

    public function test_service_price_accepts_the_upper_boundary(): void
    {
        $this->asOwner()
            ->patch('/owner/pricing/1', $this->servicePayload(['harga_per_kg' => 1000000]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('jenis_layanan', ['id_layanan' => 1, 'harga_per_kg' => 1000000]);
    }

    /*
     * PERBEDAAN DOKUMEN vs KODE: SC-OWN-06 langkah 5 meminta harga 0 ditolak,
     * tetapi ServicePricingController memakai min:0 (0 diterima).
     * Test ini diperkirakan MERAH. Jangan dilonggarkan: tim harus memutuskan.
     *  - 0 memang tidak boleh -> ubah min:0 jadi min:1 di rules() dan updateAdditional().
     *  - 0 boleh (mis. layanan promo) -> ubah dokumen dan test ini jadi assertSessionHasNoErrors().
     */
    public function test_zero_service_price_is_rejected(): void
    {
        $this->asOwner()
            ->patch('/owner/pricing/1', $this->servicePayload(['harga_per_kg' => 0]))
            ->assertSessionHasErrors('harga_per_kg');
    }

    public static function invalidAdditionalPrices(): array
    {
        return [
            'negatif'             => [-1],
            'huruf'               => ['abc'],
            'melebihi batas atas' => [1000001],
        ];
    }

    #[DataProvider('invalidAdditionalPrices')]
    public function test_additional_price_rejects_invalid_values(mixed $price): void
    {
        $this->asOwner()
            ->patch('/owner/pricing/additional', ['prices' => [1 => $price]])
            ->assertSessionHasErrors('prices.1');

        $this->assertDatabaseHas('layanan_tambahan', ['id_tambahan' => 1, 'harga' => 5000]);
    }

    public static function estimasiBoundaries(): array
    {
        return [
            '0 ditolak'   => [0, false],
            '1 diterima'  => [1, true],
            '30 diterima' => [30, true],
            '31 ditolak'  => [31, false],
        ];
    }

    #[DataProvider('estimasiBoundaries')]
    public function test_estimated_days_boundaries(int $days, bool $accepted): void
    {
        $response = $this->asOwner()
            ->patch('/owner/pricing/1', $this->servicePayload(['estimasi_hari' => $days]));

        $accepted
            ? $response->assertSessionHasNoErrors()
            : $response->assertSessionHasErrors('estimasi_hari');
    }

    // ================================================================ keamanan

    public static function protectedPricingRoutes(): array
    {
        return [
            'tambah layanan'   => ['post', '/owner/pricing'],
            'ubah layanan'     => ['patch', '/owner/pricing/1'],
            'ubah freshener'   => ['patch', '/owner/pricing/additional'],
        ];
    }

    #[DataProvider('protectedPricingRoutes')]
    public function test_cashier_cannot_use_pricing_routes(string $method, string $url): void
    {
        $before = $this->priceSnapshot();

        $this->asCashier()
            ->{$method}($url, $this->servicePayload(['nama_layanan' => 'Layanan Dilarang']) + ['prices' => [1 => 1]])
            ->assertForbidden();

        $this->assertEquals($before, $this->priceSnapshot());
    }

    #[DataProvider('protectedPricingRoutes')]
    public function test_guest_cannot_use_pricing_routes(string $method, string $url): void
    {
        $before = $this->priceSnapshot();

        $this->{$method}($url, $this->servicePayload() + ['prices' => [1 => 1]])
            ->assertRedirect('/login');

        $this->assertEquals($before, $this->priceSnapshot());
    }

    // ================================================================ ID tidak valid
    // Catatan: di SQLite, ID huruf menghasilkan 404. Di PostgreSQL bisa berbeda (error query),
    // jadi cek manual satu kali pada aplikasi yang memakai PostgreSQL.

    public static function unknownServiceIds(): array
    {
        return [
            'huruf'     => ['abc'],
            'tidak ada' => ['999999'],
        ];
    }

    #[DataProvider('unknownServiceIds')]
    public function test_unknown_service_id_returns_404(string $id): void
    {
        $this->asOwner()
            ->patch("/owner/pricing/{$id}", $this->servicePayload())
            ->assertNotFound();
    }
}