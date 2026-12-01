<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderReviewController extends Controller
{
    public function store(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->buyer_id === $request->user()->id, 403);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($order, $request, $validated): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status !== OrderStatus::Completed) {
                throw ValidationException::withMessages([
                    'order' => 'Ulasan hanya dapat diberikan untuk pesanan yang sudah selesai.',
                ]);
            }

            if ($lockedOrder->review()->exists()) {
                throw ValidationException::withMessages([
                    'order' => 'Pesanan ini sudah memiliki ulasan.',
                ]);
            }

            $lockedOrder->review()->create([
                'reviewer_id' => $request->user()->id,
                'seller_id' => $lockedOrder->seller_id,
                'rating' => $validated['rating'],
                'comment' => $validated['comment'] ?? null,
            ]);
        });

        return back()->with('success', 'Ulasan berhasil dikirim.');
    }
}
