{{-- Confirmation de suppression d'un brouillon d'inventaire (liste et fiche). --}}
<x-popup :close="$fermer" :titre="__('Supprimer le brouillon')" largeur="max-w-md">
    <x-slot:entete>
        <div class="flex items-center gap-3">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-rose-600 ring-1 ring-inset ring-rose-100 dark:bg-rose-900/30 dark:text-rose-300 dark:ring-rose-900/60">
                <x-icon name="trash" class="h-5 w-5" />
            </span>
            <div class="min-w-0">
                <h2 class="font-display text-base font-bold text-slate-900 dark:text-white">{{ __('Supprimer le brouillon') }}</h2>
                <p class="font-mono text-sm text-slate-500 dark:text-slate-400">{{ $inventaire->reference }}</p>
            </div>
        </div>
    </x-slot:entete>

    <dl class="grid grid-cols-2 gap-3 text-sm">
        <div class="rounded-xl bg-slate-50 px-3 py-2 dark:bg-slate-800/60">
            <dt class="text-xs text-slate-500 dark:text-slate-400">{{ __('Lancé le') }}</dt>
            <dd class="font-medium text-slate-900 dark:text-white">{{ $inventaire->count_date->format('d/m/Y') }}</dd>
        </div>
        <div class="rounded-xl bg-slate-50 px-3 py-2 dark:bg-slate-800/60">
            <dt class="text-xs text-slate-500 dark:text-slate-400">{{ __('Produits comptés') }}</dt>
            <dd class="font-medium tabular-nums text-slate-900 dark:text-white">{{ $inventaire->comptees_count ?? 0 }} / {{ $inventaire->lines_count ?? 0 }}</dd>
        </div>
    </dl>

    <p class="mt-4 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
        {{ __('Les quantités déjà comptées seront perdues. Le stock n\'est pas touché : un brouillon n\'a encore rien ajusté.') }}
    </p>

    <x-slot:pied>
        <button type="button" wire:click="{{ $fermer }}" class="btn-secondaire">{{ __('Annuler') }}</button>
        <button type="button" wire:click="supprimer" wire:loading.attr="disabled" wire:target="supprimer" class="btn-danger">
            <x-icon name="trash" class="h-4 w-4" /> {{ __('Supprimer définitivement') }}
        </button>
    </x-slot:pied>
</x-popup>
