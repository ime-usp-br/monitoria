<?php

namespace App\Http\Controllers;

use App\Models\MailOutbox;
use App\Services\MailOutboxService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Session;

class MailOutboxController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeOutbox();

        $status = $request->query('status');
        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;
        $outbox = MailOutbox::when($status, fn ($query) => $query->where('status', $status))
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('recipient', 'like', '%'.$search.'%')
                        ->orWhere('mailable', 'like', '%'.$search.'%');
                });
            })
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return view('mailoutbox.index', compact('outbox', 'status', 'search'));
    }

    public function retry(MailOutbox $mailoutbox)
    {
        $this->authorizeOutbox();

        if (! $mailoutbox->isFailed()) {
            Session::flash('alert-warning', 'Somente envios com falha podem ser reenviados.');
            return back();
        }

        app(MailOutboxService::class)->retry($mailoutbox);
        Session::flash('alert-success', 'E-mail reenfileirado para reenvio.');

        return back();
    }

    public function retryFailed()
    {
        $this->authorizeOutbox();

        $count = app(MailOutboxService::class)->retryFailed();
        Session::flash('alert-info', "{$count} envio(s) com falha reenfileirado(s).");

        return back();
    }

    private function authorizeOutbox(): void
    {
        if (! Gate::any(['Editar E-mails', 'Disparar emails'])) {
            abort(403);
        }
    }
}
