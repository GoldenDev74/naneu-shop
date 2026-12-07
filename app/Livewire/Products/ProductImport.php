<?php

namespace App\Livewire\Products;

use App\Enums\UserRole;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\Catalogue\CatalogueAnalysis;
use App\Services\Catalogue\CatalogueAnalyzer;
use App\Services\Catalogue\CatalogueImporter;
use App\Services\Catalogue\CatalogueRow;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Import du catalogue depuis le modèle Excel : envoi, aperçu ligne par
 * ligne sans rien écrire, puis confirmation. La confirmation relit le même
 * fichier plutôt que de faire confiance à l'aperçu gardé côté navigateur.
 */
#[Layout('layouts.app')]
#[Title('Importer le catalogue')]
class ProductImport extends Component
{
    use InteractsWithToasts, WithFileUploads;

    /** @var TemporaryUploadedFile|null */
    public $fichier = null;

    /** @var list<array{line: int, ref: ?string, name: ?string, status: string, errors: list<string>, warnings: list<string>, quantity: ?float}>|null */
    public ?array $apercu = null;

    /** @var array<string, int> */
    public array $compteurs = [];

    public int $lignesStock = 0;

    public bool $bloque = false;

    public ?string $erreurFichier = null;

    public bool $seulementProblemes = false;

    /** Fenêtre de confirmation ouverte. */
    public bool $confirmation = false;

    /** @var array{updated: int, created: int, entries: list<array{id: int, reference: string, supplier: ?string}>}|null */
    public ?array $resultat = null;

    public function mount(): void
    {
        abort_unless(auth()->user()->canWrite('produits'), 403);
    }

    protected function rules(): array
    {
        return ['fichier' => ['required', 'file', 'mimes:xlsx', 'max:5120']];
    }

    protected function messages(): array
    {
        return [
            'fichier.required' => __('Choisissez le fichier Excel à importer.'),
            'fichier.mimes'    => __('Le fichier doit être au format Excel (.xlsx).'),
            'fichier.max'      => __('Le fichier dépasse 5 Mo.'),
        ];
    }

    public function updatedFichier(): void
    {
        $this->reset(['apercu', 'compteurs', 'lignesStock', 'bloque', 'erreurFichier', 'resultat', 'confirmation']);
    }

    public function analyser(CatalogueAnalyzer $analyseur): void
    {
        $this->validate();
        $this->reset(['erreurFichier', 'resultat']);

        $this->montrer($this->analyse($analyseur));
    }

    public function demanderConfirmation(): void
    {
        if ($this->apercu !== null && ! $this->bloque) {
            $this->confirmation = true;
        }
    }

    public function annulerConfirmation(): void
    {
        $this->confirmation = false;
    }

    public function confirmer(CatalogueAnalyzer $analyseur, CatalogueImporter $importeur): void
    {
        abort_unless(auth()->user()->canWrite('produits'), 403);

        $this->confirmation = false;

        if (! $this->fichier) {
            return;
        }

        $analyse = $this->analyse($analyseur);
        $this->montrer($analyse);

        if ($analyse->hasErrors()) {
            return;
        }

        if ($analyse->stockLines() !== [] && ! auth()->user()->canWrite('entrees')) {
            $this->erreurFichier = __('Votre compte ne peut pas créer d\'entrées de stock : videz la colonne Quantité reçue ou demandez à la gérance.');

            return;
        }

        $resultat = $importeur->apply($analyse, auth()->user());

        $this->resultat = [
            'updated' => $resultat['updated'],
            'created' => $resultat['created'],
            'entries' => array_map(fn ($bon) => [
                'id'        => $bon->id,
                'reference' => $bon->reference,
                'supplier'  => $bon->supplier?->name,
            ], $resultat['entries']),
        ];
        $this->reset(['fichier', 'apercu', 'compteurs', 'lignesStock', 'bloque']);
        $this->toastSucces(__('Import terminé.'));
    }

    public function recommencer(): void
    {
        $this->reset();
    }

    /**
     * Le fichier envoyé vit sur le disque temporaire de Livewire, qui peut
     * ne pas être un dossier local : on le recopie le temps de la lecture.
     */
    private function analyse(CatalogueAnalyzer $analyseur): CatalogueAnalysis
    {
        $chemin = tempnam(sys_get_temp_dir(), 'naneu-import-');

        try {
            file_put_contents($chemin, $this->fichier->get());

            return $analyseur->analyze($chemin, canSetPrices: auth()->user()->hasAtLeast(UserRole::Gerant));
        } finally {
            @unlink($chemin);
        }
    }

    private function montrer(CatalogueAnalysis $analyse): void
    {
        $this->erreurFichier = $analyse->fileError;
        $this->bloque = $analyse->hasErrors();
        $this->compteurs = $analyse->counts();
        $this->lignesStock = count($analyse->stockLines());
        $this->apercu = array_map(fn (CatalogueRow $r) => [
            'line'     => $r->line,
            'ref'      => $r->reference(),
            'name'     => $r->values['name'],
            'status'   => $r->status,
            'errors'   => $r->errors,
            'warnings' => $r->warnings,
            'quantity' => $r->values['quantity'],
        ], $analyse->rows);
    }

    public function render(): View
    {
        $lignes = collect($this->apercu ?? [])
            ->when($this->seulementProblemes, fn ($c) => $c->filter(fn ($l) => $l['errors'] !== [] || $l['warnings'] !== []))
            ->when(! $this->seulementProblemes, fn ($c) => $c->sortByDesc(fn ($l) => [$l['errors'] !== [], $l['warnings'] !== []]))
            ->values();

        return view('livewire.products.product-import', ['lignes' => $lignes]);
    }
}
