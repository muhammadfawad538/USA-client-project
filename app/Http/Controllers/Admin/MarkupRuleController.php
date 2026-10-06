<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarkupRule;
use App\Models\Product;
use App\Models\Settings;
use App\Services\Pricing\PricingEngine;
use Illuminate\Http\Request;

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
}