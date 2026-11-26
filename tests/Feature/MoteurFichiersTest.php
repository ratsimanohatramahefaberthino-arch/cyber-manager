<?php

namespace Tests\Feature;

use App\Services\Moteur\EtatMoteur;
use App\Services\Moteur\GenerateurCaddyfile;
use App\Services\Moteur\Processus;
use App\Services\ParametresMoteur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Tests\TestCase;

class MoteurFichiersTest extends TestCase
{
    use RefreshDatabase;

    private string $dossier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dossier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cm-moteur-' . bin2hex(random_bytes(4));
        ParametresMoteur::oublier();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dossier);
        parent::tearDown();
    }

    private function etatValide(): array
    {
        return [
            'version'       => EtatMoteur::VERSION,
            'http_port'     => 8080,
            'fastcgi_ports' => [9001, 9002],
        ];
    }

    // ---- EtatMoteur ----------------------------------------------------------------

    public function test_ecriture_puis_lecture_sans_fichier_temporaire_restant(): void
    {
        $etat = new EtatMoteur($this->dossier);
        $etat->ecrire($this->etatValide());

        $lu = $etat->lire();
        $this->assertSame(8080, $lu['http_port']);
        $this->assertSame([9001, 9002], $lu['fastcgi_ports']);
        $this->assertSame([], glob($etat->dossierRuntime() . DIRECTORY_SEPARATOR . '*.tmp.*'));

        // Remplacement d'un fichier existant
        $etat->ecrire(['http_port' => 80] + $this->etatValide());
        $this->assertSame(80, $etat->lire()['http_port']);
    }

    public function test_un_fichier_corrompu_ou_incomplet_est_ignore(): void
    {
        $etat = new EtatMoteur($this->dossier);
        $etat->assurerDossiers();

        file_put_contents($etat->fichierPorts(), '{pas du json');
        $this->assertNull($etat->lire());

        file_put_contents($etat->fichierPorts(), json_encode(['version' => EtatMoteur::VERSION, 'http_port' => 80]));
        $this->assertNull($etat->lire());

        file_put_contents($etat->fichierPorts(), json_encode(['version' => 99, 'http_port' => 80, 'fastcgi_ports' => [9001]]));
        $this->assertNull($etat->lire());
    }

    public function test_un_etat_invalide_n_est_jamais_ecrit(): void
    {
        $etat = new EtatMoteur($this->dossier);

        try {
            $etat->ecrire(['http_port' => 0] + $this->etatValide());
            $this->fail('Un état invalide aurait dû être refusé.');
        } catch (InvalidArgumentException) {
            $this->assertFileDoesNotExist($etat->fichierPorts());
        }
    }

    public function test_la_coherence_detecte_un_caddyfile_modifie(): void
    {
        $etat      = new EtatMoteur($this->dossier);
        $generateur = new GenerateurCaddyfile();
        $contenu   = $generateur->generer(8080, [9001], $this->dossier);

        $generateur->installer($contenu, $etat->fichierCaddyfile());
        $fiche = $this->etatValide() + [
            'caddyfile'        => $etat->fichierCaddyfile(),
            'caddyfile_sha256' => hash('sha256', $contenu),
        ];

        $this->assertTrue($etat->coherent($fiche));

        file_put_contents($etat->fichierCaddyfile(), $contenu . "# modifie\n");
        $this->assertFalse($etat->coherent($fiche));
    }

    // ---- GenerateurCaddyfile -----------------------------------------------------------

    public function test_le_caddyfile_contient_les_directives_attendues(): void
    {
        $c = (new GenerateurCaddyfile())->generer(8080, [9001, 9002], '/srv/public', '/srv/logs/caddy.log');

        $this->assertStringContainsString('admin off', $c);
        $this->assertStringContainsString('auto_https off', $c);
        $this->assertStringContainsString(":8080 {", $c);
        $this->assertStringContainsString('root * "/srv/public"', $c);
        $this->assertStringContainsString('php_fastcgi 127.0.0.1:9001 127.0.0.1:9002 {', $c);
        $this->assertStringContainsString('lb_policy least_conn', $c);
        $this->assertStringContainsString('fail_duration 15s', $c);
        $this->assertStringContainsString('file_server', $c);
        $this->assertStringContainsString('output file "/srv/logs/caddy.log"', $c);
    }

    public function test_les_chemins_windows_sont_convertis_et_le_profil_minimal_est_plus_court(): void
    {
        $g = new GenerateurCaddyfile();

        $robuste = $g->generer(80, [9001], 'C:\Program Files\CyberManager\public', null, true);
        $minimal = $g->generer(80, [9001], 'C:\Program Files\CyberManager\public', null, false);

        $this->assertStringContainsString('root * "C:/Program Files/CyberManager/public"', $robuste);
        $this->assertStringNotContainsString('\\', $robuste);
        $this->assertStringNotContainsString('log {', $robuste);
        $this->assertStringContainsString('lb_policy least_conn', $minimal);
        $this->assertStringNotContainsString('fail_duration', $minimal);
    }

    public function test_le_generateur_refuse_les_valeurs_dangereuses(): void
    {
        $g = new GenerateurCaddyfile();

        $cas = [
            fn () => $g->generer(8080, [8080], '/srv/public'),          // FastCGI = HTTP
            fn () => $g->generer(8080, [], '/srv/public'),              // aucun worker
            fn () => $g->generer(0, [9001], '/srv/public'),             // port invalide
            fn () => $g->generer(8080, [9001], '/srv/"public'),         // guillemet dans le chemin
            fn () => $g->generer(8080, [9001], "/srv/pub\nlic"),        // saut de ligne
            fn () => $g->generer(8080, [9001], '/srv/{env.SECRET}'),    // placeholder Caddy
        ];

        foreach ($cas as $appel) {
            try {
                $appel();
                $this->fail('Une valeur dangereuse aurait dû être refusée.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_l_installation_est_atomique_sauvegarde_l_ancien_et_ignore_un_contenu_identique(): void
    {
        $g           = new GenerateurCaddyfile();
        $destination = $this->dossier . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'Caddyfile';

        $premier = $g->installer("version 1\n", $destination);
        $this->assertTrue($premier['modifie']);
        $this->assertNull($premier['sauvegarde']);

        $identique = $g->installer("version 1\n", $destination);
        $this->assertFalse($identique['modifie']);

        $second = $g->installer("version 2\n", $destination);
        $this->assertTrue($second['modifie']);
        $this->assertSame("version 1\n", file_get_contents($destination . '.bak'));
        $this->assertSame("version 2\n", file_get_contents($destination));
        $this->assertSame([], glob($destination . '.tmp.*'));
    }

    // ---- ParametresMoteur ----------------------------------------------------------------

    public function test_parametres_moteur_valeurs_par_defaut(): void
    {
        $this->assertSame(80, ParametresMoteur::portHttpPrefere());
        $this->assertSame([8080, 8000, 8081, 8888], ParametresMoteur::portsHttpRepli());
        $this->assertTrue(ParametresMoteur::workersAuto());
        $this->assertSame(4, ParametresMoteur::workersNombre());
    }

    public function test_parametres_moteur_sont_bornes(): void
    {
        ParametresMoteur::definir('port_http_prefere', 70000);
        $this->assertSame(65535, ParametresMoteur::portHttpPrefere());

        ParametresMoteur::definir('workers_nombre', 1);
        $this->assertSame(2, ParametresMoteur::workersNombre());

        ParametresMoteur::definir('workers_nombre', 50);
        $this->assertSame(8, ParametresMoteur::workersNombre());

        ParametresMoteur::definir('workers_auto', false);
        $this->assertFalse(ParametresMoteur::workersAuto());
    }

    public function test_la_liste_des_ports_de_repli_est_nettoyee(): void
    {
        ParametresMoteur::definir('ports_http_repli', '8080, 8000;8080 9090');
        $this->assertSame([8080, 8000, 9090], ParametresMoteur::portsHttpRepli());

        ParametresMoteur::definir('ports_http_repli', [8081, 8082]);
        $this->assertSame([8081, 8082], ParametresMoteur::portsHttpRepli());
    }

    public function test_une_liste_de_ports_invalide_est_refusee_et_l_ancienne_reste(): void
    {
        ParametresMoteur::definir('ports_http_repli', '8080');

        foreach (['80,abc', '70000', '', ' , ', '0'] as $mauvais) {
            try {
                ParametresMoteur::definir('ports_http_repli', $mauvais);
                $this->fail("La liste « {$mauvais} » aurait dû être refusée.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([8080], ParametresMoteur::portsHttpRepli());
    }

    // ---- Processus -----------------------------------------------------------------------------

    public function test_processus_recupere_la_sortie_et_le_code_de_retour(): void
    {
        $r = Processus::executer([PHP_BINARY, '-r', "echo 'bonjour'; exit(3);"], 20);

        $this->assertSame(3, $r['code']);
        $this->assertSame('bonjour', trim($r['sortie']));
        $this->assertFalse($r['delai_depasse']);
    }

    public function test_un_processus_trop_long_est_arrete(): void
    {
        $r = Processus::executer([PHP_BINARY, '-r', 'sleep(10);'], 1);

        $this->assertTrue($r['delai_depasse']);
        $this->assertNull($r['code']);
    }
}