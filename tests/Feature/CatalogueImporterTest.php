<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockEntry;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\Catalogue\CatalogueAnalysis;
use App\Services\Catalogue\CatalogueAnalyzer;
use App\Services\Catalogue\CatalogueColumns as C;
use App\Services\Catalogue\CatalogueImporter;
use App\Services\Catalogue\CatalogueTemplate;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CatalogueImporterTest extends TestCase
{
    use RefreshDatabase;

    private User $gerante;
    private Supplier $sangel;
    private Supplier $divers;
    private Product $lipton; // ligne 2
    private Product $riz;    // ligne 3
    private Product $sucre;  // ligne 4

    protected function setUp(): void
    {
        parent::setUp();

        $this->gerante = User::create(['name' => 'Gérante', 'email' => 'g@naneushop.tg', 'password' => 'motdepasse', 'role' => UserRole::Gerant, 'is_active' => true]);
        Unit::create(['name' => 'Pièce', 'symbol' => 'pcs', 'allows_decimal' => false]);
        $alim = Category::create(['name' => 'Alimentaires', 'is_active' => true]);
        $this->sangel = Supplier::create(['name' => 'SanGel LBV', 'is_active' => true]);
        $this->divers = Supplier::create(['name' => 'Divers Lomé', 'is_active' => true]);

        foreach (['lipton' => 'Lipton', 'riz' => 'Riz jasmin', 'sucre' => 'Sucre'] as $prop => $nom) {
            $this->{$prop} = Product::create([
                'sku' => Product::nextSku(), 'name' => $nom, 'category_id' => $alim->id,
                'sale_price' => 1000, 'alert_quantity' => 5, 'is_perishable' => false,
            ]);
        }
    }

    /** @param  callable(Worksheet): void  $modifier */
    private function analyse(callable $modifier): CatalogueAnalysis
    {
        $classeur = app(CatalogueTemplate::class)->build();
        $modifier($classeur->getSheetByName(C::SHEET_PRODUCTS));
        $chemin = tempnam(sys_get_temp_dir(), 'cat').'.xlsx';
        (new Xlsx($classeur))->save($chemin);

        return app(CatalogueAnalyzer::class)->analyze($chemin);
    }

    /** Lipton et Riz chez SanGel, Sucre chez Divers, chacun avec une quantité. */
    private function troisLignesDeStock(Worksheet $f): void
    {
        $f->fromArray([600, 'SanGel LBV', 5, 'Non', 10], null, 'F2');
        $f->fromArray([750, 'SanGel LBV', 5, 'Non', 20], null, 'F3');
        $f->fromArray([400, 'Divers Lomé', 5, 'Non', 30], null, 'F4');
    }

    public function test_met_a_jour_les_fiches(): void
    {
        $analyse = $this->analyse(function (Worksheet $f) {
            $f->setCellValue('B3', 'Riz jasmin 5 kg');
            $f->fromArray([750, 'SanGel LBV', 5, 'Oui'], null, 'F3');
        });

        $resultat = app(CatalogueImporter::class)->apply($analyse, $this->gerante);

        $riz = $this->riz->fresh();
        $this->assertSame(1, $resultat['updated']);
        $this->assertSame('Riz jasmin 5 kg', $riz->name);
        $this->assertSame(750, $riz->last_purchase_price);
        $this->assertSame($this->sangel->id, $riz->default_supplier_id);
        $this->assertTrue($riz->is_perishable);
        $this->assertSame([], $resultat['entries']);
    }

    public function test_cree_les_nouveaux_produits(): void
    {
        $analyse = $this->analyse(fn (Worksheet $f) => $f->fromArray(['', 'Couscous', 'Alimentaires', '', 900, 600, 'Divers Lomé', 3, 'Non'], null, 'A5'));

        $resultat = app(CatalogueImporter::class)->apply($analyse, $this->gerante);

        $couscous = Product::where('name', 'Couscous')->firstOrFail();
        $this->assertSame(1, $resultat['created']);
        $this->assertSame('NAN-0004', $couscous->sku);
        $this->assertSame(Unit::where('name', 'Pièce')->value('id'), $couscous->unit_id);
        $this->assertSame(600, $couscous->last_purchase_price);
        $this->assertFalse($couscous->is_perishable);
    }

    public function test_un_bon_par_fournisseur(): void
    {
        $resultat = app(CatalogueImporter::class)->apply($this->analyse(fn (Worksheet $f) => $this->troisLignesDeStock($f)), $this->gerante);

        $this->assertCount(2, $resultat['entries']);
        $this->assertSame(2, StockEntry::count());

        $bonSangel = StockEntry::where('supplier_id', $this->sangel->id)->firstOrFail();
        $this->assertSame(DocumentStatus::Valide, $bonSangel->status);
        $this->assertSame('Import Excel — stock initial', $bonSangel->note);
        $this->assertCount(2, $bonSangel->lines);

        $this->assertEquals(20, $this->riz->fresh()->quantity_on_hand);
        $this->assertSame(750, $this->riz->fresh()->batches()->first()->purchase_price);
        $this->assertEquals(30, $this->sucre->fresh()->quantity_on_hand);
    }

    public function test_rien_ecrit_si_erreur(): void
    {
        $analyse = $this->analyse(function (Worksheet $f) {
            $f->fromArray([750, 'SanGel LBV'], null, 'F3');
            $f->setCellValue('G2', 'Fournisseur fantôme');
        });

        try {
            app(CatalogueImporter::class)->apply($analyse, $this->gerante);
            $this->fail('Une analyse en erreur ne doit pas être appliquée.');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame(0, $this->riz->fresh()->last_purchase_price);
    }

    public function test_tout_ou_rien(): void
    {
        $analyse = $this->analyse(fn (Worksheet $f) => $this->troisLignesDeStock($f));

        $this->mock(StockService::class, fn ($m) => $m->shouldReceive('receive')->andThrow(new \RuntimeException('panne')));

        try {
            app(CatalogueImporter::class)->apply($analyse, $this->gerante);
            $this->fail('L\'échec d\'un bon doit remonter.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->riz->fresh()->last_purchase_price);
        $this->assertNull($this->riz->fresh()->default_supplier_id);
        $this->assertSame(0, StockEntry::count());
    }

    public function test_journal(): void
    {
        app(CatalogueImporter::class)->apply($this->analyse(fn (Worksheet $f) => $this->troisLignesDeStock($f)), $this->gerante);

        $this->assertDatabaseHas('audit_logs', ['event' => 'produits.import', 'user_id' => $this->gerante->id]);
    }
}
