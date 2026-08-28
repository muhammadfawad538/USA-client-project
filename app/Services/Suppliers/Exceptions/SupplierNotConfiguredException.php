<?php

namespace App\Services\Suppliers\Exceptions;

/**
 * Thrown when a supplier is used before its credentials exist.
 *
 * Distinct from an auth failure: this means nothing was ever configured, so there
 * is no point retrying until someone supplies the keys.
 */
class SupplierNotConfiguredException extends SupplierException
{
    public static function for(string $supplierKey): self
    {
        return new self(
            sprintf(
                'Supplier "%s" has no credentials configured. Set them in config/services.php via .env before using it.',
                $supplierKey
            ),
            $supplierKey
        );
    }
}
