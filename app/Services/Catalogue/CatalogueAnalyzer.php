<?php

namespace App\Services\Catalogue;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Catalogue\CatalogueColumns as C;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Lit un fichier rempli à partir du modèle et contrôle chaque ligne, sans
 * rien écrire. L'écran d'import montre ce résultat avant toute confirmation.
 */
class CatalogueAnalyzer
{
    /** @var Collection<int, Product> par sku */
    private Collection $produits;

    /** @var Collection<int, Product> */
    private Collection $produitsSupprimes;

    /** @var array<string, int> nom normalisé → id */
    private array $categories;

    /** @var array<string, int> nom normalisé → id */
    private array $fournisseurs;

    /** Gérance : peut fixer un prix de vente (même règle que la fiche produit). */
    private bool $peutFixerPrix = true;

    public function analyze(string $path, bool $canSetPrices = true): CatalogueAnalysis
    {
        $this->peutFixerPrix = $canSetPrices;

        try {
            $lecteur = IOFactory::createReader('Xlsx')->setReadDataOnly(true);
            $classeur = $lecteur->load($path);
        } catch (Throwable) {
            return CatalogueAnalysis::failed(__('Fichier illisible : enregistrez-le au format Excel (.xlsx) et réessayez.'));
        }

        $feuille = $classeur->getSheetByName(C::SHEET_PRODUCTS) ?? $classeur->getSheet(0);

        try {
            $cellules = $feuille->toArray(null, true, false, false);
        } catch (Throwable) {
            return CatalogueAnalysis::failed(__('Une formule du fichier ne peut pas être calculée : remplacez les formules par leurs valeurs (copier, puis collage spécial « valeurs ») et réessayez.'));
        }

        $entetes = array_map(fn ($v) => trim((string) $v), array_slice($cellules[0] ?? [], 0, count(C::HEADERS)));
        if ($entetes !== C::HEADERS) {
            return CatalogueAnalysis::failed(__('Ce fichier n\'est pas le modèle du catalogue : téléchargez le modèle depuis cet écran et remplissez-le.'));
        }

        if (($cellule = $this->celluleEnErreur($cellules)) !== null) {
            return CatalogueAnalysis::failed(__('La cellule :cellule contient une formule en erreur (:valeur) : corrigez-la ou remplacez-la par sa valeur, puis réessayez.', $cellule));
        }

        $this->charger();

        $lignes = [];
        foreach (array_slice($cellules, 1, null, true) as $index => $cellulesLigne) {
            $valeurs = array_pad(array_slice($cellulesLigne, 0, count(C::HEADERS)), count(C::HEADERS), null);

            if ($this->estVide($valeurs) || $this->seulementRecopie($valeurs)) {
                continue;
            }

            $lignes[$index + 1] = $valeurs;
        }

        $codesDuFichier = $this->compterCodes($lignes);
        $nomsDuFichier = [];
        $referencesVues = [];

        $rows = [];
        foreach ($lignes as $numero => $valeurs) {
            $rows[] = $this->ligne($numero, $valeurs, $codesDuFichier, $nomsDuFichier, $referencesVues);
        }

        return new CatalogueAnalysis($rows);
    }

    private function charger(): void
    {
        $this->produits = Product::query()->get()->keyBy('sku');
        // Les produits supprimés gardent leur code-barres (index UNIQUE) : on les connaît pour le contrôle.
        $this->produitsSupprimes = Product::onlyTrashed()->whereNotNull('barcode')->get(['id', 'name', 'barcode']);
        $this->categories = $this->parNom(Category::withTrashed()->orderByRaw('deleted_at is null')->get(['id', 'name']));
        $this->fournisseurs = $this->parNom(Supplier::withTrashed()->orderByRaw('deleted_at is null')->get(['id', 'name']));
    }

    /**
     * Nom normalisé → id. Les enregistrements supprimés sont lus en premier
     * puis écrasés par les actifs du même nom : un produit encore rangé dans
     * une catégorie supprimée ne bloque pas l'import, mais un nom actif gagne.
     *
     * @param  Collection<int, \Illuminate\Database\Eloquent\Model>  $modeles
     * @return array<string, int>
     */
    private function parNom(Collection $modeles): array
    {
        $index = [];
        foreach ($modeles as $modele) {
            $index[self::normaliser($modele->name)] = $modele->id;
        }

        return $index;
    }

    /**
     * @param  list<mixed>  $v
     * @param  array<string, int>  $codesDuFichier
     * @param  array<string, int>  $nomsDuFichier  nom normalisé → ligne, rempli au fil de l'eau
     * @param  array<string, int>  $referencesVues  référence → première ligne
     */
    private function ligne(int $numero, array $v, array $codesDuFichier, array &$nomsDuFichier, array &$referencesVues): CatalogueRow
    {
        $erreurs = [];
        $avertissements = [];

        $reference = $this->texte($v[C::REF]);
        $produit = null;
        if ($reference !== null) {
            $produit = $this->produits->get($reference);
            if (! $produit) {
                $erreurs[] = __('Référence :ref inconnue.', ['ref' => $reference]);
            } elseif (isset($referencesVues[$reference])) {
                $erreurs[] = __('Référence :ref déjà utilisée ligne :ligne : laissez la Référence vide pour un nouveau produit.', ['ref' => $reference, 'ligne' => $referencesVues[$reference]]);
                $produit = null;
            }
            $referencesVues[$reference] ??= $numero;
        }

        $nom = $this->texte($v[C::NOM]);
        if ($nom === null) {
            $erreurs[] = __('Le nom est obligatoire.');
        }

        $categorieId = null;
        if (($categorie = $this->texte($v[C::CATEGORIE])) !== null) {
            $categorieId = $this->categories[self::normaliser($categorie)] ?? null;
            if ($categorieId === null) {
                $erreurs[] = __('Catégorie « :nom » inconnue.', ['nom' => $categorie]);
            }
        }

        $codeBarres = $this->codeBarres($v[C::CODE_BARRES]);
        if ($codeBarres !== null) {
            $proprietaire = $this->produits->first(fn (Product $p) => $p->barcode === $codeBarres && ! $p->is($produit))
                ?? $this->produitsSupprimes->firstWhere('barcode', $codeBarres);
            if ($proprietaire) {
                $erreurs[] = __('Code-barres :code déjà utilisé par « :nom ».', ['code' => $codeBarres, 'nom' => $proprietaire->name]);
            } elseif (($codesDuFichier[$codeBarres] ?? 0) > 1) {
                $erreurs[] = __('Code-barres :code présent plusieurs fois dans le fichier.', ['code' => $codeBarres]);
            }
        }

        $prixVente = $this->montant($v[C::PRIX_VENTE]);
        if (! $this->peutFixerPrix) {
            // Comme sur la fiche produit : hors gérance, le prix de vente n'est
            // ni lu ni écrit ; un nouveau produit attend donc la gérance.
            $prixVente = $produit?->sale_price;
            if ($produit === null && $reference === null) {
                $erreurs[] = __('Seule la gérance peut créer un produit (prix de vente).');
            }
        } elseif ($prixVente === null || $prixVente <= 0) {
            $erreurs[] = __('Prix de vente obligatoire et supérieur à 0.');
        }

        $prixAchat = $this->montant($v[C::PRIX_ACHAT]);
        if ($prixAchat !== null && $prixAchat < 0) {
            $erreurs[] = __("Prix d'achat invalide.");
        }
        if ($prixAchat === 0) {
            $prixAchat = null;
        }

        $fournisseurId = null;
        if (($fournisseur = $this->texte($v[C::FOURNISSEUR])) !== null) {
            $fournisseurId = $this->fournisseurs[self::normaliser($fournisseur)] ?? null;
            if ($fournisseurId === null) {
                $erreurs[] = __('Fournisseur « :nom » inconnu.', ['nom' => $fournisseur]);
            }
        }

        $seuil = $this->nombre($v[C::SEUIL]);
        if ($seuil === false || ($seuil !== null && $seuil < 0)) {
            $erreurs[] = __("Seuil d'alerte invalide.");
            $seuil = null;
        }
        $seuil ??= $produit ? (float) $produit->alert_quantity : (float) config('naneu.stock.low_stock_threshold', 5);

        $perissable = $this->ouiNon($v[C::PERISSABLE]);
        if ($perissable === 'invalide') {
            $erreurs[] = __('Périssable : répondez Oui ou Non.');
            $perissable = null;
        }
        // Un nouveau produit sans réponse n'est pas périssable (la base dit l'inverse par défaut).
        $perissable ??= $produit ? (bool) $produit->is_perishable : false;

        $quantite = $this->nombre($v[C::QUANTITE]);
        if ($quantite === false || ($quantite !== null && $quantite < 0)) {
            $erreurs[] = __('Quantité reçue invalide.');
            $quantite = null;
        }
        if ($quantite === 0.0) {
            $quantite = null;
        }
        if ($quantite !== null && $prixAchat === null) {
            $erreurs[] = __("Prix d'achat obligatoire quand une quantité est saisie.");
        }

        $peremption = $this->date($v[C::PEREMPTION]);
        if ($peremption === false) {
            $erreurs[] = __('Date de péremption illisible (attendu JJ/MM/AAAA).');
            $peremption = null;
        }
        if ($peremption !== null) {
            if (! $perissable) {
                $erreurs[] = __('Date de péremption sur un produit non périssable.');
            } elseif ($quantite === null) {
                $erreurs[] = __('Date de péremption sans quantité reçue.');
            } elseif ($peremption->isPast()) {
                $erreurs[] = __('Date de péremption déjà passée.');
            }
        }

        if ($nom !== null) {
            $cle = self::normaliser($nom);
            $semblable = $this->produits->first(fn (Product $p) => ! $p->is($produit) && self::normaliser($p->name) === $cle);
            if ($semblable) {
                $avertissements[] = __('Doublon probable de « :nom » (:ref).', ['nom' => $semblable->name, 'ref' => $semblable->sku]);
            } elseif (isset($nomsDuFichier[$cle])) {
                $avertissements[] = __('Doublon probable de la ligne :ligne.', ['ligne' => $nomsDuFichier[$cle]]);
            }
            $nomsDuFichier[$cle] ??= $numero;
        }

        $valeurs = [
            'name'           => $nom,
            'category_id'    => $categorieId,
            'barcode'        => $codeBarres,
            'sale_price'     => $prixVente,
            'purchase_price' => $prixAchat,
            'supplier_id'    => $fournisseurId,
            'alert_quantity' => $seuil,
            'is_perishable'  => $perissable,
            'quantity'       => $quantite,
            'expiry_date'    => $peremption,
        ];

        $statut = match (true) {
            $erreurs !== []                        => CatalogueRow::ERREUR,
            $produit === null                      => CatalogueRow::NOUVEAU,
            $this->identique($produit, $valeurs)   => CatalogueRow::INCHANGE,
            default                                => CatalogueRow::MAJ,
        };

        return new CatalogueRow($numero, $produit, $valeurs, $statut, $erreurs, $avertissements);
    }

    /** @param  array<string, mixed>  $v */
    private function identique(Product $p, array $v): bool
    {
        return $v['quantity'] === null
            && $p->name === $v['name']
            && $p->category_id === $v['category_id']
            && $p->barcode === $v['barcode']
            && $p->sale_price === $v['sale_price']
            && ($v['purchase_price'] === null || $p->last_purchase_price === $v['purchase_price'])
            && $p->default_supplier_id === $v['supplier_id']
            && abs((float) $p->alert_quantity - $v['alert_quantity']) < 0.0001
            && (bool) $p->is_perishable === $v['is_perishable'];
    }

    /**
     * @param  array<int, list<mixed>>  $lignes
     * @return array<string, int>
     */
    private function compterCodes(array $lignes): array
    {
        $compte = [];
        foreach ($lignes as $v) {
            if (($code = $this->codeBarres($v[C::CODE_BARRES])) !== null) {
                $compte[$code] = ($compte[$code] ?? 0) + 1;
            }
        }

        return $compte;
    }

    /** @param  list<mixed>  $v */
    private function estVide(array $v): bool
    {
        foreach ($v as $cellule) {
            if ($this->texte($cellule) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ligne sans référence, nom, prix ni quantité : seules des colonnes à liste
     * (fournisseur, périssable…) ont été recopiées vers le bas sous les produits.
     *
     * @param  list<mixed>  $v
     */
    private function seulementRecopie(array $v): bool
    {
        foreach ([C::REF, C::NOM, C::CODE_BARRES, C::PRIX_VENTE, C::PRIX_ACHAT, C::QUANTITE] as $colonne) {
            if ($this->texte($v[$colonne]) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Première cellule contenant une erreur Excel (#NAME?, #REF!…), souvent
     * une formule recopiée depuis un autre classeur.
     *
     * @param  list<list<mixed>>  $cellules
     * @return array{cellule: string, valeur: string}|null
     */
    private function celluleEnErreur(array $cellules): ?array
    {
        foreach ($cellules as $i => $ligne) {
            foreach (array_slice($ligne, 0, count(C::HEADERS)) as $j => $valeur) {
                if (is_string($valeur) && preg_match('/^#(NAME\?|REF!|VALUE!|DIV\/0!|N\/A|NUM!|NULL!|CALC!|SPILL!)$/', $valeur)) {
                    return ['cellule' => C::letter($j).($i + 1), 'valeur' => $valeur];
                }
            }
        }

        return null;
    }

    /** Minuscules, sans accents, espaces réduits : « Riz  JASMIN » = « riz jasmin ». */
    public static function normaliser(string $texte): string
    {
        return (string) Str::of($texte)->ascii()->lower()->squish();
    }

    private function texte(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }

        $texte = trim((string) $valeur);

        return $texte === '' ? null : $texte;
    }

    private function codeBarres(mixed $valeur): ?string
    {
        // Un code saisi dans une cellule numérique arrive en nombre : 6111111111111.0.
        if (is_float($valeur) && floor($valeur) === $valeur) {
            return sprintf('%.0f', $valeur);
        }

        return $this->texte($valeur);
    }

    private function montant(mixed $valeur): ?int
    {
        if ($this->texte($valeur) === null) {
            return null;
        }

        if (is_string($valeur) && preg_match('/\d/', $valeur) !== 1) {
            return -1;
        }

        return Money::parse(is_string($valeur) ? trim($valeur) : $valeur);
    }

    /** @return float|null|false false = illisible */
    private function nombre(mixed $valeur): float|null|false
    {
        if (($texte = $this->texte($valeur)) === null) {
            return null;
        }

        if (is_int($valeur) || is_float($valeur)) {
            return (float) $valeur;
        }

        $texte = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $texte);

        return is_numeric($texte) ? (float) $texte : false;
    }

    /** @return bool|null|string 'invalide' si la réponse n'est ni oui ni non */
    private function ouiNon(mixed $valeur): bool|null|string
    {
        if (($texte = $this->texte($valeur)) === null) {
            return null;
        }

        return match (self::normaliser($texte)) {
            'oui', 'o', 'yes', 'y', '1', 'vrai' => true,
            'non', 'n', 'no', '0', 'faux'       => false,
            default                             => 'invalide',
        };
    }

    /** @return Carbon|null|false false = illisible */
    private function date(mixed $valeur): Carbon|null|false
    {
        if (($texte = $this->texte($valeur)) === null) {
            return null;
        }

        if (is_int($valeur) || is_float($valeur)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject($valeur))->startOfDay();
        }

        foreach (['d/m/Y', 'j/n/Y', 'd/m/y', 'Y-m-d', 'd-m-Y', 'd.m.Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $texte);
                if ($date !== false && $date->format($format) === $texte) {
                    return $date;
                }
            } catch (Throwable) {
            }
        }

        return false;
    }
}
