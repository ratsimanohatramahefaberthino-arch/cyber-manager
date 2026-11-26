<?php

namespace Tests\Feature;

use App\Models\CyberSetting;
use App\Models\Incident;
use App\Models\Poste;
use App\Models\Session;
use App\Services\ParametresResilience;
use App\Services\PosteSessionService;
use App\Services\ResilienceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResilienceCoupuresTest extends TestCase
{
    use RefreshDatabase;

    private PosteSessionService $sessions;
    private ResilienceService $resilience;

    protected function setUp(): void
    {
        parent::setUp();
        ParametresResilience::oublier();
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->sessions   = app(PosteSessionService::class);
        $this->resilience = app(ResilienceService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- Outils -----------------------------------------------------------------

    /** Poste avec un forfait de 60 min démarré à l'instant courant (10:00). */
    private function ouvrirSession(string $nom = 'Poste 1', int $duree = 60): array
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

    private function heartbeat(Poste $poste): void
    {
        $poste->update(['dernier_heartbeat' => now()]);
    }

    private function aller(string $heure): void
    {
        Carbon::setTestNow("2026-11-20 {$heure}");
    }

    // ---- Événement B : coupure du serveur -----------------------------------------

    public function test_coupure_serveur_fige_au_dernier_heartbeat_et_ne_facture_pas_le_noir(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();               // dernier signe de vie : 10:30

        $this->aller('11:15:00');                 // le courant revient 45 min plus tard
        $this->artisan('serveur:demarrage')->assertExitCode(0);

        $session->refresh();
        $this->assertSame('en_pause', $session->etat);
        $this->assertSame(Session::PAUSE_COUPURE_SERVEUR, $session->motif_pause);
        $this->assertSame('2026-11-20 10:30:00', $session->date_heure_suspension->format('Y-m-d H:i:s'));
        $this->assertSame(1800, $session->secondesConsommees());       // 30 min, pas 75

        $this->assertSame(Poste::ETAT_SUSPENDU, $poste->fresh()->etat);

        $incident = Incident::sole();
        $this->assertSame(Incident::TYPE_COUPURE_SERVEUR, $incident->type);
        $this->assertSame(2700, $incident->duree_secondes);            // 45 min
        $this->assertSame(1, $incident->nb_sessions_figees);
        $this->assertSame(Incident::STATUT_OUVERT, $incident->statut);
        $this->assertSame($incident->id, $session->incident_id);
    }

    public function test_apres_la_coupure_la_reprise_ne_compte_jamais_le_noir(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage');

        // Le poste revient : politique « client » → la session attend le bouton Reprendre
        $this->heartbeat($poste);
        $this->assertTrue($this->sessions->traiterRetourSiGele($poste->fresh()));
        $this->assertNotNull($session->fresh()->poste_revenu_at);
        $this->assertSame('en_pause', $session->fresh()->etat);

        $this->aller('11:20:00');
        $this->assertTrue($this->sessions->reprendre($poste->fresh()));

        $session->refresh();
        $this->assertSame('en_cours', $session->etat);
        $this->assertSame(3000, $session->duree_suspension);           // 10:30 → 11:20
        $this->assertSame(3000, $session->duree_coupure_secondes);
        $this->assertSame(1800, $session->secondesConsommees());       // toujours 30 min
        $this->assertSame('2026-11-20 11:50:00', $session->date_heure_fin_prevue->format('Y-m-d H:i:s'));

        $this->aller('11:30:00');                                      // 10 min de plus consommées
        $this->assertSame(2400, $session->fresh()->secondesConsommees());
        $this->assertSame(3000, $session->fresh()->tempsNonFactureSecondes());
    }

    public function test_serveur_demarrage_est_idempotent(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage');
        $this->artisan('serveur:demarrage');   // rejoué : aucun doublon

        $this->assertSame(1, Incident::count());
        $this->assertSame(1800, $session->fresh()->secondesConsommees());
    }

    public function test_redemarrage_rapide_ne_fige_rien(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('10:30:20');              // 20 s : sous le seuil
        $this->artisan('serveur:demarrage');

        $this->assertSame('en_cours', $session->fresh()->etat);
        $this->assertSame(0, Incident::count());
    }

    public function test_premier_demarrage_ne_cree_aucun_incident(): void
    {
        $this->artisan('serveur:demarrage');
        $this->assertSame(0, Incident::count());
    }

    public function test_fenetre_de_reconnexion(): void
    {
        [$poste] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage');

        $this->aller('11:22:00');
        $this->assertTrue($this->resilience->fenetreReconnexionActive());   // 7 min < 8 min
        $this->aller('11:24:00');
        $this->assertFalse($this->resilience->fenetreReconnexionActive());  // 9 min > 8 min
    }

    // ---- Politiques de reprise ---------------------------------------------------------

    public function test_politique_auto_reprend_des_le_retour_du_poste(): void
    {
        ParametresResilience::definir('politique_reprise', 'auto');
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage');
        $this->heartbeat($poste);
        $this->sessions->traiterRetourSiGele($poste->fresh());

        $session->refresh();
        $this->assertSame('en_cours', $session->etat);
        $this->assertSame(1800, $session->secondesConsommees());
    }

    public function test_politique_gerant_ne_clot_jamais_automatiquement(): void
    {
        ParametresResilience::definir('politique_reprise', 'gerant');
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage');
        $this->heartbeat($poste);
        $this->sessions->traiterRetourSiGele($poste->fresh());

        $this->aller('23:00:00');   // des heures plus tard
        $this->assertNull($this->sessions->abandonnerSiNecessaire($poste->fresh()));
        $this->assertSame('en_pause', $session->fresh()->etat);
    }

    // ---- Abandon ---------------------------------------------------------------------------

    public function test_abandon_20_minutes_apres_le_retour_facture_jusqu_au_gel(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage');
        $this->heartbeat($poste);
        $this->sessions->traiterRetourSiGele($poste->fresh());   // retour à 11:15

        $this->aller('11:30:00');                                 // 15 min : trop tôt
        $this->assertNull($this->sessions->abandonnerSiNecessaire($poste->fresh()));

        $this->aller('11:36:00');                                 // 21 min : abandon
        $this->assertNotNull($this->sessions->abandonnerSiNecessaire($poste->fresh()));

        $session->refresh();
        $this->assertSame('terminee', $session->etat);
        $this->assertSame('coupure', $session->motif_fin);
        $this->assertSame(30, $session->duree_consommee);          // 30 min facturées
        $this->assertSame(1800, $session->secondesConsommees());   // et relues correctement
        $this->assertSame(Poste::ETAT_DESACTIVE, $poste->fresh()->etat);
    }

    public function test_abandon_poste_jamais_revenu_apres_120_minutes(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage');                      // gel à 10:30, poste absent

        $this->aller('12:29:00');                                 // 119 min après le gel
        $this->assertNull($this->sessions->abandonnerSiNecessaire($poste->fresh()));

        $this->aller('12:31:00');                                 // 121 min
        $this->assertNotNull($this->sessions->abandonnerSiNecessaire($poste->fresh()));
        $this->assertSame(30, $session->fresh()->duree_consommee);
    }

    // ---- Événement A : un poste seul tombe -----------------------------------------------

    public function test_poste_injoignable_est_fige_au_dernier_heartbeat(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:30:00');
        $this->heartbeat($poste);

        $this->aller('10:40:00');   // 10 min sans signe de vie (> 180 s)
        $figee = $this->resilience->figerPosteInjoignable($poste->fresh());

        $this->assertNotNull($figee);
        $session->refresh();
        $this->assertSame('en_pause', $session->etat);
        $this->assertSame(Session::PAUSE_COUPURE_POSTE, $session->motif_pause);
        $this->assertSame(1800, $session->secondesConsommees());

        $incident = Incident::sole();
        $this->assertSame(Incident::TYPE_COUPURE_POSTE, $incident->type);
        $this->assertSame($poste->id, $incident->poste_id);

        // Rejoué : rien de plus
        $this->assertNull($this->resilience->figerPosteInjoignable($poste->fresh()));
        $this->assertSame(1, Incident::count());

        // Retour puis reprise : l'incident se résout tout seul
        $this->aller('10:45:00');
        $this->heartbeat($poste);
        $this->sessions->traiterRetourSiGele($poste->fresh());
        $this->assertNotNull($incident->fresh()->fin_at);

        $this->sessions->reprendre($poste->fresh());
        $this->assertSame(Incident::STATUT_TRAITE, $incident->fresh()->statut);
        $this->assertSame(1800, $session->fresh()->secondesConsommees());
    }

    public function test_poste_encore_en_ligne_n_est_pas_fige(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        $this->aller('10:01:00');
        $this->heartbeat($poste);
        $this->aller('10:02:00');   // 60 s : sous le délai de 180 s

        $this->assertNull($this->resilience->figerPosteInjoignable($poste->fresh()));
        $this->assertSame('en_cours', $session->fresh()->etat);
    }

    // ---- Forfait ----------------------------------------------------------------------------------

    public function test_un_forfait_gele_n_expire_pas_et_expire_au_bon_moment_apres_reprise(): void
    {
        [$poste, $session] = $this->ouvrirSession('Poste 1', 60);

        $this->aller('10:50:00');   // 50 min consommées
        $this->heartbeat($poste);

        $this->aller('11:30:00');   // gel rétroactif à 10:50, 40 min d'absence
        $this->resilience->figerPosteInjoignable($poste->fresh());

        $this->assertNull($this->sessions->expirerSiNecessaire($poste->fresh()));   // gelé : pas d'expiration

        $this->heartbeat($poste);
        $this->sessions->reprendre($poste->fresh());                                 // reprise à 11:30

        $this->aller('11:39:00');   // 9 min après la reprise : 59 min consommées
        $this->assertNull($this->sessions->expirerSiNecessaire($poste->fresh()));

        $this->aller('11:41:00');   // 11 min après la reprise : 61 min → expiré
        $this->assertNotNull($this->sessions->expirerSiNecessaire($poste->fresh()));
        $this->assertSame('terminee', $session->fresh()->etat);
        $this->assertSame(60, $session->fresh()->duree_consommee);
    }

    // ---- Garde d'horloge ------------------------------------------------------------------------

    public function test_horloge_suspecte_bloque_les_automatismes(): void
    {
        [$poste, $session] = $this->ouvrirSession();

        // Dernier pouls dans le futur : l'horloge a reculé
        CyberSetting::definir(ResilienceService::CLE_ALIVE, (string) now()->addHour()->getTimestamp());

        $this->artisan('serveur:demarrage');

        $incident = Incident::sole();
        $this->assertSame(Incident::TYPE_HORLOGE, $incident->type);
        $this->assertTrue(ResilienceService::horlogeBloquee());
        $this->assertSame('en_cours', $session->fresh()->etat);   // rien n'a été figé

        // Poste injoignable, mais maintenance bloquée : aucune action
        $this->aller('10:30:00');
        $this->artisan('postes:maintenance');
        $this->assertSame('en_cours', $session->fresh()->etat);
        $this->assertNull($this->resilience->figerPosteInjoignable($poste->fresh()));

        // Le gérant confirme l'heure : tout redevient possible
        $this->resilience->confirmerHorloge();
        $this->assertFalse(ResilienceService::horlogeBloquee());
    }

    // ---- Réglages -------------------------------------------------------------------------------

    public function test_reglages_bornes_et_valeurs_par_defaut(): void
    {
        $this->assertSame('client', ParametresResilience::politiqueReprise());
        $this->assertSame(180, ParametresResilience::delaiInjoignableSecondes());
        $this->assertSame(8, ParametresResilience::fenetreReconnexionMinutes());
        $this->assertSame(20, ParametresResilience::abandonApresRetourMinutes());
        $this->assertSame(120, ParametresResilience::abandonPosteAbsentMinutes());

        ParametresResilience::definir('delai_injoignable_secondes', 5);      // trop petit → borné
        $this->assertSame(60, ParametresResilience::delaiInjoignableSecondes());

        $this->expectException(\InvalidArgumentException::class);
        ParametresResilience::definir('politique_reprise', 'nimporte');
    }
}