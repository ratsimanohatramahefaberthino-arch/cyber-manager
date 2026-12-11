<?php

namespace App\Services;

use App\Models\CyberSetting;
use App\Services\MikroTik\MikrotikConnection;
use Illuminate\Support\Str;
use RuntimeException;

class MikroTikService
{
    public const COMMENTAIRE_WG      = 'Cyber Manager - Portail Captif';
    public const COMMENTAIRE_DNS     = 'Portail Captif (Auto)';
    public const COMMENTAIRE_SERVEUR = 'Cyber Manager - Serveur';
    private const TAILLE_MAX_REDIRECTION = 3900;

    private ?MikrotikConnection $connection = null;
    private bool $loggedIn = false;
    private int $profondeurSession = 0;
    private bool $verifierVerrou = true;
    private bool $ignorerConflitProprietaire = false;
    private array $config;

    public function __construct(array $config = [])
    {
        $this->verifierVerrou             = (bool) ($config['verifier_verrou'] ?? true);
        $this->ignorerConflitProprietaire = (bool) ($config['ignorer_conflit_proprietaire'] ?? false);

        // Source UNIQUE : les réglages en base de données (ou surcharges explicites passées à l'instance).
        // Aucun repli vers .env / config('mikrotik.host') pour les identifiants du routeur (Règle 1 & 3).
        $hostFourni = array_key_exists('host', $config) && $config['host'] !== null;
        $portFourni = array_key_exists('port', $config) && $config['port'] !== null && $config['port'] !== '';
        $userFourni = array_key_exists('user', $config) && $config['user'] !== null && $config['user'] !== '';
        $passFourni = array_key_exists('password', $config) && $config['password'] !== null;
        $sslFourni  = array_key_exists('ssl', $config) && $config['ssl'] !== null;

        $this->config = [
            'host'     => $hostFourni ? trim((string) $config['host']) : self::reglage('mikrotik_host'),
            'port'     => (int) ($portFourni ? $config['port'] : (self::reglage('mikrotik_port') ?: 8728)),
            'user'     => (string) ($userFourni ? $config['user'] : (self::reglage('mikrotik_user') ?: 'admin')),
            'password' => (string) ($passFourni ? $config['password'] : (self::reglage('mikrotik_password', '') ?? '')),
            'ssl'      => $sslFourni ? (bool) $config['ssl'] : (self::reglage('mikrotik_ssl') === '1'),
            'timeout'  => (float) ($config['timeout'] ?? 5.0),
        ];
    }

    /** Fabrique unique officielle pour toute l'application. */
    public static function depuisBase(array $overrides = []): self
    {
        return new self($overrides);
    }

    /** Instance d'inspection en lecture seule (assistant de liaison / vérification d'identité). */
    public static function sansVerrou(array $config): self
    {
        $config['verifier_verrou']             = false;
        $config['ignorer_conflit_proprietaire'] = true;

        return new self($config);
    }

    private static function reglage(string $cle, ?string $defaut = null): ?string
    {
        try {
            return CyberSetting::reseau($cle, $defaut);
        } catch (\Throwable) {
            return $defaut;
        }
    }

    public function estConfigure(): bool
    {
        return filled($this->config['host'] ?? null);
    }

    /** Informations non sensibles sur la cible utilisée (diagnostic / commandes). */
    public function resumeCible(): array
    {
        return [
            'configure' => $this->estConfigure(),
            'host'      => $this->config['host'] ?: null,
            'port'      => (int) $this->config['port'],
            'user'      => (string) $this->config['user'],
            'ssl'       => (bool) $this->config['ssl'],
        ];
    }

    // -----------------------------------------------------------------
    // Identité du serveur Cyber Manager & Anti-conflit multi-serveurs (Règle 4)
    // -----------------------------------------------------------------

    /** Identifiant unique et persistant de CETTE installation serveur. */
    public static function serveurId(): string
    {
        $id = trim((string) self::reglage('serveur_id', ''));
        if ($id !== '') {
            return $id;
        }

        $id = (string) Str::uuid();
        try {
            CyberSetting::setReseau('serveur_id', $id);
        } catch (\Throwable) {
        }

        return $id;
    }

    /** Marqueur court (8 caractères alphanumériques) inscrit dans les commentaires du routeur. */
    public static function tagServeur(?string $serveurId = null): string
    {
        $brut = $serveurId ?? self::serveurId();
        $tag  = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $brut));

        return substr($tag, 0, 8) ?: 'cm000001';
    }

    /** @return array{conflit:bool, mon_tag:string, autre_tag:?string} */
    public static function etatConflitServeur(): array
    {
        return [
            'conflit'   => self::reglage('portail_conflit_serveur') === '1',
            'mon_tag'   => self::tagServeur(),
            'autre_tag' => self::reglage('portail_autre_serveur'),
        ];
    }

    /**
     * Vérifie si un autre serveur Cyber Manager pilote déjà ce routeur via le marqueur [srv:xxxxxxxx].
     * Si $revendiquer = true (action explicite du gérant), ce serveur reprend officiellement le contrôle.
     *
     * @return array{ok:bool, conflit:bool, mon_tag:string, autre_tag:?string, message:string}
     */
    public function verifierProprietaireRouteur(bool $revendiquer = false): array
    {
        $this->exigerVerrouIdentite(ignorerConflit: true);

        $monTag = self::tagServeur();

        return $this->enSession(function () use ($monTag, $revendiquer) {
            $autresTags = [];
            $collecter  = function (?string $comment) use ($monTag, &$autresTags): void {
                if (!$comment) {
                    return;
                }
                if (preg_match('/\[srv:([a-z0-9]{4,16})\]/i', $comment, $m)) {
                    $tag = strtolower($m[1]);
                    if ($tag !== $monTag && !in_array($tag, $autresTags, true)) {
                        $autresTags[] = $tag;
                    }
                }
            };

            $dnsEntries = [];
            try {
                $dnsEntries = $this->query('/ip/dns/static/print');
                foreach ($dnsEntries as $dns) {
                    $c = (string) ($dns['comment'] ?? '');
                    if (str_contains($c, self::COMMENTAIRE_DNS) || str_starts_with($c, 'Cyber Manager')) {
                        $collecter($c);
                    }
                }
            } catch (\Throwable) {
            }

            $wgEntries = [];
            try {
                $wgEntries = $this->query('/ip/hotspot/walled-garden/ip/print');
                foreach ($wgEntries as $wg) {
                    $c = (string) ($wg['comment'] ?? '');
                    if (str_starts_with($c, self::COMMENTAIRE_WG)) {
                        $collecter($c);
                    }
                }
            } catch (\Throwable) {
            }

            if ($autresTags !== [] && !$revendiquer) {
                $autre = $autresTags[0];
                CyberSetting::setReseau('portail_conflit_serveur', '1');
                CyberSetting::setReseau('portail_autre_serveur', $autre);

                return [
                    'ok'        => false,
                    'conflit'   => true,
                    'mon_tag'   => $monTag,
                    'autre_tag' => $autre,
                    'message'   => "Conflit de serveurs : un autre serveur Cyber Manager ({$autre}) pilote déjà ce routeur. Cliquez sur « Prendre le contrôle » si ce PC est désormais le serveur principal.",
                ];
            }

            if ($revendiquer) {
                foreach ($wgEntries as $wg) {
                    $c = (string) ($wg['comment'] ?? '');
                    if (isset($wg['.id']) && str_starts_with($c, self::COMMENTAIRE_WG)) {
                        $nouveau = self::COMMENTAIRE_WG . ' [srv:' . $monTag . ']';
                        if ($c !== $nouveau) {
                            $this->queryWithId('/ip/hotspot/walled-garden/ip/set', $wg['.id'], ['comment' => $nouveau]);
                        }
                    }
                }
                foreach ($dnsEntries as $dns) {
                    $c = (string) ($dns['comment'] ?? '');
                    if (isset($dns['.id']) && str_starts_with($c, self::COMMENTAIRE_DNS)) {
                        $nouveau = self::COMMENTAIRE_DNS . ' [srv:' . $monTag . ']';
                        if ($c !== $nouveau) {
                            $this->queryWithId('/ip/dns/static/set', $dns['.id'], ['comment' => $nouveau]);
                        }
                    }
                }
            }

            CyberSetting::setReseau('portail_conflit_serveur', '0');
            CyberSetting::setReseau('portail_autre_serveur', null);

            return [
                'ok'        => true,
                'conflit'   => false,
                'mon_tag'   => $monTag,
                'autre_tag' => null,
                'message'   => "Ce serveur ({$monTag}) est propriétaire actif du routeur.",
            ];
        });
    }

    // -----------------------------------------------------------------
    // Verrou d'identité matériel
    // -----------------------------------------------------------------

    /**
     * @return array{actif:bool, serial:?string, software_id:?string, identity:?string, model:?string, verifie_le:?string}
     */
    public static function identiteVerrouillee(): array
    {
        $actif      = self::reglage('mikrotik_verrou_actif') === '1';
        $serial     = self::reglage('mikrotik_serial');
        $softwareId = self::reglage('mikrotik_software_id');
        $identity   = self::reglage('mikrotik_identity');
        $model      = self::reglage('mikrotik_model');
        $verifieLe  = self::reglage('mikrotik_verrouille_at');

        $aUneEmpreinte = filled($serial) || filled($softwareId) || filled($identity);

        return [
            'actif'       => $actif && $aUneEmpreinte,
            'serial'      => $serial,
            'software_id' => $softwareId,
            'identity'    => $identity,
            'model'       => $model,
            'verifie_le'  => $verifieLe,
        ];
    }

    public static function verrouillerIdentite(array $identite): void
    {
        $serial     = trim((string) ($identite['serial'] ?? ''));
        $softwareId = trim((string) ($identite['software_id'] ?? ''));
        $identity   = trim((string) ($identite['identity'] ?? ''));
        $model      = trim((string) ($identite['model'] ?? $identite['board_name'] ?? ''));

        if ($serial === '' && $softwareId === '' && $identity === '') {
            throw new RuntimeException('Impossible de verrouiller ce routeur : aucune empreinte matérielle lisible.');
        }

        CyberSetting::setReseau('mikrotik_verrou_actif', '1');
        CyberSetting::setReseau('mikrotik_serial', $serial !== '' ? $serial : null);
        CyberSetting::setReseau('mikrotik_software_id', $softwareId !== '' ? $softwareId : null);
        CyberSetting::setReseau('mikrotik_identity', $identity !== '' ? $identity : null);
        CyberSetting::setReseau('mikrotik_model', $model !== '' ? $model : null);
        CyberSetting::setReseau('mikrotik_verrouille_at', now()->toIso8601String());
    }

    public static function deverrouillerIdentite(): void
    {
        foreach ([
            'mikrotik_verrou_actif',
            'mikrotik_serial',
            'mikrotik_software_id',
            'mikrotik_identity',
            'mikrotik_model',
            'mikrotik_verrouille_at',
            'mikrotik_hotspot_url',
            'portail_conflit_serveur',
            'portail_autre_serveur',
        ] as $cle) {
            CyberSetting::setReseau($cle, null);
        }
    }

    public static function identiteCorrespond(array $verrou, array $actuelle): bool
    {
        if (empty($verrou['actif'])) {
            return true;
        }

        $vSerial = strtoupper(trim((string) ($verrou['serial'] ?? '')));
        $aSerial = strtoupper(trim((string) ($actuelle['serial'] ?? '')));
        if ($vSerial !== '') {
            if ($aSerial === '' || $aSerial !== $vSerial) {
                return false;
            }
        }

        $vSw = strtoupper(trim((string) ($verrou['software_id'] ?? '')));
        $aSw = strtoupper(trim((string) ($actuelle['software_id'] ?? '')));
        if ($vSw !== '') {
            if ($aSw === '' || $aSw !== $vSw) {
                return false;
            }
        }

        if ($vSerial === '' && $vSw === '') {
            $vId = trim((string) ($verrou['identity'] ?? ''));
            $aId = trim((string) ($actuelle['identity'] ?? ''));

            return $vId !== '' && $aId !== '' && strcasecmp($vId, $aId) === 0;
        }

        return true;
    }

    public static function formaterEmpreinte(array $info): string
    {
        $morceaux = [];
        if (!empty($info['identity'])) {
            $morceaux[] = (string) $info['identity'];
        }
        if (!empty($info['model']) || !empty($info['board_name'])) {
            $morceaux[] = (string) ($info['model'] ?: $info['board_name']);
        }
        if (!empty($info['serial'])) {
            $morceaux[] = 'S/N ' . $info['serial'];
        }
        if (!empty($info['software_id'])) {
            $morceaux[] = 'ID ' . $info['software_id'];
        }

        return implode(' · ', $morceaux) ?: 'Équipement MikroTik inconnu';
    }

    public static function messageConflitIdentite(array $verrou, array $actuelle, string $hote): string
    {
        return "Verrou d'identité : le routeur qui répond à {$hote} ("
            . self::formaterEmpreinte($actuelle)
            . ') ne correspond pas au routeur verrouillé ('
            . self::formaterEmpreinte($verrou)
            . '). Par sécurité, toute écriture est bloquée.';
    }

    private function exigerVerrouIdentite(bool $ignorerConflit = false): void
    {
        if (!$this->verifierVerrou) {
            return;
        }

        $verrou = self::identiteVerrouillee();
        if (!$verrou['actif']) {
            throw new RuntimeException(
                'Routeur non verrouillé : ouvrez Paramètres > Portail Captif > Réseau et cliquez sur « Tester et verrouiller ce routeur ».'
            );
        }

        if (!$ignorerConflit && !$this->ignorerConflitProprietaire) {
            $etat = self::etatConflitServeur();
            if ($etat['conflit']) {
                $autre = $etat['autre_tag'] ?: 'inconnu';
                throw new RuntimeException(
                    "Écriture suspendue : un autre serveur Cyber Manager ({$autre}) pilote ce routeur. Prenez le contrôle dans Paramètres > Portail Captif > Réseau."
                );
            }
        }
    }

    /**
     * Lit les identifiants matériels du routeur connecté (1 seule session TCP).
     *
     * @return array{identity:?string, serial:?string, software_id:?string, model:?string, version:?string, board_name:?string, uptime:?string}
     */
    public function lireIdentiteMaterielle(): array
    {
        return $this->enSession(function () {
            $this->login();

            return $this->lireIdentiteSurConnexionOuverte();
        });
    }

    private function lireIdentiteSurConnexionOuverte(): array
    {
        $identity = $this->extraireEnregistrements(
            $this->connection()->sendSentence(['/system/identity/print'])
        );

        $routerboard = [];
        try {
            $repRb = $this->connection()->sendSentence(['/system/routerboard/print']);
            if (!$this->replyHasTrap($repRb)) {
                $routerboard = $this->extraireEnregistrements($repRb);
            }
        } catch (\Throwable) {
        }

        $license = [];
        try {
            $repLic = $this->connection()->sendSentence(['/system/license/print']);
            if (!$this->replyHasTrap($repLic)) {
                $license = $this->extraireEnregistrements($repLic);
            }
        } catch (\Throwable) {
        }

        $resource = [];
        try {
            $repRes = $this->connection()->sendSentence(['/system/resource/print']);
            if (!$this->replyHasTrap($repRes)) {
                $resource = $this->extraireEnregistrements($repRes);
            }
        } catch (\Throwable) {
        }

        $serial = $routerboard[0]['serial-number'] ?? null;
        $model  = $routerboard[0]['model'] ?? ($resource[0]['board-name'] ?? null);

        return [
            'identity'    => isset($identity[0]['name']) ? trim((string) $identity[0]['name']) : null,
            'serial'      => $serial !== null && trim((string) $serial) !== '' ? trim((string) $serial) : null,
            'software_id' => isset($license[0]['software-id']) && trim((string) $license[0]['software-id']) !== ''
                ? trim((string) $license[0]['software-id'])
                : null,
            'model'       => $model !== null && trim((string) $model) !== '' ? trim((string) $model) : null,
            'version'     => $resource[0]['version']    ?? null,
            'board_name'  => $resource[0]['board-name'] ?? null,
            'uptime'      => $resource[0]['uptime']     ?? null,
        ];
    }

    private function extraireEnregistrements(array $reply): array
    {
        $records = [];
        foreach ($reply as $item) {
            if (($item['type'] ?? '') === '!re') {
                $records[] = $item['attributes'];
            }
        }

        return $records;
    }

    // -----------------------------------------------------------------
    // Connexion & protocole RouterOS
    // -----------------------------------------------------------------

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
     * Ouvre une session API et vérifie systématiquement le verrou d'identité matériel s'il est actif.
     */
    public function login(): void
    {
        if ($this->loggedIn) {
            return;
        }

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

        if ($this->verifierVerrou) {
            $verrou = self::identiteVerrouillee();
            if ($verrou['actif']) {
                $actuelle = $this->lireIdentiteSurConnexionOuverte();
                if (!self::identiteCorrespond($verrou, $actuelle)) {
                    $this->disconnect();
                    throw new RuntimeException(
                        self::messageConflitIdentite($verrou, $actuelle, (string) $this->config['host'])
                    );
                }
            }
        }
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
        return $this->lireIdentiteMaterielle();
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

        $records = $this->extraireEnregistrements($reply);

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
        $this->exigerVerrouIdentite();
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
        $this->exigerVerrouIdentite();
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
        $this->exigerVerrouIdentite();
        $mac  = strtoupper(str_replace('-', ':', trim($mac)));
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
        $this->exigerVerrouIdentite();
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
        $this->exigerVerrouIdentite();
        $mac      = strtoupper(str_replace('-', ':', trim($mac)));
        $retirees = $this->retirerSessionsActives(['mac-address' => $mac]);
        if ($username) $retirees += $this->retirerSessionsActives(['user' => $username]);

        try {
            foreach ($this->queryFiltered('/ip/hotspot/cookie/print', ['mac-address' => $mac]) as $cookie) {
                if (isset($cookie['.id'])) $this->queryWithId('/ip/hotspot/cookie/remove', $cookie['.id']);
            }
        } catch (\Throwable) {
        }

        return $retirees > 0;
    }

    public function setHotspotUserDisabled(string $username, bool $disabled): bool
    {
        $this->exigerVerrouIdentite();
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

    public function macLocaleVersRouteur(): ?string
    {
        $ipLocale = $this->detecterIpLocaleVersRouteur();

        return ReseauService::macPourIp($ipLocale);
    }

    /**
     * Garantit que ce PC serveur est autorisé (bypassed) dans le HotSpot du routeur lié,
     * sans écraser une règle manuelle déjà fonctionnelle.
     *
     * @return array{ok:bool, statut:string, mac:?string, message:string}
     */
    public function assurerBypassServeur(?string $mac = null): array
    {
        $this->exigerVerrouIdentite();

        $mac = ReseauService::normaliserMac($mac ?: $this->macLocaleVersRouteur());
        if ($mac === null) {
            return [
                'ok'      => false,
                'statut'  => 'mac_introuvable',
                'mac'     => null,
                'message' => 'Adresse MAC locale de ce serveur introuvable (bypass HotSpot non vérifié).',
            ];
        }

        return $this->enSession(function () use ($mac) {
            $hotspots = $this->query('/ip/hotspot/print');
            if ($hotspots === []) {
                return [
                    'ok'      => true,
                    'statut'  => 'sans_hotspot',
                    'mac'     => $mac,
                    'message' => "Aucun serveur HotSpot actif sur le routeur (MAC {$mac} non bloquée).",
                ];
            }

            $liens = $this->queryFiltered('/ip/hotspot/ip-binding/print', ['mac-address' => $mac]);

            foreach ($liens as $l) {
                $estBypass = ($l['type'] ?? '') === 'bypassed';
                $estActif  = ($l['disabled'] ?? 'false') !== 'true';
                if ($estBypass && $estActif) {
                    return [
                        'ok'      => true,
                        'statut'  => 'deja_autorise',
                        'mac'     => $mac,
                        'message' => "Serveur déjà autorisé dans le HotSpot (MAC {$mac}).",
                    ];
                }
            }

            $reutilise = false;
            foreach ($liens as $l) {
                if (!isset($l['.id'])) continue;
                $comment = (string) ($l['comment'] ?? '');
                if (str_starts_with($comment, 'Cyber Manager')) {
                    $this->queryWithId('/ip/hotspot/ip-binding/set', $l['.id'], [
                        'type'     => 'bypassed',
                        'disabled' => 'no',
                        'comment'  => self::COMMENTAIRE_SERVEUR,
                    ]);
                    $reutilise = true;
                    break;
                }
            }

            if (!$reutilise) {
                $this->query('/ip/hotspot/ip-binding/add', [
                    'mac-address' => $mac,
                    'type'        => 'bypassed',
                    'comment'     => self::COMMENTAIRE_SERVEUR,
                ]);
            }

            $this->retirerHotes($mac);

            return [
                'ok'      => true,
                'statut'  => $reutilise ? 'reactive' : 'ajoute',
                'mac'     => $mac,
                'message' => "Serveur ajouté automatiquement en bypass HotSpot (MAC {$mac}).",
            ];
        });
    }

    /**
     * Résout les vrais dossiers « html-directory » utilisés par les serveurs HotSpot actifs.
     *
     * @return string[]
     */
    public function resoudreDossiersHtmlHotspot(): array
    {
        $serveurs = $this->query('/ip/hotspot/print');
        $actifs   = array_values(array_filter(
            $serveurs,
            fn (array $s) => ($s['disabled'] ?? 'false') !== 'true'
        ));
        $cibles   = $actifs !== [] ? $actifs : $serveurs;

        $nomsProfils = [];
        foreach ($cibles as $hs) {
            if (!empty($hs['profile'])) {
                $nomsProfils[] = (string) $hs['profile'];
            }
        }
        $nomsProfils = array_values(array_unique($nomsProfils));

        $profils     = $this->query('/ip/hotspot/profile/print');
        $profilsById = [];
        foreach ($profils as $p) {
            if (!empty($p['name'])) {
                $profilsById[(string) $p['name']] = $p;
            }
        }

        $dossiers = [];
        foreach ($nomsProfils as $nom) {
            $dir = trim((string) ($profilsById[$nom]['html-directory'] ?? ''), '/');
            if ($dir !== '') {
                $dossiers[] = $dir;
            }
        }

        if ($dossiers === [] && isset($profilsById['default']['html-directory'])) {
            $dir = trim((string) $profilsById['default']['html-directory'], '/');
            if ($dir !== '') {
                $dossiers[] = $dir;
            }
        }

        if ($dossiers === []) {
            foreach ($profils as $p) {
                $dir = trim((string) ($p['html-directory'] ?? ''), '/');
                if ($dir !== '') {
                    $dossiers[] = $dir;
                    break;
                }
            }
        }

        return array_values(array_unique($dossiers !== [] ? $dossiers : ['flash/hotspot']));
    }

    /**
     * Résout l'URL de soumission réelle du portail HotSpot et la mémorise en base.
     */
    public function actualiserUrlLoginHotspot(): ?string
    {
        try {
            return $this->enSession(function () {
                $serveurs = $this->query('/ip/hotspot/print');
                $actifs   = array_values(array_filter(
                    $serveurs,
                    fn (array $s) => ($s['disabled'] ?? 'false') !== 'true'
                ));
                $hs = $actifs[0] ?? $serveurs[0] ?? null;

                $hote = null;
                if ($hs !== null) {
                    $nomProfil = (string) ($hs['profile'] ?? '');
                    if ($nomProfil !== '') {
                        foreach ($this->queryFiltered('/ip/hotspot/profile/print', ['name' => $nomProfil]) as $p) {
                            $dnsName = trim((string) ($p['dns-name'] ?? ''));
                            if ($dnsName !== '') {
                                $hote = $dnsName;
                                break;
                            }
                            $hsAddress = trim((string) ($p['hotspot-address'] ?? ''));
                            if ($hsAddress !== '' && $hsAddress !== '0.0.0.0') {
                                $hote = $hsAddress;
                                break;
                            }
                        }
                    }

                    if ($hote === null && !empty($hs['interface'])) {
                        $iface = (string) $hs['interface'];
                        foreach ($this->query('/ip/address/print') as $adr) {
                            if (($adr['disabled'] ?? 'false') === 'true') continue;
                            if (($adr['interface'] ?? '') !== $iface) continue;
                            $ip = explode('/', (string) ($adr['address'] ?? ''))[0] ?? '';
                            if (ReseauService::valide($ip)) {
                                $hote = $ip;
                                break;
                            }
                        }
                    }
                }

                $hote ??= ($this->config['host'] ?: null);
                if (!$hote) {
                    return null;
                }

                $url = "http://{$hote}/login";
                CyberSetting::setReseau('mikrotik_hotspot_url', $url);

                return $url;
            });
        } catch (\Throwable) {
            return null;
        }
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
     * @return array{ok:bool, message:string, etapes:array<int,array{nom:string,ok:bool,critique:bool,detail:string}>, avertissements:string[]}
     */
    public function appliquerPortailComplet(?string $ipServeur, int $port, string $domaine, bool $redemarrerHotspot = false, bool $revendiquerPropriete = true): array
    {
        if (!$this->estConfigure()) {
            return ['ok' => true, 'message' => 'Aucun routeur configuré : rien à envoyer.', 'etapes' => [], 'avertissements' => []];
        }

        $this->exigerVerrouIdentite(ignorerConflit: $revendiquerPropriete);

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

        $this->enSession(function () use ($executer, $ipServeur, $ipValide, $port, $domaine, $redemarrerHotspot, $revendiquerPropriete) {
            $connecte = $executer('Connexion au routeur', true, function () {
                $i = $this->testConnection();

                return trim(($i['identity'] ?? 'routeur') . ' · RouterOS ' . ($i['version'] ?? '?'));
            });

            if (!$connecte) {
                return;
            }

            $proprioOk = $executer('Propriété du serveur', true, function () use ($revendiquerPropriete) {
                $p = $this->verifierProprietaireRouteur($revendiquerPropriete);
                if (!$p['ok']) {
                    throw new RuntimeException($p['message']);
                }

                return $p['message'];
            });

            if (!$proprioOk) {
                return;
            }

            $executer('Autorisation de ce serveur (bypass HotSpot)', false, function () {
                $b = $this->assurerBypassServeur();

                return $b['message'];
            });

            $executer('Nettoyage des anciennes règles', false, function () {
                $this->nettoyerReglesObsoletesPortail();

                return 'Anciennes règles Cyber Manager nettoyées (règles manuelles conservées).';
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

                return "Serveur {$ipServeur} autorisé avant connexion (port {$port}).";
            });

            if ($domaine !== '') {
                $executer('Nom d\'accès local', false, function () use ($domaine, $ipServeur) {
                    $this->configurerDnsLocal($domaine, (string) $ipServeur);

                    return "{$domaine} → {$ipServeur}";
                });
            }

            $executer('DNS du DHCP', false, fn () => $this->verifierEtAjusterDhcpDns());

            $executer('Redirection HotSpot', true, function () use ($ipServeur, $port) {
                $base    = 'http://' . $ipServeur . ($port !== 80 ? ':' . $port : '');
                $suffixe = ($port !== 80 ? ':' . $port : '') . '/portail';

                return $this->installerRedirectionHotspotOuErreur("http://{$ipServeur}{$suffixe}", [$base]);
            });

            $this->actualiserUrlLoginHotspot();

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

    /**
     * Nettoie uniquement les entrées créées automatiquement par Cyber Manager ou en link-local 169.254.x.
     * Ne supprime jamais de règles manuelles du gérant.
     */
    public function nettoyerReglesObsoletesPortail(): void
    {
        $this->exigerVerrouIdentite();

        foreach ($this->query('/ip/dns/static/print') as $dns) {
            $comment = (string) ($dns['comment'] ?? '');
            $address = (string) ($dns['address'] ?? '');
            $estAuto = str_starts_with($comment, self::COMMENTAIRE_DNS)
                || str_starts_with($comment, 'Cyber Manager')
                || str_starts_with($address, '169.254.');
            if ($estAuto && isset($dns['.id'])) {
                $this->queryWithId('/ip/dns/static/remove', $dns['.id']);
            }
        }

        foreach ($this->query('/ip/hotspot/walled-garden/ip/print') as $wg) {
            $comment    = (string) ($wg['comment'] ?? '');
            $dstAddress = (string) ($wg['dst-address'] ?? '');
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

    /** N'autorise QUE l'IP serveur faisant face au routeur (jamais toutes les cartes du PC). */
    public function configurerWalledGarden(string $ip, string $port = '80'): void
    {
        $this->exigerVerrouIdentite();
        $ips = ReseauService::valide($ip) ? [$ip] : [];
        $this->synchroniserWalledGarden($ips, $port);
    }

    public function synchroniserWalledGarden(array $ips, string $port): void
    {
        $this->exigerVerrouIdentite();
        $ips             = array_values(array_unique(array_filter(array_map('strval', $ips))));
        $commentaireCible = self::COMMENTAIRE_WG . ' [srv:' . self::tagServeur() . ']';

        $presentes = [];
        foreach ($this->query('/ip/hotspot/walled-garden/ip/print') as $wg) {
            $comment = (string) ($wg['comment'] ?? '');
            if ($comment !== self::COMMENTAIRE_WG && !str_starts_with($comment, self::COMMENTAIRE_WG . ' [')) {
                continue;
            }

            $dst   = (string) ($wg['dst-address'] ?? '');
            $cle   = $dst . ':' . ($wg['dst-port'] ?? '');
            $garde = in_array($dst, $ips, true)
                && (string) ($wg['dst-port'] ?? '') === $port
                && !isset($presentes[$cle]);

            if ($garde) {
                $presentes[$cle] = true;
                if ($comment !== $commentaireCible && isset($wg['.id'])) {
                    $this->queryWithId('/ip/hotspot/walled-garden/ip/set', $wg['.id'], [
                        'comment' => $commentaireCible,
                    ]);
                }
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
                'comment'     => $commentaireCible,
            ]);
        }
    }

    public function installerRedirectionHotspot(string $urlPortail, array $bases = []): bool
    {
        try {
            $this->installerRedirectionHotspotOuErreur($urlPortail, $bases);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function installerRedirectionHotspotOuErreur(string $urlPortail, array $bases = []): string
    {
        $this->exigerVerrouIdentite();

        $p      = parse_url($urlPortail);
        $chemin = (isset($p['path']) && $p['path'] !== '') ? $p['path'] : '/portail';

        if ($bases === []) {
            $hote = (string) ($p['host'] ?? '');
            if ($hote === '') {
                throw new RuntimeException('Adresse du portail invalide : ' . $urlPortail);
            }

            $port  = (int) ($p['port'] ?? 80);
            $bases = [($p['scheme'] ?? 'http') . '://' . $hote . ($port !== 80 ? ':' . $port : '')];
        }

        $bases = array_values(array_unique(array_filter(array_map('strval', $bases))));
        if ($bases === []) {
            throw new RuntimeException('Aucune URL cible valide pour login.html.');
        }

        $contenu = $this->construirePageConnexion($bases, $chemin);
        while (strlen($contenu) > self::TAILLE_MAX_REDIRECTION && count($bases) > 1) {
            array_pop($bases);
            $contenu = $this->construirePageConnexion($bases, $chemin);
        }
        if (strlen($contenu) > self::TAILLE_MAX_REDIRECTION) {
            throw new RuntimeException('Page de redirection trop volumineuse pour le routeur.');
        }

        $dossiers     = $this->resoudreDossiersHtmlHotspot();
        $cheminsEcrits = [];

        foreach ($dossiers as $htmlDir) {
            $cheminFichier = trim($htmlDir, '/') . '/login.html';
            $fichiers      = $this->queryFiltered('/file/print', ['name' => $cheminFichier]);

            if (!empty($fichiers) && isset($fichiers[0]['.id'])) {
                if (($fichiers[0]['contents'] ?? null) !== $contenu) {
                    $this->queryWithId('/file/set', $fichiers[0]['.id'], ['contents' => $contenu]);
                }
            } else {
                $this->query('/file/add', ['name' => $cheminFichier, 'contents' => $contenu]);
            }

            $cheminsEcrits[] = $cheminFichier;
        }

        return implode(', ', $cheminsEcrits) . ' ciblé(s) (' . implode(', ', $bases) . ').';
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

    public function verifierEtAjusterDhcpDns(): string
    {
        $this->exigerVerrouIdentite();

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
        $this->exigerVerrouIdentite();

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
        } catch (\Throwable) {
        }
    }

    public function autoriserMac(string $mac, string $commentaire): void
    {
        $this->exigerVerrouIdentite();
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
        $this->exigerVerrouIdentite();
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
        $this->exigerVerrouIdentite();
        $existantes     = $this->queryFiltered('/ip/dns/static/print', ['name' => $domaine]);
        $commentaireDns = self::COMMENTAIRE_DNS . ' [srv:' . self::tagServeur() . ']';

        if (!empty($existantes)) {
            $id = $existantes[0]['.id'];
            if (($existantes[0]['address'] ?? '') !== $ip || ($existantes[0]['comment'] ?? '') !== $commentaireDns) {
                $this->queryWithId('/ip/dns/static/set', $id, [
                    'address' => $ip,
                    'comment' => $commentaireDns,
                ]);
            }
        } else {
            $this->query('/ip/dns/static/add', [
                'name'    => $domaine,
                'address' => $ip,
                'comment' => $commentaireDns,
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