<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Catalogue\CatalogueColumns;
use App\Services\Catalogue\CatalogueTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class CatalogueTemplateTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $sangel;

    protected function setUp(): void
    {
        parent::setUp();

        $alim = Category::create(['name' => 'Alimentaires', 'is_active' => true]);
        $boissons = Category::create(['name' => 'Boissons', 'is_active' => true]);
        $this->sangel = Supplier::create(['name' => 'SanGel LBV', 'is_active' => true]);
        Supplier::create(['name' => 'Fournisseurs Divers Lomé', 'is_active' => true]);
        Supplier::create(['name' => 'Ancien fournisseur', 'is_active' => false]);

        $this->produit('Zeste', $alim);
        $this->produit('Ananas', $boissons, ['last_purchase_price' => 200, 'default_supplier_id' => $this->sangel->id, 'is_perishable' => true]);
        $this->produit('Beurre', $alim);
        $this->produit('Vieux produit', $alim, ['is_active' => false]);
    }

    private function produit(string $nom, Category $categorie, array $attributs = []): Product
    {
        return Product::create([
            'sku' => Product::nextSku(), 'name' => $nom, 'category_id' => $categorie->id,
            'sale_price' => 500, 'alert_quantity' => 5, 'is_perishable' => false, ...$attributs,
        ]);
    }

    private function feuille(): Worksheet
    {
        return app(CatalogueTemplate::class)->build()->getSheetByName('Produits');
    }

    public function test_entetes_et_ordre(): void
    {
        $this->assertSame(
            ['Référence', 'Nom', 'Catégorie', 'Code-barres', 'Prix de vente', "Prix d'achat", 'Fournisseur', "Seuil d'alerte", 'Périssable', 'Quantité reçue', 'Date de péremption'],
            CatalogueColumns::HEADERS,
        );
        $this->assertSame(CatalogueColumns::HEADERS, $this->feuille()->rangeToArray('A1:K1')[0]);
    }

    public function test_produits_tries_par_categorie_puis_nom(): void
    {
        $feuille = $this->feuille();

        $this->assertSame(['Beurre', 'Zeste', 'Ananas'], [
            $feuille->getCell('B2')->getValue(), $feuille->getCell('B3')->getValue(), $feuille->getCell('B4')->getValue(),
        ]);
        $this->assertNull($feuille->getCell('B5')->getValue(), 'Un produit inactif ne doit pas figurer dans le modèle.');
    }

    public function test_valeurs_preremplies(): void
    {
        $ligne = $this->feuille()->rangeToArray('A4:K4')[0];

        $this->assertSame('Boissons', $ligne[CatalogueColumns::CATEGORIE]);
        $this->assertEquals(200, $ligne[CatalogueColumns::PRIX_ACHAT]);
        $this->assertSame('SanGel LBV', $ligne[CatalogueColumns::FOURNISSEUR]);
        $this->assertSame('Oui', $ligne[CatalogueColumns::PERISSABLE]);
        $this->assertNull($ligne[CatalogueColumns::QUANTITE]);
        $this->assertSame('Non', $this->feuille()->getCell('I2')->getValue());
    }

    public function test_hors_gerance_le_prix_de_vente_est_vide(): void
    {
        $feuille = app(CatalogueTemplate::class)->build(withSalePrices: false)->getSheetByName('Produits');

        $this->assertNull($feuille->getCell('E2')->getValue());
    }

    public function test_listes_de_choix(): void
    {
        $classeur = app(CatalogueTemplate::class)->build();
        $listes = $classeur->getSheetByName('Listes');

        $this->assertSame(Worksheet::SHEETSTATE_HIDDEN, $listes->getSheetState());
        $this->assertSame(['Fournisseurs Divers Lomé', 'SanGel LBV'], array_filter([
            $listes->getCell('A1')->getValue(), $listes->getCell('A2')->getValue(), $listes->getCell('A3')->getValue(),
        ]));

        $produits = $classeur->getSheetByName('Produits');
        $fournisseur = $produits->getCell('G2')->getDataValidation();
        $this->assertSame(DataValidation::TYPE_LIST, $fournisseur->getType());
        $this->assertStringContainsString('Listes!$A$1:$A$2', $fournisseur->getFormula1());

        // Une ligne ajoutée par le client sous les produits a aussi la liste.
        $this->assertSame(DataValidation::TYPE_LIST, $produits->getCell('G300')->getDataValidation()->getType());
        $this->assertSame(DataValidation::TYPE_LIST, $produits->getCell('I2')->getDataValidation()->getType());
    }

    public function test_entete_figee_et_filtres(): void
    {
        $feuille = $this->feuille();

        $this->assertSame('A2', $feuille->getFreezePane());
        $this->assertStringStartsWith('A1:K', $feuille->getAutoFilter()->getRange());
        $this->assertNotNull(app(CatalogueTemplate::class)->build()->getSheetByName("Mode d'emploi"));
    }

    public function test_telechargement(): void
    {
        $gerante = User::create(['name' => 'Gérante', 'email' => 'g@naneushop.tg', 'password' => 'motdepasse', 'role' => UserRole::Gerant, 'is_active' => true]);
        $caisse = User::create(['name' => 'Caisse', 'email' => 'c@naneushop.tg', 'password' => 'motdepasse', 'role' => UserRole::Caissier, 'is_active' => true]);

        $reponse = $this->actingAs($gerante->fresh())->get(route('produits.modele'));
        $reponse->assertOk();
        $this->assertStringContainsString('.xlsx', $reponse->headers->get('Content-Disposition'));

        $this->actingAs($caisse->fresh())->get(route('produits.modele'))->assertForbidden();
    }
}
