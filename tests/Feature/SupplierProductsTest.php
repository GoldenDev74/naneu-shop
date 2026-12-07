<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Livewire\Products\ProductList;
use App\Livewire\Suppliers\SupplierManager;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Un clic sur un fournisseur montre les produits dont il est le fournisseur habituel. */
class SupplierProductsTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $sangel;
    private Supplier $divers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::create([
            'name' => 'Gérante', 'email' => 'gerante@naneushop.tg', 'password' => 'motdepasse',
            'role' => UserRole::Gerant, 'is_active' => true,
        ]));

        $this->sangel = Supplier::create(['name' => 'SanGel LBV', 'is_active' => true]);
        $this->divers = Supplier::create(['name' => 'Fournisseurs Divers Lomé', 'is_active' => true]);

        foreach (['Bavaria' => $this->sangel, 'Beaufort' => $this->sangel, 'Lipton' => $this->divers] as $nom => $fournisseur) {
            Product::create([
                'sku' => Product::nextSku(), 'name' => $nom, 'sale_price' => 500,
                'alert_quantity' => 5, 'default_supplier_id' => $fournisseur->id,
            ]);
        }
    }

    public function test_la_liste_fournisseurs_compte_les_produits(): void
    {
        Livewire::test(SupplierManager::class)
            ->assertSee(__('Produits'))
            ->assertSeeHtml(route('produits.index', ['fournisseur' => $this->sangel->id]))
            ->assertViewHas('fournisseurs', fn ($liste) => $liste->firstWhere('id', $this->sangel->id)->products_count === 2);
    }

    public function test_le_filtre_fournisseur_limite_la_liste(): void
    {
        Livewire::withQueryParams(['fournisseur' => $this->sangel->id])
            ->test(ProductList::class)
            ->assertSee('Bavaria')
            ->assertSee('Beaufort')
            ->assertDontSee('Lipton');
    }
}
