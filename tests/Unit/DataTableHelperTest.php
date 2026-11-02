<?php

namespace Tests\Unit;

use App\Helpers\DataTableHelper;
use Tests\TestCase;

class DataTableHelperTest extends TestCase
{
    private function assertHoldConfig(string $code, string $fulfillmentStatus, string $expectedLabel, string $expectedColor, string $expectedNextStep): void
    {
        $config = DataTableHelper::fulfillmentHoldConfig($code, $fulfillmentStatus);
        $this->assertSame($expectedLabel, $config['label'], "Label mismatch for {$code}/{$fulfillmentStatus}");
        $this->assertSame($expectedColor, $config['color'], "Color mismatch for {$code}/{$fulfillmentStatus}");
        $this->assertSame($expectedNextStep, $config['next_step'], "Next step mismatch for {$code}/{$fulfillmentStatus}");
    }

    // held status - retry advice
    public function test_mapping_missing_held(): void
    {
        $this->assertHoldConfig('MAPPING_MISSING', 'held', 'No Mapping', 'amber', 'Fix the product mapping, then retry.');
    }

    public function test_mapping_ambiguous_held(): void
    {
        $this->assertHoldConfig('MAPPING_AMBIGUOUS', 'held', 'Ambiguous Mapping', 'amber', 'Disambiguate the offer, then retry.');
    }

    public function test_product_deleted_held(): void
    {
        $this->assertHoldConfig('PRODUCT_DELETED', 'held', 'Product Deleted', 'red', 'Restore or remap the product, then retry.');
    }

    public function test_no_supplier_slug_held(): void
    {
        $this->assertHoldConfig('NO_SUPPLIER_SLUG', 'held', 'No Supplier SKU', 'red', 'Add a supplier offer, then retry.');
    }

    public function test_denomination_mismatch_held(): void
    {
        $this->assertHoldConfig('DENOMINATION_MISMATCH', 'held', 'Denomination Mismatch', 'amber', 'Update listing or product to match, then retry.');
    }

    public function test_quantity_over_cap_held(): void
    {
        $this->assertHoldConfig('QUANTITY_OVER_CAP', 'held', 'Qty Over Auto Cap', 'amber', 'Check the quantity is genuine. If it is, buy manually or ask Awais about the cap.');
    }

    public function test_below_cost_held(): void
    {
        $this->assertHoldConfig('BELOW_COST', 'held', 'Below Cost', 'red', 'Check the price and supplier cost. Only retry if you accept this margin.');
    }

    public function test_currency_unresolved_held(): void
    {
        $this->assertHoldConfig('CURRENCY_UNRESOLVED', 'held', 'Currency Unknown', 'amber', 'The marketplace did not state a currency. Check the order on the marketplace and ask Awais before retrying.');
    }

    public function test_all_suppliers_refused_held(): void
    {
        $this->assertHoldConfig('ALL_SUPPLIERS_REFUSED', 'held', 'All Suppliers Refused', 'red', 'Check supplier stock/offers, then retry.');
    }

    public function test_supplier_silence_held(): void
    {
        $this->assertHoldConfig('SUPPLIER_SILENCE', 'held', 'Supplier Silent', 'red', 'Check supplier account first — do not retry. Reconcile instead.');
    }

    public function test_unknown_held(): void
    {
        $this->assertHoldConfig('UNKNOWN', 'held', 'Unknown', 'gray', 'Reason not recognised. Check the full error and the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    // unknown status - never retry advice
    public function test_mapping_missing_unknown_never_retry(): void
    {
        $this->assertHoldConfig('MAPPING_MISSING', 'unknown', 'No Mapping', 'amber', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_mapping_ambiguous_unknown_never_retry(): void
    {
        $this->assertHoldConfig('MAPPING_AMBIGUOUS', 'unknown', 'Ambiguous Mapping', 'amber', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_product_deleted_unknown_never_retry(): void
    {
        $this->assertHoldConfig('PRODUCT_DELETED', 'unknown', 'Product Deleted', 'red', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_no_supplier_slug_unknown_never_retry(): void
    {
        $this->assertHoldConfig('NO_SUPPLIER_SLUG', 'unknown', 'No Supplier SKU', 'red', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_denomination_mismatch_unknown_never_retry(): void
    {
        $this->assertHoldConfig('DENOMINATION_MISMATCH', 'unknown', 'Denomination Mismatch', 'amber', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_quantity_over_cap_unknown_never_retry(): void
    {
        $this->assertHoldConfig('QUANTITY_OVER_CAP', 'unknown', 'Qty Over Auto Cap', 'amber', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_below_cost_unknown_never_retry(): void
    {
        $this->assertHoldConfig('BELOW_COST', 'unknown', 'Below Cost', 'red', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_currency_unresolved_unknown_never_retry(): void
    {
        $this->assertHoldConfig('CURRENCY_UNRESOLVED', 'unknown', 'Currency Unknown', 'amber', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_all_suppliers_refused_unknown_never_retry(): void
    {
        $this->assertHoldConfig('ALL_SUPPLIERS_REFUSED', 'unknown', 'All Suppliers Refused', 'red', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_supplier_silence_unknown_never_retry(): void
    {
        $this->assertHoldConfig('SUPPLIER_SILENCE', 'unknown', 'Supplier Silent', 'red', 'Check supplier account first — do not retry. Reconcile instead.');
    }

    public function test_unknown_unknown_never_retry(): void
    {
        $this->assertHoldConfig('UNKNOWN', 'unknown', 'Unknown', 'gray', 'Reason not recognised. Check the full error and the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_unknown_code_defaults(): void
    {
        $this->assertHoldConfig('NOT_A_REAL_CODE', 'held', 'Unknown', 'gray', 'Investigate the error, then retry.');
    }

    public function test_unknown_code_unknown_status(): void
    {
        $this->assertHoldConfig('NOT_A_REAL_CODE', 'unknown', 'Unknown', 'gray', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    public function test_purchased_status_no_retry_advice(): void
    {
        $config = DataTableHelper::fulfillmentHoldConfig('MAPPING_MISSING', 'purchased');
        $this->assertStringNotContainsString('retry', strtolower($config['next_step']));
    }

    // INSUFFICIENT_STOCK - held status (retry allowed once stock returns)
    public function test_insufficient_stock_held(): void
    {
        $this->assertHoldConfig('INSUFFICIENT_STOCK', 'held', 'Insufficient Stock', 'amber', 'Retry once stock returns.');
    }

    // INSUFFICIENT_STOCK - unknown status (never retry)
    public function test_insufficient_stock_unknown_never_retry(): void
    {
        $this->assertHoldConfig('INSUFFICIENT_STOCK', 'unknown', 'Insufficient Stock', 'amber', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }

    // QUANTITY_MISMATCH - held status
    public function test_quantity_mismatch_held(): void
    {
        $this->assertHoldConfig('QUANTITY_MISMATCH', 'held', 'Quantity Mismatch', 'amber', 'Reconcile with supplier — verify they delivered the exact quantity ordered. Do not retry until resolved.');
    }

    // QUANTITY_MISMATCH - unknown status (never retry)
    public function test_quantity_mismatch_unknown_never_retry(): void
    {
        $this->assertHoldConfig('QUANTITY_MISMATCH', 'unknown', 'Quantity Mismatch', 'amber', 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.');
    }
}