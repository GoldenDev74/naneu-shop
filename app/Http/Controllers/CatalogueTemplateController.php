<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Services\Catalogue\CatalogueTemplate;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CatalogueTemplateController extends Controller
{
    public function __invoke(CatalogueTemplate $modele): StreamedResponse
    {
        $classeur = $modele->build(withSalePrices: auth()->user()->hasAtLeast(UserRole::Gerant));

        return response()->streamDownload(
            fn () => (new Xlsx($classeur))->save('php://output'),
            'modele-catalogue-naneu-'.now()->format('Y-m-d').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
