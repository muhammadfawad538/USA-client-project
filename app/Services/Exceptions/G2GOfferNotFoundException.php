<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * G2G answered 404 for an offer id we already had on file.
 *
 * upsertOffer() PATCHes /v2/offers/{g2g_offer_id} whenever a mapping already has
 * one. If G2G no longer recognises that offer (deleted/expired on their side), the
 * product id itself can still be perfectly valid -- confirmed on product 2892,
 * where productAttributes() returned 200 for the cached g2g_product_id while the
 * offer id 404'd. Raised so the job can tell "the offer is stale" apart from "the
 * product is stale" and recover by creating a new offer instead of re-matching a
 * product that was never the problem.
 */
class G2GOfferNotFoundException extends RuntimeException
{
    public function __construct(public readonly string $g2gOfferId)
    {
        parent::__construct("G2G returned 404 for offer id \"{$g2gOfferId}\"; it no longer exists on G2G.");
    }
}
