<?php

namespace App\Services;

/**
 * Service Réseau dynamique — Règles 1 & 3 (aucune IP en dur, tout-terrain multi-cartes).
 *
 * Détecte les adresses réelles et les passerelles de CHAQUE carte réseau physique (Ethernet, Wi-Fi),
 * sans se laisser tromper par les cartes virtuelles ou les câbles débranchés.
 */
class ReseauService
{
    private const CARTES_IGNOREES = '/vEthernet|VirtualBox|VMware|Hyper-V|WSL|Loopback|Bluetooth|Tailscale|ZeroTier|Docker|Npcap|TAP-|vEthernet/i';

    /**
     * Retourne la liste complète des cartes réseau physiques actives
     * avec leur nom, leur adresse IP et leur passerelle réelle.
     */
    public static function interfaces(): array
    {
        $cartes = [];

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $cartes = self::analyserIpconfigWindows();
        }

        // Si ipconfig n'a rien donné ou sous Linux/Mac : fallback standard
        if (empty($cartes)) {
            $adresses = self::adressesBrutes();
            $gwDefaut = self::passerelleParDefautSysteme();

            foreach ($adresses as $item) {
                $cartes[] = [
                    'nom'        => $item['interface'] ?: 'Carte réseau',
                    'ip'         => $item['ip'],
                    'masque'     => $item['masque'],
                    'passerelle' => $gwDefaut,
                ];
            }
        }

        return $cartes;
    }

    /**
     * Analyse directe et ultra-rapide de ipconfig sous Windows (30 ms au lieu de 2000 ms avec PowerShell).
     */
    private static function analyserIpconfigWindows(): array
    {
        $output = @shell_exec('chcp 65001 >nul && ipconfig /all');
        if (!$output) {
            $output = @shell_exec('ipconfig');
        }
        if (!$output) {
            return [];
        }

        $cartes = [];
        $lignes = explode("\n", $output);
        $nomCarteActuelle = null;
        $ipActuelle = null;
        $masqueActuel = '255.255.255.0';
        $passerelleActuelle = null;
        $estIgnoree = false;

        foreach ($lignes as $ligne) {
            $ligneTrim = trim($ligne);

            // Début d'un bloc de carte
            if (preg_match('/^(Carte |Ethernet adapter |Wireless LAN adapter )(.+):$/i', $ligneTrim, $m)) {
                // Sauvegarde de la carte précédente si valide
                if ($nomCarteActuelle && $ipActuelle && !$estIgnoree) {
                    $cartes[] = [
                        'nom'        => $nomCarteActuelle,
                        'ip'         => $ipActuelle,
                        'masque'     => $masqueActuel,
                        'passerelle' => $passerelleActuelle,
                    ];
                }

                $nomCarteActuelle   = trim($m[2]);
                $ipActuelle         = null;
                $masqueActuel       = '255.255.255.0';
                $passerelleActuelle = null;
                $estIgnoree         = (bool) preg_match(self::CARTES_IGNOREES, $nomCarteActuelle);
                continue;
            }

            if ($estIgnoree || !$nomCarteActuelle) {
                continue;
            }

            // Statut déconnecté
            if (stripos($ligneTrim, 'Statut du média') !== false || stripos($ligneTrim, 'Media State') !== false) {
                if (stripos($ligneTrim, 'déconnecté') !== false || stripos($ligneTrim, 'disconnected') !== false) {
                    $ipActuelle = null; // Ignore les cartes avec câble débranché
                }
            }

            // Adresse IPv4
            if (preg_match('/(?:Adresse IPv4|IPv4 Address)[ .]*: ([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})/i', $ligneTrim, $m)) {
                $candidatIp = trim($m[1]);
                if (self::valide($candidatIp)) {
                    $ipActuelle = $candidatIp;
                }
            }

            // Masque
            if (preg_match('/(?:Masque de sous-r[eé]seau|Subnet Mask)[ .]*: ([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})/i', $ligneTrim, $m)) {
                $masqueActuel = trim($m[1]);
            }

            // Passerelle par défaut
            if (preg_match('/(?:Passerelle par d[eé]faut|Default Gateway)[ .]*: ([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})/i', $ligneTrim, $m)) {
                $candidatGw = trim($m[1]);
                if (self::valide($candidatGw)) {
                    $passerelleActuelle = $candidatGw;
                }
            }
        }

        // Dernière carte du bloc
        if ($nomCarteActuelle && $ipActuelle && !$estIgnoree) {
            $cartes[] = [
                'nom'        => $nomCarteActuelle,
                'ip'         => $ipActuelle,
                'masque'     => $masqueActuel,
                'passerelle' => $passerelleActuelle,
            ];
        }

        return $cartes;
    }

    private static function adressesBrutes(): array
    {
        $liste = [];

        try {
            if (function_exists('net_get_interfaces')) {
                foreach ((array) @net_get_interfaces() as $nom => $carte) {
                    if (isset($carte['up']) && $carte['up'] === false) continue;
                    if (preg_match(self::CARTES_IGNOREES, (string) $nom)) continue;

                    foreach ((array) ($carte['unicast'] ?? []) as $adresse) {
                        $ip = (string) ($adresse['address'] ?? '');
                        if (!self::valide($ip) || isset($liste[$ip])) continue;

                        $liste[$ip] = [
                            'ip'        => $ip,
                            'interface' => (string) $nom,
                            'masque'    => (string) ($adresse['netmask'] ?? '255.255.255.0'),
                        ];
                    }
                }
            }
        } catch (\Throwable) {}

        try {
            foreach ((array) @gethostbynamel((string) gethostname()) as $ip) {
                if (self::valide((string) $ip) && !isset($liste[$ip])) {
                    $liste[$ip] = ['ip' => (string) $ip, 'interface' => 'Réseau', 'masque' => '255.255.255.0'];
                }
            }
        } catch (\Throwable) {}

        return array_values($liste);
    }

    public static function toutes(): array
    {
        $ips = [];
        foreach (self::interfaces() as $carte) {
            if (!empty($carte['ip']) && !in_array($carte['ip'], $ips, true)) {
                $ips[] = $carte['ip'];
            }
        }
        if (empty($ips)) {
            $ips = array_column(self::adressesBrutes(), 'ip');
        }
        return array_values(array_unique($ips));
    }

    /**
     * Retourne toutes les adresses candidates pouvant être un routeur MikroTik.
     * Inclut les vraies passerelles de CHAQUE carte active + les .1 et .254 des sous-réseaux.
     */
    public static function candidatsPasserelles(): array
    {
        $candidats = [];

        foreach (self::interfaces() as $carte) {
            // 1. Passerelle réelle détectée sur la carte
            if (!empty($carte['passerelle']) && self::valide($carte['passerelle'])) {
                if (!in_array($carte['passerelle'], $candidats, true)) {
                    $candidats[] = $carte['passerelle'];
                }
            }

            // 2. Déduction classique .1 et .254
            if (!empty($carte['ip'])) {
                $parties = explode('.', $carte['ip']);
                if (count($parties) === 4) {
                    $base1   = "{$parties[0]}.{$parties[1]}.{$parties[2]}.1";
                    $base254 = "{$parties[0]}.{$parties[1]}.{$parties[2]}.254";
                    if (self::valide($base1) && !in_array($base1, $candidats, true)) {
                        $candidats[] = $base1;
                    }
                    if (self::valide($base254) && !in_array($base254, $candidats, true)) {
                        $candidats[] = $base254;
                    }
                }
            }
        }

        $gwDefaut = self::passerelleParDefautSysteme();
        if ($gwDefaut && self::valide($gwDefaut) && !in_array($gwDefaut, $candidats, true)) {
            $candidats[] = $gwDefaut;
        }

        return array_values($candidats);
    }

    public static function ipFaisantFaceA(string $hote, int $port = 8728, float $delai = 1.0): ?string
    {
        if ($hote === '' || $port < 1 || $port > 65535) {
            return null;
        }

        // Test TCP rapide pour récupérer la socket locale
        $fp = @stream_socket_client("tcp://{$hote}:{$port}", $errno, $errstr, $delai);
        if ($fp) {
            $nom = (string) @stream_socket_get_name($fp, false);
            @fclose($fp);

            $pos = strrpos($nom, ':');
            $ip  = $pos === false ? $nom : substr($nom, 0, $pos);
            if (self::valide($ip)) {
                return $ip;
            }
        }

        // Si l'hôte est sur le même sous-réseau qu'une de nos cartes
        foreach (self::interfaces() as $carte) {
            if (self::memeReseau($carte['ip'], $hote, $carte['masque'])) {
                return $carte['ip'];
            }
        }

        return null;
    }

    public static function ipPrincipale(): ?string
    {
        foreach (self::interfaces() as $carte) {
            if (!empty($carte['passerelle']) && self::valide($carte['ip'])) {
                return $carte['ip'];
            }
        }

        $toutes = self::toutes();
        return $toutes[0] ?? '127.0.0.1';
    }

    public static function passerelleParDefautSysteme(): ?string
    {
        try {
            $output = @shell_exec('route print 0.0.0.0');
            if ($output && preg_match('/0\.0\.0\.0\s+0\.0\.0\.0\s+([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})/', $output, $m)) {
                $gw = trim($m[1]);
                if (self::valide($gw)) return $gw;
            }
        } catch (\Throwable) {}

        return null;
    }

    public static function testerPort(string $ip, int $port = 8728, float $timeout = 0.6): bool
    {
        if (!self::valide($ip)) {
            return false;
        }

        $fp = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, $timeout);
        if ($fp) {
            @fclose($fp);
            return true;
        }
        return false;
    }

    public static function valide(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && !str_starts_with($ip, '127.')
            && !str_starts_with($ip, '169.254.')
            && $ip !== '0.0.0.0';
    }

    public static function memeReseau(string $ipA, string $ipB, ?string $masque = '255.255.255.0'): bool
    {
        $a = ip2long($ipA);
        $b = ip2long($ipB);
        $m = ip2long($masque ?: '255.255.255.0');

        if ($a === false || $b === false || $m === false) return false;

        return ($a & $m) === ($b & $m);
    }

    public static function urlsServeur(int $port): array
    {
        return array_map(
            fn (string $ip) => 'http://' . $ip . ($port === 80 ? '' : ':' . $port),
            self::toutes()
        );
    }
}