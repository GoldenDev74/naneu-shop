@php
    $libelles = [
        'maj'      => ['Mis à jour', 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300'],
        'nouveau'  => ['Nouveau', 'bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300'],
        'inchange' => ['Inchangé', 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'],
        'erreur'   => ['Erreur', 'bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300'],
    ];
@endphp

<div class="mx-auto max-w-5xl space-y-5">

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-4">
            <x-illustration name="produits" />
            <div class="min-w-0">
                <h1 class="text-2xl font-bold tracking-tight text-slate-900 dark:text-white">{{ __('Importer le catalogue') }}</h1>
                <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">
                    {{ __('Complétez le modèle Excel, envoyez-le, vérifiez l\'aperçu puis confirmez.') }}
                </p>
            </div>
        </div>

        <x-back-button :href="route('produits.index')">{{ __('Retour aux produits') }}</x-back-button>
    </div>

    {{-- ============ RÉSULTAT ============ --}}
    @if ($resultat)
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5 dark:border-emerald-900 dark:bg-emerald-900/20">
            <h2 class="font-semibold text-emerald-900 dark:text-emerald-200">{{ __('Import terminé') }}</h2>
            <p class="mt-1 text-sm text-emerald-800 dark:text-emerald-300">
                {{ $resultat['updated'] }} {{ __('fiche(s) mise(s) à jour') }}, {{ $resultat['created'] }} {{ __('produit(s) créé(s)') }}.
            </p>
            @if ($resultat['entries'])
                <p class="mt-3 text-sm font-medium text-emerald-900 dark:text-emerald-200">{{ __('Bons d\'entrée créés :') }}</p>
                <ul class="mt-1 space-y-1 text-sm">
                    @foreach ($resultat['entries'] as $bon)
                        <li>
                            <a href="{{ route('entrees.show', $bon['id']) }}" wire:navigate class="font-mono font-medium text-emerald-700 hover:underline dark:text-emerald-400">{{ $bon['reference'] }}</a>
                            <span class="text-emerald-800 dark:text-emerald-300">— {{ $bon['supplier'] ?? __('sans fournisseur') }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            <button wire:click="recommencer" class="btn-secondaire mt-4">{{ __('Importer un autre fichier') }}</button>
        </div>
    @else

        {{-- ============ ÉTAPE 1 : FICHIER ============ --}}
        <x-form.card icon="upload" :title="__('1. Le fichier')"
                     :description="__('Partez toujours du dernier modèle : il contient vos produits et vos fournisseurs à jour.')">
            <div class="flex flex-wrap items-end gap-3">
                <a href="{{ route('produits.modele') }}" class="btn-secondaire">
                    <x-icon name="download" class="h-4 w-4" /> {{ __('Télécharger le modèle') }}
                </a>

                <div class="min-w-[16rem] flex-1">
                    <x-form.field :label="__('Fichier rempli (.xlsx)')" name="fichier" :hint="__('5 Mo maximum.')">
                        <input type="file" wire:model="fichier" accept=".xlsx" class="champ-fichier">
                    </x-form.field>
                </div>

                <button wire:click="analyser" wire:loading.attr="disabled" wire:target="fichier,analyser" class="btn-primaire">
                    <x-icon name="search" class="h-4 w-4" /> {{ __('Analyser') }}
                </button>
            </div>
            <p wire:loading wire:target="analyser" class="mt-2 text-sm text-slate-500">{{ __('Analyse en cours…') }}</p>
        </x-form.card>

        @if ($message)
            <div class="rounded-xl border border-rose-300 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-900/20 dark:text-rose-300">
                {{ $message }}
            </div>
        @endif

        {{-- ============ ÉTAPE 2 : APERÇU ============ --}}
        @if ($apercu !== null && $apercu !== [])
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($libelles as $cle => [$libelle, $classes])
                    <div class="rounded-2xl border border-slate-200/70 bg-white p-4 shadow-doux dark:border-slate-800 dark:bg-slate-900">
                        <p class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ __($libelle) }}</p>
                        <p class="mt-1 text-2xl font-bold tabular-nums {{ $cle === 'erreur' && $compteurs[$cle] > 0 ? 'text-rose-600' : 'text-slate-900 dark:text-white' }}">{{ $compteurs[$cle] ?? 0 }}</p>
                    </div>
                @endforeach
            </div>

            @if ($lignesStock > 0)
                <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                    <strong>{{ $lignesStock }} {{ $lignesStock > 1 ? 'lignes vont AJOUTER du stock' : 'ligne va AJOUTER du stock' }}</strong>
                    {{ __('(un bon d\'entrée par fournisseur). N\'importez pas deux fois le même fichier avec ses quantités : le stock serait compté deux fois.') }}
                </div>
            @endif

            <div class="overflow-hidden rounded-2xl border border-slate-200/70 bg-white shadow-doux dark:border-slate-800 dark:bg-slate-900">
                <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3 dark:border-slate-800">
                    <h2 class="font-semibold text-slate-900 dark:text-white">{{ __('2. Aperçu') }} <span class="text-sm font-normal text-slate-500">— {{ __('rien n\'est encore enregistré') }}</span></h2>
                    <label class="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                        <input type="checkbox" wire:model.live="seulementProblemes" class="rounded border-slate-300">
                        {{ __('Seulement les lignes à revoir') }}
                    </label>
                </div>

                <div class="max-h-[32rem] overflow-y-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead class="sticky top-0 bg-entete">
                            <tr>
                                <th class="px-4 py-2 text-left font-medium">{{ __('Ligne') }}</th>
                                <th class="px-4 py-2 text-left font-medium">{{ __('Référence') }}</th>
                                <th class="px-4 py-2 text-left font-medium">{{ __('Produit') }}</th>
                                <th class="px-4 py-2 text-left font-medium">{{ __('Statut') }}</th>
                                <th class="px-4 py-2 text-left font-medium">{{ __('À savoir') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            @forelse ($lignes as $ligne)
                                <tr wire:key="ligne-{{ $ligne['line'] }}" class="{{ $ligne['errors'] ? 'bg-rose-50/60 dark:bg-rose-900/10' : '' }}">
                                    <td class="px-4 py-2 tabular-nums text-slate-500">{{ $ligne['line'] }}</td>
                                    <td class="px-4 py-2 font-mono text-xs text-slate-500">{{ $ligne['ref'] ?? '—' }}</td>
                                    <td class="px-4 py-2 font-medium text-slate-900 dark:text-white">
                                        {{ $ligne['name'] ?? '—' }}
                                        @if ($ligne['quantity'])
                                            <span class="ml-1 text-xs font-normal text-amber-700">+{{ rtrim(rtrim(number_format($ligne['quantity'], 3, ',', ' '), '0'), ',') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2">
                                        <span class="rounded px-2 py-0.5 text-xs font-medium {{ $libelles[$ligne['status']][1] }}">{{ __($libelles[$ligne['status']][0]) }}</span>
                                    </td>
                                    <td class="px-4 py-2 text-xs">
                                        @foreach ($ligne['errors'] as $erreur)
                                            <p class="text-rose-700 dark:text-rose-300">{{ $erreur }}</p>
                                        @endforeach
                                        @foreach ($ligne['warnings'] as $avertissement)
                                            <p class="text-amber-700 dark:text-amber-300">{{ $avertissement }}</p>
                                        @endforeach
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-4 py-8 text-center text-slate-500">{{ __('Aucune ligne à revoir.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- ============ ÉTAPE 3 : CONFIRMATION ============ --}}
            <div class="flex flex-wrap items-center justify-end gap-3">
                @if ($bloque)
                    <p class="text-sm text-rose-700 dark:text-rose-300">{{ __('Corrigez les lignes en erreur dans Excel, puis renvoyez le fichier.') }}</p>
                @else
                    <button wire:click="confirmer" wire:loading.attr="disabled"
                            wire:confirm="{{ __('Enregistrer ces changements dans le catalogue ?') }}"
                            class="btn-primaire">
                        <x-icon name="check" class="h-4 w-4" /> {{ __('Confirmer l\'import') }}
                    </button>
                @endif
            </div>
        @elseif ($apercu === [])
            <div class="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                {{ __('Le fichier ne contient aucune ligne de produit.') }}
            </div>
        @endif
    @endif
</div>
