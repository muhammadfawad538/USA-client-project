<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only visibility into Vault subscriptions, for support/reporting.
 *
 * No activation, renewal or cancellation lives here -- those are the shopper's own
 * actions via SubscriptionController, and there is still no payment gateway to
 * activate a paid subscription against from this side either. This screen exists
 * so the client can answer "what does this customer have" without a database
 * console, nothing more.
 */
class SubscriptionsController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status', 'all');
        $tier   = $request->query('tier', 'all');

        $subscriptions = Subscription::with('customer')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($tier !== 'all', fn ($q) => $q->where('tier', $tier))
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.subscriptions.index', [
            'subscriptions' => $subscriptions,
            'status'        => $status,
            'tier'          => $tier,
            'tiers'         => config('subscriptions.tiers'),
        ]);
    }

    public function show(Subscription $subscription): View
    {
        $subscription->load(['customer', 'perkClaims.giftCard', 'storeCredits']);

        return view('admin.subscriptions.show', [
            'subscription' => $subscription,
            'perks'        => $subscription->perks(),
        ]);
    }
}
