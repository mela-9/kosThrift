<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ProductStatus;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminModerationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function report(?Product $product = null, ?User $reporter = null, array $attributes = []): Report
    {
        return Report::create(array_merge([
            'reporter_id' => ($reporter ?? User::factory()->create())->id,
            'product_id' => ($product ?? Product::factory()->create())->id,
            'reason' => ReportReason::Fraud,
            'status' => ReportStatus::Pending,
        ], $attributes));
    }

    private function order(array $attributes = []): Order
    {
        return Order::create(array_merge([
            'code' => 'KT-'.strtoupper(fake()->unique()->lexify('??????')),
            'buyer_id' => User::factory()->create()->id,
            'seller_id' => User::factory()->create()->id,
            'status' => OrderStatus::Pending,
            'payment_method' => PaymentMethod::Transfer,
            'total' => 150000,
        ], $attributes));
    }

    // ---------- Akses ----------

    public function test_regular_users_and_guests_cannot_open_admin_pages(): void
    {
        $user = User::factory()->create();
        $urls = ['/admin/laporan', '/admin/pesanan', '/admin/pengguna'];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect('/login');
        }

        foreach ($urls as $url) {
            $this->actingAs($user)->get($url)->assertNotFound();
        }

        $this->actingAs($user)->post('/admin/pengguna/'.$user->id.'/blokir', ['reason' => 'tes tes'])->assertNotFound();
        $this->actingAs($user)->post('/admin/laporan/1/turunkan')->assertNotFound();
    }

    // ---------- Laporan ----------

    public function test_admin_sees_pending_reports_by_default(): void
    {
        $pending = $this->report();
        $this->report(attributes: ['status' => ReportStatus::Dismissed]);

        $this->actingAs($this->admin())
            ->get('/admin/laporan')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Reports/Index')
                ->where('filters.status', 'pending')
                ->has('reports.data', 1)
                ->where('reports.data.0.id', $pending->id)
                ->where('reports.data.0.reason_label', 'Penipuan'));
    }

    public function test_reports_can_be_filtered_by_status(): void
    {
        $this->report();
        $this->report(attributes: ['status' => ReportStatus::Dismissed]);
        $this->report(attributes: ['status' => ReportStatus::Resolved]);

        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/laporan?status=all')
            ->assertInertia(fn (Assert $page) => $page->has('reports.data', 3));
        $this->actingAs($admin)->get('/admin/laporan?status=dismissed')
            ->assertInertia(fn (Assert $page) => $page->has('reports.data', 1));
        $this->actingAs($admin)->get('/admin/laporan?status=ngawur')
            ->assertSessionHasErrors('status');
    }

    public function test_report_list_shows_how_many_reports_wait_for_the_same_product(): void
    {
        $product = Product::factory()->create();
        $this->report($product);
        $this->report($product);

        $this->actingAs($this->admin())
            ->get('/admin/laporan')
            ->assertInertia(fn (Assert $page) => $page->where('reports.data.0.pending_for_product', 2));
    }

    public function test_taking_down_a_reported_product_hides_it_and_resolves_all_its_pending_reports(): void
    {
        $admin = $this->admin();
        $product = Product::factory()->create();
        $first = $this->report($product);
        $second = $this->report($product);
        $other = $this->report(); // iklan lain, tidak boleh ikut berubah

        $this->actingAs($admin)
            ->post("/admin/laporan/{$first->id}/turunkan")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSoftDeleted('products', ['id' => $product->id]);

        foreach ([$first, $second] as $report) {
            $report->refresh();
            $this->assertSame(ReportStatus::Resolved, $report->status);
            $this->assertSame($admin->id, $report->handled_by);
            $this->assertNotNull($report->handled_at);
        }

        $this->assertSame(ReportStatus::Pending, $other->fresh()->status);
    }

    public function test_taken_down_product_disappears_from_public_page(): void
    {
        $product = Product::factory()->create();
        $report = $this->report($product);

        $this->actingAs($this->admin())->post("/admin/laporan/{$report->id}/turunkan");

        $this->get("/produk/{$product->slug}")->assertNotFound();
    }

    public function test_reports_of_a_taken_down_product_still_show_in_history(): void
    {
        $product = Product::factory()->create();
        $report = $this->report($product);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/laporan/{$report->id}/turunkan");

        $this->actingAs($admin)->get('/admin/laporan?status=resolved')
            ->assertInertia(fn (Assert $page) => $page
                ->has('reports.data', 1)
                ->where('reports.data.0.product.taken_down', true)
                ->where('reports.data.0.product.title', $product->title));
    }

    public function test_dismissing_a_report_keeps_the_product_and_other_reports(): void
    {
        $admin = $this->admin();
        $product = Product::factory()->create();
        $first = $this->report($product);
        $second = $this->report($product);

        $this->actingAs($admin)
            ->post("/admin/laporan/{$first->id}/tolak")
            ->assertSessionHasNoErrors();

        $this->assertNotSoftDeleted('products', ['id' => $product->id]);
        $this->assertSame(ReportStatus::Dismissed, $first->fresh()->status);
        $this->assertSame($admin->id, $first->fresh()->handled_by);
        $this->assertSame(ReportStatus::Pending, $second->fresh()->status);
    }

    public function test_an_already_handled_report_cannot_be_handled_again(): void
    {
        $product = Product::factory()->create();
        $report = $this->report($product, attributes: ['status' => ReportStatus::Dismissed]);

        $this->actingAs($this->admin())
            ->post("/admin/laporan/{$report->id}/turunkan")
            ->assertSessionHasErrors('report');

        $this->assertNotSoftDeleted('products', ['id' => $product->id]);
    }

    public function test_closing_a_report_whose_product_is_already_gone_just_resolves_it(): void
    {
        $product = Product::factory()->create();
        $report = $this->report($product);
        $product->delete();

        $this->actingAs($this->admin())
            ->post("/admin/laporan/{$report->id}/turunkan")
            ->assertSessionHasNoErrors();

        $this->assertSame(ReportStatus::Resolved, $report->fresh()->status);
    }

    public function test_taking_down_from_the_ads_page_also_closes_pending_reports(): void
    {
        $product = Product::factory()->create();
        $report = $this->report($product);

        $this->actingAs($this->admin())->delete("/admin/iklan/{$product->slug}")->assertSessionHasNoErrors();

        $this->assertSame(ReportStatus::Resolved, $report->fresh()->status);
    }

    public function test_pending_report_count_is_shared_for_the_menu_badge(): void
    {
        $this->report();
        $this->report();
        $this->report(attributes: ['status' => ReportStatus::Resolved]);

        $this->actingAs($this->admin())
            ->get('/admin')
            ->assertInertia(fn (Assert $page) => $page->where('adminPendingReports', 2));
    }

    // ---------- Pesanan ----------

    public function test_admin_can_monitor_all_orders_and_filter_by_status(): void
    {
        $admin = $this->admin();
        $this->order(['status' => OrderStatus::Pending]);
        $this->order(['status' => OrderStatus::PaymentReported]);
        $this->order(['status' => OrderStatus::Completed]);

        $this->actingAs($admin)->get('/admin/pesanan')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Orders/Index')
                ->has('orders.data', 3)
                ->has('statuses', count(OrderStatus::cases())));

        $this->actingAs($admin)->get('/admin/pesanan?status=payment_reported')
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.status', 'payment_reported'));
    }

    public function test_orders_can_be_searched_by_code_or_participant(): void
    {
        $admin = $this->admin();
        $target = $this->order(['code' => 'KT-ABC123']);
        $this->order();

        $this->actingAs($admin)->get('/admin/pesanan?q=ABC123')
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.code', 'KT-ABC123'));

        $buyer = $target->buyer;
        $buyer->update(['name' => 'Zulkarnain Unik']);

        $this->actingAs($admin)->get('/admin/pesanan?q=Zulkarnain')
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.code', 'KT-ABC123'));
    }

    public function test_order_list_exposes_proof_link_but_never_the_seller_bank_account(): void
    {
        $order = $this->order([
            'status' => OrderStatus::PaymentReported,
            'payment_snapshot' => ['account_number' => '1234567890', 'provider' => 'BCA'],
            'payment_proof_path' => 'payment-proofs/x.png',
        ]);

        $response = $this->actingAs($this->admin())->get('/admin/pesanan');

        $response->assertInertia(fn (Assert $page) => $page
            ->where('orders.data.0.payment_proof_url', "/admin/pesanan/{$order->code}/bukti-bayar"));

        $this->assertStringNotContainsString('1234567890', $response->getContent());
    }

    public function test_admin_can_view_payment_proof_but_participants_use_their_own_route(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('payment-proofs/bukti.png', 'fake-image-bytes');

        $order = $this->order(['payment_proof_path' => 'payment-proofs/bukti.png']);

        $this->actingAs($this->admin())
            ->get("/admin/pesanan/{$order->code}/bukti-bayar")
            ->assertOk();

        // Pembeli biasa tidak boleh lewat rute admin.
        $this->actingAs($order->buyer)
            ->get("/admin/pesanan/{$order->code}/bukti-bayar")
            ->assertNotFound();
    }

    public function test_payment_proof_returns_404_when_there_is_none(): void
    {
        Storage::fake('local');
        $order = $this->order();

        $this->actingAs($this->admin())
            ->get("/admin/pesanan/{$order->code}/bukti-bayar")
            ->assertNotFound();
    }

    // ---------- Blokir akun ----------

    public function test_admin_can_suspend_a_user_with_a_reason(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin())
            ->post("/admin/pengguna/{$user->id}/blokir", ['reason' => 'Terbukti menipu pembeli'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertTrue($user->isSuspended());
        $this->assertSame('Terbukti menipu pembeli', $user->suspended_reason);
    }

    public function test_suspending_requires_a_reason(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin())
            ->post("/admin/pengguna/{$user->id}/blokir", [])
            ->assertSessionHasErrors('reason');

        $this->assertFalse($user->fresh()->isSuspended());
    }

    public function test_admin_accounts_cannot_be_suspended(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();

        $this->actingAs($admin)
            ->post("/admin/pengguna/{$otherAdmin->id}/blokir", ['reason' => 'Percobaan blokir admin'])
            ->assertNotFound();
        $this->actingAs($admin)
            ->post("/admin/pengguna/{$admin->id}/blokir", ['reason' => 'Percobaan blokir diri'])
            ->assertNotFound();

        $this->assertFalse($otherAdmin->fresh()->isSuspended());
        $this->assertFalse($admin->fresh()->isSuspended());
    }

    public function test_admin_can_reactivate_a_suspended_user(): void
    {
        $user = User::factory()->create(['suspended_at' => now(), 'suspended_reason' => 'Spam']);

        $this->actingAs($this->admin())
            ->delete("/admin/pengguna/{$user->id}/blokir")
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertFalse($user->isSuspended());
        $this->assertNull($user->suspended_reason);
    }

    public function test_user_list_can_be_filtered_by_account_state(): void
    {
        $admin = $this->admin();
        User::factory()->create();
        $blocked = User::factory()->create(['suspended_at' => now(), 'suspended_reason' => 'Spam']);

        $this->actingAs($admin)->get('/admin/pengguna?akun=suspended')
            ->assertInertia(fn (Assert $page) => $page
                ->has('users.data', 1)
                ->where('users.data.0.id', $blocked->id)
                ->where('users.data.0.suspended', true)
                ->where('users.data.0.suspended_reason', 'Spam'));

        $this->actingAs($admin)->get('/admin/pengguna?akun=active')
            ->assertInertia(fn (Assert $page) => $page->has('users.data', 1)->where('users.data.0.suspended', false));
    }

    public function test_suspended_user_cannot_log_in_and_sees_the_reason(): void
    {
        $user = User::factory()->create(['suspended_at' => now(), 'suspended_reason' => 'Terbukti menipu']);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertStringContainsString('Terbukti menipu', session('errors')->first('email'));
    }

    public function test_wrong_password_on_a_suspended_account_does_not_reveal_the_suspension(): void
    {
        $user = User::factory()->create(['suspended_at' => now(), 'suspended_reason' => 'Rahasia']);

        $this->post('/login', ['email' => $user->email, 'password' => 'salah-total']);

        $this->assertStringNotContainsString('Rahasia', session('errors')->first('email'));
    }

    public function test_already_logged_in_user_is_signed_out_once_suspended(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/profile')->assertOk();

        $user->forceFill(['suspended_at' => now(), 'suspended_reason' => 'Spam'])->save();

        $this->actingAs($user->fresh())
            ->get('/profile')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_ads_of_a_suspended_seller_are_hidden_everywhere_public(): void
    {
        $seller = User::factory()->create();
        $hidden = Product::factory()->create(['seller_id' => $seller->id]);
        $visible = Product::factory()->create();

        $seller->forceFill(['suspended_at' => now()])->save();

        $this->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.slug', $visible->slug));

        $this->get("/produk/{$hidden->slug}")->assertNotFound();

        // Admin tetap bisa membukanya untuk keperluan moderasi.
        $this->actingAs($this->admin())->get("/produk/{$hidden->slug}")->assertOk();
    }

    public function test_buyers_cannot_order_from_a_suspended_seller(): void
    {
        $seller = User::factory()->create(['suspended_at' => now()]);
        $buyer = User::factory()->create(['ktm_verified_at' => now()]);
        $product = Product::factory()->create(['seller_id' => $seller->id]);
        $buyer->cartProducts()->attach($product->id);

        $this->actingAs($buyer)
            ->post('/pesanan', ['seller_id' => $seller->id, 'payment_method' => 'cod'])
            ->assertSessionHasErrors('seller_id');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
    }

    // ---------- Pesanan berjalan saat tindakan admin ----------

    private function orderFor(Product $product, OrderStatus $status): Order
    {
        $product->update(['status' => ProductStatus::Reserved]);

        $order = $this->order([
            'buyer_id' => User::factory()->create()->id,
            'seller_id' => $product->seller_id,
            'status' => $status,
            'payment_method' => PaymentMethod::Transfer,
        ]);
        $order->items()->create(['product_id' => $product->id, 'title' => $product->title, 'price' => $product->price]);

        return $order;
    }

    public function test_taking_down_a_reported_product_cancels_its_unpaid_orders_but_not_paid_ones(): void
    {
        $product = Product::factory()->create();
        $report = $this->report($product);
        $pending = $this->orderFor($product, OrderStatus::Pending);
        $awaiting = $this->orderFor($product, OrderStatus::AwaitingPayment);
        $reported = $this->orderFor($product, OrderStatus::PaymentReported);

        $this->actingAs($this->admin())
            ->post("/admin/laporan/{$report->id}/turunkan")
            ->assertSessionHas('success', fn ($message) => str_contains($message, '2 pesanan'));

        $this->assertSame(OrderStatus::Cancelled, $pending->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $awaiting->fresh()->status);
        $this->assertNotNull($pending->fresh()->cancel_reason);
        $this->assertNull($pending->fresh()->cancelled_by);
        // Uang sudah dilaporkan: dibiarkan agar admin bisa menindaklanjutinya lewat /admin/pesanan.
        $this->assertSame(OrderStatus::PaymentReported, $reported->fresh()->status);
    }

    public function test_other_items_of_a_cancelled_multi_item_order_are_released(): void
    {
        $seller = User::factory()->create();
        $taken = Product::factory()->create(['seller_id' => $seller->id]);
        $other = Product::factory()->create(['seller_id' => $seller->id]);
        $order = $this->orderFor($taken, OrderStatus::Pending);
        $other->update(['status' => ProductStatus::Reserved]);
        $order->items()->create(['product_id' => $other->id, 'title' => $other->title, 'price' => $other->price]);

        $this->actingAs($this->admin())->delete("/admin/iklan/{$taken->slug}");

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(ProductStatus::Active, $other->fresh()->status);
    }

    public function test_suspending_a_seller_cancels_their_unpaid_orders_and_releases_the_items(): void
    {
        $seller = User::factory()->create();
        $product = Product::factory()->create(['seller_id' => $seller->id]);
        $open = $this->orderFor($product, OrderStatus::Accepted);

        $paidProduct = Product::factory()->create(['seller_id' => $seller->id]);
        $paid = $this->orderFor($paidProduct, OrderStatus::Paid);

        $this->actingAs($this->admin())
            ->post("/admin/pengguna/{$seller->id}/blokir", ['reason' => 'Terbukti menipu'])
            ->assertSessionHas('success', fn ($message) => str_contains($message, '1 pesanan'));

        $this->assertSame(OrderStatus::Cancelled, $open->fresh()->status);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);
    }

    public function test_suspending_a_buyer_cancels_their_unpaid_orders(): void
    {
        $product = Product::factory()->create();
        $order = $this->orderFor($product, OrderStatus::Pending);

        $this->actingAs($this->admin())
            ->post("/admin/pengguna/{$order->buyer_id}/blokir", ['reason' => 'Pembeli bermasalah']);

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
    }

    public function test_sensitive_endpoints_are_rate_limited(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/forgot-password', ['email' => "orang{$i}@example.com"])->assertSessionHasNoErrors();
        }

        $this->post('/forgot-password', ['email' => 'orang7@example.com'])->assertStatus(429);
    }
}
