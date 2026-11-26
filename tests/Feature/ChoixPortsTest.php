<?php

namespace Tests\Feature;

use App\Services\Moteur\ChoixPorts;
use RuntimeException;
use Tests\TestCase;

/** Tests avec de VRAIS sockets : un port est réellement occupé jusqu'à la fin du test. */
class ChoixPortsTest extends TestCase
{
    /** @var resource[] */
    private array $sockets = [];

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
        parent::tearDown();
    }

    private function choix(): ChoixPorts
    {
        return new ChoixPorts(['127.0.0.1']);
    }

    private function portDe($socket): int
    {
        $nom = (string) stream_socket_get_name($socket, false);

        return (int) substr($nom, (int) strrpos($nom, ':') + 1);
    }

    /** Occupe réellement un port jusqu'à la fin du test. */
    private function occuper(string $hote = '0.0.0.0'): int
    {
        $socket = stream_socket_server("tcp://{$hote}:0", $errno, $errstr);
        $this->assertNotFalse($socket, "Impossible d'ouvrir un socket de test : {$errstr}");
        $this->sockets[] = $socket;

        return $this->portDe($socket);
    }

    /** @return int[] n ports distincts, libres au retour */
    private function portsLibres(int $n): array
    {
        $ouverts = [];
        $ports   = [];
        for ($i = 0; $i < $n; $i++) {
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            $this->assertNotFalse($socket, "Impossible d'ouvrir un socket de test : {$errstr}");
            $ouverts[] = $socket;
            $ports[]   = $this->portDe($socket);
        }
        foreach ($ouverts as $socket) {
            fclose($socket);
        }

        return $ports;
    }

    public function test_un_port_libre_est_detecte_comme_libre(): void
    {
        [$port] = $this->portsLibres(1);

        $this->assertTrue($this->choix()->estLibre($port, '127.0.0.1'));
        $this->assertTrue($this->choix()->estLibre($port, '0.0.0.0'));
    }

    public function test_un_port_occupe_est_detecte_comme_occupe(): void
    {
        $port = $this->occuper('0.0.0.0');

        $this->assertFalse($this->choix()->estLibre($port, '0.0.0.0'));
        $this->assertFalse($this->choix()->estLibre($port, '127.0.0.1'));
    }

    public function test_un_port_occupe_sur_127_0_0_1_seulement_est_vu_occupe_pour_le_http(): void
    {
        // Cas piège de Windows : l'écoute sur 0.0.0.0 peut réussir alors qu'un programme répond déjà sur 127.0.0.1.
        $port = $this->occuper('127.0.0.1');

        $this->assertFalse($this->choix()->estLibre($port, '0.0.0.0'));
    }

    public function test_un_port_hors_plage_n_est_jamais_libre(): void
    {
        $this->assertFalse($this->choix()->estLibre(0));
        $this->assertFalse($this->choix()->estLibre(70000));
        $this->assertFalse($this->choix()->estLibre(-5));
    }

    public function test_le_port_prefere_est_pris_s_il_est_libre(): void
    {
        [$prefere, $repli] = $this->portsLibres(2);

        $res = $this->choix()->choisirHttp($prefere, [$repli]);

        $this->assertSame($prefere, $res['port']);
        $this->assertSame('prefere', $res['origine']);
    }

    public function test_un_port_prefere_occupe_est_saute_pour_le_premier_repli_libre(): void
    {
        $occupe = $this->occuper();
        [$repli1, $repli2] = $this->portsLibres(2);

        $res = $this->choix()->choisirHttp($occupe, [$repli1, $repli2]);

        $this->assertSame($repli1, $res['port']);
        $this->assertSame('repli', $res['origine']);
    }

    public function test_le_port_precedent_passe_avant_les_ports_de_repli(): void
    {
        $occupe = $this->occuper();
        [$precedent, $repli] = $this->portsLibres(2);

        $res = $this->choix()->choisirHttp($occupe, [$repli], $precedent);

        $this->assertSame($precedent, $res['port']);
        $this->assertSame('precedent', $res['origine']);
    }

    public function test_si_tout_est_occupe_le_systeme_choisit_un_port_libre(): void
    {
        $a = $this->occuper();
        $b = $this->occuper();

        $res = $this->choix()->choisirHttp($a, [$b]);

        $this->assertSame('systeme', $res['origine']);
        $this->assertNotContains($res['port'], [$a, $b]);
        $this->assertTrue($this->choix()->estLibre($res['port']));
    }

    public function test_un_port_http_impose_et_libre_est_accepte(): void
    {
        [$libre] = $this->portsLibres(1);

        $res = $this->choix()->choisirHttp(80, [], null, $libre);

        $this->assertSame($libre, $res['port']);
        $this->assertSame('demande', $res['origine']);
    }

    public function test_un_port_http_impose_et_occupe_echoue_au_lieu_de_changer_de_port(): void
    {
        $occupe = $this->occuper();

        $this->expectException(RuntimeException::class);
        $this->choix()->choisirHttp(80, [], null, $occupe);
    }

    public function test_fastcgi_donne_n_ports_distincts_libres_et_differents_du_http(): void
    {
        $http = $this->occuper();

        $ports = $this->choix()->choisirFastcgi(5, [$http]);

        $this->assertCount(5, $ports);
        $this->assertCount(5, array_unique($ports));
        $this->assertNotContains($http, $ports);
        foreach ($ports as $port) {
            $this->assertTrue($this->choix()->estLibre($port, '127.0.0.1'));
        }
    }

    public function test_fastcgi_reutilise_les_anciens_ports_libres_et_remplace_les_occupes(): void
    {
        [$ancienLibre] = $this->portsLibres(1);
        $ancienOccupe  = $this->occuper('127.0.0.1');

        $ports = $this->choix()->choisirFastcgi(2, [], [$ancienLibre, $ancienOccupe]);

        $this->assertCount(2, $ports);
        $this->assertContains($ancienLibre, $ports);
        $this->assertNotContains($ancienOccupe, $ports);
    }

    public function test_le_nombre_de_workers_reste_entre_2_et_8(): void
    {
        $c = $this->choix();

        $this->assertSame(2, $c->nombreWorkers(true, 4, 1));
        $this->assertSame(4, $c->nombreWorkers(true, 4, 4));
        $this->assertSame(8, $c->nombreWorkers(true, 4, 64));
        $this->assertSame(5, $c->nombreWorkers(false, 5, 64));
        $this->assertSame(2, $c->nombreWorkers(false, 1, 64));
        $this->assertSame(8, $c->nombreWorkers(false, 99, 1));
    }
}