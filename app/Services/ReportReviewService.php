<?php

namespace App\Services;

use App\Enums\ReportStatus;
use App\Models\Product;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Aturan peninjauan laporan oleh admin: turunkan iklan yang terbukti melanggar, atau tolak laporan. */
class ReportReviewService
{
    /**
     * Laporan terbukti: iklan diturunkan (soft delete) dan SEMUA laporan yang masih menunggu
     * untuk iklan yang sama ikut ditutup, supaya admin tidak meninjau hal yang sama berulang.
     */
    public function takeDown(Report $report, User $admin): void
    {
        DB::transaction(function () use ($report, $admin): void {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            $this->assertPending($report);

            $product = Product::withTrashed()->find($report->product_id);

            if ($product && ! $product->trashed()) {
                $product->delete();
            }

            $this->resolvePendingFor($report->product_id, $admin);
        });
    }

    /** Laporan tidak terbukti: hanya laporan ini yang ditutup, iklan tetap tayang. */
    public function dismiss(Report $report, User $admin): void
    {
        DB::transaction(function () use ($report, $admin): void {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            $this->assertPending($report);

            $report->update([
                'status' => ReportStatus::Dismissed,
                'handled_by' => $admin->id,
                'handled_at' => now(),
            ]);
        });
    }

    /**
     * Tutup semua laporan yang masih menunggu untuk satu iklan sebagai "terbukti".
     * Juga dipakai saat admin menurunkan iklan langsung dari halaman /admin/iklan.
     */
    public function resolvePendingFor(int $productId, User $admin): int
    {
        return Report::query()
            ->where('product_id', $productId)
            ->where('status', ReportStatus::Pending->value)
            ->update([
                'status' => ReportStatus::Resolved->value,
                'handled_by' => $admin->id,
                'handled_at' => now(),
            ]);
    }

    private function assertPending(Report $report): void
    {
        if ($report->status !== ReportStatus::Pending) {
            throw ValidationException::withMessages([
                'report' => 'Laporan ini sudah ditangani admin lain.',
            ]);
        }
    }
}
