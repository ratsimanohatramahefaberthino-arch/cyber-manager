<?php

namespace Tests\Feature;

use App\Models\CyberSetting;
use App\Models\Incident;
use App\Models\Session;
use App\Services\ParametresResilience;
use App\Services\ResilienceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ScenarioCoupure;
use Tests\TestCase;

/** Scénarios non couverts par ResilienceCoupuresTest. */
class ResilienceScenariosComplementairesTest extends TestCase
{
    use RefreshDatabase;
    use ScenarioCoupure;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initialiserScenario();
    }

    protected function tearDown(): void
    {
        $this->terminerScenario();
        parent::tearDown();
    }

    public function test_arret_propre_sans_session_ne_cree_aucun_incident(): void
    {
        CyberSetting::definir(ResilienceService::CLE_ALIVE, (string) now()->subMinutes(10)->getTimestamp());
        CyberSetting::definir(ResilienceService::CLE_ARRET_PROPRE, '1');

        $this->artisan('serveur:demarrage', ['--json' => true])
            ->expectsOutputToContain('arret_sans_session')
            ->assertExitCode(0);

        $this->assertSame(0, Incident::count());
    }

    public function test_coupure_sans_session_en_cours_cree_un_incident_deja_traite(): void
    {
        CyberSetting::definir(ResilienceService::CLE_ALIVE, (string) now()->subMinutes(10)->getTimestamp());
        CyberSetting::definir(ResilienceService::CLE_ARRET_PROPRE, '0');

        $this->artisan('serveur:demarrage')->assertExitCode(0);

        $incident = Incident::sole();
        $this->assertSame(Incident::TYPE_COUPURE_SERVEUR, $incident->type);
        $this->assertSame(0, $incident->nb_sessions_figees);
        $this->assertSame(Incident::STATUT_TRAITE, $incident->statut);   // rien à décider : le bandeau ne doit pas s'allumer
    }

    public function test_deux_postes_sont_figes_chacun_a_son_dernier_signe_de_vie(): void
    {
        [$p1, $s1] = $this->ouvrirSession('Poste 1');
        [$p2, $s2] = $this->ouvrirSession('Poste 2');

        $this->aller('10:20:00');
        $this->heartbeat($p2);
        $this->aller('10:30:00');
        $this->heartbeat($p1);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage')->assertExitCode(0);

        $this->assertSame(1800, $s1->fresh()->secondesConsommees());   // 10:00 → 10:30
        $this->assertSame(1200, $s2->fresh()->secondesConsommees());   // 10:00 → 10:20

        $incident = Incident::sole();
        $this->assertSame(2, $incident->nb_sessions_figees);
        $this->assertSame(
            $this->sessions->montant($s1->fresh()) + $this->sessions->montant($s2->fresh()),
            $incident->montant_fige_total
        );
    }

    public function test_le_gel_suit_le_heartbeat_du_poste_quand_il_est_plus_recent_que_le_pouls(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->resilience->pulse();            // dernier pouls : 10:30
        $this->aller('10:32:00');
        $this->heartbeat($poste);              // mais le poste a encore parlé à 10:32

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage')->assertExitCode(0);

        $this->assertSame(1920, $session->fresh()->secondesConsommees());   // 10:00 → 10:32
    }

    public function test_poste_sans_aucun_heartbeat_depuis_le_debut_n_est_pas_facture(): void
    {
        [$poste, $session] = $this->ouvrirSession();
        $poste->update(['dernier_heartbeat' => null]);

        $this->aller('10:10:00');
        $this->assertNotNull($this->resilience->figerPosteInjoignable($poste->fresh()));

        $this->assertSame(0, $session->fresh()->secondesConsommees());
    }

    public function test_horloge_en_avance_de_plus_de_7_jours_est_signalee(): void
    {
        [$poste, $session] = $this->ouvrirSession();
        $ilYa8Jours = now()->subDays(8);
        $poste->update(['dernier_heartbeat' => $ilYa8Jours]);
        CyberSetting::definir(ResilienceService::CLE_ALIVE, (string) $ilYa8Jours->getTimestamp());

        $this->artisan('serveur:demarrage')->assertExitCode(0);

        $this->assertSame(Incident::TYPE_HORLOGE, Incident::sole()->type);
        $this->assertTrue(ResilienceService::horlogeBloquee());
        $this->assertSame('en_cours', $session->fresh()->etat);
    }

    public function test_pulse_ne_pietine_pas_la_preuve_quand_l_horloge_recule(): void
    {
        $futur = (string) now()->addHour()->getTimestamp();
        CyberSetting::definir(ResilienceService::CLE_ALIVE, $futur);

        $this->resilience->pulse();

        $this->assertTrue(ResilienceService::horlogeBloquee());
        $this->assertSame($futur, (string) CyberSetting::reseau(ResilienceService::CLE_ALIVE));
    }

    public function test_garde_d_horloge_desactivee_ne_bloque_rien(): void
    {
        ParametresResilience::definir('horloge_garde_active', false);
        $futur = (string) now()->addHour()->getTimestamp();
        CyberSetting::definir(ResilienceService::CLE_ALIVE, $futur);

        $this->resilience->pulse();
        $this->assertFalse(ResilienceService::horlogeBloquee());
        $this->assertSame((string) now()->getTimestamp(), (string) CyberSetting::reseau(ResilienceService::CLE_ALIVE));

        CyberSetting::definir(ResilienceService::CLE_ALIVE, $futur);
        $this->artisan('serveur:demarrage')->assertExitCode(0);
        $this->assertSame(0, Incident::count());
    }

    public function test_la_maintenance_attend_la_fin_de_la_fenetre_de_reconnexion(): void
    {
        $this->coupureServeur('Poste A');                       // redémarrage à 11:15, fenêtre de 8 min

        $this->aller('11:16:00');
        [$posteB, $sessionB] = $this->ouvrirSession('Poste B');

        $this->aller('11:21:00');                               // dans la fenêtre : B est muet depuis 5 min mais on attend
        $this->artisan('postes:maintenance')->assertExitCode(0);
        $this->assertSame('en_cours', $sessionB->fresh()->etat);

        $this->aller('11:24:30');                               // fenêtre terminée : B est figé rétroactivement
        $this->artisan('postes:maintenance')->assertExitCode(0);

        $sessionB->refresh();
        $this->assertSame('en_pause', $sessionB->etat);
        $this->assertSame(Session::PAUSE_COUPURE_POSTE, $sessionB->motif_pause);
        $this->assertSame(0, $sessionB->secondesConsommees());   // jamais facturé pour le silence
    }

    public function test_invariant_financier_montant_apres_coupure_egal_montant_sans_coupure(): void
    {
        // Témoin : 40 minutes consommées, aucune coupure
        $this->aller('08:00:00');
        [$posteTemoin, $temoin] = $this->ouvrirSession('Temoin');
        $this->aller('08:40:00');
        $montantTemoin = $this->sessions->montant($temoin->fresh());
        $temoin->delete();
        $posteTemoin->delete();

        // Cas réel : 30 min avant la coupure + 10 min après la reprise, 45 min de noir au milieu
        $this->aller('10:00:00');
        [$poste, $session] = $this->coupureServeur('Poste 1');     // gel à 10:30, retour à 11:15
        $this->posteRevenu($poste);
        $this->aller('11:20:00');
        $this->assertTrue($this->sessions->reprendre($poste->fresh()));
        $this->aller('11:30:00');

        $this->assertSame(2400, $session->fresh()->secondesConsommees());   // 40 min exactement
        $this->assertSame($montantTemoin, $this->sessions->montant($session->fresh()));
    }

    public function test_supprimer_un_incident_delie_ses_sessions(): void
    {
        [, $session, $incident] = $this->coupureServeur();
        $this->assertSame($incident->id, $session->incident_id);

        $incident->delete();

        $this->assertNull($session->fresh()->incident_id);
        $this->assertSame('en_pause', $session->fresh()->etat);   // la session, elle, reste intacte
    }
}