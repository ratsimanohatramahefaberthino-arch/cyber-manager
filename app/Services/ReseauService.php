<?php

namespace App\Services;

use App\Models\CyberSetting;

/**
 * Service Réseau dynamique : zéro IP, zéro masque, zéro nom en dur.
 *
 * Détection (indépendante de la langue de Windows) :
 *   - adresses + masques réels : net_get_interfaces() ;
 *   - passerelle par carte : « route print » (colonnes numériques, aucun accent à interpréter) ;
 *   - repli : ipconfig, avec des expressions qui acceptent « Passerelle par défaut » / « Masque de sous-réseau ».
 */
class ReseauService
{
    /** Nom d'accès local proposé tant que le gérant n'en a pas choisi un (modifiable, mémorisé dans cyber_settings). */
    public const DOMAINE_PAR_DEFAUT = 'cyber.lan';

    private const CARTES_IGNOREES = '/vEthernet|VirtualBox|VMware|Hyper-V|WSL|Loopback|Bluetooth|Tailscale|ZeroTier|Docker|Npcap|TAP-/i';
    private const DUREE_MEMO = 20;

    private static ?array $memo = null;
    private static int $memoAt = 0;

    /** Nom d'accès local du cyber (réglage du gérant, sinon valeur par défaut unique). */
    public static function domaineLocal(): string
    {
        try {
            $d = CyberSetting::reseau('portail_domaine');
        } catch (\Throwable) {
            $d = null;
        }
        $d = strtolower(trim((string) $d));

        return $d !== '' ? $d : self::DOMAINE_PAR_DEFAUT;
    }

    // ------------------------------------------------------------------
    // Cartes réseau
    // ------------------------------------------------------------------

    /** @return array<int, array{nom:string, ip:string, masque:?string, passerelle:?string}> */
    public static function interfaces(): array
    {
        if (self::$memo !== null && (time() - self::$memoAt) < self::DUREE_MEMO) {
            return self::$memo;
        }

        $passerelles = self::passerellesParCarte();
        $cartes      = [];

        foreach (self::adressesBrutes() as $a) {
            $cartes[] = [
                'nom'        => $a['interface'] !== '' ? $a['interface'] : 'Carte réseau',
                'ip'         => $a['ip'],
                'masque'     => $a['masque'],
                'passerelle' => $passerelles[$a['ip']] ?? null,
            ];
        }

        if (empty($cartes) && strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            foreach (self::analyserIpconfigWindows() as $c) {
                $c['passerelle'] = $c['passerelle'] ?? ($passerelles[$c['ip']] ?? null);
                $cartes[]        = $c;
            }
        }

        if (empty($cartes)) {
            try {
                foreach ((array) @gethostbynamel((string) gethostname()) as $ip) {
                    if (self::valide((string) $ip)) {
                        $cartes[] = ['nom' => 'Réseau', 'ip' => (string) $ip, 'masque' => null, 'passerelle' => $passerelles[$ip] ?? null];
                    }
                }
            } catch (\Throwable) {}
        }

        self::$memo   = $cartes;
        self::$memoAt = time();

        return $cartes;
    }

    /** Adresses locales (ip, masque, interface) : utilisé par MikroTikService. */
    public static function adresses(): array
    {
        return array_map(
            fn (array $c) => ['ip' => $c['ip'], 'masque' => $c['masque'], 'interface' => $c['nom']],
            self::interfaces()
        );
    }

    public static function assainirUtf8(?string $str): string
    {
        if ($str === null || $str === '') return '';
        $utf8 = mb_convert_encoding($str, 'UTF-8', 'UTF-8, CP850, Windows-1252, ISO-8859-1');
        return iconv('UTF-8', 'UTF-8//IGNORE', $utf8) ?: preg_replace('/[^\x20-\x7E]/', '', $str);
    }

    /** Adresses + masques réels, sans passer par un programme externe. */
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

                        $masque = (string) ($adresse['netmask'] ?? '');

                        $liste[$ip] = [
                            'ip'        => $ip,
                            'interface' => self::assainirUtf8((string) $nom),
                            'masque'    => ip2long($masque) !== false ? $masque : null,
                        ];
                    }
                }
            }
        } catch (\Throwable) {}

        return array_values($liste);
    }

    /**
     * Routes par défaut actives : [ [passerelle, ip de la carte, métrique], … ].
     * « route print » est numérique : « 0.0.0.0  0.0.0.0  <passerelle>  <ip carte>  <métrique> ».
     */
    private static function routesParDefaut(): array
    {
        $sortie = self::executer('route print -4 0.0.0.0');
        if ($sortie === '') return [];

        $routes = [];
        if (preg_match_all(
            '/^\s*0\.0\.0\.0\s+0\.0\.0\.0\s+(\d{1,3}(?:\.\d{1,3}){3})\s+(\d{1,3}(?:\.\d{1,3}){3})\s+(\d+)/m',
            $sortie,
            $m,
            PREG_SET_ORDER
        )) {
            foreach ($m as $l) {
                if (self::valide($l[1])) {
                    $routes[] = ['gw' => $l[1], 'ip' => $l[2], 'metrique' => (int) $l[3]];
                }
            }
        }

        return $routes;
    }

    /** @return array<string,string> ip de la carte => passerelle (métrique la plus basse) */
    private static function passerellesParCarte(): array
    {
        $routes = self::routesParDefaut();
        usort($routes, fn ($a, $b) => $a['metrique'] <=> $b['metrique']);

        $res = [];
        foreach ($routes as $r) {
            $res[$r['ip']] ??= $r['gw'];
        }

        return $res;
    }

    private static function executer(string $commande): string
    {
        if (!function_exists('shell_exec')) return '';

        $desactivees = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('shell_exec', $desactivees, true)) return '';

        try {
            return (string) @shell_exec($commande);
        } catch (\Throwable) {
            return '';
        }
    }

    private static function analyserIpconfigWindows(): array
    {
        $output = self::executer('chcp 65001 >nul && ipconfig /all');
        if ($output === '') $output = self::executer('ipconfig');
        if ($output === '') return [];

        $output = self::assainirUtf8($output);
        $cartes = [];
        $nom = $ip = $masque = $gw = null;
        $ignoree = false;
        $v4 = '([0-9]{1,3}(?:\.[0-9]{1,3}){3})';

        $pousser = function () use (&$cartes, &$nom, &$ip, &$masque, &$gw, &$ignoree) {
            if ($nom && $ip && !$ignoree) {
                $cartes[] = ['nom' => self::assainirUtf8($nom), 'ip' => $ip, 'masque' => $masque, 'passerelle' => $gw];
            }
        };

        foreach (explode("\n", $output) as $ligne) {
            $l = trim($ligne);

            if (preg_match('/^(?:Carte |Ethernet adapter |Wireless LAN adapter |Adaptateur )(.+?)\s*:$/iu', $l, $m)) {
                $pousser();
                $nom     = trim($m[1]);
                $ip = $masque = $gw = null;
                $ignoree = (bool) preg_match(self::CARTES_IGNOREES, $nom);
                continue;
            }

            if ($ignoree || !$nom) continue;

            if (preg_match('/IPv4[^:]*:\s*' . $v4 . '/i', $l, $m) && self::valide($m[1])) $ip = $m[1];
            if (preg_match('/(?:Masque|Subnet Mask)[^:]*:\s*' . $v4 . '/i', $l, $m)) $masque = $m[1];
            if (preg_match('/(?:Passerelle|Gateway)[^:]*:\s*' . $v4 . '/i', $l, $m) && self::valide($m[1])) $gw = $m[1];
        }
        $pousser();

        return $cartes;
    }

    public static function toutes(): array
    {
        $ips = [];
        foreach (self::interfaces() as $carte) {
            if (!empty($carte['ip']) && !in_array($carte['ip'], $ips, true)) {
                $ips[] = $carte['ip'];
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * Adresses à tester pour retrouver le routeur. Aucun sous-réseau en dur : tout est dérivé des cartes réelles.
     *  1. l'adresse déjà enregistrée par le gérant ;
     *  2. les passerelles réelles de chaque carte ;
     *  3. la 1re adresse du sous-réseau réel (masque réel : classe A, B, C ou autre) ;
     *  4. la 1re adresse du /24 qui contient la carte (ex. PC en 128.0.1.x → 128.0.1.1, courant en classe B) ;
     *  5. la passerelle par défaut du système.
     */
    public static function candidatsPasserelles(): array
    {
        $candidats = [];
        $ajouter   = function (?string $ip, ?string $exclure = null) use (&$candidats) {
            if ($ip !== null && $ip !== $exclure && self::valide($ip) && !in_array($ip, $candidats, true)) {
                $candidats[] = $ip;
            }
        };

        try {
            $ajouter(CyberSetting::reseau('mikrotik_host'));
        } catch (\Throwable) {}

        foreach (self::interfaces() as $carte) {
            $ajouter($carte['passerelle'] ?? null, $carte['ip']);

            $ipLong = ip2long($carte['ip']);
            if ($ipLong === false) continue;

            $masqueLong = !empty($carte['masque']) ? ip2long($carte['masque']) : false;
            if ($masqueLong !== false) {
                $ajouter(long2ip(($ipLong & $masqueLong) + 1), $carte['ip']);
            }

            $ajouter(long2ip(($ipLong & 0xFFFFFF00) + 1), $carte['ip']);
        }

        $ajouter(self::passerelleParDefautSysteme());

        return $candidats;
    }

    public static function ipFaisantFaceA(string $hote, int $port = 8728, float $delai = 1.0): ?string
    {
        if ($hote === '' || $port < 1 || $port > 65535) return null;

        $fp = @stream_socket_client("tcp://{$hote}:{$port}", $errno, $errstr, $delai);
        if ($fp) {
            $nom = (string) @stream_socket_get_name($fp, false);
            @fclose($fp);

            $pos = strrpos($nom, ':');
            $ip  = $pos === false ? $nom : substr($nom, 0, $pos);
            if (self::valide($ip)) return $ip;
        }

        foreach (self::interfaces() as $carte) {
            if (self::memeReseau($carte['ip'], $hote, $carte['masque'] ?? null)) {
                return $carte['ip'];
            }
        }

        return null;
    }

    public static function ipPrincipale(): ?string
    {
        $cartes = self::interfaces();

        // La carte qui est sur le même réseau que le routeur enregistré passe en premier
        try {
            $hoteRouteur = CyberSetting::reseau('mikrotik_host');
        } catch (\Throwable) {
            $hoteRouteur = null;
        }
        if ($hoteRouteur) {
            foreach ($cartes as $carte) {
                if (self::memeReseau($carte['ip'], $hoteRouteur, $carte['masque'] ?? null)) {
                    return $carte['ip'];
                }
            }
        }

        foreach ($cartes as $carte) {
            if (!empty($carte['passerelle']) && self::valide($carte['ip'])) {
                return $carte['ip'];
            }
        }

        $toutes = self::toutes();
        return $toutes[0] ?? '127.0.0.1';
    }

    public static function passerelleParDefautSysteme(): ?string
    {
        $routes = self::routesParDefaut();
        if ($routes === []) return null;

        usort($routes, fn ($a, $b) => $a['metrique'] <=> $b['metrique']);

        return $routes[0]['gw'];
    }

    public static function testerPort(string $ip, int $port = 8728, float $timeout = 0.5): bool
    {
        if (!self::valide($ip)) return false;

        $fp = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, $timeout);
        if ($fp) {
            @fclose($fp);
            return true;
        }
        return false;
    }

    public static function valide(string $ip): bool
    {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && !str_starts_with($ip, '127.')
            && !str_starts_with($ip, '169.254.')
            && $ip !== '0.0.0.0';
    }

    /** Sans masque connu on ne devine rien : faux (jamais de /24 supposé). */
    public static function memeReseau(string $ipA, string $ipB, ?string $masque = null): bool
    {
        if ($masque === null || $masque === '') return false;

        $a = ip2long($ipA);
        $b = ip2long($ipB);
        $m = ip2long($masque);

        if ($a === false || $b === false || $m === false) return false;

        return ($a & $m) === ($b & $m);
    }

    /**
     * Adresses IPv4 de ce PC, de façon déterministe.
     * @return string[]
     */
    public static function ordonnees(?string $enPremier = null): array
    {
        $ips = self::toutes();
        if ($ips === []) {
            return [];
        }

        $tete = null;
        if ($enPremier !== null && in_array($enPremier, $ips, true)) {
            $tete = $enPremier;
        } else {
            $principale = self::ipPrincipale();
            if ($principale !== null && in_array($principale, $ips, true)) {
                $tete = $principale;
            }
        }

        if ($tete === null) {
            return $ips;
        }

        return array_values(array_merge([$tete], array_filter($ips, fn (string $ip) => $ip !== $tete)));
    }

    public static function urlsServeur(int $port, ?string $enPremier = null): array
    {
        return array_map(
            fn (string $ip) => 'http://' . $ip . ($port === 80 ? '' : ':' . $port),
            self::ordonnees($enPremier)
        );
    }

    /** Utilisée par InstallationController et EnregistrementController. */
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
        $ip ??= self::ipPrincipale() ?? ($hote !== '' ? $hote : '127.0.0.1');

        return 'http://' . $ip . ($port === 80 ? '' : ':' . $port);
    }
}