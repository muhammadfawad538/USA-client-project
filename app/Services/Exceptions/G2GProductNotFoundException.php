<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * G2G answered 404 for a product id we already had on file.
 *
 * G2G periodically retires or replaces catalog listings. SyncProductToG2GJob
 * trusts a mapping's cached g2g_product_id forever once set, so without this
 * the product dead-ends on every future run against an id G2G no longer
 * recognises. Raised so the job can tell "this id is stale" apart from every
 * other failure and re-match exactly once instead of failing for good.
 */
class G2GProductNotFoundException extends RuntimeException
{
    public function __construct(public readonly string $g2gProductId)
    {
        parent::__construct("G2G returned 404 for product id \"{$g2gProductId}\"; it no longer exists on G2G.");
    }
}
