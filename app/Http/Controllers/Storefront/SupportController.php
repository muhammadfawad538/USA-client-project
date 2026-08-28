<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * A customer's own support tickets.
 *
 * Scoped to whoever is signed in at the query, not by checking an id afterwards.
 * Reading someone else's ticket would mean reading their order history and their
 * email, so the scope is the first thing every action does rather than the last.
 */
class SupportController extends Controller
{
    public function __construct(
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {}

    public function index(): View
    {
        return view('storefront.support.index', [
            'tickets' => $this->tickets()->latest()->get(),
        ] + $this->chrome());
    }

    public function create(): View
    {
        return view('storefront.support.create', [
            'categories' => SupportTicket::CATEGORIES,
        ] + $this->chrome());
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'subject'         => 'required|string|max:180',
            'category'        => 'required|string|in:'.implode(',', array_keys(SupportTicket::CATEGORIES)),
            'order_reference' => 'nullable|string|max:190',
            'body'            => 'required|string|max:4000',
        ]);

        $ticket = SupportTicket::create([
            'customer_id'     => Auth::guard('customer')->id(),
            'subject'         => $validated['subject'],
            'category'        => $validated['category'],
            'order_reference' => $validated['order_reference'] ?? null,
            'status'          => SupportTicket::STATUS_OPEN,
        ]);

        $ticket->messages()->create([
            'customer_id' => Auth::guard('customer')->id(),
            'body'        => $validated['body'],
        ]);

        return redirect()
            ->route('shop.support.show', $ticket->reference)
            ->with('storefront_notice', 'Ticket '.$ticket->reference.' opened. We will come back to you here.');
    }

    public function show(string $reference): View
    {
        $ticket = $this->tickets()->where('reference', $reference)->firstOrFail();

        return view('storefront.support.show', [
            // Internal notes are staff-only, so the customer's thread is the filtered
            // relation rather than everything on the ticket.
            'ticket'   => $ticket,
            'messages' => $ticket->visibleMessages()->oldest()->get(),
        ] + $this->chrome());
    }

    public function reply(Request $request, string $reference): RedirectResponse
    {
        $validated = $request->validate(['body' => 'required|string|max:4000']);

        $ticket = $this->tickets()->where('reference', $reference)->firstOrFail();

        $ticket->messages()->create([
            'customer_id' => Auth::guard('customer')->id(),
            'body'        => $validated['body'],
        ]);

        // A customer replying to a resolved ticket reopens it. The alternative is a
        // reply nobody is looking at, which is how a complaint becomes a chargeback.
        $ticket->update(['status' => SupportTicket::STATUS_OPEN, 'resolved_at' => null]);

        return back()->with('storefront_notice', 'Reply sent.');
    }

    /** Only this customer's tickets, scoped at the query. */
    private function tickets()
    {
        return SupportTicket::where('customer_id', Auth::guard('customer')->id());
    }

    private function chrome(): array
    {
        return [
            'navCategories'  => StoreCategory::storefrontCategories(),
            'shopRegions'    => app(\App\Services\Storefront\StorefrontCatalog::class)->availableRegions(),
            'activeRegion'   => $this->visitor->region(),
            'activeCurrency' => $this->visitor->currency(),
            'retailCurrency' => $this->visitor->retailCurrency(),
            'priceFormatter' => $this->prices,
        ];
    }
}
