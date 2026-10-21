<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarkupRule;
use App\Models\Product;
use App\Models\Settings;
use App\Services\Pricing\PricingEngine;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MarkupRuleController extends Controller
{
    public function index()
    {
        $rules = MarkupRule::orderBy('min_discount', 'asc')->get();

        return view('admin.markup-rules.index', [
            'rules'   => $rules,
            'preview' => $this->pricingPreview(),
            'pricingSettings' => [
                'commission'     => (float) Settings::getByKey('pricing_commission_rate_g2g', 0),
                // The two marketplaces price independently (MarkupRule's own
                // supplier_key/marketplace scoping), so an operator verifying
                // either one needs to see both commission rates here, not just
                // G2G's -- PricingEngine::commissionRate() already reads this
                // key for G2A, it was simply never surfaced on this screen.
                'commission_g2a' => (float) Settings::getByKey('pricing_commission_rate_g2a', 0),
                // The storefront's own scope (StorefrontPrice now prices under
                // marketplace => 'storefront' rather than inheriting G2G's).
                // Unlike G2G/G2A this defaults to 0 and that is correct, not a
                // missing setting -- a direct sale has no marketplace
                // commission, only whatever payment-processor fee is
                // configured here once that exists.
                'commission_storefront' => (float) Settings::getByKey('pricing_commission_rate_storefront', 0),
                'floor_amount'   => (float) Settings::getByKey('pricing_margin_floor_amount', 0),
                'floor_percent'  => (float) Settings::getByKey('pricing_margin_floor_percent', 0),
                'minimum_retail_price' => (float) Settings::getByKey('pricing_minimum_retail_price', 0.50),
                'negative_policy' => (string) Settings::getByKey('pricing_negative_tier_policy', 'review'),
            ],
        ]);
    }

    /**
     * Run a spread of real products through the pricing engine.
     *
     * The rules screen lets you change markups but shows nothing about what those
     * markups produce. This puts the resulting prices in front of the operator —
     * including which tier each product landed in and whether it would actually be
     * listed — so a change can be sanity-checked before it goes near a storefront.
     */
    private function pricingPreview(): array
    {
        $engine = app(PricingEngine::class);

        // A spread across the discount range rather than the first N rows, so every
        // tier is represented — including the negative one, which is the case most
        // worth seeing.
        $products = Product::query()
            ->whereNotNull('price_incl_vat')
            ->whereNotNull('face_value_amount')
            ->where('face_value_amount', '>', 0)
            ->get()
            ->sortBy(fn (Product $p) => $engine->productDiscount(
                $p,
                (float) $p->price_incl_vat,
                (float) $p->face_value_amount
            )['percent']);

        if ($products->isEmpty()) {
            return [];
        }

        $sample = collect([
            $products->first(),                              // deepest overpay / lowest discount
            $products->get((int) ($products->count() * 0.35)),
            $products->get((int) ($products->count() * 0.7)),
            $products->last(),                               // deepest discount
        ])->filter()->unique('id');

        return $sample->map(function (Product $product) use ($engine) {
            $result = $engine->price($product, ['supplier_key' => 'relograde', 'marketplace' => 'g2g']);

            return [
                'name'    => $product->name,
                'pricing' => $result,
            ];
        })->values()->all();
    }

    public function update(Request $request)
    {
        $request->validate([
            'rules' => 'required|array',
            'rules.*.markup_percentage' => 'required|numeric|min:0|max:100',
        ]);

        foreach ($request->rules as $id => $data) {
            $rule = MarkupRule::find($id);
            if ($rule) {
                $rule->update([
                    'markup_percentage' => $data['markup_percentage'],
                    'is_active' => isset($data['is_active']) ? true : false
                ]);
            }
        }

        return redirect()->back()->with('success', 'Dynamic Conditional Markup Rules updated successfully!');
    }

    public function autoSave(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:markup_rules,id',
            'markup_percentage' => 'nullable|numeric|min:0|max:100',
            'is_active' => 'nullable|in:0,1'
        ]);

        $rule = MarkupRule::find($request->id);
        
        if (!$rule) {
            return response()->json(['status' => false, 'message' => 'Rule architecture layer not found.'], 404);
        }

        $updateData = [];
        if ($request->has('markup_percentage')) {
            $updateData['markup_percentage'] = $request->markup_percentage;
        }
        if ($request->has('is_active')) {
            $updateData['is_active'] = $request->is_active;
        }

        $rule->update($updateData);

        return response()->json([
            'status' => true,
            'message' => 'Configuration deployed onto production pipelines successfully.'
        ]);
    }

    /**
     * Create a new rule -- the piece this screen was missing: update()/
     * autoSave() above can only ever touch an existing row's percentage/
     * active flag, with no way to add a new per-supplier or per-marketplace
     * rule without direct database access.
     */
    public function store(Request $request)
    {
        $validated = $this->validateScope($request);

        // Checkbox convention matches update() above: unchecked means the key
        // is simply absent from the request, not sent as false.
        $validated['is_active'] = $request->has('is_active');

        $this->assertNoOverlap($validated);

        MarkupRule::create($validated);

        return redirect()->back()->with('success', 'Markup rule created.');
    }

    /**
     * Change a rule's scope (label, discount range, supplier, marketplace) --
     * the fields update()/autoSave() deliberately never touch, since those
     * exist for the frequent, low-risk edit (percentage/active) and this one
     * changes what the rule even applies to.
     */
    public function rescope(Request $request, MarkupRule $rule)
    {
        $validated = $this->validateScope($request);

        // The rescope form has no active/inactive control of its own -- that
        // stays update()/autoSave()'s job -- so an overlap check here must
        // use the rule's own current state, not assume active.
        $validated['is_active'] = $validated['is_active'] ?? $rule->is_active;

        $this->assertNoOverlap($validated, ignoreId: $rule->id);

        $rule->update($validated);

        return redirect()->back()->with('success', 'Markup rule scope updated.');
    }

    public function destroy(MarkupRule $rule)
    {
        $rule->delete();

        return redirect()->back()->with('success', 'Markup rule removed.');
    }

    /**
     * Shared validation for store()/rescope() -- null supplier_key/marketplace
     * means "applies everywhere" (MarkupRule's own fillable comment), so both
     * are nullable rather than required.
     */
    private function validateScope(Request $request): array
    {
        return $request->validate([
            'label'             => 'nullable|string|max:64',
            'min_discount'      => 'required|numeric|lt:max_discount',
            'max_discount'      => 'required|numeric|gt:min_discount',
            'markup_percentage' => 'required|numeric|min:0|max:100',
            'supplier_key'      => 'nullable|string|max:32',
            'marketplace'       => 'nullable|string|max:16',
            'is_active'         => 'nullable|boolean',
        ]);
    }

    /**
     * Refuse a range that would create a genuine ambiguity for
     * PricingEngine::resolveTier() to silently resolve -- two active rules
     * in the same supplier/marketplace scope both claiming part of the same
     * discount range, with no warning anywhere that it happened.
     *
     * Deliberately narrower than "any two ranges that touch":
     *
     *   - Inactive rules never conflict. resolveTier() only ever queries
     *     is_active=true, so an inactive rule can never actually be picked --
     *     a range disagreement with one is not a real pricing ambiguity.
     *   - A rule being saved as inactive itself cannot conflict with
     *     anything, for the same reason.
     *   - Scope overlap mirrors resolveTier()'s own matching, not a plain
     *     string comparison: a null supplier_key/marketplace is a wildcard
     *     that matches (and therefore can conflict with) every other value
     *     on that dimension, exactly as resolveTier()'s own
     *     whereNull(...)->orWhere(...) does.
     */
    private function assertNoOverlap(array $data, ?int $ignoreId = null): void
    {
        if (empty($data['is_active'])) {
            return;
        }

        // Strict, not <=/>=: two ranges that merely touch at a shared boundary
        // (the seeded Negative tier ending at 0, Baseline starting at 0) are
        // adjacent by design, not a conflict -- only a genuine overlap, where
        // some discount value would match both rules at once, is one.
        $query = MarkupRule::query()
            ->where('is_active', true)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('min_discount', '<', $data['max_discount'])
            ->where('max_discount', '>', $data['min_discount']);

        // A blank value on the new rule is itself a wildcard -- it overlaps
        // every existing rule on that dimension, so no extra constraint is
        // added (the query already matches every row for it). A concrete
        // value overlaps an existing wildcard row or an identical value.
        if (! blank($data['supplier_key'] ?? null)) {
            $query->where(fn ($q) => $q->whereNull('supplier_key')->orWhere('supplier_key', $data['supplier_key']));
        }

        if (! blank($data['marketplace'] ?? null)) {
            $query->where(fn ($q) => $q->whereNull('marketplace')->orWhere('marketplace', $data['marketplace']));
        }

        $conflict = $query->first();

        if ($conflict === null) {
            return;
        }

        throw ValidationException::withMessages([
            'min_discount' => sprintf(
                'This range (%s–%s%%) overlaps the active rule "%s" (%s–%s%%) for the same supplier/marketplace scope. '
                .'Narrow the range, change the scope, or disable one of the two rules.',
                rtrim(rtrim(number_format($data['min_discount'], 2), '0'), '.'),
                rtrim(rtrim(number_format($data['max_discount'], 2), '0'), '.'),
                $conflict->label ?: ('Rule #'.$conflict->id),
                rtrim(rtrim(number_format((float) $conflict->min_discount, 2), '0'), '.'),
                rtrim(rtrim(number_format((float) $conflict->max_discount, 2), '0'), '.'),
            ),
        ]);
    }
}