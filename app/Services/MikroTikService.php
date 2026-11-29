<?php

namespace App\Services;

use App\Services\MikroTik\MikrotikConnection;
use App\Models\CyberSetting;
use RuntimeException;

class MikroTikService
{
    /** Commentaire posé sur les entrées walled garden gérées par Cyber Manager. */
    public const COMMENTAIRE_WG = 'Cyber Manager - Portail Captif';

    /** Taille maximale prudente du contenu d'un fichier écrit par l'API (limite des anciennes versions de RouterOS). */
    private const TAILLE_MAX_REDIRECTION = 3900;

    private ?MikrotikConnection $connection = null;
    private bool $loggedIn = false;
    private int $profondeurSession = 0;
    private array $config;

    public function __construct(array $config = [])
    {
        $this->config = [
            'host'     => $config['host']     ?? CyberSetting::reseau('mikrotik_host'),
            'port'     => (int) ($config['port'] ?? CyberSetting::reseau('mikrotik_port', '8728')),
            'user'     => $config['user']     ?? CyberSetting::reseau('mikrotik_user'),
            'password' => $config['password'] ?? CyberSetting::reseau('mikrotik_password', ''),
            'ssl'      => $config['ssl']      ?? false,
            'timeout'  => $config['timeout']  ?? 5.0,
        ];
    }

    public function estConfigure(): bool
    {
        return filled($this->config['host'] ?? null);
    }

    public function connection(): MikrotikConnection
    {
        if (!$this->estConfigure()) {
            throw new RuntimeException('Routeur non configuré. Renseignez-le dans Paramètres > Portail Captif > Réseau.');
        }

        if ($this->connection === null) {
            $this->connection = new MikrotikConnection(
                host:   (string) $this->config['host'],
                port:   (int) $this->config['port'],
                timeout: (float) $this->config['timeout'],
                useSsl: (bool) $this->config['ssl'],
            );
        }
        return $this->connection;
    }

    public function login(): void
    {
        if ($this->loggedIn) return;

        $this->connection()->connect();
        $reply = $this->connection()->sendSentence([
            '/login',
            '=name='     . (string) ($this->config['user'] ?? ''),
            '=password=' . (string) ($this->config['password'] ?? ''),
        ]);

        if (!$this->replyHasDone($reply)) {
            $msg = $this->extractTrapMessage($reply) ?? 'Login MikroTik échoué';
            $this->disconnect();
            throw new RuntimeException($msg);
        }
        $this->loggedIn = true;
    }

    public function disconnect(): void
    {
        if ($this->connection !== null) {
            $this->connection->disconnect();
        }
        $this->connection = null;
        $this->loggedIn   = false;
    }

    /**
     * Exécute plusieurs commandes dans UNE seule connexion (un seul login) au lieu d'une connexion par commande.
     * Moins de poignées de main = moins de risques d'échec partiel sur un chemin Wi-Fi ou NAT.
     * La connexion est fermée à la fin, même en cas d'erreur.
     */
    public function enSession(callable $travail): mixed
    {
        $this->profondeurSession++;

        try {
            return $travail($this);
        } finally {
            $this->profondeurSession--;
            if ($this->profondeurSession === 0) {
                $this->disconnect();
            }
        }
    }

    public function testConnection(): array
    {
        $identity = $this->query('/system/identity/print');
        $resource = [];
        try {
            $resource = $this->query('/system/resource/print');
        } catch (\Throwable) {}

        return [
            'identity'   => $identity[0]['name']       ?? null,
            'version'    => $resource[0]['version']    ?? null,
            'board_name' => $resource[0]['board-name'] ?? null,
            'uptime'     => $resource[0]['uptime']     ?? null,
        ];
    }

    public function query(string $command, array $arguments = []): array
    {
        $words = [$command];
        foreach ($arguments as $key => $value) {
            $words[] = "={$key}={$value}";
        }
        return $this->send($words);
    }

    public function queryFiltered(string $command, array $filters = []): array
    {
        $words = [$command];
        foreach ($filters as $key => $value) {
            $words[] = "?{$key}={$value}";
        }
        return $this->send($words);
    }

    public function queryWithId(string $command, string $id, array $arguments = []): array
    {
        $words = [$command, "=.id={$id}"];
        foreach ($arguments as $key => $value) {
            $words[] = "={$key}={$value}";
        }
        return $this->send($words);
    }

    private function send(array $words): array
    {
        try {
            $this->login();
            $reply = $this->connection()->sendSentence($words);
        } catch (\Throwable $e) {
            // Erreur de liaison : l'état du flux n'est plus fiable, on repart d'une connexion propre.
            $this->disconnect();
            throw $e;
        }

        if ($this->replyHasTrap($reply)) {
            $msg = $this->extractTrapMessage($reply);
            // Un « trap » ordinaire laisse la connexion saine ; seul « fatal » (ou l'absence de session) la ferme.
            if ($this->replyHasFatal($reply) || $this->profondeurSession === 0) {
                $this->disconnect();
            }
            throw new RuntimeException('MikroTik ' . ($words[0] ?? '?') . ' : ' . $msg);
        }

        $records = [];
        foreach ($reply as $item) {
            if ($item['type'] === '!re') {
                $records[] = $item['attributes'];
            }
        }

        if ($this->profondeurSession === 0) {
            $this->disconnect();
        }

        return $records;
    }

    // -----------------------------------------------------------------
    // Méthodes existantes (Hotspot, DHCP, etc.)
    // -----------------------------------------------------------------

    public function listHotspotUsers(): array { return $this->query('/ip/hotspot/user/print'); }
    public function listHotspotActive(): array { return $this->query('/ip/hotspot/active/print'); }
    public function listHotspotProfiles(): array { return $this->query('/ip/hotspot/user/profile/print'); }
    public function listHotspotServers(): array { return $this->query('/ip/hotspot/print'); }

    public function listWirelessRegistrationTable(): array
    {
        try { return $this->query('/interface/wireless/registration-table/print'); }
        catch (\Throwable) { return []; }
    }

    public function listWirelessInterfaces(): array
    {
        try { return $this->query('/interface/wireless/print'); }
        catch (\Throwable) { return []; }
    }

    public function createHotspotUser(string $username, string $password, ?string $profile = null, ?string $comment = null, ?string $limitUptime = null, ?string $server = null, ?string $limitBytesTotal = null): void
    {
        $profile ??= config('mikrotik.hotspot_profile', 'default');
        $args = ['name' => $username, 'password' => $password, 'profile' => $profile];
        if ($comment) $args['comment'] = $comment;
        if ($limitUptime) $args['limit-uptime'] = $limitUptime;
        if ($server && $server !== 'all') $args['server'] = $server;
        if ($limitBytesTotal) $args['limit-bytes-total'] = $limitBytesTotal;
        $this->query('/ip/hotspot/user/add', $args);
    }

    public function findHotspotUser(string $username): ?array
    {
        return $this->queryFiltered('/ip/hotspot/user/print', ['name' => $username])[0] ?? null;
    }

    public function deleteHotspotUser(string $username): bool
    {
        $user = $this->findHotspotUser($username);
        if ($user === null || !isset($user['.id'])) return false;
        $this->queryWithId('/ip/hotspot/user/remove', $user['.id']);
        return true;
    }

    public function listDhcpLeases(): array { return $this->query('/ip/dhcp-server/lease/print'); }
    public function listHotspotHosts(): array { return $this->query('/ip/hotspot/host/print'); }
    public function findHotspotActive(string $id): ?array { return $this->queryFiltered('/ip/hotspot/active/print', ['.id' => $id])[0] ?? null; }

    public function disconnectHotspotActiveByMac(string $mac): bool
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));
        $rows = $this->queryFiltered('/ip/hotspot/active/print', ['mac-address' => $mac]);
        if (empty($rows) || !isset($rows[0]['.id'])) return false;
        $this->queryWithId('/ip/hotspot/active/remove', $rows[0]['.id']);
        return true;
    }

    public function trouverIpParMac(string $mac): ?string
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));
        foreach ($this->queryFiltered('/ip/hotspot/host/print', ['mac-address' => $mac]) as $hote) {
            if (!empty($hote['address'])) return $hote['address'];
        }
        foreach ($this->queryFiltered('/ip/dhcp-server/lease/print', ['mac-address' => $mac]) as $bail) {
            $ip = $bail['active-address'] ?? $bail['address'] ?? null;
            if (!empty($ip)) return $ip;
        }
        return null;
    }

    public function connecterPosteHotspot(string $username, string $password, string $mac, ?string $ipIndice = null): bool
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));
        $ip  = $this->trouverIpParMac($mac) ?? ($ipIndice !== '' ? $ipIndice : null);

        $actives = $this->queryFiltered('/ip/hotspot/active/print', ['mac-address' => $mac]);
        foreach ($actives as $ligne) {
            $memeCompte = ($ligne['user'] ?? null) === $username;
            $memeIp     = $ip === null || ($ligne['address'] ?? null) === $ip;
            if ($memeCompte && $memeIp) return true;
        }

        $this->retirerSessionsActives(['mac-address' => $mac]);
        $this->retirerSessionsActives(['user' => $username]);

        if ($ip === null) throw new RuntimeException("Adresse IP introuvable sur MikroTik pour la MAC {$mac}.");

        $this->query('/ip/hotspot/active/login', [
            'user'        => $username,
            'password'    => $password,
            'ip'          => $ip,
            'mac-address' => $mac,
        ]);
        return true;
    }

    public function deconnecterPosteHotspot(string $mac, ?string $username = null): bool
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));
        $retirees = $this->retirerSessionsActives(['mac-address' => $mac]);
        if ($username) $retirees += $this->retirerSessionsActives(['user' => $username]);

        try {
            foreach ($this->queryFiltered('/ip/hotspot/cookie/print', ['mac-address' => $mac]) as $cookie) {
                if (isset($cookie['.id'])) $this->queryWithId('/ip/hotspot/cookie/remove', $cookie['.id']);
            }
        } catch (\Throwable) {}
        return $retirees > 0;
    }

    public function setHotspotUserDisabled(string $username, bool $disabled): bool
    {
        $user = $this->findHotspotUser($username);
        if ($user === null || !isset($user['.id'])) return false;
        $this->queryWithId('/ip/hotspot/user/set', $user['.id'], ['disabled' => $disabled ? 'yes' : 'no']);
        return true;
    }

    public static function formatUptime(int $minutes): string
    {
        if ($minutes <= 0) return '1m';
        $days  = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $mins  = $minutes % 60;
        $out = '';
        if ($days > 0) $out .= "{$days}d";
        if ($hours > 0) $out .= "{$hours}h";
        if ($mins > 0) $out .= "{$mins}m";
        return $out ?: '1m';
    }

    private function retirerSessionsActives(array $filtres): int
    {
        $retirees = 0;
        foreach ($this->queryFiltered('/ip/hotspot/active/print', $filtres) as $ligne) {
            if (isset($ligne['.id'])) {
                $this->queryWithId('/ip/hotspot/active/remove', $ligne['.id']);
                $retirees++;
            }
        }
        return $retirees;
    }

    // -----------------------------------------------------------------
    // MÉTHODES RÉSEAU (100% PHP natif)
    // -----------------------------------------------------------------

    /**
     * Adresse de CE PC « face au routeur », déterminée par un test réel : on se connecte à l'API du routeur
     * et on lit l'adresse locale de la connexion. Si le routeur n'est pas joignable, on ne devine plus :
     * repli sur une carte du même sous-réseau (masque réel de la carte), sinon null.
     */
    public function detecterIpLocaleVersRouteur(): ?string
    {
        $hoteRouteur = (string) ($this->config['host'] ?? '');
        if ($hoteRouteur === '') return null;

        $port = (int) ($this->config['port'] ?? 8728);

        $ip = ReseauService::ipFaisantFaceA($hoteRouteur, $port, 2.0);
        if ($ip !== null) return $ip;

        foreach (ReseauService::adresses() as $carte) {
            if ($this->memeReseau($carte['ip'], $hoteRouteur, $carte['masque'])) {
                return $carte['ip'];
            }
        }

        return null;
    }

    private function memeReseau(string $ipLocale, string $ipDistante, ?string $masque): bool
    {
        $a = ip2long($ipLocale);
        $b = ip2long($ipDistante);
        $m = ip2long($masque ?: '255.255.255.0');

        if ($a === false || $b === false || $m === false) return false;

        return ($a & $m) === ($b & $m);
    }

    private function ipDansReseau(string $ip, string $cidr): bool
    {
        [$base, $prefixe] = array_pad(explode('/', $cidr), 2, '');
        $a = ip2long($ip);
        $b = ip2long($base);

        if ($a === false || $b === false || $prefixe === '' || !ctype_digit($prefixe)) return false;

        $p = (int) $prefixe;
        if ($p < 0 || $p > 32) return false;

        $masque = $p === 0 ? 0 : ((~0 << (32 - $p)) & 0xFFFFFFFF);

        return ($a & $masque) === ($b & $masque);
    }

    public function nettoyerReglesObsolètesPortail(): void
    {
        foreach ($this->query('/ip/dns/static/print') as $dns) {
            $comment = $dns['comment'] ?? '';
            $address = $dns['address'] ?? '';
            if (str_contains($comment, 'Portail Captif') || str_contains($comment, 'Cyber Manager') || str_starts_with($address, '169.254.')) {
                if (isset($dns['.id'])) $this->queryWithId('/ip/dns/static/remove', $dns['.id']);
            }
        }

        foreach ($this->query('/ip/hotspot/walled-garden/ip/print') as $wg) {
            $comment = $wg['comment'] ?? '';
            $dstAddress = $wg['dst-address'] ?? '';
            if (str_starts_with($dstAddress, '169.254.') || str_contains($comment, 'Portail Captif Laravel (Auto)')) {
                if (isset($wg['.id'])) $this->queryWithId('/ip/hotspot/walled-garden/ip/remove', $wg['.id']);
            }
        }
    }

    /**
     * Walled garden pour l'adresse donnée ET pour toutes les autres adresses de ce PC :
     * un client non authentifié doit pouvoir joindre le serveur quelle que soit la carte par laquelle il arrive.
     */
    public function configurerWalledGarden(string $ip, string $port = '80'): void
    {
        $ips = array_values(array_unique(array_merge([$ip], ReseauService::toutes())));
        $this->synchroniserWalledGarden($ips, $port);
    }

    /**
     * Réconcilie le walled garden : crée les entrées manquantes et RETIRE celles (posées par Cyber Manager)
     * qui ne correspondent plus à une adresse actuelle du serveur. C'était l'origine de l'ancienne IP restée en place.
     *
     * @param string[] $ips
     */
    public function synchroniserWalledGarden(array $ips, string $port): void
    {
        $ips = array_values(array_unique(array_filter(array_map('strval', $ips))));

        $presentes = [];
        foreach ($this->query('/ip/hotspot/walled-garden/ip/print') as $wg) {
            if (($wg['comment'] ?? '') !== self::COMMENTAIRE_WG) continue;

            $dst  = (string) ($wg['dst-address'] ?? '');
            $cle  = $dst . ':' . ($wg['dst-port'] ?? '');
            $garde = in_array($dst, $ips, true)
                && (string) ($wg['dst-port'] ?? '') === $port
                && !isset($presentes[$cle]);

            if ($garde) {
                $presentes[$cle] = true;
                continue;
            }
            if (isset($wg['.id'])) {
                $this->queryWithId('/ip/hotspot/walled-garden/ip/remove', $wg['.id']);
            }
        }

        foreach ($ips as $ip) {
            if (isset($presentes[$ip . ':' . $port])) continue;

            $this->query('/ip/hotspot/walled-garden/ip/add', [
                'dst-address' => $ip,
                'dst-port'    => $port,
                'protocol'    => 'tcp',
                'action'      => 'accept',
                'comment'     => self::COMMENTAIRE_WG,
            ]);
        }
    }

    /**
     * Écrit la page de connexion du HotSpot : elle ne contient plus UNE adresse figée, mais la liste des adresses
     * du serveur. Le téléphone teste chacune (3 s maximum) et va vers la première qui répond. Si aucune ne répond,
     * la page affiche un formulaire de ticket local : les tickets (utilisateurs HotSpot) fonctionnent sans le serveur.
     *
     * @param string[] $bases URL de base (http://ip[:port]) ; si vide, déduites de l'URL du portail et des cartes de ce PC
     */
    public function installerRedirectionHotspot(string $urlPortail, array $bases = []): bool
    {
        $p      = parse_url($urlPortail);
        $chemin = (isset($p['path']) && $p['path'] !== '') ? $p['path'] : '/portail';

        if ($bases === []) {
            $hote = (string) ($p['host'] ?? '');
            if ($hote === '') return false;

            $port   = (int) ($p['port'] ?? 80);
            $bases  = [($p['scheme'] ?? 'http') . '://' . $hote . ($port !== 80 ? ':' . $port : '')];
            foreach (ReseauService::urlsServeur($port) as $u) {
                if (!in_array($u, $bases, true)) $bases[] = $u;
            }
        }

        $bases = array_values(array_unique($bases));

        $contenu = $this->construirePageConnexion($bases, $chemin);
        while (strlen($contenu) > self::TAILLE_MAX_REDIRECTION && count($bases) > 1) {
            array_pop($bases);
            $contenu = $this->construirePageConnexion($bases, $chemin);
        }

        $profils = $this->query('/ip/hotspot/profile/print');
        $htmlDir = 'flash/hotspot';
        foreach ($profils as $profil) {
            if (!empty($profil['html-directory'])) {
                $htmlDir = $profil['html-directory'];
                break;
            }
        }

        $cheminFichier = trim($htmlDir, '/') . '/login.html';

        try {
            $fichiers = $this->queryFiltered('/file/print', ['name' => $cheminFichier]);

            if (!empty($fichiers) && isset($fichiers[0]['.id'])) {
                // Contenu identique : on ne réécrit pas (la mémoire flash du routeur s'use).
                if (isset($fichiers[0]['contents']) && $fichiers[0]['contents'] === $contenu) {
                    return true;
                }
                $this->queryWithId('/file/set', $fichiers[0]['.id'], ['contents' => $contenu]);
            } else {
                $this->query('/file/add', ['name' => $cheminFichier, 'contents' => $contenu]);
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param string[] $bases */
    private function construirePageConnexion(array $bases, string $chemin): string
    {
        $modele = <<<'HTML'
<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Wi-Fi</title>
<style>body{font-family:sans-serif;background:#0f172a;color:#fff;text-align:center;padding:32px 16px}input,button{display:block;width:100%;max-width:300px;margin:8px auto;padding:12px;border-radius:8px;border:0;font-size:16px;box-sizing:border-box}button{background:#ffb020}</style></head><body>
<p id="a">Connexion au portail Wi-Fi...</p>
<div id="s" style="display:none"><p>Portail indisponible. Entrez votre ticket :</p>
<form name="login" action="$(link-login-only)" method="post" $(if chap-id)onSubmit="return doLogin()"$(endif)>
<input type="hidden" name="dst" value="$(link-orig)"><input type="hidden" name="popup" value="true">
<input name="username" placeholder="Identifiant" autocapitalize="off"><input name="password" type="password" placeholder="Mot de passe"><button>Connexion</button></form>
<form name="sendin" action="$(link-login-only)" method="post"><input type="hidden" name="username"><input type="hidden" name="password"><input type="hidden" name="dst" value="$(link-orig)"><input type="hidden" name="popup" value="true"></form></div>
<script src="/md5.js"></script>
<script>
function doLogin(){$(if chap-id)document.sendin.username.value=document.login.username.value;document.sendin.password.value=hexMD5('$(chap-id)'+document.login.password.value+'$(chap-challenge)');document.sendin.submit();return false;$(else)return true;$(endif)}
var B=__BASES__,P="__CHEMIN__",Q="mac=$(mac)&ip=$(ip)&link-login-only=$(link-login-only-esc)&link-orig=$(link-orig-esc)&error=$(error-esc)";
function go(b){location.replace(b+P+"?"+Q)}
function fin(){document.getElementById("a").style.display="none";document.getElementById("s").style.display="block"}
if(!window.fetch||!window.AbortController){go(B[0])}else{var ok=0,n=B.length;
B.forEach(function(b){var k=new AbortController(),t=setTimeout(function(){k.abort()},3000);
fetch(b+"/api/sante?t="+Date.now(),{mode:"no-cors",cache:"no-store",signal:k.signal}).then(function(){clearTimeout(t);if(!ok){ok=1;go(b)}},function(){if(--n==0&&!ok)fin()})})}
</script></body></html>
HTML;

        return str_replace(
            ['__BASES__', '__CHEMIN__'],
            [json_encode(array_values($bases), JSON_UNESCAPED_SLASHES), addslashes($chemin)],
            $modele
        );
    }

    /**
     * Fait pointer le DNS distribué par le DHCP vers le routeur, mais UNIQUEMENT sur les réseaux DHCP
     * qui portent le HotSpot. Plus d'hypothèse sur le nom de l'interface WAN (« ether1 ») : on part
     * de l'interface réellement utilisée par le HotSpot.
     */
    public function verifierEtAjusterDhcpDns(): void
    {
        $interfaces = [];
        foreach ($this->query('/ip/hotspot/print') as $hs) {
            if (!empty($hs['interface'])) $interfaces[$hs['interface']] = true;
        }
        if ($interfaces === []) return;

        $routeurs = [];
        foreach ($this->query('/ip/address/print') as $adr) {
            if (($adr['disabled'] ?? 'false') === 'true') continue;
            if (!isset($interfaces[$adr['interface'] ?? ''])) continue;

            $ipRouteur = explode('/', (string) ($adr['address'] ?? ''))[0] ?? '';
            if ($ipRouteur !== '' && !str_starts_with($ipRouteur, '127.')) {
                $routeurs[] = ['ip' => $ipRouteur, 'cidr' => (string) $adr['address']];
            }
        }
        if ($routeurs === []) return;

        foreach ($this->query('/ip/dhcp-server/network/print') as $net) {
            if (!isset($net['.id'])) continue;

            foreach ($routeurs as $r) {
                if (!$this->ipDansReseau($r['ip'], (string) ($net['address'] ?? ''))) continue;

                $dns = array_map('trim', explode(',', (string) ($net['dns-server'] ?? '')));
                if (!in_array($r['ip'], $dns, true)) {
                    $this->queryWithId('/ip/dhcp-server/network/set', $net['.id'], ['dns-server' => $r['ip']]);
                }
                break;
            }
        }
    }

    public function redemarrerHotspotEtPurger(): void
    {
        try {
            $this->query('/ip/dns/cache/flush');

            $hotspots = $this->query('/ip/hotspot/print');
            foreach ($hotspots as $hs) {
                if (isset($hs['.id'])) $this->queryWithId('/ip/hotspot/disable', $hs['.id']);
            }
            usleep(500000);
            foreach ($hotspots as $hs) {
                if (isset($hs['.id'])) $this->queryWithId('/ip/hotspot/enable', $hs['.id']);
            }
        } catch (\Throwable) {}
    }

    // -----------------------------------------------------------------
    // Accès Internet d'un poste SANS identifiant (ip-binding par adresse MAC)
    // -----------------------------------------------------------------

    /** Autorise Internet pour cette MAC (contourne la page de connexion HotSpot). */
    public function autoriserMac(string $mac, string $commentaire): void
    {
        $mac   = strtoupper(str_replace('-', ':', trim($mac)));
        $liens = $this->queryFiltered('/ip/hotspot/ip-binding/print', ['mac-address' => $mac]);

        if (empty($liens)) {
            $this->query('/ip/hotspot/ip-binding/add', [
                'mac-address' => $mac,
                'type'        => 'bypassed',
                'comment'     => $commentaire,
            ]);
        } else {
            foreach (array_values($liens) as $i => $l) {
                if (!isset($l['.id'])) continue;
                if ($i === 0) {
                    $this->queryWithId('/ip/hotspot/ip-binding/set', $l['.id'], [
                        'type' => 'bypassed', 'disabled' => 'no', 'comment' => $commentaire,
                    ]);
                } else {
                    $this->queryWithId('/ip/hotspot/ip-binding/remove', $l['.id']);   // doublons
                }
            }
        }

        $this->retirerHotes($mac);   // le routeur recrée l'entrée avec le contournement
    }

    /** Coupe Internet pour cette MAC : retire la règle, les sessions HotSpot, l'entrée d'hôte et les cookies. */
    public function revoquerMac(string $mac): void
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));

        foreach ($this->queryFiltered('/ip/hotspot/ip-binding/print', ['mac-address' => $mac]) as $l) {
            if (isset($l['.id'])) $this->queryWithId('/ip/hotspot/ip-binding/remove', $l['.id']);
        }

        $this->retirerSessionsActives(['mac-address' => $mac]);
        $this->retirerHotes($mac);

        try {
            foreach ($this->queryFiltered('/ip/hotspot/cookie/print', ['mac-address' => $mac]) as $c) {
                if (isset($c['.id'])) $this->queryWithId('/ip/hotspot/cookie/remove', $c['.id']);
            }
        } catch (\Throwable) {
        }
    }

    private function retirerHotes(string $mac): void
    {
        try {
            foreach ($this->queryFiltered('/ip/hotspot/host/print', ['mac-address' => $mac]) as $h) {
                if (isset($h['.id'])) $this->queryWithId('/ip/hotspot/host/remove', $h['.id']);
            }
        } catch (\Throwable) {
        }
    }

    // Helpers
    private function replyHasDone(array $reply): bool
    {
        foreach ($reply as $item) if ($item['type'] === '!done') return true;
        return false;
    }

    private function replyHasTrap(array $reply): bool
    {
        foreach ($reply as $item) if ($item['type'] === '!trap' || $item['type'] === '!fatal') return true;
        return false;
    }

    private function replyHasFatal(array $reply): bool
    {
        foreach ($reply as $item) if ($item['type'] === '!fatal') return true;
        return false;
    }

    private function extractTrapMessage(array $reply): ?string
    {
        foreach ($reply as $item) {
            if ($item['type'] === '!trap' || $item['type'] === '!fatal') {
                return $item['attributes']['message'] ?? $item['attributes']['category'] ?? 'Erreur inconnue';
            }
        }
        return null;
    }

    /**
     * Ajoute une règle DNS statique sur le routeur pour associer le nom du portail
     * à l'adresse IP du serveur.
     */
    public function configurerDnsLocal(string $domaine, string $ip): void
    {
        $existantes = $this->queryFiltered('/ip/dns/static/print', ['name' => $domaine]);

        if (!empty($existantes)) {
            $id = $existantes[0]['.id'];
            if (($existantes[0]['address'] ?? '') !== $ip) {
                $this->queryWithId('/ip/dns/static/set', $id, ['address' => $ip]);
            }
        } else {
            $this->query('/ip/dns/static/add', [
                'name'    => $domaine,
                'address' => $ip,
                'comment' => 'Portail Captif (Auto)',
            ]);
        }
    }

    /** Vide le cache DNS du routeur, sans toucher au HotSpot (les clients restent connectés). */
    public function viderCacheDns(): void
    {
        try {
            $this->query('/ip/dns/cache/flush');
        } catch (\Throwable) {
        }
    }
}