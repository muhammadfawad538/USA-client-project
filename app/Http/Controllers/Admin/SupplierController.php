<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;
use Illuminate\Support\Facades\Validator;
use App\Helpers\DataTableHelper;

class SupplierController extends Controller
{
    public function index()
    {
        $suppliers = Supplier::latest()->paginate(10);

        return view('admin.suppliers.index', compact('suppliers'));
    }

    public function data(Request $request)
    {
        $query = Supplier::query();

        DataTableHelper::applyDateFilter($query, $request);
        return DataTables::of($query)
            ->addColumn('status_badge', function ($row) {
                if ($row->status) {
                    return '<span class="badge bg-success">
                            Active
                            </span>';
                }
                return '<span class="badge bg-danger">
                        Inactive
                        </span>';
            })
            ->addColumn('status_badge', function ($row) {
                $checked = $row->status ? 'checked' : '';
                return '
                    <div class="form-check form-switch modern-inner-switch mb-0 p-0">
                        <input
                            class="form-check-input status-toggle"
                            type="checkbox"
                            data-id="' . $row->id . '"
                            ' . $checked . '>
                    </div>
                ';
            })
            ->addColumn('action', function ($row) {
                return '
                <div class="action-buttons">
                    <a href="' . route('admin.suppliers.edit', $row->id) . '"
                        class="action-btn edit-btn"
                        title="Edit">
                        <i class="ti ti-pencil"></i>
                    </a>
                    <button
                        type="button"
                        class="action-btn delete-btn deleteSuppliers"
                        data-id="' . $row->id . '"
                        title="Delete">
                        <i class="ti ti-trash"></i>
                    </button>

                </div>';
            })
            ->editColumn('created_at', function ($row) {
                return DataTableHelper::formatDateTime($row->created_at);
            })
            ->rawColumns([
                'status_badge',
                'created_at',
                'action'
            ])

            ->make(true);
    }

    public function create()
    {
        return view('admin.suppliers.create');
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|max:255',
            'api_url' => 'nullable|url'
        ]);

        if ($validator->fails()) {

            return response()->json([
                'status' => false,
                'errors' => $validator->errors()
            ], 422);

        }

        Supplier::create($request->all());

        return response()->json([
            'status' => true,
            'message' => 'Supplier added successfully'
        ]);
    }

    public function edit(Supplier $supplier)
    {
        return view('admin.suppliers.edit', compact('supplier'));
    }


    public function update(Request $request, Supplier $supplier)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|max:255',
            'api_url' => 'nullable|url'
        ]);

        if ($validator->fails()) {

            return response()->json([
                'status' => false,
                'errors' => $validator->errors()
            ], 422);

        }

        $supplier->update($request->all());

        return response()->json([
            'status' => true,
            'message' => 'Supplier updated successfully'
        ]);
    }

    public function toggleStatus(Supplier $supplier)
    {
        $supplier->update([
            'status' => !$supplier->status
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Status updated successfully.'
        ]);
    }

    public function destroy(Supplier $supplier)
    {
        $supplier->delete();

        return response()->json([
            'status' => true,
            'message' => 'Supplier deleted successfully'
        ]);
    }
}