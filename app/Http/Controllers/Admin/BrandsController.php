<?php

namespace App\Http\Controllers\Admin;

use App\Models\Brand;
use App\Models\SyncLog;
use Illuminate\Http\Request;
use App\Helpers\DataTableHelper;
use App\Http\Controllers\Controller;
use App\Jobs\ImportRelogradeBrandsJob;
use Yajra\DataTables\Facades\DataTables;

class BrandsController extends Controller
{
    public function index()
    {
        $isRunning = SyncLog::where('provider', 'relograde')
            ->where('entity', 'brand_sync')
            ->where('status', 'running')
            ->exists();

        return view('admin.brands.index', compact('isRunning'));
    }

    public function data(Request $request)
    {
        $query = Brand::withCount('products');
        DataTableHelper::applyDateFilter($query, $request);

        return DataTables::of($query)
            ->addColumn('products_count', function ($row) {
                return $row->products_count;
            })
            ->editColumn('created_at', function ($row) {
                return DataTableHelper::formatDateTime($row->created_at);
            })
            ->addColumn('action', function ($row) {
                return '<a href="' . route('admin.products.index', ['brand' => $row->id]) . '" class="action-btn view-btn" title="View"><i class="bi bi-bag"></i></a>';
            })
            ->rawColumns(['action'])
            ->make(true);
    }

    public function import()
    {
        if (SyncLog::where('provider', 'relograde')->where('entity', 'brand_sync')->where('status', 'running')->exists()) {
            return response()->json(['status' => false, 'message' => 'An import process is already running.'], 400);
        }

        ImportRelogradeBrandsJob::dispatch();
        return response()->json(['status' => true, 'message' => 'Import successfully queued.']);
    }

    public function stop()
    {
        $currentLog = SyncLog::where('provider', 'relograde')
            ->where('entity', 'brand_sync')
            ->where('status', 'running')
            ->latest()
            ->first();

        if ($currentLog) {
            $currentLog->update([
                'stop_requested' => true,
                'status'         => 'stopped',
                'completed_at'   => now()
            ]);
            return response()->json(['status' => true, 'message' => 'Stop command sent successfully.']);
        }

        return response()->json(['status' => false, 'message' => 'No active process found.']);
    }
}