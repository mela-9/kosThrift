<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WishlistTest extends TestCase
{
    use RefreshDatabase;

    public function test_wishlist_hides_ads_of_suspended_sellers(): void
    {
        $user = User::factory()->create();
        $visible = Product::factory()->create();
        $hidden = Product::factory()->create();
        $user->wishlistedProducts()->attach([$visible->id, $hidden->id]);

        $hidden->seller->forceFill(['suspended_at' => now()])->save();

        $this->actingAs($user)->get('/wishlist')
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.slug', $visible->slug));
    }

    public function test_cannot_add_an_ad_of_a_suspended_seller_to_wishlist(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $product->seller->forceFill(['suspended_at' => now()])->save();

        $this->actingAs($user)->post("/wishlist/{$product->slug}")->assertNotFound();

        $this->assertDatabaseCount('wishlists', 0);
    }
}
