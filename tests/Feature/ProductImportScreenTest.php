<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Livewire\Products\ProductImport;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockEntry;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\Catalogue\CatalogueColumns as C;
use App\Services\Catalogue\CatalogueTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ProductImportScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $gerante;
    private Product $lipton; // ligne 2
    private Product $riz;    // ligne 3

    protected function setUp(): void
    {
        parent::setUp();

        $this->gerante = User::create(['name' => 'Gérante', 'email' => 'g@naneushop.tg', 'password' => 'motdepasse', 'role' => UserRole::Gerant, 'is_active' => true])->fresh();
        Unit::create(['name' => 'Pièce', 'symbol' => 'pcs', 'allows_decimal' => false]);
        $alim = Category::create(['name' => 'Alimentaires', 'is_active' => true]);
        Supplier::create(['name' => 'SanGel LBV', 'is_active' => true]);

        $this->lipton = Product::create(['sku' => 'NAN-0001', 'name' => 'Lipton', 'category_id' => $alim->id, 'sale_price' => 1000, 'alert_quantity' => 5, 'is_perishable' => false]);
        $this->riz = Product::create(['sku' => 'NAN-0002', 'name' => 'Riz jasmin', 'category_id' => $alim->id, 'sale_price' => 1000, 'alert_quantity' => 5, 'is_perishable' => false]);
    }

    /** @param  callable(Worksheet): void  $modifier */
    private function fichier(callable $modifier): UploadedFile
    {
        $classeur = app(CatalogueTemplate::class)->build();
        $modifier($classeur->getSheetByName(C::SHEET_PRODUCTS));
        $chemin = tempnam(sys_get_temp_dir(), 'cat').'.xlsx';
        (new Xlsx($classeur))->save($chemin);

        return UploadedFile::fake()->createWithContent('catalogue.xlsx', file_get_contents($chemin));
    }

    private function avecStock(Worksheet $f): void
    {
        $f->fromArray([600, 'SanGel LBV', 5, 'Non', 10], null, 'F2');
        $f->fromArray([750, 'SanGel LBV', 5, 'Non', 20], null, 'F3');
    }

    public function test_page_accessible_et_lien_modele(): void
    {
        $this->actingAs($this->gerante)->get(route('produits.import'))
            ->assertOk()
            ->assertSee(route('produits.modele'));

        $caisse = User::create(['name' => 'Caisse', 'email' => 'c@naneushop.tg', 'password' => 'motdepasse', 'role' => UserRole::Caissier, 'is_active' => true])->fresh();
        $this->actingAs($caisse)->get(route('produits.import'))->assertForbidden();
    }

    public function test_le_bouton_figure_sur_la_liste_des_produits(): void
    {
        $this->actingAs($this->gerante)->get(route('produits.index'))->assertSee(route('produits.import'));
    }

    public function test_apercu_sans_ecriture(): void
    {
        Livewire::actingAs($this->gerante)->test(ProductImport::class)
            ->set('fichier', $this->fichier(fn (Worksheet $f) => $f->setCellValue('F3', 750)))
            ->call('analyser')
            ->assertHasNoErrors()
            ->assertSee(__('Mis à jour'))
            ->assertSee('Riz jasmin')
            ->assertSee(__('Confirmer l’import'));

        $this->assertSame(0, $this->riz->fresh()->last_purchase_price);
    }

    public function test_confirmer_bloque_si_erreurs(): void
    {
        Livewire::actingAs($this->gerante)->test(ProductImport::class)
            ->set('fichier', $this->fichier(fn (Worksheet $f) => $f->fromArray([750, 'Fournisseur fantôme'], null, 'F3')))
            ->call('analyser')
            ->assertSee('Fournisseur « Fournisseur fantôme » inconnu.')
            ->assertDontSee(__('Confirmer l’import'))
            ->call('confirmer');

        $this->assertSame(0, $this->riz->fresh()->last_purchase_price);
    }

    public function test_confirmer_applique_et_affiche_les_bons(): void
    {
        $composant = Livewire::actingAs($this->gerante)->test(ProductImport::class)
            ->set('fichier', $this->fichier(fn (Worksheet $f) => $this->avecStock($f)))
            ->call('analyser')
            ->call('confirmer');

        $bon = StockEntry::firstOrFail();
        $composant->assertSee($bon->reference)->assertSeeHtml(route('entrees.show', $bon));
        $this->assertSame(750, $this->riz->fresh()->last_purchase_price);
        $this->assertEquals(20, $this->riz->fresh()->quantity_on_hand);
    }

    public function test_la_confirmation_passe_par_une_fenetre(): void
    {
        Livewire::actingAs($this->gerante)->test(ProductImport::class)
            ->set('fichier', $this->fichier(fn (Worksheet $f) => $this->avecStock($f)))
            ->call('analyser')
            ->assertDontSee(__('Enregistrer dans le catalogue ?'))
            ->call('demanderConfirmation')
            ->assertSee(__('Enregistrer dans le catalogue ?'))
            ->assertSee('Les quantités de 2 ligne(s) seront AJOUTÉES au stock')
            ->call('annulerConfirmation')
            ->assertDontSee(__('Enregistrer dans le catalogue ?'));

        $this->assertSame(0, StockEntry::count());
    }

    public function test_avertit_que_les_quantites_ajoutent_du_stock(): void
    {
        Livewire::actingAs($this->gerante)->test(ProductImport::class)
            ->set('fichier', $this->fichier(fn (Worksheet $f) => $this->avecStock($f)))
            ->call('analyser')
            ->assertSee('2 lignes vont AJOUTER du stock');
    }

    public function test_fichier_non_xlsx(): void
    {
        Livewire::actingAs($this->gerante)->test(ProductImport::class)
            ->set('fichier', UploadedFile::fake()->createWithContent('catalogue.csv', "Référence;Nom\n"))
            ->call('analyser')
            ->assertHasErrors('fichier');
    }

    public function test_mauvais_classeur_affiche_un_message(): void
    {
        Livewire::actingAs($this->gerante)->test(ProductImport::class)
            ->set('fichier', UploadedFile::fake()->createWithContent('catalogue.xlsx', 'pas un classeur'))
            ->call('analyser')
            ->assertSee(__('Fichier illisible : enregistrez-le au format Excel (.xlsx) et réessayez.'));
    }

    public function test_quantites_sans_droit_entrees(): void
    {
        $magasinier = User::create([
            'name' => 'Magasinier', 'email' => 'm@naneushop.tg', 'password' => 'motdepasse',
            'role' => UserRole::Magasinier, 'is_active' => true,
        ]);
        $magasinier->forceFill(['permissions' => ['produits' => 'complet', 'entrees' => 'lecture']])->save();
        $magasinier = $magasinier->fresh();

        Livewire::actingAs($magasinier)->test(ProductImport::class)
            ->set('fichier', $this->fichier(fn (Worksheet $f) => $this->avecStock($f)))
            ->call('analyser')
            ->call('confirmer')
            ->assertSee(__('Votre compte ne peut pas créer d\'entrées de stock : videz la colonne Quantité reçue ou demandez à la gérance.'));

        $this->assertSame(0, StockEntry::count());
        $this->assertSame(0, $this->riz->fresh()->last_purchase_price);
    }
}
