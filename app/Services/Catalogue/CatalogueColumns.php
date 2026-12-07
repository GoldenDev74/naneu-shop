<?php

namespace App\Services\Catalogue;

/**
 * Colonnes du modèle Excel du catalogue. Le modèle et la lecture du fichier
 * importé partagent ces positions : les changer ici change les deux.
 */
final class CatalogueColumns
{
    public const REF = 0;
    public const NOM = 1;
    public const CATEGORIE = 2;
    public const CODE_BARRES = 3;
    public const PRIX_VENTE = 4;
    public const PRIX_ACHAT = 5;
    public const FOURNISSEUR = 6;
    public const SEUIL = 7;
    public const PERISSABLE = 8;
    public const QUANTITE = 9;
    public const PEREMPTION = 10;

    /** @var list<string> */
    public const HEADERS = [
        'Référence', 'Nom', 'Catégorie', 'Code-barres', 'Prix de vente', "Prix d'achat",
        'Fournisseur', "Seuil d'alerte", 'Périssable', 'Quantité reçue', 'Date de péremption',
    ];

    public const SHEET_PRODUCTS = 'Produits';
    public const SHEET_LISTS = 'Listes';
    public const SHEET_GUIDE = "Mode d'emploi";

    public const OUI = 'Oui';
    public const NON = 'Non';

    /** Lettre Excel d'une colonne (0 → A). */
    public static function letter(int $index): string
    {
        return chr(ord('A') + $index);
    }
}
