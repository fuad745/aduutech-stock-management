<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only product catalogue API (see routes/api.php for access control).
 */
class ProductController extends Controller
{
    /** Columns that may be sorted on. */
    private const SORTABLE = ['id', 'product_name', 'brand', 'model', 'price', 'quantity', 'type'];

    public function index(Request $request): JsonResponse
    {
        $query = Product::query();

        $search = $request->query('search');

        if (is_string($search) && ($search = trim(mb_substr($search, 0, 100))) !== '') {
            // Escape LIKE wildcards so "%" / "_" in the input match literally.
            // An explicit ESCAPE character keeps this portable across MySQL,
            // MariaDB and SQLite (backslash escaping is MySQL-only).
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';

            $query->where(function ($q) use ($like) {
                foreach (['product_name', 'brand', 'model'] as $column) {
                    $q->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        $sortBy = $request->query('sort_by', 'id');
        $sortBy = is_string($sortBy) && in_array($sortBy, self::SORTABLE, true) ? $sortBy : 'id';
        $sortDir = $request->query('sort_dir') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = (int) $request->integer('per_page', 15);
        $perPage = $perPage > 0 && $perPage <= 100 ? $perPage : 15;

        $page = $query->paginate($perPage);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Product $product): array => $this->present($product))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['data' => $this->present($product)]);
    }

    /**
     * Explicit whitelist — never expose audit ids, timestamps or any column
     * added to the model later.
     *
     * @return array<string, mixed>
     */
    private function present(Product $product): array
    {
        return [
            'id' => $product->id,
            'product_name' => $product->product_name,
            'brand' => $product->brand,
            'model' => $product->model,
            'type' => $product->type,
            'price' => $product->price,
            'quantity' => $product->quantity,
            'image_url' => $product->image_url,
        ];
    }
}
