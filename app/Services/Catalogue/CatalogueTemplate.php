<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use App\Models\Supplier;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Modèle Excel du catalogue, pré-rempli avec les produits actifs. Le client
 * complète les colonnes vertes (prix d'achat, fournisseur, périssable,
 * quantité, péremption) puis le renvoie par l'écran d'import.
 */
class CatalogueTemplate
{
    /** Lignes vides équipées des listes de choix sous les produits, pour les ajouts. */
    public const EXTRA_ROWS = 500;

    private const A_REMPLIR = [
        CatalogueColumns::PRIX_ACHAT, CatalogueColumns::FOURNISSEUR, CatalogueColumns::PERISSABLE,
        CatalogueColumns::QUANTITE, CatalogueColumns::PEREMPTION,
    ];

    /** @param  bool  $withSalePrices  false hors gérance : la colonne Prix de vente reste vide (ignorée à l'import). */
    public function build(bool $withSalePrices = true): Spreadsheet
    {
        $classeur = new Spreadsheet();
        $classeur->getProperties()->setTitle('Catalogue '.config('naneu.shop.name', 'Naneu Shop'))->setCreator('Naneu Shop');

        $produits = $classeur->getActiveSheet()->setTitle(CatalogueColumns::SHEET_PRODUCTS);
        $fournisseurs = Supplier::query()->active()->orderBy('name')->pluck('name')->all();

        $listes = $this->feuilleListes($classeur, $fournisseurs);
        $derniere = $this->remplirProduits($produits, $withSalePrices);
        $this->mettreEnForme($produits, $derniere, count($fournisseurs));
        $this->feuilleModeEmploi($classeur);

        $listes->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $classeur->setActiveSheetIndex(0);

        return $classeur;
    }

    /** @return int numéro de la dernière ligne de produit */
    private function remplirProduits(Worksheet $feuille, bool $avecPrixVente): int
    {
        $feuille->fromArray(CatalogueColumns::HEADERS, null, 'A1');

        $lignes = Product::query()
            ->where('products.is_active', true)
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->with('defaultSupplier:id,name')
            ->orderByRaw('categories.name is null')
            ->orderBy('categories.name')
            ->orderBy('products.name')
            ->get(['products.*', 'categories.name as nom_categorie'])
            ->map(fn (Product $p) => [
                $p->sku,
                $p->name,
                $p->nom_categorie,
                $p->barcode,
                $avecPrixVente ? $p->sale_price : null,
                $p->last_purchase_price ?: null,
                $p->defaultSupplier?->name,
                (float) $p->alert_quantity,
                $p->is_perishable ? CatalogueColumns::OUI : CatalogueColumns::NON,
                null,
                null,
            ])
            ->all();

        if ($lignes !== []) {
            $feuille->fromArray($lignes, null, 'A2', true);
        }

        // Code-barres en texte : sinon Excel affiche 6.1E+12 et perd les zéros de tête.
        foreach ($lignes as $i => $ligne) {
            if (filled($ligne[CatalogueColumns::CODE_BARRES])) {
                $feuille->setCellValueExplicit('D'.($i + 2), (string) $ligne[CatalogueColumns::CODE_BARRES], DataType::TYPE_STRING);
            }
        }

        return count($lignes) + 1;
    }

    /** @param  list<string>  $fournisseurs */
    private function feuilleListes(Spreadsheet $classeur, array $fournisseurs): Worksheet
    {
        $listes = $classeur->createSheet()->setTitle(CatalogueColumns::SHEET_LISTS);

        foreach ($fournisseurs as $i => $nom) {
            $listes->setCellValue('A'.($i + 1), $nom);
        }

        $listes->setCellValue('B1', CatalogueColumns::OUI);
        $listes->setCellValue('B2', CatalogueColumns::NON);

        return $listes;
    }

    private function mettreEnForme(Worksheet $feuille, int $derniere, int $nbFournisseurs): void
    {
        $fin = $derniere + self::EXTRA_ROWS;
        $derniereColonne = CatalogueColumns::letter(count(CatalogueColumns::HEADERS) - 1);

        $feuille->freezePane('A2');
        $feuille->setAutoFilter("A1:{$derniereColonne}{$derniere}");
        $feuille->getStyle("A1:{$derniereColonne}1")->getFont()->setBold(true);
        $feuille->getStyle("A1:{$derniereColonne}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F7A4D');
        $feuille->getStyle("A1:{$derniereColonne}1")->getFont()->getColor()->setRGB('FFFFFF');

        foreach (range(0, count(CatalogueColumns::HEADERS) - 1) as $colonne) {
            $feuille->getColumnDimension(CatalogueColumns::letter($colonne))->setAutoSize(true);
        }

        foreach (self::A_REMPLIR as $colonne) {
            $lettre = CatalogueColumns::letter($colonne);
            $feuille->getStyle("{$lettre}2:{$lettre}{$fin}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8F5EE');
        }

        $feuille->getStyle("A2:A{$derniere}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEEEEE');
        $feuille->getStyle('K2:K'.$fin)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $feuille->getStyle('D2:D'.$fin)->getNumberFormat()->setFormatCode('@');

        // Listes de choix, prolongées sous les produits pour les lignes ajoutées.
        if ($nbFournisseurs > 0) {
            $this->liste($feuille, 'G', $fin, CatalogueColumns::SHEET_LISTS.'!$A$1:$A$'.$nbFournisseurs, 'Choisissez un fournisseur de la liste.');
        }
        $this->liste($feuille, 'I', $fin, CatalogueColumns::SHEET_LISTS.'!$B$1:$B$2', 'Choisissez Oui ou Non.');

        // Référence verrouillée : c'est elle qui relie la ligne au produit.
        // Protection sans mot de passe : un simple garde-fou contre la fausse manœuvre.
        $feuille->getStyle("B2:{$derniereColonne}{$fin}")->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
        $feuille->getStyle("A".($derniere + 1).":A{$fin}")->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
        $feuille->getProtection()->setSheet(true)->setAutoFilter(false)->setSort(false)
            ->setFormatColumns(false)->setInsertRows(false)->setDeleteRows(false);
    }

    private function liste(Worksheet $feuille, string $colonne, int $fin, string $source, string $erreur): void
    {
        $validation = new DataValidation();
        $validation->setType(DataValidation::TYPE_LIST)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setErrorTitle('Valeur non reconnue')
            ->setError($erreur)
            ->setFormula1($source);

        $feuille->setDataValidation("{$colonne}2:{$colonne}{$fin}", $validation);
    }

    private function feuilleModeEmploi(Spreadsheet $classeur): void
    {
        $guide = $classeur->createSheet()->setTitle(CatalogueColumns::SHEET_GUIDE);

        $guide->fromArray([
            ['Mode d\'emploi du modèle'],
            ['1. Ne modifiez pas la colonne Référence : elle relie chaque ligne à son produit.'],
            ['2. Remplissez les colonnes vertes : prix d\'achat, fournisseur (liste), périssable (Oui/Non).'],
            ['3. Nouveau produit : ajoutez une ligne en bas en laissant la Référence vide ; la Catégorie doit exister dans l\'application.'],
            ['4. Quantité reçue AJOUTE du stock (un bon d\'entrée est créé) : ne la remplissez qu\'une seule fois.'],
            ['5. Enregistrez en .xlsx puis envoyez le fichier par Produits > Importer.'],
        ], null, 'A1');
        $guide->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $guide->getColumnDimension('A')->setAutoSize(true);
    }
}
