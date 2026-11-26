<?php

namespace Tests\Feature;

use App\Http\Middleware\ForceEmailVerification;
use App\Models\CyberSetting;
use App\Models\Incident;
use App\Models\User;
use App\Services\ResilienceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ScenarioCoupure;
use Tests\TestCase;

class IncidentActionsTest extends TestCase
{
    use RefreshDatabase;
    use ScenarioCoupure;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initialiserScenario();
        $this->withoutMiddleware(ForceEmailVerification::class);   // ADAPTER si le nom diffère
    }

    protected function tearDown(): void
    {
        $this->terminerScenario();
        parent::tearDown();
    }

    private function utilisateur(string $role = 'admin'): User
    {
        return User::factory()->create(['role' => $role]);   // ADAPTER à votre modèle User
    }

    public function test_reprendre_tout_reprend_les_sessions_dont_le_poste_est_revenu(): void
    {
        [$poste, $session, $incident] = $this->coupureServeur();
        $this->posteRevenu($poste);

        $this->actingAs($this->utilisateur())
            ->post(route('incidents.reprendre-tout', $incident))
            ->assertRedirect(route('incidents.show', $incident))
            ->assertSessionHas('succes');

        $session->refresh();
        $this->assertSame('en_cours', $session->etat);
        $this->assertSame(1800, $session->secondesConsommees());      // le noir n'est pas facturé
        $this->assertSame(Incident::STATUT_TRAITE, $incident->fresh()->statut);
    }

    public function test_reprendre_tout_refuse_un_poste_toujours_hors_ligne(): void
    {
        [, $session, $incident] = $this->coupureServeur();   // dernier heartbeat à 10:30, il est 11:15

        $this->actingAs($this->utilisateur())
            ->post(route('incidents.reprendre-tout', $incident))
            ->assertSessionHas('detail_erreurs');

        $this->assertSame('en_pause', $session->fresh()->etat);
        $this->assertSame(Incident::STATUT_OUVERT, $incident->fresh()->statut);
    }

    public function test_cloturer_tout_cloture_au_montant_gele(): void
    {
        [, $session, $incident] = $this->coupureServeur();
        $montantGele = $this->sessions->montant($session->fresh());

        $this->actingAs($this->utilisateur())
            ->post(route('incidents.cloturer-tout', $incident))
            ->assertSessionHas('succes');

        $session->refresh();
        $this->assertSame('terminee', $session->etat);
        $this->assertSame(1800, $session->secondesConsommees());
        $this->assertSame($montantGele, $this->sessions->montant($session));
        $this->assertSame(Incident::STATUT_TRAITE, $incident->fresh()->statut);
    }

    public function test_acquitter_est_refuse_tant_que_des_sessions_sont_gelees(): void
    {
        [, $session, $incident] = $this->coupureServeur();

        $this->actingAs($this->utilisateur())
            ->post(route('incidents.acquitter', $incident))
            ->assertSessionHas('erreur');

        $this->assertSame(Incident::STATUT_OUVERT, $incident->fresh()->statut);
        $this->assertSame('en_pause', $session->fresh()->etat);
    }

    public function test_acquitter_un_incident_d_horloge_exige_la_confirmation_de_l_heure(): void
    {
        $this->ouvrirSession();
        CyberSetting::definir(ResilienceService::CLE_ALIVE, (string) now()->addHour()->getTimestamp());
        $this->artisan('serveur:demarrage')->assertExitCode(0);

        $incident = Incident::sole();
        $admin    = $this->utilisateur();
        $this->assertTrue(ResilienceService::horlogeBloquee());

        $this->actingAs($admin)->post(route('incidents.acquitter', $incident))->assertSessionHas('erreur');
        $this->assertSame(Incident::STATUT_OUVERT, $incident->fresh()->statut);

        $this->actingAs($admin)->post(route('incidents.horloge.confirmer'))->assertSessionHas('succes');
        $this->assertFalse(ResilienceService::horlogeBloquee());

        $this->actingAs($admin)->post(route('incidents.acquitter', $incident))->assertSessionHas('succes');
        $incident->refresh();
        $this->assertSame(Incident::STATUT_TRAITE, $incident->statut);
        $this->assertSame($admin->id, $incident->traite_par);
    }

    public function test_actions_unitaires_puis_cloture_automatique_de_l_incident(): void
    {
        [$p1, $s1] = $this->ouvrirSession('Poste 1');
        [$p2, $s2] = $this->ouvrirSession('Poste 2');

        $this->aller('10:30:00');
        $this->heartbeat($p1);
        $this->heartbeat($p2);
        $this->resilience->pulse();

        $this->aller('11:15:00');
        $this->artisan('serveur:demarrage')->assertExitCode(0);
        $incident = Incident::sole();
        $admin    = $this->utilisateur();

        $this->posteRevenu($p1);
        $this->actingAs($admin)->post(route('incidents.session.reprendre', [$incident, $s1]))->assertSessionHas('succes');

        $this->assertSame('en_cours', $s1->fresh()->etat);
        $this->assertSame('en_pause', $s2->fresh()->etat);
        $this->assertSame(Incident::STATUT_OUVERT, $incident->fresh()->statut);   // il reste une session à décider

        $this->actingAs($admin)->post(route('incidents.session.cloturer', [$incident, $s2]))->assertSessionHas('succes');

        $this->assertSame('terminee', $s2->fresh()->etat);
        $this->assertSame(Incident::STATUT_TRAITE, $incident->fresh()->statut);   // plus rien à décider
    }

    public function test_une_session_d_un_autre_incident_est_refusee(): void
    {
        [, $session, $incident] = $this->coupureServeur();

        $autre = Incident::create([
            'cle'      => 'autre:test',
            'type'     => Incident::TYPE_COUPURE_SERVEUR,
            'debut_at' => now(),
            'statut'   => Incident::STATUT_OUVERT,
        ]);

        $this->actingAs($this->utilisateur())
            ->post(route('incidents.session.reprendre', [$autre, $session]))
            ->assertNotFound();

        $this->assertSame('en_pause', $session->fresh()->etat);
        $this->assertSame($incident->id, $session->fresh()->incident_id);
    }

    public function test_rejouer_la_meme_action_est_sans_effet(): void
    {
        [$poste, $session, $incident] = $this->coupureServeur();
        $this->posteRevenu($poste);
        $admin = $this->utilisateur();

        $this->actingAs($admin)->post(route('incidents.reprendre-tout', $incident));
        $apres = $session->fresh()->secondesConsommees();

        $this->actingAs($admin)
            ->post(route('incidents.reprendre-tout', $incident))
            ->assertSessionHas('succes', '0 session(s) traitée(s).');

        $this->assertSame('en_cours', $session->fresh()->etat);
        $this->assertSame($apres, $session->fresh()->secondesConsommees());
    }

    public function test_le_personnel_ne_peut_pas_decider(): void
    {
        [, $session, $incident] = $this->coupureServeur();

        $reponse = $this->actingAs($this->utilisateur('personnel'))   // ADAPTER : valeur réelle du rôle non-admin
            ->post(route('incidents.cloturer-tout', $incident));

        $this->assertGreaterThanOrEqual(300, $reponse->getStatusCode());   // redirection ou 403, jamais un succès
        $this->assertSame('en_pause', $session->fresh()->etat);
    }

    public function test_le_bandeau_suit_l_etat_des_incidents(): void
    {
        $admin = $this->utilisateur();

        $this->actingAs($admin)->getJson(route('incidents.bandeau'))->assertOk()->assertJson(['visible' => false]);

        [, , $incident] = $this->coupureServeur();

        $this->actingAs($admin)->getJson(route('incidents.bandeau'))
            ->assertOk()
            ->assertJson(['visible' => true, 'horloge' => false, 'nb_incidents' => 1, 'nb_sessions' => 1]);

        $this->actingAs($admin)->post(route('incidents.cloturer-tout', $incident));

        $this->actingAs($admin)->getJson(route('incidents.bandeau'))->assertOk()->assertJson(['visible' => false]);
    }

    public function test_les_pages_incidents_s_affichent(): void
    {
        [, , $incident] = $this->coupureServeur();
        $admin = $this->utilisateur();

        $this->actingAs($admin)->get(route('incidents.index'))->assertOk()->assertSee('Coupure du serveur');
        $this->actingAs($admin)->get(route('incidents.show', $incident))->assertOk()->assertSee('Sessions concernées');
    }
}