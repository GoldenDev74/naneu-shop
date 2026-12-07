<?php

namespace App\Services\Catalogue;

use App\Data\EntryLineData;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\StockEntry;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;

/**
 * Applique une analyse sans erreur : met à jour ou crée les fiches, puis
 * enregistre un bon d'entrée « stock initial » par fournisseur pour les
 * lignes qui portent une quantité. Tout ou rien.
 */
class CatalogueImporter
{
    public const NOTE = 'Import Excel — stock initial';

    public function __construct(
        private readonly StockService $stock,
    ) {
    }

    /** @return array{updated: int, created: int, entries: list<StockEntry>} */
    public function apply(CatalogueAnalysis $analysis, User $user): array
    {
        if ($analysis->hasErrors()) {
            throw new \InvalidArgumentException('Le fichier contient des erreurs : rien n\'a été importé.');
        }

        return DB::transaction(function () use ($analysis, $user) {
            $mises = 0;
            $creees = 0;
            $piece = Unit::where('name', 'Pièce')->value('id');

            /** @var array<int, Product> $produits ligne → produit enregistré */
            $produits = [];

            // Les fiches d'abord : le prix d'achat et le fournisseur doivent
            // exister avant les bons d'entrée.
            foreach ($analysis->rows as $row) {
                if ($row->status === CatalogueRow::INCHANGE) {
                    $produits[$row->line] = $row->product;

                    continue;
                }

                $v = $row->values;
                $champs = [
                    'name'                => $v['name'],
                    'category_id'         => $v['category_id'],
                    'barcode'             => $v['barcode'],
                    'sale_price'          => $v['sale_price'],
                    'default_supplier_id' => $v['supplier_id'],
                    'alert_quantity'      => $v['alert_quantity'],
                    'is_perishable'       => $v['is_perishable'],
                ];
                if ($v['purchase_price'] !== null) {
                    $champs['last_purchase_price'] = $v['purchase_price'];
                }

                if ($row->product) {
                    $row->product->fill($champs)->save();
                    $produits[$row->line] = $row->product;
                    $mises++;
                } else {
                    $produits[$row->line] = Product::create([...$champs, 'sku' => Product::nextSku(), 'unit_id' => $piece]);
                    $creees++;
                }
            }

            $bons = [];
            $parFournisseur = collect($analysis->stockLines())->groupBy(fn (CatalogueRow $r) => $r->values['supplier_id'] ?? 0);

            foreach ($parFournisseur as $fournisseurId => $lignes) {
                $bons[] = $this->stock->receive(
                    $user,
                    $lignes->map(fn (CatalogueRow $r) => new EntryLineData(
                        productId: $produits[$r->line]->id,
                        quantity: (float) $r->values['quantity'],
                        purchasePrice: (int) $r->values['purchase_price'],
                        expiryDate: $r->values['expiry_date'],
                    ))->values()->all(),
                    ['supplier_id' => $fournisseurId ?: null, 'note' => self::NOTE],
                );
            }

            AuditLog::record('produits.import', $user, null, [
                'mis_a_jour' => $mises,
                'crees'      => $creees,
                'bons'       => array_map(fn (StockEntry $b) => $b->reference, $bons),
            ]);

            return ['updated' => $mises, 'created' => $creees, 'entries' => $bons];
        });
    }
}
