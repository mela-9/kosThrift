<?php

namespace App\Http\Controllers;

use App\Enums\ProductStatus;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SellerProfileController extends Controller
{
    public function show(Request $request, User $seller): Response
    {
        $seller->load('campus.university')
            ->loadCount('reviewsReceived')
            ->loadAvg('reviewsReceived', 'rating');

        $products = Product::query()
            ->where('seller_id', $seller->id)
            ->where('status', ProductStatus::Active)
            ->with(['primaryImage', 'seller:id,name,ktm_verified_at', 'campus.university'])
            ->latest('id');

        if ($request->user()) {
            $products->withExists([
                'wishlistedBy as is_wishlisted' => fn ($query) => $query->whereKey($request->user()->id),
            ]);
        }

        return Inertia::render('Seller/Show', [
            'seller' => [
                'id' => $seller->id,
                'name' => $seller->name,
                'avatar_url' => null,
                'campus' => $seller->campus?->label,
                'ktm_verified' => $seller->isKtmVerified(),
                'member_since' => $seller->created_at->locale('id')->translatedFormat('F Y'),
                'rating_average' => $seller->reviews_received_avg_rating
                    ? round((float) $seller->reviews_received_avg_rating, 1)
                    : null,
                'reviews_count' => $seller->reviews_received_count,
            ],
            'products' => ProductResource::collection($products->get())->resolve(),
        ]);
    }
}
