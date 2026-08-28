<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\DataTableHelper;
use App\Http\Controllers\Controller;
use App\Models\SyncLog;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class SyncLogController extends Controller
{
    public function index()
    {
        return view('admin.sync-logs.index');
    }

    public function allData(Request $request)
    {
        $query = SyncLog::select([
            'id',
            'provider',
            'type',
            'entity',
            'total_count',
            'created_count',
            'updated_count',
            'failed_count',
            'status',
            'message',
            'started_at',
            'completed_at',
            'created_at',
        ])
            ->latest();

        DataTableHelper::applyDateFilter($query, $request);

        return DataTables::of($query)
            ->editColumn('provider', function ($row) {
                $badgeClass = $row->provider === 'g2g' ? 'bg-danger-subtle text-danger' : 'bg-primary-subtle text-primary';

                return '<span class="badge '.$badgeClass.' px-2.5 py-1 fw-bold text-uppercase" style="font-size: 0.75rem;">'.$row->provider.'</span>';
            })
            ->editColumn('entity', function ($row) {
                $cleanEntity = ucwords(str_replace('_', ' ', $row->entity));

                return $cleanEntity;
            })
            /*
             * "Skipped" is what the code calls a pause, and it is the wrong word on a
             * screen the client reads: it says nothing was imported when in fact a
             * slice finished, handed over, and the next job carried on from the page
             * it reached. A catalogue the size of Keybin's needs dozens of these, so
             * the log is mostly pauses and it read like mostly failures.
             */
            ->editColumn('status', function ($row) {
                [$label, $tone, $title] = match ($row->status) {
                    'success' => ['Complete', 'success', 'Finished the whole catalogue.'],
                    'failed'  => ['Failed', 'danger', 'Stopped on an error. Nothing already imported was lost.'],
                    'running' => ['Running', 'info', 'In progress now.'],
                    'skipped', 'paused' => ['Paused', 'warning', 'Reached the supplier\'s rate limit or its time slice, and handed over to the next run. Nothing was missed.'],
                    default   => [ucfirst((string) $row->status), 'warning', ''],
                };

                return '<span class="badge bg-'.$tone.'-subtle text-'.$tone.' px-2.5 py-1" title="'.e($title).'">'.$label.'</span>';
            })
            ->editColumn('message', function ($row) {
                return '<div class="text-truncate" style="max-width: 280px;" title="'.e($row->message).'">'.($row->message ?? '-').'</div>';
            })
            ->editColumn('started_at', function ($row) {
                return $row->started_at ? DataTableHelper::formatDateTime($row->started_at) : '-';
            })
            ->editColumn('completed_at', function ($row) {
                return $row->completed_at ? DataTableHelper::formatDateTime($row->completed_at) : '-';
            })
            ->addColumn('action', function ($row) {
                return '
                <div class="action-buttons">
                    <button
                        class="action-btn view-btn viewLog"
                        data-id="'.$row->id.'"
                        title="View Details">
                         <i class="ti ti-eye"></i>
                    </button>
                </div>';
            })
            ->rawColumns(['provider', 'entity', 'status', 'message', 'action'])
            ->make(true);
    }

    public function view(SyncLog $syncLog)
    {
        return response()->json($syncLog);
    }
}
