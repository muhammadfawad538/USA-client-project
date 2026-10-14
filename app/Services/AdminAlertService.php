<?php

namespace App\Services;

use App\Models\AdminAlert;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Raises and manages operator alerts — plan section 12.
 *
 * Every alert is persisted first. Outbound delivery can be layered on later, but
 * the record must survive regardless: mail being broken is itself an alertable
 * condition, so an alerting system that depends on mail can fail exactly when it
 * matters.
 */
class AdminAlertService
{
    /**
     * Raise an alert, or fold it into the matching open one.
     *
     * Repeats bump a counter rather than adding rows, so one persistent problem
     * stays one line in the dashboard instead of burying everything else.
     */
    public function raise(
        string $type,
        string $title,
        string $message,
        string $dedupeKey,
        string $severity = AdminAlert::SEVERITY_WARNING,
        array $context = []
    ): AdminAlert {
        $existing = AdminAlert::where('dedupe_key', $dedupeKey)
            ->whereIn('status', [AdminAlert::STATUS_OPEN, AdminAlert::STATUS_ACKNOWLEDGED])
            ->first();

        if ($existing) {
            return $this->recordRecurrence($existing, $message, $context);
        }

        try {
            $alert = AdminAlert::create([
                'type'          => $type,
                'severity'      => $severity,
                'title'         => $title,
                'message'       => $message,
                'context'       => $context,
                'dedupe_key'    => $dedupeKey,
                'occurrences'   => 1,
                'status'        => AdminAlert::STATUS_OPEN,
                'first_seen_at' => now(),
                'last_seen_at'  => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Another request raised the same alert between the check above and this
            // insert. The unique index is what makes concurrent raises safe; fold
            // into whichever row won.
            $alert = AdminAlert::where('dedupe_key', $dedupeKey)
                ->whereIn('status', [AdminAlert::STATUS_OPEN, AdminAlert::STATUS_ACKNOWLEDGED])
                ->first();

            return $alert ? $this->recordRecurrence($alert, $message, $context) : throw $e;
        }

        $this->log($alert);

        return $alert;
    }

    private function recordRecurrence(AdminAlert $alert, string $message, array $context): AdminAlert
    {
        $alert->increment('occurrences');

        $alert->forceFill([
            'last_seen_at' => now(),
            'message'      => $message,
            'context'      => $context,
            // A problem recurring after someone acknowledged it is unacknowledged
            // again — it clearly was not dealt with.
            'status'       => AdminAlert::STATUS_OPEN,
        ])->save();

        return $alert;
    }

    private function log(AdminAlert $alert): void
    {
        $line = sprintf('[ALERT:%s] %s — %s', strtoupper($alert->severity), $alert->title, $alert->message);

        match ($alert->severity) {
            AdminAlert::SEVERITY_CRITICAL => Log::critical($line, ['alert_id' => $alert->id]),
            AdminAlert::SEVERITY_INFO     => Log::info($line, ['alert_id' => $alert->id]),
            default                       => Log::warning($line, ['alert_id' => $alert->id]),
        };
    }

    public function acknowledge(AdminAlert $alert, ?string $by = null): AdminAlert
    {
        $alert->forceFill([
            'status'          => AdminAlert::STATUS_ACKNOWLEDGED,
            'acknowledged_by' => $by,
            'acknowledged_at' => now(),
        ])->save();

        return $alert;
    }

    public function resolve(AdminAlert $alert): AdminAlert
    {
        $alert->forceFill([
            'status'      => AdminAlert::STATUS_RESOLVED,
            'resolved_at' => now(),
        ])->save();

        return $alert;
    }

    /**
     * Close an open alert automatically because the condition has cleared.
     *
     * Used when the system can see the problem has gone — stock returning, a wallet
     * being topped up — so operators are not left dismissing stale warnings.
     */
    public function resolveByDedupeKey(string $dedupeKey): int
    {
        return AdminAlert::where('dedupe_key', $dedupeKey)
            ->whereIn('status', [AdminAlert::STATUS_OPEN, AdminAlert::STATUS_ACKNOWLEDGED])
            ->update([
                'status'      => AdminAlert::STATUS_RESOLVED,
                'resolved_at' => now(),
            ]);
    }

    // ---------------------------------------------------------------------
    // Typed helpers. Callers use these rather than raise() directly, so the
    // dedupe keys for a given condition are defined in exactly one place.
    // ---------------------------------------------------------------------

    /** An order no supplier could fill. The customer paid; nothing was bought. */
    public function orderFailed(string $orderReference, string $detail, array $context = []): AdminAlert
    {
        return $this->raise(
            AdminAlert::TYPE_ORDER_FAILED,
            'Order could not be fulfilled',
            sprintf('Order %s could not be fulfilled by any supplier. %s', $orderReference, $detail),
            'order-failed:'.$orderReference,
            AdminAlert::SEVERITY_CRITICAL,
            $context + ['order_reference' => $orderReference]
        );
    }

    /**
     * A supplier gave no confirmed answer, so the order may or may not exist there.
     * Critical because money may already have moved and only a human can tell.
     */
    public function orderNeedsReconciliation(
        string $orderReference,
        string $supplierKey,
        string $detail,
        array $context = []
    ): AdminAlert {
        return $this->raise(
            AdminAlert::TYPE_ORDER_UNRESOLVED,
            'Order needs manual reconciliation',
            sprintf(
                'No confirmed response from %s for order %s. Check the %s account before retrying — the purchase may already exist. %s',
                $supplierKey,
                $orderReference,
                $supplierKey,
                $detail
            ),
            'order-unresolved:'.$orderReference,
            AdminAlert::SEVERITY_CRITICAL,
            $context + ['order_reference' => $orderReference, 'supplier' => $supplierKey]
        );
    }

    public function outOfStockEverywhere(int $productId, string $productName = ''): AdminAlert
    {
        return $this->raise(
            AdminAlert::TYPE_OUT_OF_STOCK,
            'Product out of stock at every supplier',
            sprintf(
                'No supplier currently has %s in stock. Its marketplace listings should be unpublished until stock returns.',
                $productName !== '' ? '"'.$productName.'"' : 'product #'.$productId
            ),
            'out-of-stock:'.$productId,
            AdminAlert::SEVERITY_WARNING,
            ['product_id' => $productId, 'product_name' => $productName]
        );
    }

    /** Stock returned, so the matching alert closes itself. */
    public function stockRestored(int $productId): int
    {
        return $this->resolveByDedupeKey('out-of-stock:'.$productId);
    }

    public function walletLow(string $supplierKey, float $balance, string $currency, float $threshold): AdminAlert
    {
        return $this->raise(
            AdminAlert::TYPE_WALLET_LOW,
            'Supplier wallet balance is low',
            sprintf(
                '%s balance is %s %s, below the configured minimum of %s %s. Orders will start failing once it reaches zero.',
                ucfirst($supplierKey),
                number_format($balance, 2),
                $currency,
                number_format($threshold, 2),
                $currency
            ),
            sprintf('wallet-low:%s:%s', $supplierKey, strtoupper($currency)),
            AdminAlert::SEVERITY_CRITICAL,
            ['supplier' => $supplierKey, 'balance' => $balance, 'currency' => $currency, 'threshold' => $threshold]
        );
    }

    public function walletRestored(string $supplierKey, string $currency): int
    {
        return $this->resolveByDedupeKey(sprintf('wallet-low:%s:%s', $supplierKey, strtoupper($currency)));
    }

    public function supplierOutage(string $supplierKey, string $detail, int $minutesDown = 0): AdminAlert
    {
        return $this->raise(
            AdminAlert::TYPE_SUPPLIER_OUTAGE,
            'Supplier API unreachable',
            sprintf(
                '%s has been failing%s. Catalog syncs and routing will skip it until it recovers. %s',
                ucfirst($supplierKey),
                $minutesDown > 0 ? sprintf(' for %d minute(s)', $minutesDown) : '',
                $detail
            ),
            'supplier-outage:'.$supplierKey,
            AdminAlert::SEVERITY_WARNING,
            ['supplier' => $supplierKey, 'minutes_down' => $minutesDown]
        );
    }

    public function supplierRecovered(string $supplierKey): int
    {
        return $this->resolveByDedupeKey('supplier-outage:'.$supplierKey);
    }

    /**
     * A supplier flagged a risk change on a SKU via a risk-postback-style webhook.
     * The affected SKU is paused automatically; this is the notification that it
     * needs reviewing before it goes back on sale.
     *
     * Currently unused -- its only caller (CodesWholesale's risk postback) was
     * removed at the client's request. Left in place as generic infrastructure
     * for any future supplier with a similar risk-notification webhook.
     */
    public function supplierRiskNotification(string $supplierKey, string $sku, string $detail, array $context = []): AdminAlert
    {
        return $this->raise(
            AdminAlert::TYPE_SUPPLIER_RISK,
            'Supplier risk notification',
            sprintf('%s flagged a risk change for SKU %s. It has been paused pending review. %s', ucfirst($supplierKey), $sku, $detail),
            sprintf('supplier-risk:%s:%s', $supplierKey, $sku),
            AdminAlert::SEVERITY_CRITICAL,
            $context + ['supplier' => $supplierKey, 'sku' => $sku]
        );
    }

    /**
     * New stock has appeared at a supplier.
     *
     * Informational rather than a warning: nothing is wrong, but new products are
     * revenue sitting unlisted until someone looks at them, and the catalogue sync
     * previously only recorded the count in a log line nobody reads.
     *
     * Deduped per supplier per day, so a supplier syncing every three hours raises
     * one alert that counts up rather than eight separate ones.
     */
    public function newProductsAvailable(string $supplierKey, int $count, array $samples = []): AdminAlert
    {
        return $this->raise(
            AdminAlert::TYPE_NEW_PRODUCTS,
            sprintf('%d new product(s) from %s', $count, ucfirst($supplierKey)),
            sprintf(
                '%s added %d product(s) to its catalogue. They are in the products list and are not listed on any marketplace until switched on.',
                ucfirst($supplierKey),
                $count
            ),
            'new-products:'.$supplierKey.':'.now()->toDateString(),
            AdminAlert::SEVERITY_INFO,
            ['supplier' => $supplierKey, 'count' => $count, 'examples' => array_slice($samples, 0, 5)]
        );
    }

    public function catalogSyncFailed(string $supplierKey, string $detail): AdminAlert
    {
        return $this->raise(
            AdminAlert::TYPE_SYNC_FAILED,
            'Catalog sync failed',
            sprintf('The catalog sync for %s failed. Existing product data was left untouched. %s', ucfirst($supplierKey), $detail),
            'sync-failed:'.$supplierKey,
            AdminAlert::SEVERITY_WARNING,
            ['supplier' => $supplierKey]
        );
    }
}
