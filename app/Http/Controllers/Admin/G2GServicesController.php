<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\DataTableHelper;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessG2GServicesSync;
use App\Models\G2GCategory;
use App\Models\SyncLog;
use Illuminate\Http\Request;

class G2GServicesController extends Controller
{
    public function index()
    {
        $isRunning = SyncLog::where('provider', 'g2g')
            ->where('entity', 'services_sync')
            ->where('status', 'running')
            ->exists();

        return view('admin.g2g-services.index', compact('isRunning'));
    }

    public function data(Request $request)
    {
        $categories = G2GCategory::whereNull('parent_id')
            ->with('subCategories')
            ->orderBy('category_name')
            ->get();

        $data = $categories->map(function ($category) {
            return [
                'id' => $category->category_id,
                'service_name' => $category->category_name,
                'created_at' => DataTableHelper::formatDateTime($category->created_at),
                'categories' => $category->subCategories->map(function ($sub) {
                    return [
                        'category_id' => $sub->category_id,
                        'category_name' => $sub->category_name,
                    ];
                })->values(),
            ];
        });

        return response()->json([
            'data' => $data,
        ]);
    }

    public function import()
    {
        if (SyncLog::where('provider', 'g2g')->where('entity', 'services_sync')->where('status', 'running')->exists()) {
            return response()->json(['status' => false, 'message' => 'A sync process is already running.'], 400);
        }

        ProcessG2GServicesSync::dispatch();

        return response()->json(['status' => true, 'message' => 'Sync successfully queued.']);
    }
}
