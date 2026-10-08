<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Select All on This Page" vs "Select All Pages" on the Marketplace
 * Listings screen, and the stale-selection fix that goes with them.
 *
 * The actual selection state lives in the browser (a JS Set persisted to
 * localStorage -- see index.blade.php's own STORAGE_KEY docblock), so a
 * server-side feature test cannot drive a click and assert a DOM result the
 * way a browser test would; this project has no JS test runner (the same
 * constraint MarketplaceListingsBulkPushButtonTest already documents). What
 * these tests verify instead is the two things a server-rendered page test
 * actually can: (a) the rendered markup and script contain the right
 * elements wired to the right handlers, each scoped to the right data
 * source, and (b) the filteredIds endpoint and the index page's own
 * pagination/filtering -- the real server-side data "Select All Pages" and
 * "page-only" selection both depend on -- keep working together correctly.
 * MarketplaceListingFilteredIdsTest already covers the endpoint itself in
 * depth; this file does not repeat that.
 */
class MarketplaceListingsSelectionModesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(array $overrides = []): Product
    {
        $n = Product::count() + 1;

        return Product::create(array_merge(['slug' => 'product-'.$n, 'name' => 'Product '.$n], $overrides));
    }

    private function visit(array $query = [])
    {
        return $this->actingAs($this->admin())
            ->get(route('admin.marketplace.listings.index', $query));
    }

    // --------------------------------------------------- 1. page-only selection

    public function test_the_page_checkbox_keeps_its_select_all_on_this_page_title(): void
    {
        $this->visit()->assertOk()->assertSee('title="Select all on this page"', false);
    }

    /**
     * The per-page checkbox's own handler must only ever touch rendered rows
     * -- no fetch, no reach beyond this page. Asserted by locating the
     * handler block in the rendered script and confirming nothing inside it
     * references filteredIdsUrl, while also confirming the handler iterates
     * rowCheckboxes() (this page's own elements) instead.
     */
    public function test_the_page_checkbox_handler_never_fetches_beyond_this_page(): void
    {
        $script = $this->selectionScript();

        $handlerStart = strpos($script, "selectAll.addEventListener('change'");
        $this->assertNotFalse($handlerStart, 'The page checkbox change handler must exist.');

        $handlerEnd = strpos($script, "if (selectAllPagesCheckbox)", $handlerStart);
        $this->assertNotFalse($handlerEnd, 'The select-all-pages block must follow the page handler.');

        $handlerBlock = substr($script, $handlerStart, $handlerEnd - $handlerStart);

        $this->assertStringContainsString('rowCheckboxes()', $handlerBlock);
        $this->assertStringNotContainsString('filteredIdsUrl', $handlerBlock);
    }

    /**
     * The page checkbox must stay a pure, safe add/remove of this page's own
     * rows -- it must never discard an existing "Select All Pages" selection
     * just because this page's rows happen to already be members of it.
     * Adding an already-selected id is a correct no-op, not a bug to "fix"
     * by collapsing a deliberate 5000+ product selection down to 25; the
     * bulk bar's own scope label (see the next test) is what makes a large,
     * all-pages count self-explanatory instead.
     */
    public function test_checking_the_page_box_never_discards_an_existing_selection(): void
    {
        $script = $this->selectionScript();

        $handlerStart = strpos($script, "selectAll.addEventListener('change'");
        $handlerEnd = strpos($script, "if (selectAllPagesCheckbox)", $handlerStart);
        $handlerBlock = substr($script, $handlerStart, $handlerEnd - $handlerStart);

        $this->assertStringNotContainsString('selectedIds = ', $handlerBlock, 'The page checkbox must never replace the whole selection, only add/remove its own rows.');
        $this->assertStringContainsString('selectedIds.add(id)', $handlerBlock);
        $this->assertStringContainsString('selectedIds.delete(id)', $handlerBlock);

        // The "all pages selected" flag must only be cleared on the
        // unchecking (removal) branch -- clearing it on every toggle
        // regardless of direction would hide the scope label on a no-op
        // check while selectedIds still held every matching product.
        $uncheckBranchStart = strpos($handlerBlock, 'selectedIds.delete(id)');
        $this->assertGreaterThan(
            $uncheckBranchStart,
            strpos($handlerBlock, 'clearAllFilteredFlag()'),
            'clearAllFilteredFlag() must only run after the delete, in the unchecking branch.'
        );
    }

    /** The bulk bar must say so, out loud, whenever the count reflects every matching product rather than a hand-built selection. */
    public function test_the_bulk_bar_labels_an_all_pages_selection_explicitly(): void
    {
        $script = $this->selectionScript();

        $this->assertStringContainsString('bulkScope', $script);
        $this->assertStringContainsString('every product matching these filters', $script);
    }

    // --------------------------------------------------- 2. all-pages selection

    public function test_the_select_all_pages_control_shows_the_true_total_across_every_page(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->product(['store_category' => 'gift_cards']);
        }
        $this->product(['store_category' => 'game_keys']); // must not count

        // 25 per page (see MarketplaceListingsController::index()), so this proves
        // the figure is the full filtered count, not just what one page renders.
        $this->visit(['category' => 'gift_cards'])
            ->assertOk()
            ->assertSee('Select all 30 product(s) across all pages');
    }

    /**
     * It must be a real checkbox of its own, not a link styled as plain
     * text -- the client's own complaint was that the previous button
     * version was too easy to mistake for (or conflate with) the per-page
     * header checkbox.
     */
    public function test_the_select_all_pages_control_is_a_real_checkbox_not_a_styled_link(): void
    {
        $this->visit()
            ->assertOk()
            ->assertSee('type="checkbox" class="form-check-input" id="selectAllPages"', false)
            ->assertDontSee('btn btn-sm btn-link p-0" id="selectAllPages"', false);
    }

    /** The select-all-pages checkbox's own handler, and only that one, reaches across every page via filteredIds. */
    public function test_the_select_all_pages_handler_uses_the_filtered_ids_endpoint(): void
    {
        $script = $this->selectionScript();

        $handlerStart = strpos($script, "selectAllPagesCheckbox.addEventListener('change'");
        $this->assertNotFalse($handlerStart, 'The select-all-pages change handler must exist.');

        $handlerBlock = substr($script, $handlerStart, 1400);

        $this->assertStringContainsString('filteredIdsUrl', $handlerBlock);
        $this->assertStringContainsString('markAllFilteredSelected', $handlerBlock);
    }

    /** Unchecking it (once it was actually representing "all of them") clears the whole selection -- the same end state Clear Selection produces. */
    public function test_unchecking_select_all_pages_clears_the_whole_selection(): void
    {
        $script = $this->selectionScript();

        $handlerStart = strpos($script, "selectAllPagesCheckbox.addEventListener('change'");
        $handlerBlock = substr($script, $handlerStart, 1400);

        $this->assertStringContainsString('if (!checking)', $handlerBlock);
        $this->assertStringContainsString('selectedIds = new Set();', $handlerBlock);
    }

    // --------------------------------------------------- 3. pagination persistence

    /**
     * Selection itself is client-side (localStorage), but what it depends on
     * server-side -- the page rendering the *correct* rows for its own page
     * number under a filter, and every row's checkbox carrying the right
     * product id for applySelectionToPage() to re-apply the persisted
     * selection against -- must still work after this change.
     */
    public function test_each_page_renders_its_own_distinct_rows_with_their_own_ids(): void
    {
        $ids = [];
        for ($i = 0; $i < 30; $i++) {
            $ids[] = $this->product(['store_category' => 'gift_cards'])->id;
        }

        $page1Ids = $this->rowIds($this->visit(['category' => 'gift_cards', 'page' => 1])->assertOk()->getContent());
        $page2Ids = $this->rowIds($this->visit(['category' => 'gift_cards', 'page' => 2])->assertOk()->getContent());

        // 25 per page (see MarketplaceListingsController::index()).
        $this->assertCount(25, $page1Ids);
        $this->assertCount(5, $page2Ids);
        $this->assertEmpty(array_intersect($page1Ids, $page2Ids), 'No row id may appear on both pages.');
        $this->assertEqualsCanonicalizing($ids, array_merge($page1Ids, $page2Ids), 'Together, both pages must account for every matching product.');
    }

    /** @return array<int, int> every row checkbox's product id, in the order rendered */
    private function rowIds(string $html): array
    {
        preg_match_all('/class="form-check-input listing-select"\s+value="(\d+)"/', $html, $matches);

        return array_map('intval', $matches[1]);
    }

    public function test_the_persisted_selection_is_reapplied_on_every_page_load(): void
    {
        $script = $this->selectionScript();

        // applySelectionToPage() (which re-checks rows against the persisted
        // selectedIds) must still run unconditionally on every load, same as
        // before this change.
        $this->assertStringContainsString('applySelectionToPage();', $script);
        $this->assertStringContainsString('loadSelection()', $script);
    }

    // --------------------------------------------------- 4. stale selection on filter change

    public function test_a_stale_selection_from_a_different_filter_is_cleared_on_load(): void
    {
        $script = $this->selectionScript();

        $this->assertStringContainsString('SELECTION_FILTER_KEY', $script);
        $this->assertStringContainsString('clearSelectionIfFilterChanged', $script);
        $this->assertStringContainsString('storedFilterKey !== currentFilterKey()', $script);
    }

    /** The clearing logic runs regardless of which filter is active -- it is not itself gated behind a specific filter value. */
    public function test_the_stale_selection_check_runs_on_every_filter(): void
    {
        foreach ([[], ['listed' => 'g2g'], ['listed' => 'g2a'], ['category' => 'gift_cards']] as $query) {
            $this->visit($query)->assertOk()->assertSee('clearSelectionIfFilterChanged', false);
        }
    }

    // --------------------------------------------------- 5. Enable G2G/G2A reliability

    /**
     * Enable G2G/Enable G2A are pure consumers of whatever is currently
     * selected -- they read selected() and post to bulkToggle, nothing more.
     * They must never themselves add/remove ids from selectedIds or write to
     * its localStorage key, which would make them silently interact with
     * (and corrupt) whichever selection mode -- page-only or all-pages --
     * is active. Verified by isolating wireEnableAllCheckbox()'s own
     * function body and confirming what it does and does not reference.
     */
    public function test_enable_all_checkboxes_read_the_selection_but_never_mutate_it(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $this->assertNotFalse($fnStart, 'wireEnableAllCheckbox() must exist.');

        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $this->assertNotFalse($fnEnd, 'Both checkboxes must be wired right after the function is defined.');

        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        // Reads the current selection to act on it.
        $this->assertStringContainsString('selected()', $fnBody);
        $this->assertStringContainsString('bulkUrl', $fnBody);

        // Never mutates it.
        $this->assertStringNotContainsString('selectedIds.add', $fnBody);
        $this->assertStringNotContainsString('selectedIds.delete', $fnBody);
        $this->assertStringNotContainsString('selectedIds =', $fnBody);
        $this->assertStringNotContainsString('saveSelection(', $fnBody);
    }

    /** Both header switches are actually wired through that same function, not some separate/duplicated path. */
    public function test_both_enable_all_checkboxes_are_wired_through_the_same_function(): void
    {
        $script = $this->selectionScript();

        $this->assertStringContainsString("wireEnableAllCheckbox('enableAllG2G', 'g2g');", $script);
        $this->assertStringContainsString("wireEnableAllCheckbox('enableAllG2A', 'g2a');", $script);
    }

    /**
     * The traced UX defect: Bootstrap's own CSS has no rule at all for
     * .form-switch:indeterminate, so a mixed-enablement selection (checked
     * stays false, indeterminate becomes true) rendered pixel-identical to
     * nothing-enabled -- there was no way to tell "some selected products
     * are enabled" apart from "none are". Fixed by a scoped CSS rule and a
     * dedicated class on exactly the two controls that need it, not a
     * change to checked/indeterminate's own (already correct) computation.
     */
    public function test_the_enable_all_switches_have_a_visible_indeterminate_style(): void
    {
        $html = $this->visit()->assertOk()->getContent();

        $this->assertStringContainsString('.enable-all-switch:indeterminate', $html);
        $this->assertStringContainsString('id="enableAllG2G" title=', $html);
        $this->assertStringContainsString('id="enableAllG2A" title=', $html);

        // Both switches carry the class the new rule targets.
        $this->assertMatchesRegularExpression(
            '/class="form-check-input enable-all-switch"[^>]*id="enableAllG2G"/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/class="form-check-input enable-all-switch"[^>]*id="enableAllG2A"/',
            $html
        );
    }

    /** The checked/indeterminate computation in refreshEnableAllCheckboxes() itself must be untouched for the per-page-selection case. */
    public function test_checked_and_indeterminate_computation_is_unchanged(): void
    {
        $script = $this->selectionScript();

        $this->assertStringContainsString('header.checked = res.total > 0 && enabledCount === res.total;', $script);
        $this->assertStringContainsString('header.indeterminate = enabledCount > 0 && enabledCount < res.total;', $script);
    }

    /**
     * Select All Pages: the header switches must show a flat OFF, never
     * indeterminate, regardless of how many of the (potentially huge)
     * filtered set already happen to be enabled -- reflecting the real
     * count there made a correctly-computed partial state look identical to
     * "nothing selected at all". This is a display-only branch; it must not
     * touch wireEnableAllCheckbox() (the click behaviour), bulkToggle, or
     * bulkLimit.
     */
    public function test_select_all_pages_forces_the_header_switches_off_not_indeterminate(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function refreshEnableAllCheckboxes(');
        $this->assertNotFalse($fnStart, 'refreshEnableAllCheckboxes() must exist.');

        $fnEnd = strpos($script, 'function applySelectionToPage(', $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString('if (isAllFilteredSelected())', $fnBody);

        $branchStart = strpos($fnBody, 'if (isAllFilteredSelected())');
        $branchEnd = strpos($fnBody, '} else {', $branchStart);
        $branch = substr($fnBody, $branchStart, $branchEnd - $branchStart);

        $this->assertStringContainsString('h.checked = false;', $branch);
        $this->assertStringContainsString('h.indeterminate = false;', $branch);

        // The real counts are still fetched and still passed to the push
        // buttons either way -- only the header switches' own display is
        // forced in this branch.
        $this->assertStringContainsString('refreshPushButtons(res.total, res.g2g_enabled, res.g2a_enabled);', $fnBody);
    }

    /**
     * The click handler still reads the selection, and still never branches
     * on selection mode itself -- it acts on every selected id either way,
     * whether that came from a page or from Select All Pages, via batching
     * now rather than one request (see the batching tests below).
     */
    public function test_enable_all_click_behaviour_does_not_branch_on_selection_mode(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString('const ids = selected();', $fnBody);
        $this->assertStringNotContainsString('isAllFilteredSelected', $fnBody, 'The click handler must not branch on selection mode -- it already acts on every selected id either way.');
    }

    /**
     * A cancelled action, a request that did not fully complete, or a
     * failed one must all re-derive the checkbox's own checked/indeterminate
     * state from the server's real counts (refreshEnableAllCheckboxes())
     * rather than leaving a guessed state behind -- so it can never drift
     * from what is actually enabled.
     */
    public function test_enable_all_checkboxes_resync_from_the_server_on_every_non_success_path(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertSame(
            4,
            substr_count($fnBody, 'refreshEnableAllCheckboxes()'),
            'The cancel, batch-failure, request-failure, and all-batches-succeeded paths must all resync from the server.'
        );
    }

    /**
     * The actual second reported bug: a successful bulk enable/disable used
     * to wait 900ms and then reload the whole page -- which eventually
     * showed the right state for whatever was on screen, but never
     * confirmed anything for a Select-All-Pages selection's ids that are not
     * on the current page, and was slow/indirect even for the common case.
     * It must instead immediately set every visible .listing-toggle for the
     * marketplace just changed, for exactly the ids just acted on, and
     * re-derive the header's own state right away -- no reload, no delay.
     */
    public function test_a_successful_bulk_toggle_refreshes_visible_rows_immediately_without_reloading(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString('applyEnablementToVisibleRows(ids, marketplace, enabling)', $fnBody);
        $this->assertStringNotContainsString('location.reload', $fnBody);
    }

    /** applyEnablementToVisibleRows() itself must target exactly this marketplace's row toggles, for exactly the ids just acted on. */
    public function test_apply_enablement_to_visible_rows_targets_the_right_marketplace_and_ids(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function applyEnablementToVisibleRows(');
        $this->assertNotFalse($fnStart, 'applyEnablementToVisibleRows() must exist.');

        $fnEnd = strpos($script, 'function wireEnableAllCheckbox(', $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString('.listing-toggle[data-marketplace="${marketplace}"]', $fnBody);
        $this->assertStringContainsString('idSet.has(parseInt(toggle.dataset.product, 10))', $fnBody);
        $this->assertStringContainsString('toggle.checked = enabling', $fnBody);
    }

    /**
     * The actual remaining bug: a Select-All-Pages selection can easily
     * exceed the deliberate bulkToggle() cap (a 5,534-product selection
     * against a 500-per-request limit), and the earlier fix only refused
     * the action with a message -- it never actually enabled/disabled
     * anything for a selection that size. Fixed by splitting into
     * sequential batches of at most bulkLimit each, reusing the exact same
     * bulkToggle request shape per batch -- the cap itself (bulkLimit,
     * bulkToggle, BULK_LIMIT) is never touched, only how many times the
     * existing request is sent.
     */
    public function test_a_selection_larger_than_the_bulk_limit_is_split_into_sequential_batches(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString('for (let i = 0; i < ids.length; i += bulkLimit)', $fnBody);
        $this->assertStringContainsString('batches.push(ids.slice(i, i + bulkLimit));', $fnBody);
        $this->assertStringContainsString('product_ids: batches[index]', $fnBody, 'Each request must send one batch, not the whole selection.');
    }

    /** Each batch must wait for the previous one -- the next request is only sent from inside the previous one's own success callback. */
    public function test_batches_are_sent_sequentially_not_all_at_once(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString('const runBatch = (index) => {', $fnBody);
        $this->assertStringContainsString('runBatch(index + 1);', $fnBody);
        $this->assertStringContainsString('runBatch(0);', $fnBody);
    }

    /** A failed batch must stop the run rather than silently continuing past it, and must say so clearly. */
    public function test_a_failed_batch_stops_the_run_with_a_clear_message(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString('if (!ok || !res.status)', $fnBody);
        $this->assertStringContainsString('Stopped after batch', $fnBody);

        // The failure branch must not call runBatch() again -- the fix for this
        // must never let a run continue past its own first failure.
        $failBranchStart = strpos($fnBody, 'if (!ok || !res.status)');
        $failBranchEnd = strpos($fnBody, 'changedTotal += res.changed', $failBranchStart);
        $failBranch = substr($fnBody, $failBranchStart, $failBranchEnd - $failBranchStart);

        $this->assertStringNotContainsString('runBatch(', $failBranch);
    }

    /** <=500 selected (the common case) must still behave exactly as before: one request, the server's own message shown verbatim. */
    public function test_a_selection_within_the_bulk_limit_still_sends_exactly_one_request(): void
    {
        $script = $this->selectionScript();

        $fnStart = strpos($script, 'function wireEnableAllCheckbox(');
        $fnEnd = strpos($script, "wireEnableAllCheckbox('enableAllG2G'", $fnStart);
        $fnBody = substr($script, $fnStart, $fnEnd - $fnStart);

        $this->assertStringContainsString(
            'batches.length > 1',
            $fnBody,
            'The multi-batch-vs-single-batch branch must exist.'
        );
        $this->assertStringContainsString(': lastMessage;', $fnBody);
    }

    public function test_the_bulk_limit_constant_matches_the_controller_cap(): void
    {
        $script = $this->selectionScript();

        $this->assertStringContainsString('const bulkLimit = 500;', $script);
    }

    /** The confirmation prompt must still show the true, full selection size -- batching is an implementation detail, not something the person deciding has to account for. */
    public function test_the_confirm_prompt_still_shows_the_true_full_count(): void
    {
        $script = $this->selectionScript();

        $this->assertStringContainsString('List ${ids.length} product(s) on ${marketplace.toUpperCase()}?${cost}', $script);
    }

    private function selectionScript(): string
    {
        return $this->visit()->assertOk()->getContent();
    }
}
