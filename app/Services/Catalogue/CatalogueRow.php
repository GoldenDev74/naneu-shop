<?php

namespace App\Services\Catalogue;

use App\Models\Product;

/**
 * Une ligne du fichier importé, une fois lue et contrôlée.
 *
 * `values` contient : name, category_id, barcode, sale_price,
 * purchase_price (null = inchangé), supplier_id, alert_quantity,
 * is_perishable, quantity (null = pas d'entrée de stock), expiry_date (?Carbon).
 */
final class CatalogueRow
{
    public const MAJ = 'maj';
    public const NOUVEAU = 'nouveau';
    public const INCHANGE = 'inchange';
    public const ERREUR = 'erreur';

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly int $line,
        public readonly ?Product $product,
        public readonly array $values,
        public readonly string $status,
        public readonly array $errors = [],
        public readonly array $warnings = [],
    ) {
    }

    public function reference(): ?string
    {
        return $this->product?->sku;
    }

    public function addsStock(): bool
    {
        return $this->status !== self::ERREUR && ($this->values['quantity'] ?? 0) > 0;
    }
}
