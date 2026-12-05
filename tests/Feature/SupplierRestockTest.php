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
 * SC-SUP-01 (IDOR) dan SC-SUP-03 (data pengiriman).
 * Setiap langkah negatif didahului test kontrol pada restock milik supplier A.
 */
class SupplierRestockTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    // Milik CV Kemasan Jaya (supplier B) menurut dokumen
    private const FOREIGN_CODE = 'RST-261002-017';

    /** Kolom yang dipakai {order} di URL: id_restock atau kode_restock (ditentukan saat test berjalan). */
    private ?string $keyColumn = null;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();                              // blokir HTTP keluar
        Queue::fake();                             // notifikasi WhatsApp tidak dijalankan
        config(['whatsapp.gap_seconds' => 0]);
    }

    // ================================================================ helper

    private function asSupplierA(): static
    {
        return $this->actingAs($this->userByEmail('aroma@mamexpress.test'));
    }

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

    private function supplierIdOf(string $email): int
    {
        $id = DB::table('supplier')
            ->where('id_user', $this->userByEmail($email)->getKey())
            ->value('id_supplier');

        $this->assertNotNull($id, "Akun {$email} tidak punya baris di tabel supplier");

        return (int) $id;
    }

    /** Restock milik supplier A (dari seeder). */
    private function ownOrder(): object
    {
        $row = DB::table('pemesanan_restock')
            ->where('id_supplier', $this->supplierIdOf('aroma@mamexpress.test'))
            ->orderBy('id_restock')
            ->first();

        $this->assertNotNull($row, 'Seeder tidak punya restock untuk supplier A (aroma@mamexpress.test)');

        return $row;
    }

    /** Restock milik supplier lain (CV Kemasan Jaya). */
    private function foreignOrder(): object
    {
        $row = DB::table('pemesanan_restock')->where('kode_restock', self::FOREIGN_CODE)->first();

        $this->assertNotNull($row, 'Seeder tidak memuat ' . self::FOREIGN_CODE);
        $this->assertNotSame(
            $this->supplierIdOf('aroma@mamexpress.test'),
            (int) $row->id_supplier,
            self::FOREIGN_CODE . ' ternyata milik supplier A'
        );

        return $row;
    }

    private function setStatus(object $row, string $status): void
    {
        $values = ['status' => $status];

        // Restock yang sudah dikonfirmasi punya tanggal konfirmasi; aturan shipped_at membandingkannya
        $values['tanggal_dikonfirmasi'] = $status === 'diajukan' ? null : now()->subDay();

        DB::table('pemesanan_restock')->where('id_restock', $row->id_restock)->update($values);
    }

    private function statusOf(object $row): string
    {
        return (string) DB::table('pemesanan_restock')->where('id_restock', $row->id_restock)->value('status');
    }

    /**
     * Nilai {order} untuk sebuah restock. Kolomnya ditentukan dari restock milik A,
     * yang pasti boleh dibuka A: itu sekaligus kontrol bahwa URL-nya benar.
     */
    private function key(object $row): string
    {
        if ($this->keyColumn === null) {
            $own = $this->ownOrder();

            foreach (['id_restock', 'kode_restock'] as $column) {
                $status = $this->asSupplierA()->get('/supplier/restock/' . $own->{$column})->getStatusCode();
                if ($status === 200) {
                    $this->keyColumn = $column;
                    break;
                }
            }

            $this->assertNotNull(
                $this->keyColumn,
                'Supplier A tidak bisa membuka restock miliknya lewat id_restock maupun kode_restock (kontrol URL gagal)'
            );
        }

        return (string) $row->{$this->keyColumn};
    }

    /** Sesuai RestockOrderController::confirm */
    private function confirmPayload(): array
    {
        return [
            'estimated_delivery' => now()->addDays(2)->format('Y-m-d'),
            'confirmation_note' => 'Siap dikirim',
            'agree' => 1,
        ];
    }

    /** Sesuai ShipmentController::update */
    private function shipmentPayload(): array
    {
        return [
            'carrier' => 'JNE',
            'courier_name' => 'Budi Kurir',
            'courier_phone' => '081255550001',
            'tracking_number' => 'RESI-UJI-0001',
            'shipped_at' => now()->format('Y-m-d H:i'),     // setelah tanggal konfirmasi (kemarin)
            'estimated_arrival' => now()->addDays(3)->format('Y-m-d'),
            'shipping_note' => 'Hati-hati',
            'handed_over' => 1,
        ];
    }

    // ================================================================ data awal

    public function test_seed_has_restocks_for_both_suppliers(): void
    {
        $this->ownOrder();
        $this->foreignOrder();

        $this->addToAssertionCount(1);
    }

    // ================================================================ SC-SUP-01 langkah 1

    public function test_supplier_list_does_not_show_another_suppliers_restock(): void
    {
        $html = $this->asSupplierA()->get('/supplier/restock')->assertOk()->getContent();

        // Kontrol: daftar tidak kosong, jadi test ini bermakna
        $this->assertMatchesRegularExpression(
            '/RST-\d{6}-\d{3}/',
            $html,
            'Daftar supplier A tidak menampilkan satu pun kode restock'
        );

        $this->assertStringNotContainsString(self::FOREIGN_CODE, $html);
    }

    // ================================================================ SC-SUP-01 langkah 2

    public function test_supplier_cannot_open_another_suppliers_restock(): void
    {
        $foreign = $this->foreignOrder();

        $response = $this->asSupplierA()->get('/supplier/restock/' . $this->key($foreign));

        $this->assertContains(
            $response->getStatusCode(),
            [403, 404],
            'Supplier A bisa membuka restock supplier B. ' . $this->describeResponse($response)
        );
        $this->assertStringNotContainsString(self::FOREIGN_CODE, $response->getContent());
    }

    // ================================================================ SC-SUP-01 langkah 3

    public function test_supplier_cannot_confirm_another_suppliers_restock(): void
    {
        // Kontrol: A bisa mengonfirmasi restock miliknya sendiri
        $own = $this->ownOrder();
        $this->setStatus($own, 'diajukan');
        $control = $this->asSupplierA()->patch('/supplier/restock/' . $this->key($own) . '/confirm', $this->confirmPayload());
        $this->assertSame(
            'dikonfirmasi',
            $this->statusOf($own),
            'Kontrol gagal: A tidak bisa mengonfirmasi restock miliknya (cek payload confirm). ' . $this->describeResponse($control)
        );

        // Target: restock supplier B berstatus diajukan
        $foreign = $this->foreignOrder();
        $this->setStatus($foreign, 'diajukan');

        $response = $this->asSupplierA()->patch('/supplier/restock/' . $this->key($foreign) . '/confirm', $this->confirmPayload());

        $this->assertSame(
            'diajukan',
            $this->statusOf($foreign),
            'Supplier A berhasil mengonfirmasi restock supplier B. ' . $this->describeResponse($response)
        );
    }

    // ================================================================ SC-SUP-01 langkah 4

    public function test_supplier_cannot_open_another_suppliers_shipment_form(): void
    {
        // Kontrol: form pengiriman milik A terbuka
        $own = $this->ownOrder();
        $this->setStatus($own, 'dikonfirmasi');
        $this->asSupplierA()->get('/supplier/shipments/' . $this->key($own))->assertOk();

        // Target: restock B berstatus dikonfirmasi
        $foreign = $this->foreignOrder();
        $this->setStatus($foreign, 'dikonfirmasi');

        $response = $this->asSupplierA()->get('/supplier/shipments/' . $this->key($foreign));

        $this->assertContains(
            $response->getStatusCode(),
            [403, 404],
            'Supplier A bisa membuka form pengiriman supplier B. ' . $this->describeResponse($response)
        );
        $this->assertStringNotContainsString(self::FOREIGN_CODE, $response->getContent());
    }

    public function test_supplier_cannot_update_another_suppliers_shipment(): void
    {
        // Kontrol: payload pengiriman sah pada restock milik A
        $own = $this->ownOrder();
        $this->setStatus($own, 'dikonfirmasi');
        $control = $this->asSupplierA()->patch('/supplier/shipments/' . $this->key($own), $this->shipmentPayload());
        $this->assertSame(
            'dikirim',
            $this->statusOf($own),
            'Kontrol gagal: pengiriman milik A tidak tersimpan (cek payload). ' . $this->describeResponse($control)
        );

        // Target
        $foreign = $this->foreignOrder();
        $this->setStatus($foreign, 'dikonfirmasi');

        $response = $this->asSupplierA()->patch('/supplier/shipments/' . $this->key($foreign), $this->shipmentPayload());

        $this->assertSame(
            'dikonfirmasi',
            $this->statusOf($foreign),
            'Supplier A berhasil mengisi pengiriman restock supplier B. ' . $this->describeResponse($response)
        );
    }

    // ================================================================ SC-SUP-03 langkah 1

    public function test_shipping_form_opens_for_a_confirmed_restock(): void
    {
        $own = $this->ownOrder();
        $this->setStatus($own, 'dikonfirmasi');

        $this->asSupplierA()->get('/supplier/shipments/' . $this->key($own))->assertOk();
    }

    // ================================================================ SC-SUP-03 langkah 2

    public function test_shipping_data_saves_and_sets_status_to_shipped(): void
    {
        $own = $this->ownOrder();
        $this->setStatus($own, 'dikonfirmasi');

        $response = $this->asSupplierA()->patch('/supplier/shipments/' . $this->key($own), $this->shipmentPayload());

        $row = DB::table('pemesanan_restock')->where('id_restock', $own->id_restock)->first();
        $context = $this->describeResponse($response);

        $this->assertSame('dikirim', $row->status, 'Status tidak menjadi dikirim. ' . $context);
        $this->assertSame('JNE', $row->ekspedisi, $context);
        $this->assertSame('Budi Kurir', $row->nama_kurir, $context);
        $this->assertSame('081255550001', $row->kontak_kurir, $context);
        $this->assertSame('RESI-UJI-0001', $row->nomor_resi, $context);
        $this->assertNotNull($row->estimasi_tiba, $context);
    }

    // Terpisah dari test penyimpanan: kalau gagal, penyebabnya tampilan di sisi owner, bukan penyimpanan
public function test_shipping_data_is_visible_to_the_owner(): void
{
    $own = $this->ownOrder();
    $this->setStatus($own, 'dikonfirmasi');
    $this->asSupplierA()->patch('/supplier/shipments/' . $this->key($own), $this->shipmentPayload());
    $this->assertSame('dikirim', $this->statusOf($own), 'Pengiriman tidak tersimpan, test tampilan owner tidak bermakna');

    // Pilih restock yang benar lewat ?order=<kode>
    $html = $this->asOwner()
        ->get('/owner/restock?order=' . $own->kode_restock)
        ->assertOk()
        ->getContent();

    // Kontrol: panel rincian memang menampilkan restock ini
    $this->assertMatchesRegularExpression(
        '/Application Details<\/h2>\s*<p[^>]*>\s*' . preg_quote($own->kode_restock, '/') . '/',
        $html,
        'Panel rincian tidak menampilkan restock ' . $own->kode_restock . ', test ini belum bermakna'
    );

    // Data pengiriman yang diisi supplier
    $missing = collect([
        'RESI-UJI-0001' => 'nomor resi',
        'Budi Kurir'    => 'nama kurir',
        '081255550001'  => 'kontak kurir',
        'JNE'           => 'ekspedisi',
    ])->reject(fn ($label, $needle) => str_contains($html, $needle))->values()->all();

    $this->assertSame([], $missing, 'Panel rincian owner tidak menampilkan: ' . implode(', ', $missing));
}

    // ================================================================ SC-SUP-03 langkah 3

    public static function invalidShipmentStates(): array
    {
        return [
            'belum dikonfirmasi' => ['diajukan'],
            'sudah diterima'     => ['diterima'],
        ];
    }

    // Perilaku yang diharapkan: ditolak, karena melompat status.
    // Kalau merah di assertion pertama, itu temuan nyata (catat perilaku aktual).
    #[DataProvider('invalidShipmentStates')]
    public function test_shipment_cannot_skip_the_status_flow(string $state): void
    {
        $own = $this->ownOrder();
        $url = '/supplier/shipments/' . $this->key($own);

        $this->setStatus($own, $state);
        $response = $this->asSupplierA()->patch($url, $this->shipmentPayload());

        $this->assertSame(
            $state,
            $this->statusOf($own),
            "Pengiriman berhasil diisi pada restock berstatus {$state}. " . $this->describeResponse($response)
        );

        // Kontrol: payload yang sama diterima pada restock berstatus dikonfirmasi
        $this->setStatus($own, 'dikonfirmasi');
        $control = $this->asSupplierA()->patch($url, $this->shipmentPayload());
        $this->assertSame(
            'dikirim',
            $this->statusOf($own),
            'Kontrol gagal: payload tidak diterima pada status dikonfirmasi, jadi penolakan di atas belum bermakna. '
                . $this->describeResponse($control)
        );
    }
}