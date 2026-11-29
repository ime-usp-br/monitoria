<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Gate;
use romanzipp\QueueMonitor\Models\Monitor;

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
