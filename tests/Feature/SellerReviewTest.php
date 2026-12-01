<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SellerReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->create();
        $this->seller = User::factory()->create(['ktm_verified_at' => now()]);
    }

    private function order(OrderStatus $status = OrderStatus::Completed): Order
    {
        return Order::create([
            'code' => 'KT-'.strtoupper(fake()->unique()->lexify('??????')),
            'buyer_id' => $this->buyer->id,
            'seller_id' => $this->seller->id,
            'status' => $status,
            'payment_method' => PaymentMethod::Cod,
            'total' => 10000,
        ]);
    }

    private function addReview(Order $order, int $rating): Review
    {
        return $order->review()->create([
            'reviewer_id' => $this->buyer->id,
            'seller_id' => $this->seller->id,
            'rating' => $rating,
            'comment' => 'Transaksi lancar.',
        ]);
    }

    public function test_buyer_can_review_a_completed_order_once(): void
    {
        $order = $this->order();

        $this->actingAs($this->buyer)
            ->from("/pesanan/{$order->code}")
            ->post("/orders/{$order->code}/review", [
                'rating' => 5,
                'comment' => 'Barang sesuai deskripsi.',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/pesanan/{$order->code}");

        $this->assertDatabaseHas('reviews', [
            'order_id' => $order->id,
            'reviewer_id' => $this->buyer->id,
            'seller_id' => $this->seller->id,
            'rating' => 5,
            'comment' => 'Barang sesuai deskripsi.',
        ]);

        $this->actingAs($this->buyer)
            ->post("/orders/{$order->code}/review", ['rating' => 4])
            ->assertSessionHasErrors('order');

        $this->assertDatabaseCount('reviews', 1);
    }

    public function test_only_the_buyer_can_review_and_order_must_be_completed(): void
    {
        $completed = $this->order();
        $pending = $this->order(OrderStatus::Pending);
        $otherUser = User::factory()->create();

        $this->actingAs($this->seller)
            ->post("/orders/{$completed->code}/review", ['rating' => 5])
            ->assertForbidden();

        $this->actingAs($otherUser)
            ->post("/orders/{$completed->code}/review", ['rating' => 5])
            ->assertForbidden();

        $this->actingAs($this->buyer)
            ->post("/orders/{$pending->code}/review", ['rating' => 5])
            ->assertSessionHasErrors('order');

        $this->assertDatabaseCount('reviews', 0);
    }

    public function test_rating_is_limited_to_one_through_five(): void
    {
        $order = $this->order();

        $this->actingAs($this->buyer)
            ->post("/orders/{$order->code}/review", ['rating' => 6])
            ->assertSessionHasErrors('rating');

        $this->assertDatabaseCount('reviews', 0);
    }

    public function test_public_seller_profile_shows_only_active_items_and_rating_summary(): void
    {
        $active = Product::factory()->create(['seller_id' => $this->seller->id]);
        Product::factory()->sold()->create(['seller_id' => $this->seller->id]);
        $this->addReview($this->order(), 4);
        $this->addReview($this->order(), 5);

        $this->get("/penjual/{$this->seller->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Seller/Show')
                ->where('seller.id', $this->seller->id)
                ->where('seller.ktm_verified', true)
                ->where('seller.rating_average', 4.5)
                ->where('seller.reviews_count', 2)
                ->has('products', 1)
                ->where('products.0.slug', $active->slug));
    }

    public function test_product_detail_includes_seller_review_summary(): void
    {
        $product = Product::factory()->create(['seller_id' => $this->seller->id]);
        $this->addReview($this->order(), 3);
        $this->addReview($this->order(), 5);

        $this->get("/produk/{$product->slug}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Show')
                ->where('product.seller.id', $this->seller->id)
                ->where('product.seller.rating_average', 4)
                ->where('product.seller.reviews_count', 2));
    }

    public function test_order_detail_includes_submitted_review(): void
    {
        $order = $this->order();
        $this->addReview($order, 4);

        $this->actingAs($this->buyer)
            ->get("/pesanan/{$order->code}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Show')
                ->where('order.review.rating', 4)
                ->where('order.review.comment', 'Transaksi lancar.'));
    }
}
