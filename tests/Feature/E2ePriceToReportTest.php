<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\InteractsWithAuth;
use Tests\Concerns\InteractsWithOrderFlow;
use Tests\TestCase;

/**
 * SC-E2E-03: perubahan harga sampai masuk laporan.
 * Owner ubah harga Laundry 8.000 -> 9.000 -> kasir buat pesanan 2 kg (Rp18.000) -> petugas proses
 * -> kasir tandai diambil -> owner membuka dan mengekspor laporan.
 *
 * Jalankan: php artisan test tests/Feature/E2ePriceToReportTest.php
 */
class E2ePriceToReportTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth, InteractsWithOrderFlow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeExternalServices();
    }

    /** Payload lengkap Service Pricing (sama dengan OwnerPricingTest). */
    private function servicePayload(array $overrides = []): array
    {
        return array_merge([
            'nama_layanan'  => 'Laundry',
            'harga_per_kg'  => 9000,
            'estimasi_hari' => 3,
            'status_aktif'  => 1,
        ], $overrides);
    }

    private function revenueDone(): float
    {
        return (float) Order::where('status', Order::STATUS_DONE)->sum('total_harga');
    }

    private function rowOf(Order $order): string
    {
        return json_encode(DB::table('pesanan')->where('id_pesanan', $order->id_pesanan)->first());
    }

    /** Isi mentah respons unduhan, apa pun bentuknya (stream, file, atau biasa). */
    private function downloadBody($response): string
    {
        $base = $response->baseResponse;

        if ($base instanceof StreamedResponse) {
            return (string) $response->streamedContent();
        }
        if ($base instanceof BinaryFileResponse) {
            return (string) file_get_contents($base->getFile()->getPathname());
        }

        return (string) $response->getContent();
    }

    private function containsAmount(string $text, int $amount): bool
    {
        $dot = number_format($amount, 0, ',', '.');
        $comma = number_format($amount, 0, '.', ',');

        return str_contains($text, $dot) || str_contains($text, $comma) || str_contains($text, (string) $amount);
    }

    public function test_e2e03_perubahan_harga_sampai_masuk_laporan(): void
    {
        // ---- Prasyarat: pesanan lama pada harga lama (2 kg x 8.000 = 16.000), angka awal laporan dicatat
        $lama = $this->placeOrderViaForm(['weight' => '2', 'customer_name' => 'Pelanggan Lama']);
        $this->assertEquals(16000.0, $lama->total_harga);
        $barisLama = $this->rowOf($lama);

        $omzetAwal = $this->revenueDone();
        $laporanAwal = $this->actingAs($this->owner())->get('/owner/reports')->assertOk()->getContent();

        // ---- Langkah 1: owner mengubah harga Laundry ke 9.000
        $this->actingAs($this->owner())
            ->patch('/owner/pricing/1', $this->servicePayload())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('jenis_layanan', ['id_layanan' => 1, 'harga_per_kg' => 9000]);

        // ---- Langkah 2: kasir membuat pesanan 2 kg, total Rp18.000
        $baru = $this->placeOrderViaForm(['weight' => '2', 'customer_name' => 'Pelanggan Baru']);
        $this->assertEquals(18000.0, $baru->total_harga);

        // ---- Langkah 3: petugas memproses sampai siap diambil
        $petugas = $this->createStaffAsGuest();
        $this->advanceToPacked($petugas, $baru);

        // ---- Langkah 4: kasir menandai diambil
        $kode = $baru->kode_pesanan;
        $this->actingAs($this->kasir())
            ->post("/cashier/orders/{$kode}/complete", ['from' => 'dikemas_siap_diambil'])
            ->assertSessionHas('status', "Order {$kode} marked as picked up.");

        $this->assertSame(Order::STATUS_DONE, $baru->fresh()->status);
        $this->assertNotNull($baru->fresh()->waktu_selesai);

        // ---- Langkah 5: owner membuka dan mengekspor laporan
        // Pendapatan naik tepat 18.000 (dari pesanan baru saja)
        $this->assertEqualsWithDelta($omzetAwal + 18000, $this->revenueDone(), 0.01);

        // Pesanan lama tidak berubah setelah harga naik
        $this->assertSame($barisLama, $this->rowOf($lama->fresh()), 'Pesanan lama ikut berubah setelah harga naik');
        $this->assertEquals(16000.0, $lama->fresh()->total_harga);

        // Laporan di layar berubah dan memuat Rp18.000. SESUAIKAN format angka/periode laporan kalau merah.
        $laporan = $this->actingAs($this->owner())->get('/owner/reports')->assertOk()->getContent();
        $this->assertNotSame($laporanAwal, $laporan, 'Laporan tidak berubah setelah pesanan selesai');
        $this->assertTrue($this->containsAmount($laporan, 18000), 'Laporan tidak memuat Rp18.000');

        // Ekspor: terunduh, dan (kalau berformat teks/CSV) isinya sama dengan tampilan
        $ekspor = $this->actingAs($this->owner())->get('/owner/reports/export');
        $ekspor->assertOk();

        $this->assertStringContainsString('attachment', strtolower((string) $ekspor->headers->get('Content-Disposition')));

        $tipe = strtolower((string) $ekspor->headers->get('Content-Type'));
        if (str_contains($tipe, 'csv') || str_contains($tipe, 'text')) {
            $this->assertTrue(
                $this->containsAmount($this->downloadBody($ekspor), 18000),
                'Berkas ekspor tidak memuat Rp18.000 padahal tampilan memuatnya'
            );
        }
    }
}