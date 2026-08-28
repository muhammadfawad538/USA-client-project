<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAlert;
use App\Services\AdminAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Operator view of the alert log — plan section 12.
 */
class AlertsController extends Controller
{
    public function __construct(private readonly AdminAlertService $alerts)
    {
    }

    public function index(Request $request): View
    {
        $status = $request->query('status', 'active');

        $alerts = AdminAlert::query()
            ->when($status === 'active', fn ($q) => $q->active())
            ->when($status !== 'active' && $status !== 'all', fn ($q) => $q->where('status', $status))
            // Critical first, then most recently seen — the order an operator should
            // work through them in. A CASE expression rather than MySQL's FIELD(),
            // so this behaves the same on SQLite where the tests run.
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->orderByDesc('last_seen_at')
            ->paginate(25)
            ->withQueryString();

        return view('admin.alerts.index', [
            'alerts'        => $alerts,
            'status'        => $status,
            'openCount'     => AdminAlert::where('status', AdminAlert::STATUS_OPEN)->count(),
            'criticalCount' => AdminAlert::active()->critical()->count(),
            'resolvedCount' => AdminAlert::where('status', AdminAlert::STATUS_RESOLVED)->count(),
        ]);
    }

    public function acknowledge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'alert_id' => ['required', 'integer', 'exists:admin_alerts,id'],
        ]);

        $alert = $this->alerts->acknowledge(
            AdminAlert::findOrFail($validated['alert_id']),
            Auth::user()?->email
        );

        return response()->json([
            'status'  => true,
            'message' => 'Alert acknowledged. It stays on the list until resolved.',
            'alert'   => ['id' => $alert->id, 'status' => $alert->status],
        ]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'alert_id' => ['required', 'integer', 'exists:admin_alerts,id'],
        ]);

        $alert = $this->alerts->resolve(AdminAlert::findOrFail($validated['alert_id']));

        return response()->json([
            'status'  => true,
            'message' => 'Alert resolved.',
            'alert'   => ['id' => $alert->id, 'status' => $alert->status],
        ]);
    }
}
