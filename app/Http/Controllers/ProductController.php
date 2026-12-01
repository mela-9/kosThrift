<?php

namespace App\Http\Controllers;

use App\Enums\ProductStatus;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Http\Requests\AnalyzeProductPhotoRequest;
use App\Http\Requests\HomeIndexRequest;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\CampusResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductDetailResource;
use App\Http\Resources\ProductFormResource;
use App\Http\Resources\ProductResource;
use App\Models\Campus;
use App\Models\Category;
use App\Models\Product;
use App\Services\ProductAiService;
use App\Services\ProductPublishingService;
use App\Services\ProductQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    /** JSON untuk tombol "muat lebih banyak" di Beranda. */
    public function index(HomeIndexRequest $request, ProductQueryService $products): AnonymousResourceCollection
    {
        return ProductResource::collection(
            $products->paginate($request->filters(), $request->user()),
        );
    }

    /** Detail produk: GET /produk/{slug} */
    public function show(Request $request, Product $product, ProductQueryService $products): Response
    {
        Gate::authorize('view', $product);

        $user = $request->user();

        $product->load(['images', 'seller:id,name,ktm_verified_at,created_at', 'campus.university', 'category']);
        $product->seller->loadCount('reviewsReceived')->loadAvg('reviewsReceived', 'rating');

        if ($user) {
            $product->loadExists([
                'wishlistedBy as is_wishlisted' => fn ($query) => $query->whereKey($user->id),
                'cartedBy as in_cart' => fn ($query) => $query->whereKey($user->id),
                // sudah melaporkan iklan ini dan laporannya belum ditinjau
                'reports as has_reported' => fn ($query) => $query
                    ->where('reporter_id', $user->id)
                    ->where('status', ReportStatus::Pending->value),
            ]);
        }

        return Inertia::render('Products/Show', [
            'product' => ProductDetailResource::make($product)->resolve(),
            'related' => ProductResource::collection($products->related($product, $user))->resolve(),
            'report_reasons' => ReportReason::options(),
        ]);
    }

    /** Form Jual: GET /jual */
    public function create(Request $request): Response
    {
        return Inertia::render('Products/Create', [
            'categories' => CategoryResource::collection(
                Category::query()->orderBy('sort_order')->get(),
            )->resolve(),
            'campuses' => CampusResource::collection(Campus::selectable())->resolve(),
            // kampus penjual dipakai sebagai pilihan awal lokasi barang
            'default_campus_id' => $request->user()->campus_id,
        ]);
    }

    /** Simpan iklan baru: POST /produk */
    public function store(StoreProductRequest $request, ProductPublishingService $publisher): RedirectResponse
    {
        $product = $publisher->publish(
            $request->user(),
            $request->safe()->except('images'),
            $request->file('images'),
        );

        return redirect()
            ->route('products.show', $product)
            ->with('success', 'Iklanmu sudah tayang.');
    }

    /** Form Edit Iklan: GET /produk/{slug}/edit */
    public function edit(Product $product): Response
    {
        Gate::authorize('update', $product);

        $product->load('images');

        return Inertia::render('Products/Edit', [
            'product' => ProductFormResource::make($product)->resolve(),
            'categories' => CategoryResource::collection(
                Category::query()->orderBy('sort_order')->get(),
            )->resolve(),
            'campuses' => CampusResource::collection(Campus::selectable())->resolve(),
        ]);
    }

    /** Simpan perubahan: PUT /produk/{slug} */
    public function update(
        UpdateProductRequest $request,
        Product $product,
        ProductPublishingService $publisher,
    ): RedirectResponse {
        $publisher->update(
            $product,
            $request->safe()->except(['images', 'image_order']),
            $request->validated('image_order'),
            $request->file('images', []),
        );

        return redirect()
            ->route('products.show', $product)
            ->with('success', 'Perubahan disimpan.');
    }

    /** Analisis foto barang dengan AI untuk mengisi form Jual: POST /produk/analisis-foto */
    public function analyzePhoto(AnalyzeProductPhotoRequest $request, ProductAiService $ai): JsonResponse
    {
        return response()->json([
            'suggestion' => $ai->suggestFromPhoto($request->file('image')),
        ]);
    }

    /** Hapus iklan (soft delete): DELETE /produk/{slug} */
    public function destroy(Product $product): RedirectResponse
    {
        Gate::authorize('delete', $product);

        abort_if($product->status === ProductStatus::Reserved, 409, 'Iklan sedang dipesan.');

        $product->delete();

        return redirect()
            ->route('my-products.index')
            ->with('success', 'Iklan dihapus.');
    }
}
