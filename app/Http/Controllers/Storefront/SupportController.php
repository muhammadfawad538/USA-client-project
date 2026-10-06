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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    /**
     * Mirror a newly opened ticket to Freshdesk.
     *
     * Best-effort only: the local ticket is already saved and is what
     * `show`/`reply` run against, so a Freshdesk outage or misconfiguration
     * must not stop a customer from opening a ticket — it's logged and
     * swallowed instead. Skipped entirely when the domain/key aren't set,
     * so a dev environment with no Freshdesk credentials doesn't attempt
     * a call that can only fail.
     */
    private function syncToFreshdesk(SupportTicket $ticket, string $body): void
    {
        $domain = config('services.freshdesk.domain');
        $apiKey = config('services.freshdesk.api_key');

        if (! $domain || ! $apiKey) {
            return;
        }

        // Freshdesk's `type` field only accepts its own fixed values (Question,
        // Incident, Problem, Feature Request, Refund) — our category labels
        // ('Item not received', etc.) aren't among them, which is what produced
        // the 400 "invalid_value" error on the type field.
        $freshdeskType = match ($ticket->category) {
            'refund' => 'Refund',
            'not_received', 'faulty', 'replacement' => 'Problem',
            default => 'Question',
        };

        try {
            $response = Http::withBasicAuth($apiKey, 'X')
                ->post("https://{$domain}/api/v2/tickets", [
                    'name'        => Auth::guard('customer')->user()->name ?? 'Storefront Customer',
                    'email'       => Auth::guard('customer')->user()->email,
                    'subject'     => $ticket->subject ?? 'Refund Request - '.$ticket->reference,
                    'description' => $body ?? 'No details provided',
                    // Freshdesk: 2 = Open, 1 = Low priority.
                    'status'      => 2,
                    'priority'    => 1,
                    'type'        => $freshdeskType,
                    'tags'        => array_filter([$ticket->reference, $ticket->order_reference]),
                ]);

            // Temporary: Http::post() only throws on network-level failures, not on
            // a 4xx/5xx from Freshdesk itself — a bad API key or domain fails
            // silently without this, which is what happened to DV-9SQEIRRI.
            Log::info('Freshdesk API Response:', ['status' => $response->status(), 'body' => $response->json()]);
        } catch (\Throwable $e) {
            report($e);
        }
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

        $this->syncToFreshdesk($ticket, $validated['body']);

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
