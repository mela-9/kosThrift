<?php

namespace Tests\Feature;

use App\Enums\ProductStatus;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CartTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->create();
    }

    public function test_buyer_adds_an_active_item_once(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->buyer)->post('/troli', ['product_id' => $product->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->actingAs($this->buyer)->post('/troli', ['product_id' => $product->id])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->buyer->cartProducts()->count());
    }

    public function test_unavailable_or_own_items_cannot_be_added(): void
    {
        $sold = Product::factory()->sold()->create();
        $reserved = Product::factory()->create(['status' => ProductStatus::Reserved]);
        $deleted = Product::factory()->create();
        $deleted->delete();
        $own = Product::factory()->create(['seller_id' => $this->buyer->id]);

        foreach ([$sold, $reserved, $deleted, $own] as $product) {
            $this->actingAs($this->buyer)->post('/troli', ['product_id' => $product->id])
                ->assertSessionHasErrors('product_id');
        }

        $this->actingAs($this->buyer)->post('/troli', ['product_id' => 9999])->assertSessionHasErrors('product_id');
        $this->actingAs($this->buyer)->post('/troli', [])->assertSessionHasErrors('product_id');

        $this->assertSame(0, $this->buyer->cartProducts()->count());
    }

    public function test_items_of_a_suspended_seller_cannot_be_added(): void
    {
        $product = Product::factory()->create();
        $product->seller->forceFill(['suspended_at' => now()])->save();

        $this->actingAs($this->buyer)->post('/troli', ['product_id' => $product->id])
            ->assertSessionHasErrors('product_id');

        $this->assertSame(0, $this->buyer->cartProducts()->count());
    }

    public function test_guests_and_admins_cannot_use_the_cart(): void
    {
        $product = Product::factory()->create();

        $this->post('/troli', ['product_id' => $product->id])->assertRedirect('/login');
        $this->get('/troli')->assertRedirect('/login');

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/troli')->assertRedirect('/admin');
    }

    public function test_item_can_be_removed_and_removing_a_missing_one_is_harmless(): void
    {
        $product = Product::factory()->create();
        $this->buyer->cartProducts()->attach($product->id);

        $this->actingAs($this->buyer)->delete("/troli/{$product->slug}")->assertSessionHas('success');
        $this->assertSame(0, $this->buyer->cartProducts()->count());

        $this->actingAs($this->buyer)->delete("/troli/{$product->slug}")->assertSessionHasNoErrors();
    }

    public function test_cart_is_private_to_each_buyer(): void
    {
        $product = Product::factory()->create();
        $this->buyer->cartProducts()->attach($product->id);

        $other = User::factory()->create();
        $this->actingAs($other)->get('/troli')
            ->assertInertia(fn (Assert $page) => $page->has('groups', 0));
    }

    public function test_cart_groups_items_by_seller_and_ignores_unavailable_ones_in_totals(): void
    {
        $sellerA = User::factory()->create();
        $sellerB = User::factory()->create();

        $a1 = Product::factory()->create(['seller_id' => $sellerA->id, 'price' => 100000]);
        $a2 = Product::factory()->create(['seller_id' => $sellerA->id, 'price' => 50000]);
        $aSold = Product::factory()->sold()->create(['seller_id' => $sellerA->id, 'price' => 999000]);
        $b1 = Product::factory()->create(['seller_id' => $sellerB->id, 'price' => 20000]);

        $this->buyer->cartProducts()->attach([$a1->id, $a2->id, $aSold->id, $b1->id]);

        $this->actingAs($this->buyer)->get('/troli')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cart/Index')
                ->has('groups', 2)
                ->where('summary.items', 4)
                ->where('summary.available', 3)
                ->where('summary.amount', 170000));
    }

    public function test_items_taken_down_by_an_admin_vanish_from_the_cart(): void
    {
        $product = Product::factory()->create();
        $this->buyer->cartProducts()->attach($product->id);
        $product->delete();

        $this->actingAs($this->buyer)->get('/troli')
            ->assertInertia(fn (Assert $page) => $page->has('groups', 0));
    }

    public function test_checkout_summary_only_offers_available_items_of_that_seller(): void
    {
        $seller = User::factory()->create(['ktm_verified_at' => now()]);
        $buyer = User::factory()->create(['ktm_verified_at' => now()]);
        $ok = Product::factory()->create(['seller_id' => $seller->id, 'price' => 40000]);
        $sold = Product::factory()->sold()->create(['seller_id' => $seller->id]);
        $buyer->cartProducts()->attach([$ok->id, $sold->id]);

        $this->actingAs($buyer)->get("/checkout/{$seller->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Create')
                ->has('items', 1)
                ->where('unavailable_count', 1)
                ->where('total', 40000));

        // Tidak ada barang dari penjual itu di troli: kembali ke troli.
        $stranger = User::factory()->create();
        $this->actingAs($buyer)->get("/checkout/{$stranger->id}")->assertRedirect('/troli');
        // Penjual tidak bisa checkout ke dirinya sendiri.
        $this->actingAs($seller)->get("/checkout/{$seller->id}")->assertNotFound();
    }
}
