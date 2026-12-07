<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\UserRole;
use App\Livewire\Inventory\InventoryForm;
use App\Livewire\Inventory\InventoryList;
use App\Models\InventoryCount;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Un brouillon d'inventaire n'a touché à aucun stock : on peut le supprimer.
 * Un inventaire validé a ajusté le stock : il reste au registre.
 */
class InventoryDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $gerant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gerant = $this->utilisateur(UserRole::Gerant, 'gerant@naneushop.tg');
    }

    private function utilisateur(UserRole $role, string $email): User
    {
        return User::create([
            'name' => $role->value, 'email' => $email, 'password' => 'motdepasse',
            'role' => $role, 'is_active' => true,
        ]);
    }

    private function inventaire(DocumentStatus $statut): InventoryCount
    {
        $inventaire = InventoryCount::create([
            'reference'  => InventoryCount::nextReference(),
            'user_id'    => $this->gerant->id,
            'count_date' => now()->toDateString(),
            'scope'      => 'complet',
            'status'     => $statut,
        ]);

        foreach (['Riz', 'Sucre'] as $i => $nom) {
            $produit = Product::create(['sku' => 'NAN-000'.($i + 1), 'name' => $nom, 'sale_price' => 500, 'alert_quantity' => 5]);
            $inventaire->lines()->create(['product_id' => $produit->id, 'expected_quantity' => 0, 'counted_quantity' => 3]);
        }

        return $inventaire;
    }

    public function test_un_brouillon_est_supprime_avec_ses_lignes(): void
    {
        $inventaire = $this->inventaire(DocumentStatus::Brouillon);

        Livewire::actingAs($this->gerant)->test(InventoryList::class)
            ->call('demanderSuppression', $inventaire->id)
            ->assertSee(__('Supprimer définitivement'))
            ->assertSee('2 / 2');

        $this->assertDatabaseHas('inventory_counts', ['id' => $inventaire->id]);

        Livewire::actingAs($this->gerant)->test(InventoryList::class)
            ->call('demanderSuppression', $inventaire->id)
            ->call('supprimer');

        $this->assertDatabaseMissing('inventory_counts', ['id' => $inventaire->id]);
        $this->assertDatabaseCount('inventory_count_lines', 0);
        $this->assertDatabaseHas('audit_logs', ['event' => 'inventaire.supprime']);
    }

    public function test_un_inventaire_valide_ne_se_supprime_pas(): void
    {
        $inventaire = $this->inventaire(DocumentStatus::Valide);

        Livewire::actingAs($this->gerant)->test(InventoryList::class)
            ->call('demanderSuppression', $inventaire->id)
            ->assertForbidden();

        $this->assertDatabaseHas('inventory_counts', ['id' => $inventaire->id]);
    }

    public function test_annuler_ferme_la_fenetre_sans_supprimer(): void
    {
        $inventaire = $this->inventaire(DocumentStatus::Brouillon);

        Livewire::actingAs($this->gerant)->test(InventoryList::class)
            ->call('demanderSuppression', $inventaire->id)
            ->call('annulerSuppression')
            ->assertDontSee(__('Supprimer définitivement'))
            ->call('supprimer');

        $this->assertDatabaseHas('inventory_counts', ['id' => $inventaire->id]);
    }

    public function test_sans_droit_ecriture_refuse(): void
    {
        $inventaire = $this->inventaire(DocumentStatus::Brouillon);
        $caissier = $this->utilisateur(UserRole::Caissier, 'caisse@naneushop.tg');

        $this->actingAs($caissier);
        abort_if($caissier->canWrite('inventaires'), 500, 'Le profil caisse ne devrait pas écrire les inventaires.');

        Livewire::test(InventoryList::class)->assertForbidden();
        $this->assertDatabaseHas('inventory_counts', ['id' => $inventaire->id]);
    }

    public function test_suppression_depuis_la_fiche_redirige(): void
    {
        $inventaire = $this->inventaire(DocumentStatus::Brouillon);

        Livewire::actingAs($this->gerant)->test(InventoryForm::class, ['count' => $inventaire])
            ->assertSee(__('Supprimer le brouillon'))
            ->call('demanderSuppression')
            ->assertSee(__('Supprimer définitivement'))
            ->call('supprimer')
            ->assertRedirect(route('inventaires.index'));

        $this->assertDatabaseMissing('inventory_counts', ['id' => $inventaire->id]);
    }
}
