<?php

namespace Tests\Feature;

use App\Http\Middleware\ForceEmailVerification;
use App\Models\User;
use App\Services\ParametresResilience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReglagesResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ParametresResilience::oublier();
        $this->withoutMiddleware(ForceEmailVerification::class);   // ADAPTER si le nom diffère
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);   // ADAPTER à votre modèle User
    }

    private function valides(array $surcharge = []): array
    {
        return array_merge([
            'politique_reprise'            => 'auto',
            'delai_injoignable_secondes'   => 240,
            'delai_grace_agent_secondes'   => 120,
            'fenetre_reconnexion_minutes'  => 10,
            'abandon_apres_retour_minutes' => 0,
            'abandon_poste_absent_minutes' => 60,
            'port_decouverte_udp'          => 47475,
            'horloge_garde_active'         => '1',
        ], $surcharge);
    }

    private function envoyer(array $donnees)
    {
        return $this->actingAs($this->admin())
            ->from(route('parametres.resilience.index'))
            ->post(route('parametres.resilience.update'), $donnees);
    }

    public function test_enregistrement_valide(): void
    {
        $this->envoyer($this->valides())->assertSessionHasNoErrors()->assertSessionHas('succes');

        ParametresResilience::oublier();
        $this->assertSame('auto', ParametresResilience::politiqueReprise());
        $this->assertSame(240, ParametresResilience::delaiInjoignableSecondes());
        $this->assertSame(120, ParametresResilience::delaiGraceAgentSecondes());
        $this->assertSame(10, ParametresResilience::fenetreReconnexionMinutes());
        $this->assertSame(0, ParametresResilience::abandonApresRetourMinutes());
        $this->assertSame(60, ParametresResilience::abandonPosteAbsentMinutes());
        $this->assertSame(47475, ParametresResilience::portDecouverteUdp());
        $this->assertTrue(ParametresResilience::horlogeGardeActive());
    }

    public function test_valeurs_hors_bornes_sont_refusees_et_rien_n_est_enregistre(): void
    {
        $cas = [
            'politique_reprise'            => 'nimporte',
            'delai_injoignable_secondes'   => 59,
            'delai_grace_agent_secondes'   => 901,
            'fenetre_reconnexion_minutes'  => 31,
            'abandon_apres_retour_minutes' => -1,
            'abandon_poste_absent_minutes' => 1441,
            'port_decouverte_udp'          => 80,
        ];

        foreach ($cas as $champ => $valeur) {
            $this->envoyer($this->valides([$champ => $valeur]))->assertSessionHasErrors($champ);
        }

        $this->envoyer($this->valides(['delai_injoignable_secondes' => 'abc']))->assertSessionHasErrors('delai_injoignable_secondes');

        ParametresResilience::oublier();
        $this->assertSame('client', ParametresResilience::politiqueReprise());          // valeurs par défaut intactes
        $this->assertSame(180, ParametresResilience::delaiInjoignableSecondes());
        $this->assertSame(47474, ParametresResilience::portDecouverteUdp());
    }

    public function test_bornes_exactes_acceptees(): void
    {
        $this->envoyer($this->valides([
            'delai_injoignable_secondes'   => 60,
            'delai_grace_agent_secondes'   => 900,
            'fenetre_reconnexion_minutes'  => 1,
            'abandon_apres_retour_minutes' => 240,
            'abandon_poste_absent_minutes' => 1440,
            'port_decouverte_udp'          => 65535,
        ]))->assertSessionHasNoErrors();
    }

    public function test_reinitialiser_remet_les_valeurs_recommandees(): void
    {
        $this->envoyer($this->valides())->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->post(route('parametres.resilience.reinitialiser'))->assertSessionHas('succes');

        ParametresResilience::oublier();
        $this->assertSame('client', ParametresResilience::politiqueReprise());
        $this->assertSame(180, ParametresResilience::delaiInjoignableSecondes());
        $this->assertSame(8, ParametresResilience::fenetreReconnexionMinutes());
        $this->assertSame(20, ParametresResilience::abandonApresRetourMinutes());
        $this->assertSame(120, ParametresResilience::abandonPosteAbsentMinutes());
        $this->assertTrue(ParametresResilience::horlogeGardeActive());
    }

    public function test_la_page_s_affiche(): void
    {
        $this->actingAs($this->admin())->get(route('parametres.resilience.index'))->assertOk()->assertSee('Coupures de courant');
    }
}