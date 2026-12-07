<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Catalogue\CatalogueAnalysis;
use App\Services\Catalogue\CatalogueAnalyzer;
use App\Services\Catalogue\CatalogueColumns as C;
use App\Services\Catalogue\CatalogueRow;
use App\Services\Catalogue\CatalogueTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CatalogueAnalyzerTest extends TestCase
{
    use RefreshDatabase;

    private Product $riz;
    private Product $lipton;
    private Supplier $sangel;

    protected function setUp(): void
    {
        parent::setUp();

        $alim = Category::create(['name' => 'Alimentaires', 'is_active' => true]);
        $this->sangel = Supplier::create(['name' => 'SanGel LBV', 'is_active' => true]);

        $this->riz = $this->produit('Riz jasmin', $alim, ['barcode' => '6111111111111']);
        $this->lipton = $this->produit('Lipton', $alim);
    }

    private function produit(string $nom, Category $categorie, array $attributs = []): Product
    {
        return Product::create([
            'sku' => Product::nextSku(), 'name' => $nom, 'category_id' => $categorie->id,
            'sale_price' => 1000, 'alert_quantity' => 5, 'is_perishable' => false, ...$attributs,
        ]);
    }

    /**
     * Construit le modèle, laisse le test le modifier, l'enregistre et l'analyse.
     *
     * @param  callable(Worksheet): void  $modifier
     */
    private function analyser(callable $modifier): CatalogueAnalysis
    {
        $classeur = app(CatalogueTemplate::class)->build();
        $modifier($classeur->getSheetByName(C::SHEET_PRODUCTS));

        return $this->analyserClasseur($classeur);
    }

    private function analyserClasseur(Spreadsheet $classeur): CatalogueAnalysis
    {
        $chemin = tempnam(sys_get_temp_dir(), 'cat').'.xlsx';
        (new Xlsx($classeur))->save($chemin);

        return app(CatalogueAnalyzer::class)->analyze($chemin);
    }

    /** Ligne du modèle où se trouve un produit (tri par catégorie puis nom : Lipton = 2, Riz = 3). */
    private function ligne(Product $produit): int
    {
        return $produit->is($this->lipton) ? 2 : 3;
    }

    private function rangee(CatalogueAnalysis $analyse, int $ligne): CatalogueRow
    {
        return collect($analyse->rows)->firstWhere('line', $ligne);
    }

    private function cellule(int $colonne, int $ligne): string
    {
        return C::letter($colonne).$ligne;
    }

    public function test_fichier_inchange_donne_tout_inchange(): void
    {
        $analyse = $this->analyser(fn () => null);

        $this->assertNull($analyse->fileError);
        $this->assertSame(['maj' => 0, 'nouveau' => 0, 'inchange' => 2, 'erreur' => 0], $analyse->counts());
        $this->assertFalse($analyse->hasErrors());
    }

    public function test_prix_achat_et_fournisseur_donnent_maj(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(function (Worksheet $f) use ($l) {
            $f->setCellValue($this->cellule(C::PRIX_ACHAT, $l), 750);
            $f->setCellValue($this->cellule(C::FOURNISSEUR, $l), 'SanGel LBV');
            $f->setCellValue($this->cellule(C::PERISSABLE, $l), 'Oui');
        });

        $rangee = $this->rangee($analyse, $l);
        $this->assertSame(CatalogueRow::MAJ, $rangee->status);
        $this->assertSame(750, $rangee->values['purchase_price']);
        $this->assertSame($this->sangel->id, $rangee->values['supplier_id']);
        $this->assertTrue($rangee->values['is_perishable']);
        $this->assertTrue($rangee->product->is($this->riz));
    }

    public function test_reference_vide_donne_nouveau(): void
    {
        $analyse = $this->analyser(fn (Worksheet $f) => $f->fromArray(['', 'Couscous', 'Alimentaires', '', 900, 600, 'SanGel LBV', 5, 'Non'], null, 'A4'));

        $rangee = $this->rangee($analyse, 4);
        $this->assertSame(CatalogueRow::NOUVEAU, $rangee->status, implode(' ', $rangee->errors));
        $this->assertNull($rangee->product);
        $this->assertSame('Couscous', $rangee->values['name']);
    }

    public function test_nouveau_produit_sans_perissable_est_non_perissable(): void
    {
        $analyse = $this->analyser(fn (Worksheet $f) => $f->fromArray(['', 'Couscous', 'Alimentaires', '', 900], null, 'A4'));

        $this->assertFalse($this->rangee($analyse, 4)->values['is_perishable']);
    }

    public function test_reference_inconnue_est_une_erreur(): void
    {
        $analyse = $this->analyser(fn (Worksheet $f) => $f->fromArray(['NAN-9999', 'Fantôme', 'Alimentaires', '', 900], null, 'A4'));

        $rangee = $this->rangee($analyse, 4);
        $this->assertSame(CatalogueRow::ERREUR, $rangee->status);
        $this->assertContains('Référence NAN-9999 inconnue.', $rangee->errors);
        $this->assertTrue($analyse->hasErrors());
    }

    public function test_categorie_inconnue_est_une_erreur(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(fn (Worksheet $f) => $f->setCellValue($this->cellule(C::CATEGORIE, $l), 'Épicerie fine'));

        $this->assertContains('Catégorie « Épicerie fine » inconnue.', $this->rangee($analyse, $l)->errors);
    }

    public function test_fournisseur_inconnu_est_une_erreur(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(fn (Worksheet $f) => $f->setCellValue($this->cellule(C::FOURNISSEUR, $l), 'Inconnu SARL'));

        $this->assertContains('Fournisseur « Inconnu SARL » inconnu.', $this->rangee($analyse, $l)->errors);
    }

    public function test_quantite_sans_prix_achat_est_une_erreur(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(fn (Worksheet $f) => $f->setCellValue($this->cellule(C::QUANTITE, $l), 12));

        $this->assertContains("Prix d'achat obligatoire quand une quantité est saisie.", $this->rangee($analyse, $l)->errors);
    }

    public function test_peremption_sur_produit_non_perissable_est_une_erreur(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(function (Worksheet $f) use ($l) {
            $f->setCellValue($this->cellule(C::PRIX_ACHAT, $l), 750);
            $f->setCellValue($this->cellule(C::QUANTITE, $l), 12);
            $f->setCellValue($this->cellule(C::PEREMPTION, $l), '31/12/2030');
        });

        $this->assertContains('Date de péremption sur un produit non périssable.', $this->rangee($analyse, $l)->errors);
    }

    public function test_code_barres_en_double(): void
    {
        $l = $this->ligne($this->lipton);
        $analyse = $this->analyser(function (Worksheet $f) use ($l) {
            $f->setCellValue($this->cellule(C::CODE_BARRES, $l), '6111111111111');
            $f->fromArray(['', 'Thé vert', 'Alimentaires', '6222222222222', 900], null, 'A4');
            $f->fromArray(['', 'Thé noir', 'Alimentaires', '6222222222222', 900], null, 'A5');
        });

        $this->assertContains('Code-barres 6111111111111 déjà utilisé par « Riz jasmin ».', $this->rangee($analyse, $l)->errors);
        $this->assertContains('Code-barres 6222222222222 présent plusieurs fois dans le fichier.', $this->rangee($analyse, 5)->errors);
    }

    public function test_doublon_probable_est_un_avertissement(): void
    {
        $analyse = $this->analyser(fn (Worksheet $f) => $f->fromArray(['', 'riz  JASMIN', 'Alimentaires', '', 900], null, 'A4'));

        $rangee = $this->rangee($analyse, 4);
        $this->assertSame(CatalogueRow::NOUVEAU, $rangee->status);
        $this->assertNotEmpty($rangee->warnings);
        $this->assertStringContainsString('Riz jasmin', $rangee->warnings[0]);
    }

    public function test_formats_excel(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(function (Worksheet $f) use ($l) {
            $f->setCellValue($this->cellule(C::PERISSABLE, $l), 'Oui');
            $f->setCellValue($this->cellule(C::PRIX_ACHAT, $l), '1 500');
            $f->setCellValue($this->cellule(C::QUANTITE, $l), 10);
            $f->setCellValue($this->cellule(C::PEREMPTION, $l), 47483); // 31/12/2029 en numéro de série Excel
            $f->fromArray(['', 'Thé', 'Alimentaires', '', 900.0, 1500.0, '', 5, 'Oui', 4, '31/12/2029'], null, 'A4');
        });

        $riz = $this->rangee($analyse, $l);
        $the = $this->rangee($analyse, 4);
        $this->assertSame([], $riz->errors);
        $this->assertSame(1500, $riz->values['purchase_price']);
        $this->assertSame(1500, $the->values['purchase_price']);
        $this->assertSame('2029-12-31', $riz->values['expiry_date']->toDateString());
        $this->assertSame('2029-12-31', $the->values['expiry_date']->toDateString());
    }

    public function test_lignes_vides_ignorees(): void
    {
        $analyse = $this->analyser(function (Worksheet $f) {
            $f->fromArray([['', '', '', ''], ['', ' ', null, ''], [null, null, null, null]], null, 'A4');
        });

        $this->assertCount(2, $analyse->rows);
        $this->assertFalse($analyse->hasErrors());
    }

    public function test_casse_et_espaces_ignores(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(function (Worksheet $f) use ($l) {
            $f->setCellValue($this->cellule(C::FOURNISSEUR, $l), ' sangel lbv ');
            $f->setCellValue($this->cellule(C::CATEGORIE, $l), 'alimentaires');
        });

        $rangee = $this->rangee($analyse, $l);
        $this->assertSame([], $rangee->errors);
        $this->assertSame($this->sangel->id, $rangee->values['supplier_id']);
    }

    public function test_mauvais_entetes(): void
    {
        $classeur = new Spreadsheet();
        $classeur->getActiveSheet()->fromArray([['Article', 'Prix'], ['Riz', 1000]]);

        $analyse = $this->analyserClasseur($classeur);

        $this->assertNotNull($analyse->fileError);
        $this->assertSame([], $analyse->rows);
        $this->assertTrue($analyse->hasErrors());
    }

    public function test_fichier_illisible(): void
    {
        $chemin = tempnam(sys_get_temp_dir(), 'cat').'.xlsx';
        file_put_contents($chemin, 'ceci n\'est pas un classeur');

        $analyse = app(CatalogueAnalyzer::class)->analyze($chemin);

        $this->assertNotNull($analyse->fileError);
        $this->assertSame([], $analyse->rows);
    }

    public function test_reference_en_double_est_une_erreur(): void
    {
        $analyse = $this->analyser(fn (Worksheet $f) => $f->fromArray([$this->riz->sku, 'Riz jasmin GM', 'Alimentaires', '', 1500], null, 'A4'));

        $this->assertSame(CatalogueRow::ERREUR, $this->rangee($analyse, 4)->status);
        $this->assertContains('Référence '.$this->riz->sku.' déjà utilisée ligne 3 : laissez la Référence vide pour un nouveau produit.', $this->rangee($analyse, 4)->errors);
    }

    public function test_sans_droit_prix_le_prix_de_vente_est_ignore_et_un_nouveau_produit_refuse(): void
    {
        $l = $this->ligne($this->riz);
        $classeur = app(CatalogueTemplate::class)->build();
        $f = $classeur->getSheetByName(C::SHEET_PRODUCTS);
        $f->setCellValue($this->cellule(C::PRIX_VENTE, $l), 9999);
        $f->fromArray(['', 'Couscous', 'Alimentaires', '', 900], null, 'A4');
        $chemin = tempnam(sys_get_temp_dir(), 'cat').'.xlsx';
        (new Xlsx($classeur))->save($chemin);

        $analyse = app(CatalogueAnalyzer::class)->analyze($chemin, canSetPrices: false);

        $this->assertSame(1000, $this->rangee($analyse, $l)->values['sale_price']);
        $this->assertSame(CatalogueRow::INCHANGE, $this->rangee($analyse, $l)->status);
        $this->assertContains('Seule la gérance peut créer un produit (prix de vente).', $this->rangee($analyse, 4)->errors);
    }

    public function test_formule_illisible_donne_un_message(): void
    {
        $l = $this->ligne($this->riz);
        $analyse = $this->analyser(fn (Worksheet $f) => $f->setCellValue($this->cellule(C::PRIX_ACHAT, $l), '=FONCTIONINEXISTANTE(A1)'));

        $this->assertNotNull($analyse->fileError);
    }

    public function test_code_barres_d_un_produit_supprime(): void
    {
        $ancien = $this->produit('Ancien thé', Category::first(), ['barcode' => '6333333333333']);
        $ancien->delete();

        $analyse = $this->analyser(fn (Worksheet $f) => $f->setCellValue($this->cellule(C::CODE_BARRES, $this->ligne($this->riz)), '6333333333333'));

        $this->assertContains('Code-barres 6333333333333 déjà utilisé par « Ancien thé ».', $this->rangee($analyse, $this->ligne($this->riz))->errors);
    }

    public function test_cellules_recopiees_vers_le_bas_ignorees(): void
    {
        $analyse = $this->analyser(function (Worksheet $f) {
            foreach (range(4, 30) as $ligne) {
                $f->setCellValue('I'.$ligne, 'Non');
                $f->setCellValue('G'.$ligne, 'SanGel LBV');
            }
            $f->fromArray(['', '', '', '', '', 500, '', '', '', 10], null, 'A31');
        });

        $this->assertCount(3, $analyse->rows, 'Seule la ligne 31 (prix et quantité sans nom) doit rester, en erreur.');
        $this->assertSame(CatalogueRow::ERREUR, $this->rangee($analyse, 31)->status);
    }

    public function test_categorie_supprimee_ne_bloque_pas(): void
    {
        $vieille = Category::create(['name' => 'Vieux rayon', 'is_active' => true]);
        $produit = $this->produit('Produit du vieux rayon', $vieille);
        $vieille->delete();

        $analyse = $this->analyser(fn () => null);

        $this->assertFalse($analyse->hasErrors(), json_encode(array_map(fn ($r) => $r->errors, $analyse->rows)));
    }
}
