<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Gate;
use romanzipp\QueueMonitor\Models\Monitor;

/**
 * Leitura explícita de `queue_monitor` (DOS-034 / DTC-015 / ETP-049).
 *
 * A tabela tem dono: é escrita pelos jobs monitorados, lida por este
 * controller e podada por `App\Console\Commands\PruneOperationalDataCommand`
 * conforme `config/queue-monitor.php` (`retention_days`).
 */
class MonitorController extends Controller
{
    public function getImportSchoolClassesJob()
    {
        if (! Gate::allows('visualizar monitor de fila')) {
            abort(403);
        }

        $monitor = Monitor::where('name', 'App\\Jobs\\ProcessGetSchoolClassesFromReplicado')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'id' => $monitor?->id,
            'name' => $monitor?->name,
            'progress' => $monitor?->progress,
            'status' => $monitor?->status,
            'failed' => (bool) ($monitor?->failed ?? false),
        ]);
    }
}
