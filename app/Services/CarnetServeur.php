<?php

namespace App\Services;

use App\Models\CyberSetting;
use App\Services\Moteur\EtatMoteur;

/**
 * Carnet d'adresses du serveur : source UNIQUE de ce que le serveur annonce aux postes, aux téléphones
 * et au routeur (adresses de toutes ses cartes, port HTTP réel, port de découverte, ports possibles).
 * Rien n'est écrit en dur : tout vient de la machine, de ports.json (moteur) ou des réglages du gérant.
 */
final class CarnetServeur
{
    /**
     * Port HTTP réel du serveur : celui de la requête en cours (fiable derrière Caddy),
     * sinon celui choisi par « serveur:preparer » (ports.json), sinon celui d'APP_URL.
     */
    public static function portHttp(?int $portRequete = null): int
    {
        if ($portRequete !== null && $portRequete > 0) {
            return $portRequete;
        }

        try {
            $etat = (new EtatMoteur())->lire();
            if (is_array($etat) && (int) ($etat['http_port'] ?? 0) > 0) {
                return (int) $etat['http_port'];
            }
        } catch (\Throwable) {
        }

        $portApp = parse_url((string) config('app.url'), PHP_URL_PORT);

        return $portApp ? (int) $portApp : 80;
    }

    /** Port UDP de découverte configuré par le gérant (réglages de résilience), ou null. */
    public static function portUdp(): ?int
    {
        try {
            $valeur = (int) CyberSetting::query()->where('cle', 'resilience.port_decouverte_udp')->value('valeur');

            return $valeur >= 1024 && $valeur <= 65535 ? $valeur : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ports HTTP sur lesquels le serveur peut se trouver (courant, préféré, repli) : sert aux balayages des postes.
     *
     * @return int[]
     */
    public static function ports(int $courant): array
    {
        $ports = [$courant];

        try {
            $ports[] = ParametresMoteur::portHttpPrefere();
            foreach (ParametresMoteur::portsHttpRepli() as $p) {
                $ports[] = $p;
            }
        } catch (\Throwable) {
        }

        $ports = array_values(array_unique(array_filter(array_map('intval', $ports), fn (int $p) => $p >= 1 && $p <= 65535)));

        return array_slice($ports, 0, 8);
    }

    /** @return string[] adresses IP, celle donnée en premier en tête */
    public static function adresses(?string $enPremier = null): array
    {
        return ReseauService::ordonnees($enPremier);
    }

    /** @return string[] URL de base de chaque adresse */
    public static function urls(int $port, ?string $enPremier = null): array
    {
        return ReseauService::urlsServeur($port, $enPremier);
    }

    /**
     * @return array{port:int, adresses:string[], udp_port:?int, ports_balayage:int[]}
     */
    public static function instantane(?int $portRequete = null): array
    {
        $port = self::portHttp($portRequete);

        return [
            'port'           => $port,
            'adresses'       => self::urls($port),
            'udp_port'       => self::portUdp(),
            'ports_balayage' => self::ports($port),
        ];
    }
}