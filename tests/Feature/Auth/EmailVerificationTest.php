<?php

namespace Tests\Feature\Auth;

use App\Models\Campus;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_verification_screen_can_be_rendered(): void
    {
        $user = User::factory()->unverified()->create();

        $response = $this->actingAs($user)->get('/verify-email');

        $response->assertStatus(200);
    }

    public function test_email_can_be_verified(): void
    {
        $user = User::factory()->unverified()->create();

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $response = $this->actingAs($user)->get($verificationUrl);

        Event::assertDispatched(Verified::class);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $response->assertRedirect(route('home', absolute: false).'?verified=1');
    }

    public function test_email_is_not_verified_with_invalid_hash(): void
    {
        $user = User::factory()->unverified()->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('wrong-email')]
        );

        $this->actingAs($user)->get($verificationUrl);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_registering_sends_a_verification_email_and_lands_on_the_notice_page(): void
    {
        Notification::fake();

        $campus = Campus::factory()->create();

        $this->post('/register', [
            'name' => 'Mahasiswa Baru',
            'email' => 'baru@example.com',
            'password' => 'password-kuat-123',
            'password_confirmation' => 'password-kuat-123',
            'campus_id' => $campus->id,
        ])->assertRedirect('/verify-email');

        $user = User::where('email', 'baru@example.com')->first();
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_unverified_users_can_browse_but_not_sell_order_report_or_submit_ktm(): void
    {
        $user = User::factory()->unverified()->create(['ktm_verified_at' => now()]);
        $seller = User::factory()->create();
        $product = Product::factory()->create(['seller_id' => $seller->id]);
        $user->cartProducts()->attach($product->id);

        $this->actingAs($user)->get('/')->assertOk();
        $this->actingAs($user)->get("/produk/{$product->slug}")->assertOk();

        $this->actingAs($user)->get('/jual')->assertRedirect('/verify-email');
        $this->actingAs($user)->post('/produk', [])->assertRedirect('/verify-email');
        $this->actingAs($user)->get("/checkout/{$seller->id}")->assertRedirect('/verify-email');
        $this->actingAs($user)->post('/pesanan', ['seller_id' => $seller->id, 'payment_method' => 'cod'])
            ->assertRedirect('/verify-email');
        $this->actingAs($user)->post("/produk/{$product->slug}/laporan", ['reason' => 'spam'])
            ->assertRedirect('/verify-email');
        $this->actingAs($user)->post('/verifikasi-ktm', [])->assertRedirect('/verify-email');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_verified_users_pass_the_email_check(): void
    {
        $user = User::factory()->create(['ktm_verified_at' => now()]);
        $seller = User::factory()->create();
        $product = Product::factory()->create(['seller_id' => $seller->id]);
        $user->cartProducts()->attach($product->id);

        $this->actingAs($user)->get('/jual')->assertOk();
        $this->actingAs($user)->post("/produk/{$product->slug}/laporan", ['reason' => 'spam'])
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/pesanan', ['seller_id' => $seller->id, 'payment_method' => 'cod'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('orders', 1);
    }

    public function test_verification_email_can_be_resent_and_is_not_sent_to_verified_users(): void
    {
        Notification::fake();

        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)->post('/email/verification-notification')
            ->assertSessionHas('status', 'verification-link-sent');
        Notification::assertSentTo($unverified, VerifyEmail::class);

        $verified = User::factory()->create();
        $this->actingAs($verified)->post('/email/verification-notification');
        Notification::assertNotSentTo($verified, VerifyEmail::class);
    }

    public function test_the_verification_link_works_and_unlocks_selling(): void
    {
        $user = User::factory()->unverified()->create(['ktm_verified_at' => now()]);

        $this->actingAs($user)->get('/jual')->assertRedirect('/verify-email');

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => sha1($user->email),
        ]);
        $this->actingAs($user)->get($url);

        $this->actingAs($user->fresh())->get('/jual')->assertOk();
    }

    public function test_admin_accounts_are_not_blocked_by_email_verification(): void
    {
        $admin = User::factory()->unverified()->create(['role' => 'admin']);

        $this->actingAs($admin)->get('/admin')->assertOk();
    }
}
