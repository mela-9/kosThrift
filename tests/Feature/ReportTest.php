<?php

namespace Tests\Feature;

use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\Product;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        return Product::factory()->create();
    }

    public function test_guest_cannot_report_a_product(): void
    {
        $product = $this->product();

        $this->post("/produk/{$product->slug}/laporan", ['reason' => 'fraud'])
            ->assertRedirect('/login');

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_user_can_report_a_product(): void
    {
        $product = $this->product();
        $reporter = User::factory()->create();

        $this->actingAs($reporter)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'fraud', 'detail' => 'Minta transfer di luar aplikasi'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reports', [
            'reporter_id' => $reporter->id,
            'product_id' => $product->id,
            'reason' => ReportReason::Fraud->value,
            'status' => ReportStatus::Pending->value,
        ]);
    }

    public function test_reason_is_required_and_must_be_known(): void
    {
        $product = $this->product();
        $reporter = User::factory()->create();

        $this->actingAs($reporter)
            ->post("/produk/{$product->slug}/laporan", [])
            ->assertSessionHasErrors('reason');

        $this->actingAs($reporter)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'tidak-ada'])
            ->assertSessionHasErrors('reason');

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_other_reason_requires_a_description(): void
    {
        $product = $this->product();
        $reporter = User::factory()->create();

        $this->actingAs($reporter)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'other'])
            ->assertSessionHasErrors('detail');

        $this->actingAs($reporter)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'other', 'detail' => 'Barang ini bukan milik penjual'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('reports', 1);
    }

    public function test_seller_cannot_report_own_product(): void
    {
        $product = $this->product();

        $this->actingAs($product->seller)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'spam'])
            ->assertSessionHasErrors('reason');

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_same_user_cannot_file_a_second_pending_report_for_the_same_product(): void
    {
        $product = $this->product();
        $reporter = User::factory()->create();

        $this->actingAs($reporter)->post("/produk/{$product->slug}/laporan", ['reason' => 'spam']);
        $this->actingAs($reporter)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'fraud'])
            ->assertSessionHasErrors('reason');

        $this->assertDatabaseCount('reports', 1);
    }

    public function test_user_can_report_again_after_the_previous_report_was_handled(): void
    {
        $product = $this->product();
        $reporter = User::factory()->create();

        Report::create([
            'reporter_id' => $reporter->id,
            'product_id' => $product->id,
            'reason' => ReportReason::Spam,
            'status' => ReportStatus::Dismissed,
        ]);

        $this->actingAs($reporter)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'fraud'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('reports', 2);
    }

    public function test_two_different_users_can_report_the_same_product(): void
    {
        $product = $this->product();

        $this->actingAs(User::factory()->create())->post("/produk/{$product->slug}/laporan", ['reason' => 'spam']);
        $this->actingAs(User::factory()->create())->post("/produk/{$product->slug}/laporan", ['reason' => 'spam']);

        $this->assertDatabaseCount('reports', 2);
    }

    public function test_admin_cannot_file_reports(): void
    {
        $product = $this->product();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post("/produk/{$product->slug}/laporan", ['reason' => 'spam'])
            ->assertRedirect('/admin');

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_product_page_exposes_reasons_and_report_state(): void
    {
        $product = $this->product();
        $reporter = User::factory()->create();

        $this->actingAs($reporter)
            ->get("/produk/{$product->slug}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Show')
                ->where('product.has_reported', false)
                ->has('report_reasons', count(ReportReason::cases()))
                ->where('report_reasons.0.value', 'fraud'));

        $this->actingAs($reporter)->post("/produk/{$product->slug}/laporan", ['reason' => 'spam']);

        $this->actingAs($reporter)
            ->get("/produk/{$product->slug}")
            ->assertInertia(fn (Assert $page) => $page->where('product.has_reported', true));
    }

    public function test_product_page_still_works_for_guests(): void
    {
        $product = $this->product();

        $this->get("/produk/{$product->slug}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('product.has_reported', false));
    }
}
