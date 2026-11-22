<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentAccountType;
use App\Enums\PaymentMethod;
use App\Enums\ProductStatus;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Alur pesanan dari troli sampai selesai: aturan status, penahanan barang, hak akses, dan kedaluwarsa. */
class OrderFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->create(['ktm_verified_at' => now()]);
        $this->seller = User::factory()->create(['ktm_verified_at' => now()]);
    }

    private function product(array $attributes = []): Product
    {
        return Product::factory()->create(array_merge(['seller_id' => $this->seller->id], $attributes));
    }

    private function account(?User $owner = null): PaymentAccount
    {
        return PaymentAccount::create([
            'user_id' => ($owner ?? $this->seller)->id,
            'type' => PaymentAccountType::Bank,
            'provider' => 'BCA',
            'account_name' => 'Penjual Tes',
            'account_number' => '1234567890',
        ]);
    }

    /** Buat pesanan langsung di database pada status tertentu, lengkap dengan barang yang ditahan. */
    private function order(OrderStatus $status, PaymentMethod $method = PaymentMethod::Cod, ?Product $product = null): Order
    {
        $product ??= $this->product(['status' => ProductStatus::Reserved]);

        $order = Order::create([
            'code' => 'KT-'.strtoupper(fake()->unique()->lexify('??????')),
            'buyer_id' => $this->buyer->id,
            'seller_id' => $this->seller->id,
            'status' => $status,
            'payment_method' => $method,
            'total' => $product->price,
            'accepted_at' => in_array($status, [OrderStatus::Pending], true) ? null : now(),
        ]);
        $order->items()->create(['product_id' => $product->id, 'title' => $product->title, 'price' => $product->price]);

        return $order;
    }

    private function place(array $overrides = [])
    {
        return $this->actingAs($this->buyer)->post('/pesanan', array_merge([
            'seller_id' => $this->seller->id,
            'payment_method' => 'cod',
        ], $overrides));
    }

    // ---------- Checkout ----------

    public function test_buyer_places_an_order_and_the_item_is_reserved(): void
    {
        $first = $this->product(['price' => 100000]);
        $second = $this->product(['price' => 50000]);
        $this->buyer->cartProducts()->attach([$first->id, $second->id]);

        $response = $this->place(['buyer_note' => 'Bisa COD di perpustakaan?']);

        $order = Order::first();
        $response->assertRedirect("/pesanan/{$order->code}");

        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(150000, $order->total);
        $this->assertSame($this->buyer->id, $order->buyer_id);
        $this->assertCount(2, $order->items);
        $this->assertSame(ProductStatus::Reserved, $first->fresh()->status);
        $this->assertSame(ProductStatus::Reserved, $second->fresh()->status);
        $this->assertSame(0, $this->buyer->cartProducts()->count());
    }

    public function test_only_items_from_the_chosen_seller_are_ordered(): void
    {
        $mine = $this->product();
        $other = Product::factory()->create();
        $this->buyer->cartProducts()->attach([$mine->id, $other->id]);

        $this->place();

        $this->assertCount(1, Order::first()->items);
        $this->assertSame(ProductStatus::Active, $other->fresh()->status);
        $this->assertSame([$other->id], $this->buyer->cartProducts()->pluck('products.id')->all());
    }

    public function test_unverified_buyer_is_sent_to_ktm_verification(): void
    {
        $this->buyer->forceFill(['ktm_verified_at' => null])->save();
        $this->buyer->cartProducts()->attach($this->product()->id);

        $this->place()->assertRedirect('/verifikasi-ktm');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cannot_order_with_an_empty_cart_or_invalid_payment_method(): void
    {
        $this->place()->assertSessionHasErrors('seller_id');

        $this->buyer->cartProducts()->attach($this->product()->id);
        $this->place(['payment_method' => 'bitcoin'])->assertSessionHasErrors('payment_method');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_seller_cannot_order_their_own_items(): void
    {
        $product = $this->product();

        $this->actingAs($this->seller)->post('/troli', ['product_id' => $product->id])
            ->assertSessionHasErrors('product_id');

        $this->seller->cartProducts()->attach($product->id);
        $this->actingAs($this->seller)->post('/pesanan', ['seller_id' => $this->seller->id, 'payment_method' => 'cod'])
            ->assertSessionHasErrors('seller_id');
    }

    public function test_an_item_already_reserved_by_someone_else_cannot_be_ordered(): void
    {
        $product = $this->product();
        $this->buyer->cartProducts()->attach($product->id);

        $latecomer = User::factory()->create(['ktm_verified_at' => now()]);
        $latecomer->cartProducts()->attach($product->id);

        $this->place()->assertSessionHasNoErrors();

        $this->actingAs($latecomer)
            ->post('/pesanan', ['seller_id' => $this->seller->id, 'payment_method' => 'cod'])
            ->assertSessionHasErrors('seller_id');

        $this->assertDatabaseCount('orders', 1);
    }

    // ---------- Alur COD ----------

    public function test_cod_flow_from_accept_to_complete_marks_the_item_sold(): void
    {
        $product = $this->product();
        $this->buyer->cartProducts()->attach($product->id);
        $this->place();
        $order = Order::first();

        $this->actingAs($this->seller)->post("/pesanan/{$order->code}/setujui")->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);

        $this->actingAs($this->buyer)->post("/pesanan/{$order->code}/selesai")->assertSessionHasNoErrors();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->completed_at);
        $this->assertSame(ProductStatus::Sold, $product->fresh()->status);
    }

    public function test_cod_order_cannot_be_completed_before_it_is_accepted(): void
    {
        $order = $this->order(OrderStatus::Pending);

        $this->actingAs($this->buyer)->post("/pesanan/{$order->code}/selesai")->assertSessionHasErrors('order');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    // ---------- Alur transfer ----------

    public function test_transfer_flow_from_accept_to_complete(): void
    {
        Storage::fake('local');
        $product = $this->product(['status' => ProductStatus::Reserved]);
        $order = $this->order(OrderStatus::Pending, PaymentMethod::Transfer, $product);
        $account = $this->account();

        // Penjual menyetujui dengan memilih rekening: data rekening disalin ke pesanan.
        $this->actingAs($this->seller)
            ->post("/pesanan/{$order->code}/setujui", ['payment_account_id' => $account->id])
            ->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(OrderStatus::AwaitingPayment, $order->status);
        $this->assertSame('1234567890', $order->payment_snapshot['account_number']);

        // Pembeli melapor sudah transfer beserta fotonya.
        $this->actingAs($this->buyer)
            ->post("/pesanan/{$order->code}/lapor-bayar", ['payment_proof' => UploadedFile::fake()->image('bukti.png')])
            ->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(OrderStatus::PaymentReported, $order->status);
        Storage::disk('local')->assertExists($order->payment_proof_path);

        // Penjual memastikan uang masuk, lalu keduanya bisa menyelesaikan.
        $this->actingAs($this->seller)->post("/pesanan/{$order->code}/konfirmasi-bayar")->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);

        $this->actingAs($this->seller)->post("/pesanan/{$order->code}/selesai")->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(ProductStatus::Sold, $product->fresh()->status);
    }

    public function test_transfer_order_requires_a_payment_account_of_the_seller_when_accepting(): void
    {
        $order = $this->order(OrderStatus::Pending, PaymentMethod::Transfer);

        $this->actingAs($this->seller)->post("/pesanan/{$order->code}/setujui")
            ->assertSessionHasErrors('payment_account_id');

        // Rekening milik orang lain ditolak.
        $foreign = $this->account($this->buyer);
        $this->actingAs($this->seller)->post("/pesanan/{$order->code}/setujui", ['payment_account_id' => $foreign->id])
            ->assertSessionHasErrors('payment_account_id');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_transfer_order_cannot_be_completed_before_payment_is_confirmed(): void
    {
        $order = $this->order(OrderStatus::AwaitingPayment, PaymentMethod::Transfer);

        $this->actingAs($this->buyer)->post("/pesanan/{$order->code}/selesai")->assertSessionHasErrors('order');

        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
    }

    public function test_payment_proof_must_be_an_image_and_is_discarded_when_the_status_is_wrong(): void
    {
        Storage::fake('local');
        $awaiting = $this->order(OrderStatus::AwaitingPayment, PaymentMethod::Transfer);
        $pending = $this->order(OrderStatus::Pending, PaymentMethod::Transfer);

        $this->actingAs($this->buyer)
            ->post("/pesanan/{$awaiting->code}/lapor-bayar", ['payment_proof' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('payment_proof');

        // Status belum menunggu pembayaran: ditolak dan file yang terlanjur diunggah dihapus lagi.
        $this->actingAs($this->buyer)
            ->post("/pesanan/{$pending->code}/lapor-bayar", ['payment_proof' => UploadedFile::fake()->image('bukti.png')])
            ->assertSessionHasErrors('order');

        $this->assertEmpty(Storage::disk('local')->allFiles('payment-proofs'));
    }

    // ---------- Pembatalan ----------

    public function test_buyer_cancelling_releases_the_item_again(): void
    {
        $product = $this->product(['status' => ProductStatus::Reserved]);
        $order = $this->order(OrderStatus::AwaitingPayment, PaymentMethod::Transfer, $product);

        $this->actingAs($this->buyer)
            ->post("/pesanan/{$order->code}/batalkan", ['reason' => 'Tidak jadi beli'])
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('Tidak jadi beli', $order->cancel_reason);
        $this->assertSame($this->buyer->id, $order->cancelled_by);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
    }

    public function test_seller_can_reject_a_pending_order(): void
    {
        $product = $this->product(['status' => ProductStatus::Reserved]);
        $order = $this->order(OrderStatus::Pending, PaymentMethod::Cod, $product);

        $this->actingAs($this->seller)
            ->post("/pesanan/{$order->code}/batalkan", ['reason' => 'Barang sudah laku'])
            ->assertSessionHasNoErrors();

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
    }

    public function test_cancelling_requires_a_reason(): void
    {
        $order = $this->order(OrderStatus::Pending);

        $this->actingAs($this->buyer)->post("/pesanan/{$order->code}/batalkan", [])->assertSessionHasErrors('reason');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_finished_or_paid_orders_cannot_be_cancelled(): void
    {
        foreach ([OrderStatus::PaymentReported, OrderStatus::Paid, OrderStatus::Completed, OrderStatus::Cancelled] as $status) {
            $order = $this->order($status, PaymentMethod::Transfer);

            $this->actingAs($this->buyer)
                ->post("/pesanan/{$order->code}/batalkan", ['reason' => 'Coba batalkan'])
                ->assertSessionHasErrors('order');

            $this->assertSame($status, $order->fresh()->status);
        }
    }

    // ---------- Hak akses ----------

    public function test_strangers_cannot_view_or_act_on_an_order(): void
    {
        Storage::fake('local');
        $order = $this->order(OrderStatus::Pending);
        $stranger = User::factory()->create(['ktm_verified_at' => now()]);

        $this->actingAs($stranger)->get("/pesanan/{$order->code}")->assertForbidden();
        $this->actingAs($stranger)->post("/pesanan/{$order->code}/setujui")->assertForbidden();
        $this->actingAs($stranger)->post("/pesanan/{$order->code}/batalkan", ['reason' => 'Iseng'])->assertForbidden();
        $this->actingAs($stranger)->get("/pesanan/{$order->code}/bukti-bayar")->assertForbidden();

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_each_side_can_only_do_its_own_steps(): void
    {
        $pending = $this->order(OrderStatus::Pending);
        $awaiting = $this->order(OrderStatus::AwaitingPayment, PaymentMethod::Transfer);

        // Pembeli tidak boleh menyetujui pesanannya sendiri.
        $this->actingAs($this->buyer)->post("/pesanan/{$pending->code}/setujui")->assertForbidden();

        // Penjual tidak boleh melapor "sudah bayar" atas nama pembeli.
        $this->actingAs($this->seller)
            ->post("/pesanan/{$awaiting->code}/lapor-bayar", ['payment_proof' => UploadedFile::fake()->image('b.png')])
            ->assertForbidden();

        // Pembeli tidak boleh mengonfirmasi uang masuk.
        $this->actingAs($this->buyer)->post("/pesanan/{$awaiting->code}/konfirmasi-bayar")->assertForbidden();
    }

    public function test_admin_cannot_use_the_participant_order_pages(): void
    {
        $order = $this->order(OrderStatus::Pending);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get("/pesanan/{$order->code}")->assertRedirect('/admin');
    }

    public function test_order_page_lists_only_the_actions_allowed_for_the_viewer(): void
    {
        $order = $this->order(OrderStatus::Pending);
        $service = app(OrderService::class);

        $this->assertSame(['accept', 'cancel'], $service->actionsFor($order, $this->seller));
        $this->assertSame(['cancel'], $service->actionsFor($order, $this->buyer));
        $this->assertSame([], $service->actionsFor($order, User::factory()->create()));
        $this->assertSame([], $service->actionsFor($this->order(OrderStatus::Completed), $this->buyer));
    }

    // ---------- Kedaluwarsa ----------

    public function test_stale_pending_orders_expire_and_release_the_item(): void
    {
        $product = $this->product(['status' => ProductStatus::Reserved]);
        $stale = $this->order(OrderStatus::Pending, PaymentMethod::Cod, $product);
        $stale->forceFill(['created_at' => now()->subHours(25)])->save();

        $fresh = $this->order(OrderStatus::Pending);

        $expired = app(OrderService::class)->expireStaleOrders();

        $this->assertSame(1, $expired);
        $this->assertSame(OrderStatus::Cancelled, $stale->fresh()->status);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
        $this->assertSame(OrderStatus::Pending, $fresh->fresh()->status);
    }

    public function test_unpaid_orders_expire_based_on_acceptance_time(): void
    {
        $product = $this->product(['status' => ProductStatus::Reserved]);
        $late = $this->order(OrderStatus::AwaitingPayment, PaymentMethod::Transfer, $product);
        $late->forceFill(['accepted_at' => now()->subHours(30)])->save();

        $onTime = $this->order(OrderStatus::AwaitingPayment, PaymentMethod::Transfer);

        app(OrderService::class)->expireStaleOrders();

        $this->assertSame(OrderStatus::Cancelled, $late->fresh()->status);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
        $this->assertSame(OrderStatus::AwaitingPayment, $onTime->fresh()->status);
    }

    public function test_orders_that_are_paid_or_reported_never_expire(): void
    {
        $reported = $this->order(OrderStatus::PaymentReported, PaymentMethod::Transfer);
        $paid = $this->order(OrderStatus::Paid, PaymentMethod::Transfer);
        foreach ([$reported, $paid] as $order) {
            $order->forceFill(['created_at' => now()->subDays(5), 'accepted_at' => now()->subDays(5)])->save();
        }

        $this->assertSame(0, app(OrderService::class)->expireStaleOrders());
    }

    public function test_expire_command_runs(): void
    {
        $stale = $this->order(OrderStatus::Pending);
        $stale->forceFill(['created_at' => now()->subHours(48)])->save();

        $this->artisan('orders:expire')->assertSuccessful();

        $this->assertSame(OrderStatus::Cancelled, $stale->fresh()->status);
    }
}
