<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\Session;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompatibiliteSqliteTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_schema_complet_se_construit_sur_sqlite(): void
    {
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertTrue(Schema::hasTable('cyber_sessions'));
        $this->assertTrue(Schema::hasTable('cyber_incidents'));
    }

    public function test_reglages_sqlite_de_production(): void
    {
        $cfg = config('database.connections.sqlite');

        $this->assertSame('WAL', $cfg['journal_mode']);
        $this->assertSame('FULL', $cfg['synchronous']);
        $this->assertSame('IMMEDIATE', $cfg['transaction_mode']);
        $this->assertGreaterThanOrEqual(5000, $cfg['busy_timeout']);
        $this->assertTrue((bool) $cfg['foreign_key_constraints']);
    }

    public function test_etat_wifi_accepte_en_pause(): void
    {
        // Régression B5 : sur SQLite, un enum aurait refusé 'en_pause' (contrainte CHECK)
        $s = Session::create([
            'type_session' => 'wifi',
            'etat'         => 'en_cours',
            'etat_wifi'    => Session::WIFI_EN_PAUSE,
        ]);

        $this->assertSame('en_pause', $s->fresh()->etat_wifi);
    }

    public function test_colonnes_de_resilience_presentes(): void
    {
        $this->assertTrue(Schema::hasColumns('cyber_sessions', [
            'motif_pause', 'incident_id', 'poste_revenu_at', 'duree_coupure_secondes',
        ]));
    }

    public function test_incident_relie_aux_sessions(): void
    {
        $incident = Incident::create([
            'cle'      => 'serveur:1700000000',
            'type'     => Incident::TYPE_COUPURE_SERVEUR,
            'debut_at' => now()->subMinutes(45),
            'fin_at'   => now(),
        ]);

        Session::create([
            'type_session' => 'ethernet',
            'etat'         => 'en_pause',
            'motif_pause'  => Session::PAUSE_COUPURE_SERVEUR,
            'incident_id'  => $incident->id,
        ]);

        $this->assertSame(1, $incident->sessions()->count());
        $this->assertSame(1, Session::interrompues()->count());

        // La suppression délie les sessions (pas de FK en base)
        $incident->delete();
        $this->assertSame(0, Session::where('incident_id', $incident->id)->count());
    }

    public function test_un_meme_redemarrage_ne_cree_qu_un_incident(): void
    {
        $donnees = [
            'cle'      => 'serveur:1700000000',
            'type'     => Incident::TYPE_COUPURE_SERVEUR,
            'debut_at' => now(),
        ];

        Incident::create($donnees);

        $this->expectException(QueryException::class);
        Incident::create($donnees);
    }
}