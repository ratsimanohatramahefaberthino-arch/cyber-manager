<?php

namespace Tests\Concerns;

use App\Models\Incident;
use App\Models\Poste;
use App\Models\Session;
use App\Services\ParametresResilience;
use App\Services\PosteSessionService;
use App\Services\ResilienceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Outils communs aux tests de résilience (mêmes conventions que ResilienceCoupuresTest). */
trait ScenarioCoupure
{
    protected PosteSessionService $sessions;
    protected ResilienceService $resilience;

    protected function initialiserScenario(): void
    {
        ParametresResilience::oublier();
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->sessions   = app(PosteSessionService::class);
        $this->resilience = app(ResilienceService::class);
    }

    protected function terminerScenario(): void
    {
        Carbon::setTestNow();
    }

    protected function aller(string $heure): void
    {
        Carbon::setTestNow("2026-11-20 {$heure}");
    }

    protected function heartbeat(Poste $poste): void
    {
        $poste->update(['dernier_heartbeat' => now()]);
    }

    /** Poste avec un forfait démarré à l'instant courant. */
    protected function ouvrirSession(string $nom = 'Poste 1', int $duree = 60): array
    {
        $poste = Poste::create([
            'nom_poste'         => $nom,
            'etat'              => Poste::ETAT_OCCUPE,
            'actif'             => true,
            'dernier_heartbeat' => now(),
            'agent_token'       => Str::random(64),
        ]);

        $session = $this->sessions->creerSession($poste, 'forfait', $duree);

        return [$poste->fresh(), $session->fresh()];
    }

    /** Le poste redonne signe de vie (comme un heartbeat de l'agent après la coupure). */
    protected function posteRevenu(Poste $poste): void
    {
        $this->heartbeat($poste);
        $this->sessions->traiterRetourSiGele($poste->fresh());
    }

    /**
     * Serveur coupé de 10:30 à 11:15 avec une session ouverte depuis 10:00.
     * À la fin : il est 11:15, la session est gelée à 10:30, le poste est encore « hors ligne ».
     *
     * @return array{0:Poste, 1:Session, 2:Incident}
     */
    protected function coupureServeur(string $nom = 'Poste 1'): array
    {
        [$poste, $session] = $this->ouvrirSession($nom);

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage')->assertExitCode(0);

        return [$poste->fresh(), $session->fresh(), Incident::query()->latest('id')->firstOrFail()];
    }
}