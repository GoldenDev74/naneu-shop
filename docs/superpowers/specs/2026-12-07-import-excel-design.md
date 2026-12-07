# Import Excel du catalogue, suppression des brouillons d'inventaire, produits par fournisseur

Date : 2026-12-07 · Branche : `import-excel`

## Pourquoi

Le client a saisi 259 produits (catégorie, prix de vente, seuil) mais rien d'autre :
aucun prix d'achat, aucun fournisseur habituel, aucun produit périssable, stock à 0.
Ses trois bons d'entrée sont annulés et deux inventaires traînent en brouillon.
La saisie à la main, produit par produit, l'a découragé.

Le blocage de fond est le prix d'achat : `StockService::adjustTo` crée le stock
gagné à l'inventaire au `last_purchase_price` du produit, aujourd'hui 0. Valider
un inventaire maintenant donnerait un stock valorisé à 0 FCFA et 100 % de marge.

Objectif : que le client complète son catalogue dans Excel, l'importe en une fois,
puis lance son inventaire du mois avec des coûts justes.

## Ce qui est construit

### 1. Modèle Excel téléchargeable

Bouton « Importer / modèle Excel » sur la page Produits, qui mène à `/produits/importer`,
où se trouve « Télécharger le modèle ».

Fichier `.xlsx` généré à la volée (maatwebsite/excel 4.0.3, déjà installé) :

- Onglet **Produits** : une ligne par produit actif, triée par catégorie puis par nom.
  Ligne d'en-tête figée, filtres automatiques sur les en-têtes.
- Colonnes, dans l'ordre :
  | Colonne | Pré-remplie | Règle |
  |---|---|---|
  | Référence | oui | clé de rapprochement (`sku`). Vide = nouveau produit. |
  | Nom | oui | obligatoire, modifiable (corrige les fautes) |
  | Catégorie | oui | texte ; doit correspondre au nom d'une catégorie existante |
  | Code-barres | oui | facultatif, unique |
  | Prix de vente | oui | entier > 0 |
  | **Prix d'achat** | oui si connu | entier ≥ 0 ; obligatoire > 0 si une quantité est saisie |
  | **Fournisseur** | oui si défini | **liste de choix** (validation de données) des fournisseurs actifs |
  | Seuil d'alerte | oui | nombre ≥ 0 |
  | **Périssable** | oui | liste de choix Oui / Non |
  | Quantité reçue | non | facultative, > 0 |
  | Date de péremption | non | facultative, JJ/MM/AAAA ; seulement si périssable |
- Les listes de choix lisent un onglet caché **Listes** (fournisseurs, Oui/Non), pour
  ne pas buter sur la limite de 255 caractères d'une liste en ligne.
- Colonnes à remplir sur fond coloré ; Référence grisée.
- Onglet **Mode d'emploi** : 5 lignes en français.
- La catégorie n'a **pas** de liste de choix (décision utilisateur : les produits
  existants sont déjà classés) ; elle sert au tri et aux nouveaux produits.

### 2. Écran d'import `/produits/importer` (Livewire)

1. Envoi du fichier (.xlsx, 5 Mo max).
2. **Aperçu, rien n'est écrit** : compteurs (mis à jour / nouveaux / inchangés / erreurs)
   puis tableau ligne par ligne avec statut et raison des erreurs (catégorie inconnue,
   fournisseur inconnu, prix d'achat manquant pour une quantité, code-barres déjà
   pris, référence inconnue, date illisible…). Avertissement « doublon probable »
   quand un nom normalisé (minuscules, sans accents ni espaces) égale celui d'un
   autre produit ; avertissement seulement, il ne bloque pas.
3. **Confirmer** n'est possible que s'il n'y a aucune erreur. Tout se fait dans une
   seule transaction :
   - mise à jour ou création des fiches produits (nom, catégorie, code-barres, prix de
     vente, `last_purchase_price`, `default_supplier_id`, seuil, `is_perishable`) ;
   - lignes avec quantité : regroupées par fournisseur, un appel à
     `StockService::receive` par groupe (note « Import Excel — stock initial »,
     date du jour). Lignes sans fournisseur : un bon sans fournisseur.
   - `AuditLog::record('produits.import', …)` avec les compteurs.
4. Écran de résultat : compteurs et liens vers les bons d'entrée créés.

Droits : `canWrite('produits')`, plus `canWrite('entrees')` si des quantités sont
présentes.

Nouveaux produits : référence générée comme dans le formulaire, unité « Pièce » par
défaut (l'unité est facultative depuis la PR #7).

### 3. Supprimer un inventaire en brouillon

- Bouton « Supprimer » (avec confirmation) dans la liste des inventaires et sur la fiche,
  visible seulement pour un brouillon et avec `canWrite('inventaires')`.
- Suppression réelle (les lignes partent en cascade), `AuditLog::record('inventaire.supprime', …)`.
- Un inventaire validé ou annulé n'est jamais supprimable (refus côté serveur aussi).

### 4. Produits d'un fournisseur

- Liste des fournisseurs : colonne « Produits » (nombre de produits dont il est le
  fournisseur habituel), cliquable : elle mène à `/produits?fournisseur={id}`.
- Liste des produits : filtre Fournisseur (paramètre d'URL `fournisseur`) à côté du
  filtre Catégorie.

## Hors périmètre

- Fusion ou suppression automatique des doublons : signalés seulement, le client
  corrige dans le fichier ou dans l'application.
- Import des unités de mesure, photos, TVA.
- Import d'inventaire (comptage) par Excel : le client compte dans l'écran Inventaire.

## Déroulé côté client après mise en ligne

1. Supprimer INV-2026-0001 et INV-2026-0002.
2. Télécharger le modèle, compléter au minimum prix d'achat et fournisseur.
3. Importer.
4. Lancer l'inventaire du mois : les écarts positifs prennent le prix d'achat importé.

## Approches envisagées

- **Écran d'import avec aperçu (retenue)** : le client est autonome et voit les
  erreurs avant d'écrire.
- Commande artisan `naneu:importer-inventaire` : écartée, le client ne peut pas la lancer.
- Grille de saisie en masse dans l'application : écartée, lourde à construire pour
  259 lignes, et le client travaille déjà dans Excel.

## Laissé au développeur

Découpage des classes (export, lecture, service d'import), style exact du fichier,
format des messages d'erreur, pagination de l'aperçu.
