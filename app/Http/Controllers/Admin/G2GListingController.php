<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\Brand;
use App\Models\SyncLog;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Yajra\DataTables\Facades\DataTables;
use App\Helpers\DataTableHelper;
class G2GListingController extends Controller
{
    public function index()
    {
        return view('admin.g2g-listings.index');
    }

    public function data(Request $request)
    {
        $query = Product::with('brand');

        $brandId = $request->brand_id ?? $request->brand;
        if (!empty($brandId)) {
            $query->where('brand_id', $brandId);
        }

        $status = $request->status;

        if ($status !== null && $status !== '') {
            $query->where('is_available', $status);
        }

        DataTableHelper::applyDateFilter($query, $request);

        return DataTables::of($query)
            ->editColumn('name', function ($row) {

                if ($row->is_edited) {
                    return '<span class="apple-sync-dot"></span>'. $row->name;
                }

                return $row->name;
            })
            ->setRowClass(function ($row) {
                if ($row->is_edited) {
                    return 'edited-row';
                }

                return '';
            })
            ->editColumn('created_at', function ($row) {
                return DataTableHelper::formatDateTime($row->created_at);
            })
            ->addColumn('brand', function ($row) {
                return $row->brand?->name ?? '-';
            })

            ->addColumn('status_badge', function ($row) {
                if ($row->is_available) {
                    return '<span class="custom-badge badge-available">Available</span>';
                }

                return '<span class="custom-badge badge-unavailable">Unavailable</span>';
            })
            ->addColumn('action', function ($row) {
                $syncButton = '';

                if ($row->is_edited) {
                    $syncButton = '
                        <button
                            type="button"
                            class="action-btn sync-btn syncProduct"
                            data-id="' . $row->id . '"
                            title="Sync Product">
                            <i class="ti ti-refresh"></i>
                        </button>
                    ';
                }
                return '
                
                <div class="action-buttons">
                  ' . $syncButton . '
                    <a href="' . route('admin.products.view', $row->id) . '"
                        class="action-btn view-btn"
                        title="View">
                        <i class="ti ti-eye"></i>
                    </a>
                    <a href="' . route('admin.products.edit', $row->id) . '"
                        class="action-btn edit-btn"
                        title="Edit">
                        <i class="ti ti-pencil"></i>
                    </a>
                    <button
                        type="button"
                        class="action-btn delete-btn deleteProduct"
                        data-id="' . $row->id . '"
                        title="Delete">
                        <i class="ti ti-trash"></i>
                    </button>

                </div>';
            })
            ->rawColumns(['id', 'status_badge', 'action', 'created_at', 'name'])
            ->make(true);
    }

    public function view(Product $product)
    {
        return view('admin.products.view', compact('product'));
    }

    public function edit(Product $product)
    {
        $brands = Brand::orderBy('name')->get();

        return view('admin.products.edit', compact(
            'product',
            'brands'
        ));
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'retail_value' => ['nullable', 'numeric'],
        ]);

        $validated['is_available'] = $request->has('is_available');
        $validated['is_virtual'] = $request->has('is_virtual');
        $validated['live_feed'] = $request->has('live_feed');
        $validated['is_edited'] = 1;

        $product->update($validated);

        return response()->json([
            'status' => true,
            'message' => 'Product updated successfully',
            'redirect' => route('admin.products.index')
        ]);
    }

    public function destroy(Product $product)
    {
        try {
            $product->delete();
            return response()->json([
                'status' => true,
                'message' => 'Product deleted successfully'
            ]);

        } catch (\Exception $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);

        }
    }
    public function importProducts()
    {
        $running = SyncLog::where('provider', 'relograde')
            ->where('entity', 'product_sync')
            ->where('status', 'running')
            ->exists();


        if ($running) {
            return response()->json([
                'status' => false,
                'message' => 'Import already running'
            ]);
        }

        $php = base_path('artisan');

        pclose(
            popen(
                'start /B php "' . $php . '" relograde:import-products',
                'r'
            )
        );

        return response()->json([
            'status' => true,
            'message' => 'Import Started'
        ]);
    }
    public function importStatus()
    {
        $log = SyncLog::where('provider', 'relograde')
            ->where('entity', 'product_sync')
            ->latest()
            ->first();

        return response()->json([
            'running' => $log?->status === 'running',
            'status' => $log?->status,
            'created' => $log?->created_count,
            'updated' => $log?->updated_count,
            'skipped' => $log?->skipped_count,
            'failed' => $log?->failed_count,
        ]);
    }

    public function stopImport()
    {
        $log = SyncLog::where('provider', 'relograde')
            ->where('entity', 'product_sync')
            ->where('status', 'running')
            ->latest()
            ->first();

        if (!$log) {
            return response()->json([
                'status' => false,
                'message' => 'No running import found'
            ]);
        }

        $log->update([
            'stop_requested' => true
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Stopping import...'
        ]);
    }
}