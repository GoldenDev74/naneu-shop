# Import Excel du catalogue — Plan de réalisation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Le client complète son catalogue (prix d'achat, fournisseur, périssable, quantités) dans un modèle Excel, l'importe avec aperçu, supprime ses brouillons d'inventaire et voit les produits de chaque fournisseur.

**Architecture:** Trois classes dans `app/Services/Catalogue/` (modèle, analyse, application) pilotées par PhpSpreadsheet (fourni par maatwebsite/excel 4.0.3) ; un écran Livewire `ProductImport` qui analyse puis applique ; l'entrée de stock passe par `StockService::receive` existant. Le reste est de petits ajouts aux composants Livewire existants.

**Tech Stack:** Laravel 12, Livewire 3, PhpSpreadsheet, PHPUnit (`RefreshDatabase`), Blade/Tailwind.

**Spec:** `docs/superpowers/specs/2026-12-07-import-excel-design.md`

## Global Constraints

- Textes de l'interface en français, passés par `__()` comme le reste de l'application.
- En-têtes du modèle, exactement et dans cet ordre : `Référence`, `Nom`, `Catégorie`, `Code-barres`, `Prix de vente`, `Prix d'achat`, `Fournisseur`, `Seuil d'alerte`, `Périssable`, `Quantité reçue`, `Date de péremption`.
- Montants = entiers sans centimes, lus avec `App\Support\Money::parse`.
- Rapprochement par `products.sku` ; référence vide = nouveau produit (`Product::nextSku()`, unité « Pièce »).
- Aucune écriture tant qu'une ligne est en erreur ; l'application se fait dans une seule `DB::transaction`.
- Journal : `AuditLog::record('produits.import', $user, null, [...])` et `AuditLog::record('inventaire.supprime', $user, $inventaire, ['reference' => ...])`.
- Droits : import = `canWrite('produits')` (+ `canWrite('entrees')` si quantités) ; suppression d'inventaire = `canWrite('inventaires')` et statut Brouillon.
- Tests : `docker compose exec app php artisan test tests/Feature/<Fichier>.php` — lancer seulement le fichier ciblé (montage E:\ lent) ; la CI passe la suite complète.

## Review Focus

1. Cellules Excel typées différemment de ce qu'on attend : prix saisi `1 500` ou `1500.0`, date en numéro de série Excel (45992) ou texte `31/12/2026` — doivent être lus correctement (test Tâche 4).
2. Lignes entièrement vides en bas du fichier (Excel les garde souvent) — ignorées, jamais en erreur (test Tâche 4).
3. Fournisseur ou catégorie tapé avec une casse ou des espaces différents (`sangel lbv `) — reconnu (test Tâche 4).
4. Mauvais fichier (autre classeur, en-têtes différents, .xlsx corrompu) — message clair, pas d'erreur 500 (test Tâche 4 et 6).
5. Même fichier importé deux fois avec des quantités — doublerait le stock : l'aperçu annonce « N lignes vont AJOUTER du stock » (test Tâche 6).

---

### Task 1: Supprimer un inventaire en brouillon

**Files:**
- Modify: `app/Livewire/Inventory/InventoryList.php`, `app/Livewire/Inventory/InventoryForm.php`
- Modify: `resources/views/livewire/inventory/inventory-list.blade.php`, `resources/views/livewire/inventory/inventory-form.blade.php`
- Test: `tests/Feature/InventoryDeleteTest.php`

**Interfaces:**
- Produces: `InventoryList::supprimer(int $id): void`, `InventoryForm::supprimer()` (redirige vers `inventaires.index`).

- [ ] **Step 1: Tests qui échouent**
  - `test_un_brouillon_est_supprime_avec_ses_lignes` : gérant, inventaire Brouillon avec 2 lignes → `Livewire::test(InventoryList::class)->call('supprimer', $id)` → `assertDatabaseMissing('inventory_counts', ['id'=>$id])`, `inventory_count_lines` pour cet id = 0, une ligne `audit_logs` `event = 'inventaire.supprime'`.
  - `test_un_inventaire_valide_ne_se_supprime_pas` : statut Valide → appel → `assertForbidden()` (ou statut inchangé et ligne toujours présente).
  - `test_sans_droit_ecriture_refuse` : utilisateur Vente (caisse) → `assertForbidden()`.
  - `test_suppression_depuis_la_fiche_redirige` : `InventoryForm` → `call('supprimer')` → `assertRedirect(route('inventaires.index'))`.
- [ ] **Step 2:** Lancer `tests/Feature/InventoryDeleteTest.php` → FAIL (méthode inexistante).
- [ ] **Step 3:** Implémenter : `abort_unless(canWrite('inventaires'))`, `abort_unless($inventaire->isDraft())` (méthode existante de `InventoryCount`), journaliser avant `delete()`. Bouton « Supprimer » rouge avec `wire:confirm="Supprimer définitivement ce brouillon d'inventaire ?"`, affiché seulement pour un brouillon et si droit d'écriture.
- [ ] **Step 4:** Relancer → PASS.
- [ ] **Step 5:** Commit `Permet de supprimer un inventaire en brouillon`.

### Task 2: Produits d'un fournisseur

**Files:**
- Modify: `app/Livewire/Suppliers/SupplierManager.php` (+ vue), `app/Livewire/Products/ProductList.php` (+ vue)
- Test: `tests/Feature/SupplierProductsTest.php`

**Interfaces:**
- Produces: `ProductList::$fournisseur` (`#[Url(except: '')] public string $fournisseur = ''`), filtre `default_supplier_id`.

- [ ] **Step 1: Tests**
  - `test_la_liste_fournisseurs_compte_les_produits` : fournisseur A avec 2 produits (`default_supplier_id`) → la vue contient `2` et un lien `route('produits.index', ['fournisseur' => $a->id])`.
  - `test_le_filtre_fournisseur_limite_la_liste` : `Livewire::withQueryParams(['fournisseur' => $a->id])->test(ProductList::class)` → `assertSee` produit de A, `assertDontSee` produit de B.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** `withCount('products')` dans `SupplierManager::render` (relation `Supplier::products()` existe) ; colonne « Produits » cliquable ; dans `ProductList`, `->when($this->fournisseur, fn ($q) => $q->where('default_supplier_id', $this->fournisseur))` et un `<select>` « Tous les fournisseurs » à côté du filtre catégorie ; `updatedFournisseur()` remet la pagination à zéro.
- [ ] **Step 4:** PASS.
- [ ] **Step 5:** Commit `Affiche les produits de chaque fournisseur`.

### Task 3: Modèle Excel téléchargeable

**Files:**
- Create: `app/Services/Catalogue/CatalogueColumns.php`, `app/Services/Catalogue/CatalogueTemplate.php`, `app/Http/Controllers/CatalogueTemplateController.php`
- Modify: `routes/web.php` (groupe produits, **avant** `produits/{product}/modifier`)
- Test: `tests/Feature/CatalogueTemplateTest.php`

**Interfaces:**
- Produces:
  - `CatalogueColumns::HEADERS` (`list<string>`, ordre des Global Constraints) et constantes d'index `REF=0, NOM=1, CATEGORIE=2, CODE_BARRES=3, PRIX_VENTE=4, PRIX_ACHAT=5, FOURNISSEUR=6, SEUIL=7, PERISSABLE=8, QUANTITE=9, PEREMPTION=10`.
  - `CatalogueTemplate::build(): \PhpOffice\PhpSpreadsheet\Spreadsheet`.
  - Route `GET produits/modele-excel` nommée `produits.modele`, middleware `section:produits,ecriture`, réponse `modele-catalogue-naneu-AAAA-MM-JJ.xlsx`.

- [ ] **Step 1: Tests** (`build()` puis lecture directe de l'objet)
  - `test_entetes_et_ordre` : ligne 1 de l'onglet `Produits` = `CatalogueColumns::HEADERS`.
  - `test_produits_tries_par_categorie_puis_nom` : produits « Zeste » (cat. Alimentaires), « Ananas » (cat. Boissons), « Beurre » (cat. Alimentaires) → lignes 2-4 = Beurre, Zeste, Ananas. Produit inactif absent.
  - `test_valeurs_preremplies` : prix d'achat, fournisseur (nom), `Oui`/`Non` pour périssable, quantité vide.
  - `test_listes_de_choix` : onglet `Listes` caché (`SHEETSTATE_HIDDEN`) contient les fournisseurs actifs ; `getCell('G2')->getDataValidation()->getType() === DataValidation::TYPE_LIST` et sa formule vise `Listes!$A$…` ; `I2` liste `Oui,Non` (par l'onglet Listes).
  - `test_entete_figee_et_filtres` : `getFreezePane() === 'A2'`, `getAutoFilter()->getRange()` commence par `A1`.
  - `test_telechargement` : `get(route('produits.modele'))` → 200, `Content-Disposition` contient `.xlsx` ; utilisateur caisse → 403.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implémenter. Validation de données appliquée sur la plage `G2:G{dernière+500}` et `I2:I{dernière+500}` pour que les lignes ajoutées par le client aient aussi les listes. Colonnes à remplir (F, G, I, J, K) sur fond vert clair `E8F5EE`, colonne A grise et verrouillée (protection de feuille sans mot de passe, cellules B:K déverrouillées). Onglet `Mode d'emploi` : 5 lignes (ne pas modifier la Référence ; laisser la Référence vide pour un nouveau produit ; choisir le fournisseur dans la liste ; Quantité reçue = ajoute du stock, à ne remplir qu'une fois ; enregistrer en .xlsx). Contrôleur : `Xlsx` writer vers `response()->streamDownload`.
- [ ] **Step 4:** PASS. Ouvrir une fois le fichier dans Excel/LibreOffice pour vérifier les listes déroulantes à l'œil.
- [ ] **Step 5:** Commit `Génère le modèle Excel du catalogue`.

### Task 4: Analyse du fichier importé

**Files:**
- Create: `app/Services/Catalogue/CatalogueRow.php`, `app/Services/Catalogue/CatalogueAnalysis.php`, `app/Services/Catalogue/CatalogueAnalyzer.php`
- Test: `tests/Feature/CatalogueAnalyzerTest.php` (fichiers construits en test avec `CatalogueTemplate::build()` puis modifiés et enregistrés dans un fichier temporaire)

**Interfaces:**
- Consumes: `CatalogueColumns`.
- Produces:
  - `final class CatalogueRow` : `int $line`, `?Product $product`, `array $values` (clés : `name, category_id, barcode, sale_price, purchase_price, supplier_id, alert_quantity, is_perishable, quantity, expiry_date`), `string $status` parmi `CatalogueRow::MAJ='maj'`, `NOUVEAU='nouveau'`, `INCHANGE='inchange'`, `ERREUR='erreur'`, `list<string> $errors`, `list<string> $warnings`.
  - `final class CatalogueAnalysis` : `list<CatalogueRow> $rows`, `?string $fileError`, `counts(): array{maj:int,nouveau:int,inchange:int,erreur:int}`, `hasErrors(): bool` (erreur de fichier incluse), `stockLines(): list<CatalogueRow>` (quantité > 0).
  - `CatalogueAnalyzer::analyze(string $path): CatalogueAnalysis`.

- [ ] **Step 1: Tests**
  - `test_fichier_inchange_donne_tout_inchange`.
  - `test_prix_achat_et_fournisseur_donnent_maj` : valeurs attendues dans `values`.
  - `test_reference_vide_donne_nouveau` ; `test_reference_inconnue_est_une_erreur` (« Référence NAN-9999 inconnue »).
  - `test_categorie_inconnue_est_une_erreur` ; `test_fournisseur_inconnu_est_une_erreur`.
  - `test_quantite_sans_prix_achat_est_une_erreur` (« Prix d'achat obligatoire quand une quantité est saisie »).
  - `test_peremption_sur_produit_non_perissable_est_une_erreur`.
  - `test_code_barres_en_double` : déjà pris par un autre produit, et présent deux fois dans le fichier → erreur.
  - `test_doublon_probable_est_un_avertissement` : « Tartina GM » et « tartina  gm » → `warnings` non vide, statut ≠ erreur.
  - Review Focus 1 : `test_formats_excel` : prix `'1 500'` et `1500.0` → 1500 ; date `45992` (série) et `'31/12/2026'` → même `Carbon` 2026-12-31.
  - Review Focus 2 : `test_lignes_vides_ignorees` : 3 lignes vides en fin → absentes de `rows`.
  - Review Focus 3 : `test_casse_et_espaces_ignores` : fournisseur `' sangel lbv '` → reconnu.
  - Review Focus 4 : `test_mauvais_entetes` et `test_fichier_illisible` → `fileError` renseigné, `rows` vide, pas d'exception.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implémenter. Lecture : `IOFactory::createReader('Xlsx')->setReadDataOnly(true)`, onglet `Produits` (sinon premier onglet), `toArray(null, true, false, false)` pour garder les nombres bruts. Comparaison des noms : `Str::of($s)->ascii()->lower()->squish()`. Dates : numérique → `ExcelDate::excelToDateTimeObject`, texte → `Carbon::createFromFormat('d/m/Y')`. Statut `INCHANGE` quand toutes les `values` égalent la fiche et quantité vide. Précharger produits, catégories et fournisseurs en mémoire (une requête chacun).
- [ ] **Step 4:** PASS.
- [ ] **Step 5:** Commit `Analyse un fichier Excel de catalogue`.

### Task 5: Application de l'import

**Files:**
- Create: `app/Services/Catalogue/CatalogueImporter.php`
- Test: `tests/Feature/CatalogueImporterTest.php`

**Interfaces:**
- Consumes: `CatalogueAnalysis`, `StockService::receive(User, list<EntryLineData>, array{supplier_id?:int, note?:string})`.
- Produces: `CatalogueImporter::apply(CatalogueAnalysis $analysis, User $user): array{updated:int, created:int, entries: list<StockEntry>}` ; lève `\InvalidArgumentException` si `hasErrors()`.

- [ ] **Step 1: Tests**
  - `test_met_a_jour_les_fiches` : `last_purchase_price`, `default_supplier_id`, `is_perishable`, nom corrigé.
  - `test_cree_les_nouveaux_produits` : sku `NAN-…` généré, unité Pièce.
  - `test_un_bon_par_fournisseur` : 3 lignes avec quantité (2 fournisseur A, 1 fournisseur B) → 2 `StockEntry` valides, note `Import Excel — stock initial`, stock et lots créés au prix d'achat du fichier.
  - `test_rien_ecrit_si_erreur` : analyse avec erreur → exception, base inchangée.
  - `test_tout_ou_rien` : `receive` qui échoue sur le 2e bon (mock) → aucune fiche modifiée.
  - `test_journal` : une ligne `produits.import` avec les compteurs.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implémenter dans une `DB::transaction` : fiches d'abord (pour que `last_purchase_price` existe), puis `stockLines()` groupées par `supplier_id` (null = bon sans fournisseur) → `EntryLineData` avec `expiryDate`.
- [ ] **Step 4:** PASS.
- [ ] **Step 5:** Commit `Applique l'import du catalogue`.

### Task 6: Écran d'import

**Files:**
- Create: `app/Livewire/Products/ProductImport.php`, `resources/views/livewire/products/product-import.blade.php`
- Modify: `routes/web.php` (`GET produits/importer` → `produits.import`, avant `produits/{product}/modifier`), `resources/views/livewire/products/product-list.blade.php` (bouton « Importer / Excel » à côté de « Nouveau produit », visible si `canWrite('produits')`)
- Test: `tests/Feature/ProductImportScreenTest.php`

**Interfaces:**
- Consumes: `CatalogueAnalyzer`, `CatalogueImporter`, route `produits.modele`.
- Produces: composant `WithFileUploads` : `$fichier` (règle `required|file|mimes:xlsx|max:5120`), `analyser(CatalogueAnalyzer)`, `confirmer(CatalogueAnalyzer, CatalogueImporter)` (ré-analyse le même fichier temporaire avant d'appliquer), propriété `?array $resultat`.

- [ ] **Step 1: Tests**
  - `test_page_accessible_et_lien_modele` : 200, `assertSee(route('produits.modele'))` ; utilisateur caisse → 403.
  - `test_apercu_sans_ecriture` : `UploadedFile::fake()->createWithContent('cat.xlsx', <contenu d'un modèle modifié>)` → `call('analyser')` → `assertSee('mis à jour')`, base inchangée.
  - `test_confirmer_bloque_si_erreurs` : bouton absent, `call('confirmer')` sans effet.
  - `test_confirmer_applique_et_affiche_les_bons` : bons créés, `assertSee` leur référence avec lien `entrees.show`.
  - Review Focus 5 : `test_avertit_que_les_quantites_ajoutent_du_stock` : 2 lignes avec quantité → `assertSee('2 lignes vont AJOUTER du stock')`.
  - Review Focus 4 : `test_fichier_non_xlsx` → erreur de validation affichée, pas de 500.
  - `test_quantites_sans_droit_entrees` : utilisateur avec produits en écriture mais pas entrées → confirmation refusée avec message.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implémenter. Vue : étape 1 (lien « Télécharger le modèle », champ fichier, bouton « Analyser ») ; étape 2 (4 compteurs, bandeau d'avertissement quantités, tableau : ligne, référence, nom, statut en pastille, erreurs/avertissements ; filtre « seulement les erreurs » ; pagination simple 50 lignes) ; étape 3 (résultat). Reprendre les composants Blade et classes des écrans Entrées/Inventaires.
- [ ] **Step 4:** PASS, puis lancer aussi `tests/Feature/ScreensTest.php` et `tests/Feature/AccessControlTest.php` (nouvelles routes).
- [ ] **Step 5:** Commit `Ajoute l'écran d'import Excel du catalogue`.

### Task 7: Documentation client et livraison

**Files:**
- Modify: `docs/PRISE-EN-MAIN.md` (section « Compléter le catalogue avec Excel » : les 4 étapes du déroulé client de la spec)

- [ ] **Step 1:** Rédiger la section.
- [ ] **Step 2:** Pousser la branche, ouvrir la PR, attendre la CI verte.
- [ ] **Step 3:** Commit `Documente l'import Excel`.
