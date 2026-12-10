<?php

namespace App\Http\Controllers;

use App\Models\Poste;
use App\Models\PosteCommande;
use App\Models\PosteMessage;
use App\Models\Session;
use App\Models\Voucher;
use Illuminate\Http\JsonResponse;

class RevisionController extends Controller
{
    public function show(): JsonResponse
    {
        $p = [];
        $mesure = function (string $cle, callable $f) use (&$p) {
            try { $p[$cle] = $f(); } catch (\Throwable) { $p[$cle] = null; }
        };

        $mesure('postes', fn () => Poste::orderBy('id')->get()
            ->map(fn ($x) => [$x->id, $x->nom_poste, $x->etat, $x->estEnLigne(), $x->ecranAbsent(), $x->internet_etat])->all());

        $mesure('sessions', fn () => Session::query()
            ->where(fn ($q) => $q->whereIn('etat', ['en_cours', 'en_pause'])
                ->orWhereIn('etat_wifi', ['connecte', 'deconnecte', 'en_pause'])
                ->orWhere('updated_at', '>=', now()->subSeconds(30)))
            ->orderBy('id')
            ->get(['id', 'etat', 'etat_wifi', 'motif_pause', 'duree_prevue', 'alarme_active', 'alarme_fin_prevue', 'remarque', 'montant_total'])
            ->toArray());

        $mesure('vouchers', fn () => Voucher::query()->selectRaw('etat, count(*) as n')->groupBy('etat')->orderBy('etat')->get()->toArray());
        $mesure('messages', fn () => PosteMessage::max('id'));
        $mesure('commandes', fn () => PosteCommande::max('id'));

        return response()->json(['rev' => md5(json_encode($p))])->header('Cache-Control', 'no-store');
    }
}