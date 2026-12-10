<?php

namespace App\Services;

use App\Services\MikroTik\MikrotikConnection;
use App\Models\CyberSetting;
use RuntimeException;

class MikroTikService
{
    public const COMMENTAIRE_WG = 'Cyber Manager - Portail Captif';
    private const TAILLE_MAX_REDIRECTION = 3900;

    private ?MikrotikConnection $connection = null;
    private bool $loggedIn = false;
    private int $profondeurSession = 0;
    private array $config;

    public function __construct(array $config = [])
    {
        // Règle 3 : un réglage illisible (base momentanément indisponible) ne doit JAMAIS faire planter une page.
        $this->config = [
            'host'     => $config['host']     ?? (self::reglage('mikrotik_host') ?: config('mikrotik.host')),
            'port'     => (int) ($config['port'] ?? (self::reglage('mikrotik_port') ?: config('mikrotik.port', 8728))),
            'user'     => $config['user']     ?? (self::reglage('mikrotik_user') ?: config('mikrotik.user', 'admin')),
            'password' => $config['password'] ?? (self::reglage('mikrotik_password') ?? config('mikrotik.password', '')),
            'ssl'      => $config['ssl']      ?? (bool) config('mikrotik.ssl', false),
            'timeout'  => $config['timeout']  ?? (float) config('mikrotik.timeout', 5.0),
        ];
    }

    private static function reglage(string $cle): ?string
    {
        try {
            return CyberSetting::reseau($cle);
        } catch (\Throwable) {
            return null;
        }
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
                host:    (string) $this->config['host'],
                port:    (int) $this->config['port'],
                timeout: (float) $this->config['timeout'],
                useSsl:  (bool) $this->config['ssl'],
            );
        }
        return $this->connection;
    }

    /**
     * Ouvre une session API. Échoue (exception) dès que RouterOS répond « !trap » :
     * un mauvais mot de passe renvoie « !trap » PUIS « !done », la présence de « !done » ne prouve rien.
     * Gère aussi RouterOS < 6.43 (login par défi MD5).
     */
    public function login(): void
    {
        if ($this->loggedIn) return;

        $this->connection()->connect();

        $user = (string) ($this->config['user'] ?: 'admin');
        $pass = (string) ($this->config['password'] ?? '');

        $reply = $this->connection()->sendSentence(['/login', '=name=' . $user, '=password=' . $pass]);
        $this->verifierLogin($reply, $user);

        // RouterOS < 6.43 : « !done =ret=<défi> » (le mot de passe en clair n'est pas accepté)
        $defi = $this->extraireAttribut($reply, 'ret');
        if ($defi !== null && ctype_xdigit($defi) && strlen($defi) % 2 === 0) {
            $reponse = '00' . md5(chr(0) . $pass . hex2bin($defi));
            $reply   = $this->connection()->sendSentence(['/login', '=name=' . $user, '=response=' . $reponse]);
            $this->verifierLogin($reply, $user);
        }

        $this->loggedIn = true;
    }

    private function verifierLogin(array $reply, string $user): void
    {
        if ($this->replyHasTrap($reply) || !$this->replyHasDone($reply)) {
            $brut = $this->extractTrapMessage($reply) ?? 'Login MikroTik échoué';
            $this->disconnect();
            throw new RuntimeException($this->traduireErreurLogin($brut, $user));
        }
    }

    private function traduireErreurLogin(string $brut, string $user): string
    {
        if (preg_match('/invalid user name or password|cannot log in/i', $brut)) {
            return "Identifiant ou mot de passe du routeur incorrect (utilisateur « {$user} »). "
                 . 'Utilisez exactement ceux de Winbox/WebFig ; un routeur neuf a le mot de passe vide.';
        }
        return 'Connexion refusée par le routeur : ' . $brut;
    }

    private function extraireAttribut(array $reply, string $nom): ?string
    {
        foreach ($reply as $item) {
            if (($item['type'] ?? '') === '!done' && isset($item['attributes'][$nom])) {
                return (string) $item['attributes'][$nom];
            }
        }
        return null;
    }

    public function disconnect(): void
    {
        if ($this->connection !== null) {
            $this->connection->disconnect();
        }
        $this->connection = null;
        $this->loggedIn   = false;
    }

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
        // Une seule session TCP pour identity + resource
        return $this->enSession(function () {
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
        });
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
            $this->disconnect();
            throw $e;
        }

        if ($this->replyHasTrap($reply)) {
            $msg = $this->extractTrapMessage($reply);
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

    public function detecterIpLocaleVersRouteur(): ?string
    {
        $hoteRouteur = (string) ($this->config['host'] ?? '');
        if ($hoteRouteur === '') return null;

        $port = (int) ($this->config['port'] ?? 8728);

        $ip = ReseauService::ipFaisantFaceA($hoteRouteur, $port, 2.0);
        if ($ip !== null) return $ip;

        foreach (ReseauService::adresses() as $carte) {
            if ($this->memeReseau($carte['ip'], $hoteRouteur, $carte['masque'] ?? null)) {
                return $carte['ip'];
            }
        }

        return null;
    }

    private function memeReseau(string $ipLocale, string $ipDistante, ?string $masque): bool
    {
        return ReseauService::memeReseau($ipLocale, $ipDistante, $masque);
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

    // =====================================================================
    //  Portail captif : application complète, étape par étape, SANS faux succès
    // =====================================================================

    /**
     * Applique tout le portail sur le routeur et renvoie le détail de CHAQUE étape.
     * ok = faux dès qu'une étape CRITIQUE échoue (connexion, adresse du PC, walled garden, redirection).
     * Les étapes non critiques (DNS local, DHCP, cache) produisent des avertissements.
     *
     * @return array{ok:bool, message:string, etapes:array<int,array{nom:string,ok:bool,critique:bool,detail:string}>, avertissements:string[]}
     */
    public function appliquerPortailComplet(?string $ipServeur, int $port, string $domaine, bool $redemarrerHotspot = false): array
    {
        if (!$this->estConfigure()) {
            return ['ok' => true, 'message' => 'Aucun routeur configuré : rien à envoyer.', 'etapes' => [], 'avertissements' => []];
        }

        $etapes = [];

        $executer = function (string $nom, bool $critique, callable $travail) use (&$etapes): bool {
            try {
                $detail   = (string) $travail();
                $etapes[] = ['nom' => $nom, 'ok' => true, 'critique' => $critique, 'detail' => $detail];
                return true;
            } catch (\Throwable $e) {
                $etapes[] = ['nom' => $nom, 'ok' => false, 'critique' => $critique, 'detail' => $e->getMessage()];
                return false;
            }
        };

        $ipValide = $ipServeur !== null && ReseauService::valide($ipServeur);

        $this->enSession(function () use ($executer, $ipServeur, $ipValide, $port, $domaine, $redemarrerHotspot) {
            $connecte = $executer('Connexion au routeur', true, function () {
                $i = $this->testConnection();
                return trim(($i['identity'] ?? 'routeur') . ' · RouterOS ' . ($i['version'] ?? '?'));
            });

            if (!$connecte) {
                return;
            }

            $executer('Nettoyage des anciennes règles', false, function () {
                $this->nettoyerReglesObsoletesPortail();
                return 'Anciennes règles retirées.';
            });

            $adresseOk = $executer('Adresse de ce PC', true, function () use ($ipServeur, $ipValide) {
                if (!$ipValide) {
                    throw new RuntimeException('Adresse IP de ce PC introuvable. Renseignez-la dans « Forcer une adresse IP manuellement ».');
                }
                return (string) $ipServeur;
            });

            if (!$adresseOk) {
                return;
            }

            $executer('Accès au portail (walled garden)', true, function () use ($ipServeur, $port) {
                $this->configurerWalledGarden((string) $ipServeur, (string) $port);
                return "Serveur autorisé avant connexion (port {$port}).";
            });

            if ($domaine !== '') {
                $executer('Nom d\'accès local', false, function () use ($domaine, $ipServeur) {
                    $this->configurerDnsLocal($domaine, (string) $ipServeur);
                    return "{$domaine} → {$ipServeur}";
                });
            }

            $executer('DNS du DHCP', false, fn () => $this->verifierEtAjusterDhcpDns());

            $executer('Redirection HotSpot', true, function () use ($ipServeur, $port) {
                $suffixe = ($port !== 80 ? ':' . $port : '') . '/portail';
                return $this->installerRedirectionHotspotOuErreur("http://{$ipServeur}{$suffixe}");
            });

            $executer('Cache DNS', false, function () {
                $this->query('/ip/dns/cache/flush');
                return 'Cache DNS vidé.';
            });

            if ($redemarrerHotspot) {
                $executer('Redémarrage du HotSpot', false, function () {
                    $hotspots = $this->query('/ip/hotspot/print');
                    foreach ($hotspots as $hs) {
                        if (isset($hs['.id'])) $this->queryWithId('/ip/hotspot/disable', $hs['.id']);
                    }
                    usleep(500000);
                    foreach ($hotspots as $hs) {
                        if (isset($hs['.id'])) $this->queryWithId('/ip/hotspot/enable', $hs['.id']);
                    }
                    return 'HotSpot relancé.';
                });
            }
        });

        $critiques = array_values(array_filter($etapes, fn ($e) => !$e['ok'] && $e['critique']));
        $avert     = array_values(array_map(
            fn ($e) => $e['nom'] . ' : ' . $e['detail'],
            array_filter($etapes, fn ($e) => !$e['ok'] && !$e['critique'])
        ));

        if ($critiques !== []) {
            $premier = $critiques[0];
            return [
                'ok'             => false,
                'message'        => 'Échec à l\'étape « ' . $premier['nom'] . ' » : ' . $premier['detail'],
                'etapes'         => $etapes,
                'avertissements' => $avert,
            ];
        }

        $nbOk = count(array_filter($etapes, fn ($e) => $e['ok']));

        return [
            'ok'             => true,
            'message'        => "Routeur synchronisé ({$nbOk} étape(s) réussie(s)).",
            'etapes'         => $etapes,
            'avertissements' => $avert,
        ];
    }

    public function nettoyerReglesObsoletesPortail(): void
    {
        foreach ($this->query('/ip/dns/static/print') as $dns) {
            $comment = $dns['comment'] ?? '';
            $address = $dns['address'] ?? '';
            if (str_contains($comment, 'Portail Captif') || str_contains($comment, 'Cyber Manager') || str_starts_with($address, '169.254.')) {
                if (isset($dns['.id'])) $this->queryWithId('/ip/dns/static/remove', $dns['.id']);
            }
        }

        foreach ($this->query('/ip/hotspot/walled-garden/ip/print') as $wg) {
            $comment    = $wg['comment'] ?? '';
            $dstAddress = $wg['dst-address'] ?? '';
            if (str_starts_with($dstAddress, '169.254.') || str_contains($comment, 'Portail Captif Laravel (Auto)')) {
                if (isset($wg['.id'])) $this->queryWithId('/ip/hotspot/walled-garden/ip/remove', $wg['.id']);
            }
        }
    }

    /** Ancien nom (avec accent), conservé pour compatibilité. */
    public function nettoyerReglesObsolètesPortail(): void
    {
        $this->nettoyerReglesObsoletesPortail();
    }

    public function configurerWalledGarden(string $ip, string $port = '80'): void
    {
        $ips = array_values(array_unique(array_merge([$ip], ReseauService::toutes())));
        $this->synchroniserWalledGarden($ips, $port);
    }

    public function synchroniserWalledGarden(array $ips, string $port): void
    {
        $ips = array_values(array_unique(array_filter(array_map('strval', $ips))));

        $presentes = [];
        foreach ($this->query('/ip/hotspot/walled-garden/ip/print') as $wg) {
            if (($wg['comment'] ?? '') !== self::COMMENTAIRE_WG) continue;

            $dst   = (string) ($wg['dst-address'] ?? '');
            $cle   = $dst . ':' . ($wg['dst-port'] ?? '');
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

    /** Version « booléenne » conservée pour compatibilité : ne donne pas la raison d'un échec. */
    public function installerRedirectionHotspot(string $urlPortail, array $bases = []): bool
    {
        try {
            $this->installerRedirectionHotspotOuErreur($urlPortail, $bases);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Écrit login.html sur le routeur. Lève une exception explicite en cas d'échec.
     *
     * @return string description de ce qui a été fait
     */
    public function installerRedirectionHotspotOuErreur(string $urlPortail, array $bases = []): string
    {
        $p      = parse_url($urlPortail);
        $chemin = (isset($p['path']) && $p['path'] !== '') ? $p['path'] : '/portail';

        if ($bases === []) {
            $hote = (string) ($p['host'] ?? '');
            if ($hote === '') {
                throw new RuntimeException('Adresse du portail invalide : ' . $urlPortail);
            }

            $port  = (int) ($p['port'] ?? 80);
            $bases = [($p['scheme'] ?? 'http') . '://' . $hote . ($port !== 80 ? ':' . $port : '')];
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
        if (strlen($contenu) > self::TAILLE_MAX_REDIRECTION) {
            throw new RuntimeException('Page de redirection trop volumineuse pour le routeur.');
        }

        $htmlDir = 'flash/hotspot';
        foreach ($this->query('/ip/hotspot/profile/print') as $profil) {
            if (!empty($profil['html-directory'])) {
                $htmlDir = $profil['html-directory'];
                break;
            }
        }

        $cheminFichier = trim($htmlDir, '/') . '/login.html';
        $fichiers      = $this->queryFiltered('/file/print', ['name' => $cheminFichier]);

        if (!empty($fichiers) && isset($fichiers[0]['.id'])) {
            if (isset($fichiers[0]['contents']) && $fichiers[0]['contents'] === $contenu) {
                return "{$cheminFichier} déjà à jour.";
            }
            $this->queryWithId('/file/set', $fichiers[0]['.id'], ['contents' => $contenu]);
        } else {
            $this->query('/file/add', ['name' => $cheminFichier, 'contents' => $contenu]);
        }

        return "{$cheminFichier} écrit (" . count($bases) . ' adresse(s) du serveur).';
    }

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
     * Les clients doivent interroger le DNS du routeur (sinon « cyber.lan » est introuvable), et le routeur
     * doit accepter ces requêtes (sinon plus aucune résolution, donc plus d'Internet).
     * Les autres serveurs DNS déjà présents sont conservés en secours.
     */
    public function verifierEtAjusterDhcpDns(): string
    {
        $interfaces = [];
        foreach ($this->query('/ip/hotspot/print') as $hs) {
            if (!empty($hs['interface'])) $interfaces[$hs['interface']] = true;
        }
        if ($interfaces === []) return 'Aucun serveur HotSpot détecté : DHCP inchangé.';

        $routeurs = [];
        foreach ($this->query('/ip/address/print') as $adr) {
            if (($adr['disabled'] ?? 'false') === 'true') continue;
            if (!isset($interfaces[$adr['interface'] ?? ''])) continue;

            $ipRouteur = explode('/', (string) ($adr['address'] ?? ''))[0] ?? '';
            if ($ipRouteur !== '' && !str_starts_with($ipRouteur, '127.')) {
                $routeurs[] = ['ip' => $ipRouteur, 'cidr' => (string) $adr['address']];
            }
        }
        if ($routeurs === []) return 'Aucune adresse routeur trouvée sur le HotSpot : DHCP inchangé.';

        $cfgDns = $this->query('/ip/dns/print')[0] ?? [];
        if (($cfgDns['allow-remote-requests'] ?? 'false') !== 'true') {
            $this->query('/ip/dns/set', ['allow-remote-requests' => 'yes']);
        }

        $modifies = 0;
        foreach ($this->query('/ip/dhcp-server/network/print') as $net) {
            if (!isset($net['.id'])) continue;

            foreach ($routeurs as $r) {
                if (!$this->ipDansReseau($r['ip'], (string) ($net['address'] ?? ''))) continue;

                $dns = array_values(array_filter(array_map('trim', explode(',', (string) ($net['dns-server'] ?? ''))), fn ($d) => $d !== ''));
                if (($dns[0] ?? '') !== $r['ip']) {
                    $nouveau = array_values(array_unique(array_merge([$r['ip']], array_filter($dns, fn ($d) => $d !== $r['ip']))));
                    $this->queryWithId('/ip/dhcp-server/network/set', $net['.id'], ['dns-server' => implode(',', $nouveau)]);
                    $modifies++;
                }
                break;
            }
        }

        return $modifies > 0 ? "DNS du DHCP mis à jour sur {$modifies} réseau(x)." : 'DNS du DHCP déjà correct.';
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
                    $this->queryWithId('/ip/hotspot/ip-binding/remove', $l['.id']);
                }
            }
        }

        $this->retirerHotes($mac);
    }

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

    public function viderCacheDns(): void
    {
        try {
            $this->query('/ip/dns/cache/flush');
        } catch (\Throwable) {
        }
    }
}