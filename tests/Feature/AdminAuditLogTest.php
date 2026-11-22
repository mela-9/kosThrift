<?php

namespace Tests\Feature;

use App\Enums\AdminActionType;
use App\Enums\KtmVerificationStatus;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\AdminAction;
use App\Models\KtmVerification;
use App\Models\Product;
use App\Models\Report;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Setiap tindakan admin harus meninggalkan jejak: siapa, apa, terhadap siapa/apa, dan kapan. */
class AdminAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Rani']);
    }

    private function pendingReport(?Product $product = null): Report
    {
        return Report::create([
            'reporter_id' => User::factory()->create()->id,
            'product_id' => ($product ?? Product::factory()->create())->id,
            'reason' => ReportReason::Fraud,
            'status' => ReportStatus::Pending,
        ]);
    }

    private function pendingKtm(): KtmVerification
    {
        Storage::fake(config('ktm.disk'));

        return KtmVerification::create([
            'user_id' => User::factory()->create(['name' => 'Budi Mahasiswa'])->id,
            'university_id' => University::factory()->create()->id,
            'document_path' => 'ktm/tes.jpg',
            'status' => KtmVerificationStatus::Pending,
        ]);
    }

    public function test_suspending_and_reactivating_a_user_are_logged(): void
    {
        $user = User::factory()->create(['name' => 'Siti Penjual', 'email' => 'siti@example.com']);

        $this->actingAs($this->admin)->post("/admin/pengguna/{$user->id}/blokir", ['reason' => 'Terbukti menipu']);
        $this->actingAs($this->admin)->delete("/admin/pengguna/{$user->id}/blokir");

        $suspended = AdminAction::where('action', AdminActionType::UserSuspended->value)->first();
        $this->assertSame($this->admin->id, $suspended->admin_id);
        $this->assertSame($user->id, $suspended->subject_id);
        $this->assertSame('user', $suspended->subject_type);
        $this->assertStringContainsString('Siti Penjual', $suspended->summary);
        $this->assertSame('Terbukti menipu', $suspended->meta['reason']);

        $this->assertDatabaseHas('admin_actions', ['action' => 'user_unsuspended', 'subject_id' => $user->id]);
    }

    public function test_taking_down_from_a_report_is_logged_with_the_cancelled_orders_count(): void
    {
        $product = Product::factory()->create(['title' => 'Kipas Angin Mini']);
        $report = $this->pendingReport($product);

        $this->actingAs($this->admin)->post("/admin/laporan/{$report->id}/turunkan");

        $entry = AdminAction::where('action', 'product_taken_down')->first();
        $this->assertStringContainsString('Kipas Angin Mini', $entry->summary);
        $this->assertStringContainsString($product->seller->name, $entry->summary);
        $this->assertSame($product->id, $entry->subject_id);
        $this->assertSame($report->id, $entry->meta['report_id']);
        $this->assertSame(0, $entry->meta['orders_cancelled']);
    }

    public function test_closing_a_report_whose_product_is_already_gone_is_logged_as_resolved(): void
    {
        $product = Product::factory()->create();
        $report = $this->pendingReport($product);
        $product->delete();

        $this->actingAs($this->admin)->post("/admin/laporan/{$report->id}/turunkan");

        $this->assertDatabaseHas('admin_actions', ['action' => 'report_resolved']);
        $this->assertDatabaseMissing('admin_actions', ['action' => 'product_taken_down']);
    }

    public function test_dismissing_a_report_is_logged(): void
    {
        $report = $this->pendingReport();

        $this->actingAs($this->admin)->post("/admin/laporan/{$report->id}/tolak");

        $entry = AdminAction::where('action', 'report_dismissed')->first();
        $this->assertSame($report->id, $entry->subject_id);
        $this->assertSame('report', $entry->subject_type);
    }

    public function test_taking_down_from_the_ads_page_is_logged(): void
    {
        $product = Product::factory()->create(['title' => 'Rice Cooker']);

        $this->actingAs($this->admin)->delete("/admin/iklan/{$product->slug}");

        $entry = AdminAction::where('action', 'product_taken_down')->first();
        $this->assertStringContainsString('Rice Cooker', $entry->summary);
        $this->assertSame('admin_ads', $entry->meta['source']);
    }

    public function test_ktm_decisions_are_logged(): void
    {
        $approved = $this->pendingKtm();
        $rejected = $this->pendingKtm();

        $this->actingAs($this->admin)->post("/admin/verifikasi-ktm/{$approved->id}/setujui");
        $this->actingAs($this->admin)->post("/admin/verifikasi-ktm/{$rejected->id}/tolak", ['reason' => 'Foto buram']);

        $this->assertDatabaseHas('admin_actions', ['action' => 'ktm_approved', 'subject_id' => $approved->user_id]);

        $entry = AdminAction::where('action', 'ktm_rejected')->first();
        $this->assertSame($rejected->user_id, $entry->subject_id);
        $this->assertSame('Foto buram', $entry->meta['reason']);
    }

    public function test_failed_actions_leave_no_trace(): void
    {
        $handled = Report::create([
            'reporter_id' => User::factory()->create()->id,
            'product_id' => Product::factory()->create()->id,
            'reason' => ReportReason::Spam,
            'status' => ReportStatus::Dismissed,
        ]);

        $this->actingAs($this->admin)->post("/admin/laporan/{$handled->id}/turunkan")->assertSessionHasErrors('report');
        $this->actingAs($this->admin)->post("/admin/pengguna/{$this->admin->id}/blokir", ['reason' => 'Percobaan'])->assertNotFound();
        $this->actingAs($this->admin)->post('/admin/pengguna/'.User::factory()->create()->id.'/blokir', [])
            ->assertSessionHasErrors('reason');

        $this->assertDatabaseCount('admin_actions', 0);
    }

    public function test_log_page_lists_entries_newest_first_and_can_be_filtered(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin)->post("/admin/pengguna/{$user->id}/blokir", ['reason' => 'Spam berulang']);
        $this->actingAs($this->admin)->delete("/admin/pengguna/{$user->id}/blokir");

        $this->actingAs($this->admin)->get('/admin/log')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/AuditLog/Index')
                ->has('entries.data', 2)
                ->where('entries.data.0.action', 'user_unsuspended')
                ->where('entries.data.0.admin', 'Admin Rani')
                ->has('actions', count(AdminActionType::cases())));

        $this->actingAs($this->admin)->get('/admin/log?action=user_suspended')
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 1)
                ->where('entries.data.0.reason', 'Spam berulang'));

        $this->actingAs($this->admin)->get('/admin/log?action=ngawur')->assertSessionHasErrors('action');
    }

    public function test_log_survives_deleting_the_admin_account(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin)->post("/admin/pengguna/{$user->id}/blokir", ['reason' => 'Spam berulang']);

        $other = User::factory()->create(['role' => 'admin']);
        $this->admin->delete();

        $this->assertDatabaseCount('admin_actions', 1);
        $this->assertNull(AdminAction::first()->admin_id);

        $this->actingAs($other)->get('/admin/log')
            ->assertInertia(fn (Assert $page) => $page->where('entries.data.0.admin', 'Admin terhapus'));
    }

    public function test_only_admins_can_read_the_log(): void
    {
        $this->get('/admin/log')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/admin/log')->assertNotFound();
    }
}
