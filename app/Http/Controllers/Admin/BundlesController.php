<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Promotional bundles: three products sold together at one flat price.
 *
 * The client's rule -- exactly three products per bundle -- is enforced here, at
 * the only place a bundle's product list is actually written, rather than on the
 * Bundle/BundleItem models themselves. The storefront's own cart-side check
 * (BasketService::addBundle()) re-verifies this independently before letting one
 * into a basket, the same "never trust where it came from" rule the rest of the
 * storefront already applies to stock and region.
 */
class BundlesController extends Controller
{
    public function index(): View
    {
        return view('admin.bundles.index', [
            'bundles' => Bundle::withCount('items')->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.bundles.form', [
            'bundle'   => new Bundle(),
            'products' => Product::orderBy('name')->limit(500)->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $bundle = Bundle::create($data['bundle']);
        $bundle->items()->createMany($this->itemRows($data['items']));

        return redirect()->route('admin.bundles.index')->with('status', 'Bundle created.');
    }

    public function edit(Bundle $bundle): View
    {
        return view('admin.bundles.form', [
            'bundle'   => $bundle->load('items'),
            'products' => Product::orderBy('name')->limit(500)->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, Bundle $bundle): RedirectResponse
    {
        $data = $this->validated($request);

        $bundle->update($data['bundle']);

        // Replaced wholesale rather than diffed: three rows, rewritten together,
        // is simpler and no less correct than reconciling adds/removes for a
        // list this small -- and it is the only way to guarantee the "exactly
        // three, and exactly these three" result the validation above promised.
        $bundle->items()->delete();
        $bundle->items()->createMany($this->itemRows($data['items']));

        return redirect()->route('admin.bundles.index')->with('status', 'Bundle saved.');
    }

    /** Activate or deactivate without touching anything else about the bundle. */
    public function toggle(Bundle $bundle): RedirectResponse
    {
        $bundle->update(['is_active' => ! $bundle->is_active]);

        return back()->with('status', $bundle->is_active ? 'Bundle activated.' : 'Bundle deactivated.');
    }

    public function destroy(Bundle $bundle): RedirectResponse
    {
        $bundle->delete();

        return redirect()->route('admin.bundles.index')->with('status', 'Bundle removed.');
    }

    /** @return array{bundle: array, items: array<int, int>} */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'name'         => ['required', 'string', 'max:120'],
            'description'  => ['nullable', 'string', 'max:1000'],
            'price_amount' => ['required', 'numeric', 'min:0.01'],
            'currency'     => ['required', 'string', 'size:3'],
            'starts_at'    => ['nullable', 'date'],
            'ends_at'      => ['nullable', 'date', 'after_or_equal:starts_at'],

            // Exactly three, each a real product, none repeated -- the client's
            // own rule, enforced the moment a bundle is written rather than left
            // for the cart to discover later.
            'items'   => ['required', 'array', 'size:3'],
            'items.*' => ['required', 'integer', 'distinct', 'exists:products,id'],
        ]);

        return [
            'bundle' => [
                'name'         => $validated['name'],
                'description'  => $validated['description'] ?? null,
                'price_amount' => $validated['price_amount'],
                'currency'     => strtoupper($validated['currency']),
                'is_active'    => $request->boolean('is_active'),
                'starts_at'    => $validated['starts_at'] ?? null,
                'ends_at'      => $validated['ends_at'] ?? null,
            ],
            'items' => $validated['items'],
        ];
    }

    /** @param array<int, int> $productIds */
    private function itemRows(array $productIds): array
    {
        return array_map(fn (int $productId) => ['product_id' => $productId, 'quantity' => 1], $productIds);
    }
}
