<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * SC-OWN-01: dashboard dan laporan. Angka di tampilan dan isi berkas ekspor belum diuji.
 */
class OwnerDashboardTest extends TestCase
{
    use RefreshDatabase, InteractsWithAuth;

    private function asOwner(): static
    {
        return $this->actingAs($this->userByEmail('owner@mamexpress.test'));
    }

    public static function pages(): array
    {
        return [
            'dashboard'        => ['/owner/dashboard'],
            'laporan'          => ['/owner/reports'],
            'versi cetak'      => ['/owner/reports/print'],
        ];
    }

    public static function exports(): array
    {
        return [
            'ekspor dashboard' => ['/owner/dashboard/export'],
            'ekspor laporan'   => ['/owner/reports/export'],
        ];
    }

    public static function allOwnerUrls(): array
    {
        return self::pages() + self::exports();
    }

    // Langkah 1 dan 4
    #[DataProvider('pages')]
    public function test_owner_can_open_the_page(string $url): void
    {
        $response = $this->asOwner()->get($url);

        $this->assertSame(200, $response->getStatusCode(), "GET {$url} bukan 200");
    }

    // Langkah 3: berkas terunduh
    #[DataProvider('exports')]
    public function test_export_downloads_a_file(string $url): void
    {
        $response = $this->asOwner()->get($url);

        $this->assertSame(200, $response->getStatusCode(), "GET {$url} bukan 200");

        $disposition = strtolower((string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString(
            'attachment',
            $disposition,
            "{$url} tidak mengirim berkas unduhan. Content-Type: " . $response->headers->get('Content-Type')
        );
    }

    #[DataProvider('allOwnerUrls')]
    public function test_non_owner_cannot_open_dashboard_or_reports(string $url): void
    {
        foreach (['aroma@mamexpress.test', 'kartiko@gmail.com'] as $email) {
            $this->actingAs($this->userByEmail($email))->get($url)->assertForbidden();
        }
    }

    #[DataProvider('allOwnerUrls')]
    public function test_guests_are_redirected_to_login_on_dashboard_and_reports(string $url): void
    {
        $this->get($url)->assertRedirect('/login');
    }
}