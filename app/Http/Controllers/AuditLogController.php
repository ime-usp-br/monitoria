<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Leitura controlada da trilha de auditoria (RGN-015 / INV-004).
 *
 * Restrita a Administrador e Secretaria pelo gate `visualizar auditoria`;
 * cada acesso é registrado antes da consulta para que a leitura também seja
 * parte da trilha.
 */
class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        if (! Gate::allows('visualizar auditoria')) {
            abort(403);
        }

        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:120'],
            'actor' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        app(AuditLogger::class)->auditViewed($request->user(), array_filter($filters));

        $logs = AuditLog::query()
            ->with('actor')
            ->when($filters['action'] ?? null, fn ($query, $action) => $query->where('action', 'like', '%'.$action.'%'))
            ->when($filters['actor'] ?? null, function ($query, $actor) {
                $query->where(function ($query) use ($actor) {
                    $query->where('actor_codpes', 'like', '%'.$actor.'%')
                        ->orWhereHas('actor', fn ($query) => $query->where('name', 'like', '%'.$actor.'%'));
                });
            })
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('audit.index', compact('logs', 'filters'));
    }
}
