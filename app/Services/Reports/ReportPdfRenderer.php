<?php

namespace App\Services\Reports;

use Ismaelw\LaraTeX\LaraTeX;

/**
 * Renderizador de PDF dos relatórios (isola o controller da API do LaraTeX).
 */
class ReportPdfRenderer
{
    public function render(string $view, ReportData $data): string
    {
        return (new LaraTeX($view))->with(['data' => $data])->content('raw');
    }
}
