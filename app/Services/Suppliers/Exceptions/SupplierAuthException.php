<?php

namespace App\Services\Suppliers\Exceptions;

/**
 * Thrown when a supplier has credentials configured, but they were refused.
 *
 * Distinct from SupplierNotConfiguredException: this means the client id/secret (or
 * API key) exist but the supplier's own auth endpoint would not issue a token for
 * them, so retrying immediately would not help until someone checks the value.
 */
class SupplierAuthException extends SupplierException
{
    public static function for(string $supplierKey, string $reason): self
    {
        return new self(
            sprintf('Supplier "%s" refused the credentials: %s', $supplierKey, $reason),
            $supplierKey
        );
    }
}
