<?php

namespace App\Services\Catalogue;

/** Résultat de l'analyse d'un fichier : rien n'a encore été écrit en base. */
final class CatalogueAnalysis
{
    /** @param  list<CatalogueRow>  $rows */
    public function __construct(
        public readonly array $rows = [],
        public readonly ?string $fileError = null,
    ) {
    }

    public static function failed(string $message): self
    {
        return new self([], $message);
    }

    /** @return array{maj: int, nouveau: int, inchange: int, erreur: int} */
    public function counts(): array
    {
        $compteurs = [CatalogueRow::MAJ => 0, CatalogueRow::NOUVEAU => 0, CatalogueRow::INCHANGE => 0, CatalogueRow::ERREUR => 0];

        foreach ($this->rows as $row) {
            $compteurs[$row->status]++;
        }

        return $compteurs;
    }

    public function hasErrors(): bool
    {
        return $this->fileError !== null || $this->counts()[CatalogueRow::ERREUR] > 0;
    }

    /** @return list<CatalogueRow> lignes qui vont créer du stock */
    public function stockLines(): array
    {
        return array_values(array_filter($this->rows, fn (CatalogueRow $r) => $r->addsStock()));
    }
}
