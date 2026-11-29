<?php

namespace App\Services;

/**
 * Service Réseau dynamique — Règles 1 & 3 (aucune IP en dur, tolérance multi-cartes).
 *
 * Détecte les adresses réelles de chaque carte réseau et identifie les routeurs locaux
 * sans se laisser tromper par la passerelle Internet par défaut d'une autre carte.
 */
class ReseauService
{
    private const CARTES_IGNOREES = '/vEthernet|VirtualBox|VMware|Hyper-V|WSL|Loopback|Bluetooth|Tailscale|ZeroTier|Docker|Npcap|TAP-/i';

    public static function adresses(): array
    {
        $liste = [];

        try {
            if (function_exists('net_get_interfaces')) {
                foreach ((array) @net_get_interfaces() as $nom => $carte) {
                    if (isset($carte['up']) && $carte['up'] === false) {
                        continue;
                    }
                    if (preg_match(self::CARTES_IGNOREES, (string) $nom)) {
                        continue;
                    }
                    foreach ((array) ($carte['unicast'] ?? []) as $adresse) {
                        $ip = (string) ($adresse['address'] ?? '');
                        if (!self::valide($ip) || isset($liste[$ip])) {
                            continue;
                        }
                        $liste[$ip] = [
                            'ip'        => $ip,
                            'interface' => (string) $nom,
                            'masque'    => isset($adresse['netmask']) ? (string) $adresse['netmask'] : '255.255.255.0',
                        ];
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            foreach ((array) @gethostbynamel((string) gethostname()) as $ip) {
                if (self::valide((string) $ip) && !isset($liste[$ip])) {
                    $liste[$ip] = ['ip' => (string) $ip, 'interface' => '', 'masque' => '255.255.255.0'];
                }
            }
        } catch (\Throwable) {
        }

        return array_values($liste);
    }

    public static function toutes(): array
    {
        return array_column(self::adresses(), 'ip');
    }

    /**
     * Retourne toutes les adresses IP candidates pouvant être un routeur MikroTik
     * en inspectant CHAQUE carte réseau active (câble Ethernet, Wi-Fi local, etc.).
     */
    public static function candidatsPasserelles(): array
    {
        $candidats = [];

        // 1. Passerelle Internet par défaut (si existante)
        $gwDefaut = self::passerelleParDefaut();
        if ($gwDefaut && self::valide($gwDefaut)) {
            $candidats[] = $gwDefaut;
        }

        // 2. Déduction universelle du .1 et du .254 pour chaque sous-réseau connecté
        foreach (self::adresses() as $carte) {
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

        return array_values(array_unique($candidats));
    }

    public static function ipFaisantFaceA(string $hote, int $port, float $delai = 2.0): ?string
    {
        if ($hote === '' || $port < 1 || $port > 65535) {
            return null;
        }

        $fp = @stream_socket_client("tcp://{$hote}:{$port}", $errno, $errstr, $delai);
        if (!$fp) {
            return null;
        }

        $nom = (string) @stream_socket_get_name($fp, false);
        @fclose($fp);

        $pos = strrpos($nom, ':');
        $ip  = $pos === false ? $nom : substr($nom, 0, $pos);

        return self::valide($ip) ? $ip : null;
    }

    public static function ipPrincipale(): ?string
    {
        $passerelle = self::passerelleParDefaut();

        if ($passerelle !== null) {
            try {
                $s = @stream_socket_client("udp://{$passerelle}:9", $errno, $errstr, 1);
                if ($s) {
                    $nom = (string) @stream_socket_get_name($s, false);
                    @fclose($s);
                    $pos = strrpos($nom, ':');
                    $ip  = $pos === false ? $nom : substr($nom, 0, $pos);
                    if (self::valide($ip)) {
                        return $ip;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return self::toutes()[0] ?? null;
    }

    public static function passerelleParDefaut(): ?string
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            try {
                $output = @shell_exec('route print 0.0.0.0');
                if ($output && preg_match('/0\.0\.0\.0\s+0\.0\.0\.0\s+([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})/', $output, $matches)) {
                    $gw = trim($matches[1]);
                    if (self::valide($gw)) {
                        return $gw;
                    }
                }
            } catch (\Throwable) {
            }

            try {
                $output = @shell_exec('powershell -NoProfile -Command "(Get-NetRoute -DestinationPrefix \'0.0.0.0/0\' -ErrorAction SilentlyContinue | Select-Object -ExpandProperty NextHop)[0]"');
                $gw = trim((string) $output);
                if (self::valide($gw)) {
                    return $gw;
                }
            } catch (\Throwable) {
            }
        } else {
            try {
                $output = @shell_exec("ip route show default 2>/dev/null | awk '{print $3}'");
                $gw = trim((string) $output);
                if (self::valide($gw)) {
                    return $gw;
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }

    public static function testerPort(string $ip, int $port = 8728, float $timeout = 1.5): bool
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

    public static function ordonnees(?string $enPremier = null): array
    {
        $ips = self::toutes();

        if ($enPremier !== null && in_array($enPremier, $ips, true)) {
            $ips = array_merge([$enPremier], array_values(array_diff($ips, [$enPremier])));
        }

        return $ips;
    }

    public static function urlsServeur(int $port, ?string $enPremier = null): array
    {
        return array_map(
            fn (string $ip) => 'http://' . $ip . ($port === 80 ? '' : ':' . $port),
            self::ordonnees($enPremier)
        );
    }

    public static function urlServeur(?int $port = null): string
    {
        $requete = function_exists('request') ? request() : null;

        $port = ($port !== null && $port > 0) ? $port : (int) ($requete?->getPort() ?: 80);
        $hote = (string) ($requete?->getHost() ?? '');

        $ip = null;
        if ($hote !== '' && filter_var($hote, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && self::valide($hote)
            && in_array($hote, self::toutes(), true)) {
            $ip = $hote;
        }
        $ip ??= self::ipPrincipale() ?? ($hote !== '' ? $hote : 'localhost');

        return 'http://' . $ip . ($port === 80 ? '' : ':' . $port);
    }
}