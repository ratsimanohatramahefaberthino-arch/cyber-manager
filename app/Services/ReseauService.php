<?php

namespace App\Services;

use App\Models\CyberSetting;

/**
 * Service Réseau dynamique : zéro IP, zéro masque, zéro nom en dur.
 *
 * Détection (indépendante de la langue de Windows) :
 *   - adresses + masques réels : net_get_interfaces() ;
 *   - passerelle par carte : « route print » (colonnes numériques, aucun accent à interpréter) ;
 *   - adresses MAC & repli : ipconfig /all (extraction indépendante de la langue sur motif XX-XX-XX-XX-XX-XX).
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

    /** @return array<int, array{nom:string, ip:string, masque:?string, passerelle:?string, mac:?string}> */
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
                'mac'        => $a['mac'],
            ];
        }

        if (empty($cartes) && strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            foreach (self::analyserIpconfigWindows() as $c) {
                $c['passerelle'] = $c['passerelle'] ?? ($passerelles[$c['ip']] ?? null);
                $cartes[]        = $c;
            }
        } elseif (!empty($cartes) && strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // Complète les adresses MAC si net_get_interfaces() ne les expose pas sous Windows
            $manqueMac = false;
            foreach ($cartes as $c) {
                if (empty($c['mac'])) {
                    $manqueMac = true;
                    break;
                }
            }
            if ($manqueMac) {
                $macsParIp = self::macsParIpWindows();
                foreach ($cartes as &$c) {
                    if (empty($c['mac']) && isset($macsParIp[$c['ip']])) {
                        $c['mac'] = $macsParIp[$c['ip']];
                    }
                }
                unset($c);
            }
        }

        if (empty($cartes)) {
            try {
                foreach ((array) @gethostbynamel((string) gethostname()) as $ip) {
                    if (self::valide((string) $ip)) {
                        $cartes[] = [
                            'nom'        => 'Réseau',
                            'ip'         => (string) $ip,
                            'masque'     => null,
                            'passerelle' => $passerelles[$ip] ?? null,
                            'mac'        => null,
                        ];
                    }
                }
            } catch (\Throwable) {
            }
        }

        self::$memo   = $cartes;
        self::$memoAt = time();

        return $cartes;
    }

    /** Adresses locales (ip, masque, interface, mac) : utilisé par MikroTikService. */
    public static function adresses(): array
    {
        return array_map(
            fn (array $c) => [
                'ip'        => $c['ip'],
                'masque'    => $c['masque'],
                'interface' => $c['nom'],
                'mac'       => $c['mac'] ?? null,
            ],
            self::interfaces()
        );
    }

    /** Retourne l'adresse MAC (AA:BB:CC:DD:EE:FF) associée à une IP locale de ce PC. */
    public static function macPourIp(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        foreach (self::interfaces() as $carte) {
            if ($carte['ip'] === $ip && !empty($carte['mac'])) {
                return $carte['mac'];
            }
        }

        return null;
    }

    public static function normaliserMac(?string $mac): ?string
    {
        if ($mac === null) {
            return null;
        }
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
        if (strlen($hex) !== 12 || $hex === '000000000000') {
            return null;
        }

        return implode(':', str_split($hex, 2));
    }

    public static function assainirUtf8(?string $str): string
    {
        if ($str === null || $str === '') return '';
        $utf8 = mb_convert_encoding($str, 'UTF-8', 'UTF-8, CP850, Windows-1252, ISO-8859-1');

        return iconv('UTF-8', 'UTF-8//IGNORE', $utf8) ?: preg_replace('/[^\x20-\x7E]/', '', $str);
    }

    /** Adresses + masques réels (+ MAC si disponible), sans passer par un programme externe. */
    private static function adressesBrutes(): array
    {
        $liste = [];

        try {
            if (function_exists('net_get_interfaces')) {
                foreach ((array) @net_get_interfaces() as $nom => $carte) {
                    if (isset($carte['up']) && $carte['up'] === false) continue;
                    if (preg_match(self::CARTES_IGNOREES, (string) $nom)) continue;

                    $macCarte = self::normaliserMac(isset($carte['mac']) ? (string) $carte['mac'] : null);

                    foreach ((array) ($carte['unicast'] ?? []) as $adresse) {
                        $ip = (string) ($adresse['address'] ?? '');
                        if (!self::valide($ip) || isset($liste[$ip])) continue;

                        $masque = (string) ($adresse['netmask'] ?? '');

                        $liste[$ip] = [
                            'ip'        => $ip,
                            'interface' => self::assainirUtf8((string) $nom),
                            'masque'    => ip2long($masque) !== false ? $masque : null,
                            'mac'       => $macCarte,
                        ];
                    }
                }
            }
        } catch (\Throwable) {
        }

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

    /** @return array<string, string> [ip => MAC] */
    private static function macsParIpWindows(): array
    {
        $res = [];
        foreach (self::analyserIpconfigWindows() as $c) {
            if (!empty($c['ip']) && !empty($c['mac'])) {
                $res[$c['ip']] = $c['mac'];
            }
        }

        return $res;
    }

    private static function analyserIpconfigWindows(): array
    {
        $output = self::executer('chcp 65001 >nul && ipconfig /all');
        if ($output === '') $output = self::executer('ipconfig');
        if ($output === '') return [];

        $output  = self::assainirUtf8($output);
        $cartes  = [];
        $nom     = $ip = $masque = $gw = $mac = null;
        $ignoree = false;
        $v4      = '([0-9]{1,3}(?:\.[0-9]{1,3}){3})';

        $pousser = function () use (&$cartes, &$nom, &$ip, &$masque, &$gw, &$mac, &$ignoree) {
            if ($nom && $ip && !$ignoree) {
                $cartes[] = [
                    'nom'        => self::assainirUtf8($nom),
                    'ip'         => $ip,
                    'masque'     => $masque,
                    'passerelle' => $gw,
                    'mac'        => $mac,
                ];
            }
        };

        foreach (explode("\n", $output) as $ligne) {
            $l = trim($ligne);

            if (preg_match('/^(?:Carte |Ethernet adapter |Wireless LAN adapter |Adaptateur )(.+?)\s*:$/iu', $l, $m)) {
                $pousser();
                $nom     = trim($m[1]);
                $ip      = $masque = $gw = $mac = null;
                $ignoree = (bool) preg_match(self::CARTES_IGNOREES, $nom);
                continue;
            }

            if ($ignoree || !$nom) continue;

            if ($mac === null && preg_match('/:\s*([0-9A-F]{2}(?:-[0-9A-F]{2}){5})\s*$/i', $l, $m)) {
                $mac = self::normaliserMac($m[1]);
            }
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
        } catch (\Throwable) {
        }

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

    /**
     * Liste détaillée et dédupliquée des routeurs candidats avec la carte réseau associée.
     *
     * @return array<int, array{
     *   ip:string, source:string, est_passerelle_reelle:bool,
     *   carte_nom:?string, ip_locale:?string, mac_locale:?string
     * }>
     */
    public static function candidatsRouteurs(): array
    {
        $parIp   = [];
        $cartes  = self::interfaces();
        $ajouter = function (?string $ip, string $source, bool $estPasserelleReelle, ?array $carte = null) use (&$parIp): void {
            if ($ip === null || !self::valide($ip)) {
                return;
            }
            if ($carte !== null && $ip === $carte['ip']) {
                return;
            }

            if (!isset($parIp[$ip])) {
                $parIp[$ip] = [
                    'ip'                    => $ip,
                    'source'                => $source,
                    'est_passerelle_reelle' => $estPasserelleReelle,
                    'carte_nom'             => $carte['nom'] ?? null,
                    'ip_locale'             => $carte['ip'] ?? null,
                    'mac_locale'            => $carte['mac'] ?? null,
                ];
            } elseif ($estPasserelleReelle && !$parIp[$ip]['est_passerelle_reelle']) {
                $parIp[$ip]['est_passerelle_reelle'] = true;
                $parIp[$ip]['source']                = $source;
                if ($carte !== null) {
                    $parIp[$ip]['carte_nom']  = $carte['nom'];
                    $parIp[$ip]['ip_locale']  = $carte['ip'];
                    $parIp[$ip]['mac_locale'] = $carte['mac'] ?? null;
                }
            }
        };

        foreach ($cartes as $carte) {
            if (!empty($carte['passerelle'])) {
                $ajouter($carte['passerelle'], 'passerelle', true, $carte);
            }

            $ipLong = ip2long($carte['ip']);
            if ($ipLong === false) {
                continue;
            }

            $masqueLong = !empty($carte['masque']) ? ip2long($carte['masque']) : false;
            if ($masqueLong !== false) {
                $ajouter(long2ip(($ipLong & $masqueLong) + 1), 'sous_reseau', false, $carte);
            }

            $ajouter(long2ip(($ipLong & 0xFFFFFF00) + 1), 'prefixe_24', false, $carte);
        }

        $gwDefaut = self::passerelleParDefautSysteme();
        if ($gwDefaut !== null) {
            $carteAssociee = null;
            foreach ($cartes as $c) {
                if (($c['passerelle'] ?? null) === $gwDefaut || self::memeReseau($c['ip'], $gwDefaut, $c['masque'] ?? null)) {
                    $carteAssociee = $c;
                    break;
                }
            }
            $ajouter($gwDefaut, 'passerelle', true, $carteAssociee);
        }

        try {
            $hoteEnregistre = CyberSetting::reseau('mikrotik_host');
            if ($hoteEnregistre) {
                $carteAssociee = null;
                foreach ($cartes as $c) {
                    if (self::memeReseau($c['ip'], $hoteEnregistre, $c['masque'] ?? null)) {
                        $carteAssociee = $c;
                        break;
                    }
                }
                $ajouter($hoteEnregistre, 'enregistre', false, $carteAssociee);
            }
        } catch (\Throwable) {
        }

        return array_values($parIp);
    }

    /**
     * Sonde TCP précise : distingue port ouvert, refus immédiat (TCP RST / HotSpot / service fermé), et timeout.
     *
     * @return array{ouvert:bool, statut:string, errno:int, ip_locale:?string}
     */
    public static function sonderTcp(string $ip, int $port = 8728, float $timeout = 0.5): array
    {
        if (!self::valide($ip) || $port < 1 || $port > 65535) {
            return ['ouvert' => false, 'statut' => 'invalide', 'errno' => 0, 'ip_locale' => null];
        }

        $errno  = 0;
        $errstr = '';
        $fp     = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, $timeout);

        if ($fp !== false) {
            $nom = (string) @stream_socket_get_name($fp, false);
            @fclose($fp);
            $pos      = strrpos($nom, ':');
            $ipLocale = $pos === false ? $nom : substr($nom, 0, $pos);

            return [
                'ouvert'    => true,
                'statut'    => 'ouvert',
                'errno'     => 0,
                'ip_locale' => self::valide($ipLocale) ? $ipLocale : null,
            ];
        }

        // 10061 = Windows WSAECONNREFUSED, 111 = Linux ECONNREFUSED (TCP RST reçu)
        if (in_array((int) $errno, [10061, 111], true)) {
            return ['ouvert' => false, 'statut' => 'refuse', 'errno' => (int) $errno, 'ip_locale' => null];
        }

        if (in_array((int) $errno, [10051, 10065, 101, 113], true)) {
            return ['ouvert' => false, 'statut' => 'injoignable', 'errno' => (int) $errno, 'ip_locale' => null];
        }

        return ['ouvert' => false, 'statut' => 'timeout', 'errno' => (int) $errno, 'ip_locale' => null];
    }

    /**
     * Détecte si un portail HotSpot MikroTik répond sur le port 64873 (ou 80) alors que l'API 8728 est refusée.
     */
    public static function sonderHotspotHttp(string $ip, float $timeout = 0.5): bool
    {
        if (!self::valide($ip)) {
            return false;
        }

        foreach ([64873, 80] as $portHttp) {
            $fp = @stream_socket_client("tcp://{$ip}:{$portHttp}", $errno, $errstr, $timeout);
            if ($fp === false) {
                continue;
            }

            stream_set_timeout($fp, 1, 0);
            @fwrite($fp, "GET /login HTTP/1.0\r\nHost: {$ip}\r\nConnection: close\r\n\r\n");
            $reponse = (string) @fread($fp, 1536);
            @fclose($fp);

            if ($portHttp === 64873 && str_starts_with($reponse, 'HTTP/')) {
                return true;
            }
            if ($reponse !== '' && preg_match('/hotspot|mikrotik|routeros|link-login|chap-id/i', $reponse)) {
                return true;
            }
        }

        return false;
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
        return self::sonderTcp($ip, $port, $timeout)['ouvert'];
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
        $port    = ($port !== null && $port > 0) ? $port : (int) ($requete?->getPort() ?: 80);
        $hote    = (string) ($requete?->getHost() ?? '');

        $ip = null;
        if ($hote !== '' && filter_var($hote, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && self::valide($hote)
            && in_array($hote, self::toutes(), true)) {
            $ip = $hote;
        }
        $ip ??= self::ipPrincipale() ?? ($hote !== '' ? $hote : '127.0.0.1');

        return 'http://' . $ip . ($port === 80 ? '' : ':' . $port);
    }
}