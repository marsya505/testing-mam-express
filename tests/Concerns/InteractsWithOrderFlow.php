<?php

namespace Tests\Concerns;

use App\Http\Controllers\Processing\ProcessingController;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

/**
 * Helper bersama untuk tes E2E: alur pesanan kasir -> petugas Processing.
 * Dipakai bersama InteractsWithAuth.
 */
trait InteractsWithOrderFlow
{
    /** Blokir semua efek luar: HTTP, antrean, job, dan WhatsApp. Panggil di setUp(). */
    protected function fakeExternalServices(): void
    {
        Http::fake();
        Queue::fake();
        Bus::fake();
        config(['whatsapp.gap_seconds' => 0]);

        // Tipe "status_pelanggan" ditolak CHECK sqlite (lihat IntegrationIntTest), jadi dipalsukan
        $this->partialMock(WhatsAppService::class, function (MockInterface $mock) {
            $mock->shouldReceive('sendStatusUpdate')->andReturnNull();
        });
    }

    protected function kasir(): User
    {
        return $this->userByEmail('kartiko@gmail.com');
    }

    protected function owner(): User
    {
        return $this->userByEmail('owner@mamexpress.test');
    }

    /** Petugas aktif dibuat lewat /register, jadi harus sebagai tamu (keluar dari sesi sebelumnya). */
    protected function createStaffAsGuest(): User
    {
        $this->app['auth']->forgetGuards();

        return $this->createActiveProcessingStaff();
    }

    /** Kasir membuat pesanan lewat form New Order (payload sama dengan CashierKsrTest). */
    protected function placeOrderViaForm(array $override = []): Order
    {
        $this->actingAs($this->kasir())
            ->post('/cashier/orders', array_merge([
                'whatsapp'      => '081234567890',
                'customer_name' => 'Budi E2E',
                'weight'        => '3',
                'service'       => (int) Service::where('nama_layanan', 'Laundry')->value('id_layanan'),
                'payment'       => 'cash_paid',
            ], $override))
            ->assertRedirect(route('cashier.orders.success'));

        return Order::orderByDesc('id_pesanan')->firstOrFail();
    }

    /** Request sebagai petugas dengan shift SUDAH dimulai (sama dengan ProcessingPrcTest::onShift). */
    protected function onShiftAs(User $petugas): static
    {
        return $this->actingAs($petugas)
            ->withSession([ProcessingController::SHIFT_KEY => now()->toIso8601String()]);
    }

    /** Petugas memajukan satu tahap status lewat Work Session. */
    protected function advanceOrder(User $petugas, Order $order, string $from): void
    {
        $this->onShiftAs($petugas)
            ->postJson('/processing/work-session/update-status', [
                'order_id' => $order->kode_pesanan,
                'from'     => $from,
            ])
            ->assertOk();
    }

    /** antre_cuci -> diproses -> dikemas_siap_diambil. */
    protected function advanceToPacked(User $petugas, Order $order): void
    {
        $this->advanceOrder($petugas, $order, 'antre_cuci');
        $this->advanceOrder($petugas, $order, 'diproses');

        $this->assertSame(Order::STATUS_PACKED, $order->fresh()->status);
    }
}