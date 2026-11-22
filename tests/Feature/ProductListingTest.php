<?php

namespace Tests\Feature;

use App\Enums\ProductStatus;
use App\Models\Campus;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Memasang, mengubah, menghapus, dan menandai terjual iklan milik sendiri. */
class ProductListingTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private Category $category;

    private Campus $campus;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->seller = User::factory()->create(['ktm_verified_at' => now()]);
        $this->category = Category::factory()->create();
        $this->campus = Campus::factory()->create();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Kipas angin meja bekas',
            'category_id' => $this->category->id,
            'condition' => 'second',
            'price' => 75000,
            'original_price' => 150000,
            'description' => 'Masih mulus, dipakai satu semester saja.',
            'campus_id' => $this->campus->id,
            'location_note' => 'Dekat gerbang timur',
            'images' => [UploadedFile::fake()->image('a.jpg', 600, 600), UploadedFile::fake()->image('b.jpg', 600, 600)],
        ], $overrides);
    }

    /** Iklan milik $this->seller dengan sejumlah foto yang benar-benar ada di disk. */
    private function ownProduct(int $photos = 2, array $attributes = []): Product
    {
        $product = Product::factory()->create(array_merge(['seller_id' => $this->seller->id], $attributes));

        for ($i = 0; $i < $photos; $i++) {
            $path = UploadedFile::fake()->image("foto{$i}.jpg")->store('products', 'public');
            $product->images()->create(['path' => $path, 'is_primary' => $i === 0, 'sort_order' => $i]);
        }

        return $product;
    }

    // ---------- Akses ----------

    public function test_only_ktm_verified_users_can_open_the_sell_form(): void
    {
        $this->actingAs($this->seller)->get('/jual')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Products/Create')->where('default_campus_id', $this->seller->campus_id));

        $unverified = User::factory()->create();
        $this->actingAs($unverified)->get('/jual')->assertRedirect('/verifikasi-ktm');
        $this->actingAs($unverified)->post('/produk', $this->payload())->assertRedirect('/verifikasi-ktm');

        $this->assertDatabaseCount('products', 0);
    }

    // ---------- Memasang iklan ----------

    public function test_seller_publishes_a_listing_with_photos(): void
    {
        $response = $this->actingAs($this->seller)->post('/produk', $this->payload());

        $product = Product::first();
        $response->assertRedirect("/produk/{$product->slug}")->assertSessionHas('success');

        $this->assertSame($this->seller->id, $product->seller_id);
        $this->assertSame(ProductStatus::Active, $product->status);
        $this->assertStringStartsWith('kipas-angin-meja-bekas-', $product->slug);

        $images = $product->images()->orderBy('sort_order')->get();
        $this->assertCount(2, $images);
        $this->assertTrue($images[0]->is_primary);
        $this->assertFalse($images[1]->is_primary);
        foreach ($images as $image) {
            Storage::disk('public')->assertExists($image->path);
        }
    }

    public function test_listing_data_is_validated(): void
    {
        $invalid = [
            'title' => ['title' => 'abc'],
            'category' => ['category_id' => 9999],
            'condition' => ['condition' => 'rusak-parah'],
            'price' => ['price' => 500],
            'original_price' => ['original_price' => 1000, 'price' => 5000],
            'description' => ['description' => 'pendek'],
            'campus' => ['campus_id' => 9999],
        ];

        foreach ($invalid as $override) {
            $key = array_key_first($override);
            $this->actingAs($this->seller)->post('/produk', $this->payload($override))->assertSessionHasErrors($key);
        }

        $this->assertDatabaseCount('products', 0);
    }

    public function test_listing_needs_between_one_and_five_valid_photos(): void
    {
        $this->actingAs($this->seller)->post('/produk', $this->payload(['images' => []]))->assertSessionHasErrors('images');

        $six = array_map(fn ($i) => UploadedFile::fake()->image("{$i}.jpg"), range(1, 6));
        $this->actingAs($this->seller)->post('/produk', $this->payload(['images' => $six]))->assertSessionHasErrors('images');

        $this->actingAs($this->seller)
            ->post('/produk', $this->payload(['images' => [UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf')]]))
            ->assertSessionHasErrors('images.0');

        $this->actingAs($this->seller)
            ->post('/produk', $this->payload(['images' => [UploadedFile::fake()->image('besar.jpg')->size(3000)]]))
            ->assertSessionHasErrors('images.0');

        $this->assertDatabaseCount('products', 0);
        $this->assertEmpty(Storage::disk('public')->allFiles());
    }

    // ---------- Mengubah iklan ----------

    public function test_only_the_owner_can_edit_or_update(): void
    {
        $product = $this->ownProduct();
        $other = User::factory()->create(['ktm_verified_at' => now()]);

        $this->actingAs($other)->get("/produk/{$product->slug}/edit")->assertForbidden();
        $this->actingAs($other)->put("/produk/{$product->slug}", $this->payload(['image_order' => []]))->assertForbidden();
        $this->actingAs($this->seller)->get("/produk/{$product->slug}/edit")->assertOk();
    }

    public function test_owner_updates_details_and_reorders_photos_keeping_the_slug(): void
    {
        $product = $this->ownProduct(2);
        $slug = $product->slug;
        [$first, $second] = $product->images()->orderBy('sort_order')->get()->all();

        $data = $this->payload(['title' => 'Judul baru yang lebih bagus', 'price' => 90000]);
        unset($data['images']);

        $this->actingAs($this->seller)
            ->put("/produk/{$slug}", $data + ['image_order' => ["existing:{$second->id}", "existing:{$first->id}"]])
            ->assertRedirect("/produk/{$slug}");

        $product->refresh();
        $this->assertSame('Judul baru yang lebih bagus', $product->title);
        $this->assertSame(90000, $product->price);
        $this->assertSame($slug, $product->slug);

        $this->assertTrue($second->fresh()->is_primary);
        $this->assertSame(0, $second->fresh()->sort_order);
        $this->assertFalse($first->fresh()->is_primary);
    }

    public function test_update_can_add_a_new_photo_and_drop_an_old_one_removing_its_file(): void
    {
        $product = $this->ownProduct(2);
        [$keep, $drop] = $product->images()->orderBy('sort_order')->get()->all();
        $droppedPath = $drop->path;

        $data = $this->payload(['images' => [UploadedFile::fake()->image('baru.jpg', 600, 600)]]);

        $this->actingAs($this->seller)
            ->put("/produk/{$product->slug}", $data + ['image_order' => ["existing:{$keep->id}", 'new:0']])
            ->assertSessionHasNoErrors();

        $this->assertCount(2, $product->images()->get());
        $this->assertDatabaseMissing('product_images', ['id' => $drop->id]);
        Storage::disk('public')->assertMissing($droppedPath);

        $new = $product->images()->where('sort_order', 1)->first();
        Storage::disk('public')->assertExists($new->path);
    }

    public function test_update_must_keep_at_least_one_photo_and_only_own_photos(): void
    {
        $product = $this->ownProduct(1);
        $foreign = ProductImage::create([
            'product_id' => $this->ownProduct(1)->id, 'path' => 'products/x.jpg', 'is_primary' => false, 'sort_order' => 5,
        ]);
        $data = $this->payload();
        unset($data['images']);

        $this->actingAs($this->seller)->put("/produk/{$product->slug}", $data + ['image_order' => []])
            ->assertSessionHasErrors('image_order');

        $this->actingAs($this->seller)->put("/produk/{$product->slug}", $data + ['image_order' => ["existing:{$foreign->id}"]])
            ->assertSessionHasErrors('image_order');

        $this->assertCount(1, $product->images()->get());
    }

    // ---------- Menghapus & status ----------

    public function test_owner_can_delete_but_not_while_reserved(): void
    {
        $product = $this->ownProduct();
        $reserved = $this->ownProduct(1, ['status' => ProductStatus::Reserved]);

        $this->actingAs($this->seller)->delete("/produk/{$product->slug}")->assertRedirect('/iklan-saya');
        $this->assertSoftDeleted('products', ['id' => $product->id]);

        $this->actingAs($this->seller)->delete("/produk/{$reserved->slug}")->assertStatus(409);
        $this->assertNotSoftDeleted('products', ['id' => $reserved->id]);
    }

    public function test_others_cannot_delete_or_change_status(): void
    {
        $product = $this->ownProduct();
        $other = User::factory()->create(['ktm_verified_at' => now()]);

        $this->actingAs($other)->delete("/produk/{$product->slug}")->assertForbidden();
        $this->actingAs($other)->patch("/produk/{$product->slug}/status", ['status' => 'sold'])->assertForbidden();

        $this->assertNotSoftDeleted('products', ['id' => $product->id]);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
    }

    public function test_owner_toggles_sold_and_active_but_not_while_reserved_or_with_other_values(): void
    {
        $product = $this->ownProduct(1);

        $this->actingAs($this->seller)->patch("/produk/{$product->slug}/status", ['status' => 'sold']);
        $this->assertSame(ProductStatus::Sold, $product->fresh()->status);

        $this->actingAs($this->seller)->patch("/produk/{$product->slug}/status", ['status' => 'active']);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);

        $this->actingAs($this->seller)->patch("/produk/{$product->slug}/status", ['status' => 'reserved'])
            ->assertSessionHasErrors('status');

        $product->update(['status' => ProductStatus::Reserved]);
        $this->actingAs($this->seller)->patch("/produk/{$product->slug}/status", ['status' => 'sold'])->assertStatus(409);
        $this->assertSame(ProductStatus::Reserved, $product->fresh()->status);
    }

    // ---------- Iklan Saya ----------

    public function test_my_products_lists_only_own_ads_with_status_counts(): void
    {
        $this->ownProduct(1);
        $this->ownProduct(1, ['status' => ProductStatus::Sold]);
        Product::factory()->create(); // milik orang lain

        $this->actingAs($this->seller)->get('/iklan-saya')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Mine')
                ->has('products.data', 2)
                ->where('statusCounts', ['all' => 2, 'active' => 1, 'sold' => 1]));

        $this->actingAs($this->seller)->get('/iklan-saya?status=sold')
            ->assertInertia(fn (Assert $page) => $page->has('products.data', 1));
    }
}
