<?php

namespace Tests\Feature;

use App\Enums\KtmVerificationStatus;
use App\Models\KtmVerification;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Verifikasi KTM: pengajuan, privasi foto, keputusan admin, dan pengajuan ulang. */
class KtmVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private University $university;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('ktm.disk'));

        $this->student = User::factory()->create(['name' => 'Budi Mahasiswa']);
        $this->university = University::factory()->create();
    }

    private function submit(array $overrides = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->student)->post('/verifikasi-ktm', array_merge([
            'document' => UploadedFile::fake()->image('ktm.png', 800, 500),
            'university_id' => $this->university->id,
            'consent' => '1',
        ], $overrides));
    }

    private function pending(?User $user = null): KtmVerification
    {
        $path = 'ktm/'.fake()->uuid().'.jpg';
        Storage::disk(config('ktm.disk'))->put($path, 'foto-ktm');

        return KtmVerification::create([
            'user_id' => ($user ?? $this->student)->id,
            'university_id' => $this->university->id,
            'document_path' => $path,
            'status' => KtmVerificationStatus::Pending,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    // ---------- Pengajuan ----------

    public function test_status_page_shows_the_form_for_a_new_student(): void
    {
        $this->actingAs($this->student)->get('/verifikasi-ktm')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Ktm/Show')
                ->where('verified', false)
                ->where('verification', null)
                ->has('universities', 1));
    }

    public function test_student_can_submit_a_ktm_and_the_photo_is_stored_privately_as_jpeg(): void
    {
        $this->submit()->assertRedirect('/verifikasi-ktm')->assertSessionHasNoErrors();

        $verification = KtmVerification::first();
        $this->assertSame(KtmVerificationStatus::Pending, $verification->status);
        $this->assertSame($this->student->id, $verification->user_id);

        $disk = Storage::disk(config('ktm.disk'));
        $disk->assertExists($verification->document_path);
        // Dienkode ulang ke JPEG (metadata dibuang), apa pun format unggahannya.
        $this->assertStringStartsWith("\xFF\xD8", $disk->get($verification->document_path));
    }

    public function test_submission_is_validated(): void
    {
        $this->submit(['consent' => null])->assertSessionHasErrors('consent');
        $this->submit(['university_id' => 9999])->assertSessionHasErrors('university_id');
        $this->submit(['document' => UploadedFile::fake()->create('ktm.pdf', 100, 'application/pdf')])
            ->assertSessionHasErrors('document');
        $this->submit(['document' => UploadedFile::fake()->image('kecil.png', 100, 80)])
            ->assertSessionHasErrors('document');
        $this->submit(['document' => null])->assertSessionHasErrors('document');

        $this->assertDatabaseCount('ktm_verifications', 0);
        $this->assertEmpty(Storage::disk(config('ktm.disk'))->allFiles());
    }

    public function test_cannot_submit_again_while_one_is_pending_or_once_verified(): void
    {
        $this->pending();

        $this->submit()->assertSessionHasErrors('document');
        $this->assertDatabaseCount('ktm_verifications', 1);

        $verified = User::factory()->create(['ktm_verified_at' => now()]);
        $this->submit(as: $verified)->assertSessionHasErrors('document');
    }

    public function test_can_resubmit_after_a_rejection(): void
    {
        $verification = $this->pending();
        $this->actingAs($this->admin())->post("/admin/verifikasi-ktm/{$verification->id}/tolak", ['reason' => 'Foto buram']);

        $this->submit()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('ktm_verifications', 2);
    }

    public function test_guests_and_admins_cannot_submit(): void
    {
        $this->post('/verifikasi-ktm', [])->assertRedirect('/login');
        $this->actingAs($this->admin())->post('/verifikasi-ktm', [])->assertRedirect('/admin');
    }

    // ---------- Privasi foto ----------

    public function test_only_the_owner_and_admins_can_view_the_document(): void
    {
        $verification = $this->pending();
        $url = "/verifikasi-ktm/{$verification->id}/dokumen";

        $this->actingAs($this->student)->get($url)->assertOk();
        $this->actingAs($this->admin())->get($url)->assertOk();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get($url)->assertForbidden();
    }

    public function test_document_is_served_without_caching(): void
    {
        $verification = $this->pending();

        $response = $this->actingAs($this->student)->get("/verifikasi-ktm/{$verification->id}/dokumen");

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    // ---------- Keputusan admin ----------

    public function test_approving_verifies_the_student_and_deletes_the_photo(): void
    {
        $verification = $this->pending();
        $path = $verification->document_path;
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/verifikasi-ktm/{$verification->id}/setujui")->assertSessionHasNoErrors();

        $verification->refresh();
        $this->assertSame(KtmVerificationStatus::Approved, $verification->status);
        $this->assertSame($admin->id, $verification->reviewed_by);
        $this->assertNull($verification->document_path);
        $this->assertNotNull($this->student->fresh()->ktm_verified_at);
        Storage::disk(config('ktm.disk'))->assertMissing($path);

        // Foto sudah tiada, jadi tidak ada lagi yang bisa dibuka.
        $this->actingAs($this->student)->get("/verifikasi-ktm/{$verification->id}/dokumen")->assertNotFound();
    }

    public function test_rejecting_stores_the_reason_deletes_the_photo_and_does_not_verify(): void
    {
        $verification = $this->pending();
        $path = $verification->document_path;

        $this->actingAs($this->admin())
            ->post("/admin/verifikasi-ktm/{$verification->id}/tolak", ['reason' => 'Nama tidak terbaca'])
            ->assertSessionHasNoErrors();

        $verification->refresh();
        $this->assertSame(KtmVerificationStatus::Rejected, $verification->status);
        $this->assertSame('Nama tidak terbaca', $verification->rejection_reason);
        $this->assertNull($this->student->fresh()->ktm_verified_at);
        Storage::disk(config('ktm.disk'))->assertMissing($path);
    }

    public function test_rejecting_requires_a_reason(): void
    {
        $verification = $this->pending();

        $this->actingAs($this->admin())
            ->post("/admin/verifikasi-ktm/{$verification->id}/tolak", [])
            ->assertSessionHasErrors('reason');

        $this->assertSame(KtmVerificationStatus::Pending, $verification->fresh()->status);
    }

    public function test_an_already_decided_submission_cannot_be_decided_again(): void
    {
        $verification = $this->pending();
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/verifikasi-ktm/{$verification->id}/tolak", ['reason' => 'Foto buram']);

        $this->actingAs($admin)->post("/admin/verifikasi-ktm/{$verification->id}/setujui")
            ->assertSessionHasErrors('verification');

        $this->assertNull($this->student->fresh()->ktm_verified_at);
    }

    public function test_regular_users_cannot_decide_submissions(): void
    {
        $verification = $this->pending();

        $this->actingAs(User::factory()->create())
            ->post("/admin/verifikasi-ktm/{$verification->id}/setujui")
            ->assertNotFound();

        $this->assertSame(KtmVerificationStatus::Pending, $verification->fresh()->status);
    }

    public function test_the_admin_queue_lists_pending_submissions_and_recent_history(): void
    {
        $this->pending();
        $decided = $this->pending(User::factory()->create());
        $admin = $this->admin();
        $this->actingAs($admin)->post("/admin/verifikasi-ktm/{$decided->id}/setujui");

        $this->actingAs($admin)->get('/admin/verifikasi-ktm')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Ktm/Index')
                ->has('pending', 1)
                ->has('history', 1));
    }
}
