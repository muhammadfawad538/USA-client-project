<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\StoreCredit;
use App\Services\Storefront\LoyaltyLedger;
use App\Services\Storefront\StoreCreditLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Validation\ValidationException;

/**
 * A customer's store credit and DV Gold ledgers, from the admin side.
 *
 * Every write here goes through the same StoreCreditLedger/LoyaltyLedger the
 * storefront itself uses -- grant()/adjust() -- never a direct update() on a
 * balance column, so a manual correction leaves the same kind of audit row an
 * automatic one would, and redemption/expiry still see it correctly afterwards.
 */
class CustomerLedgersController extends Controller
{
    public function __construct(
        private readonly StoreCreditLedger $storeCredit,
        private readonly LoyaltyLedger $loyalty,
    ) {
    }

    public function credits(Customer $customer): View
    {
        $currency = $customer->currency ?: 'USD';

        return view('admin.customer-ledgers.credits', [
            'customer' => $customer,
            'currency' => $currency,
            'balance'  => $this->storeCredit->balance($customer, $currency),
            'grants'   => StoreCredit::forCustomer($customer->id)->latest('id')->get(),
        ]);
    }

    public function grantCredit(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'amount'        => ['required', 'numeric', 'min:0.01'],
            'currency'      => ['required', 'string', 'size:3'],
            'expiry_months' => ['nullable', 'integer', 'min:1', 'max:36'],
        ]);

        $this->storeCredit->grant(
            $customer,
            (float) $validated['amount'],
            strtoupper($validated['currency']),
            StoreCredit::SOURCE_ADMIN_GRANT,
            $validated['expiry_months'] ?? null
        );

        return back()->with('status', 'Store credit granted.');
    }

    public function loyalty(Customer $customer): View
    {
        return view('admin.customer-ledgers.loyalty', [
            'customer' => $customer,
            'balance'  => $this->loyalty->balance($customer),
            'history'  => LoyaltyEntry::forCustomer($customer->id)->latest('id')->limit(100)->get(),
        ]);
    }

    public function adjustLoyalty(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'points'      => ['required', 'integer', 'not_in:0'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->loyalty->adjust($customer, (int) $validated['points'], $validated['description']);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['points' => $e->getMessage()]);
        }

        return back()->with('status', 'Loyalty balance adjusted.');
    }
}
