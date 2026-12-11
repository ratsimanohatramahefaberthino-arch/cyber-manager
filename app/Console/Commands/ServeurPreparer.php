<?php

namespace App\Console\Commands;

use App\Services\Moteur\ChoixPorts;
use App\Services\Moteur\EtatMoteur;
use App\Services\Moteur\GenerateurCaddyfile;
use App\Services\Moteur\Processus;
use App\Services\ParametresMoteur;
use App\Services\ParametresResilience;
use App\Services\ReseauService;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Prépare le moteur d'exécution autonome (Caddy + pool php-cgi).
 * Optimisé pour un démarrage rapide : vérifie php-cgi, extensions, autoload et OPcache
 * en un seul test combiné, et active OPcache sur les workers dès que php_opcache.dll est présent.
 */
class ServeurPreparer extends Command
{
    private const EXTENSIONS_REQUISES = ['pdo_sqlite', 'curl', 'mbstring', 'sockets', 'fileinfo', 'openssl', 'zip'];

    private const PHP_MINIMUM = '8.2.0';

    private const FCGI_MAX_REQUESTS   = '500';
    private const UPLOAD_MAX_FILESIZE = '12M';
    private const POST_MAX_SIZE       = '14M';

    protected $signature = 'serveur:preparer
        {--json : Resultat au format JSON (pour le service Windows)}
        {--simuler : Calcule et teste tout, sans rien ecrire}
        {--http-port= : Impose le port HTTP (echoue s il est occupe)}
        {--workers= : Impose le nombre de processus php-cgi (2 a 8)}';

    protected $description = 'Prépare le moteur autonome : ports libres, Caddyfile validé, ports.json';

    public function handle(EtatMoteur $etat, ChoixPorts $ports, GenerateurCaddyfile $generateur): int
    {
        $simuler = (bool) $this->option('simuler');

        $bilan = [
            'ok'                   => false,
            'simulation'           => $simuler,
            'erreurs'              => [],
            'avertissements'       => [],
            'tests'                => [],
            'etat'                 => null,
            'modifie'              => null,
            'caddyfile_modifie'    => null,
            'sauvegarde_caddyfile' => null,
        ];

        try {
            $httpImpose    = $this->optionEntiere('http-port', 1, 65535);
            $workersImpose = $this->optionEntiere('workers', ChoixPorts::WORKERS_MIN, ChoixPorts::WORKERS_MAX);
        } catch (RuntimeException $e) {
            $bilan['erreurs'][] = $e->getMessage();

            return $this->terminer($bilan);
        }

        $caddy          = $etat->cheminCaddy();
        $phpCgi         = $etat->cheminPhpCgi();
        $racinePublique = realpath(public_path()) ?: public_path();

        $caddyPresent = is_file($caddy);
        $phpPresent   = is_file($phpCgi);

        if (!$caddyPresent) {
            $bilan['erreurs'][] = "caddy.exe introuvable : {$caddy}";
        }
        if (!$phpPresent) {
            $bilan['erreurs'][] = "php-cgi.exe introuvable : {$phpCgi}";
        }
        if (!is_file($racinePublique . DIRECTORY_SEPARATOR . 'index.php')) {
            $bilan['erreurs'][] = "public/index.php introuvable dans : {$racinePublique}";
        }

        if ($caddyPresent) {
            $this->testerCaddy($caddy, $bilan);
        }

        $opcacheDejaActif = false;
        if ($phpPresent) {
            $opcacheDejaActif = $this->testerPhpCgiCombine($phpCgi, $bilan);
        }

        $interfaces = ReseauService::interfaces(rafraichir: true);
        if ($interfaces === []) {
            $bilan['avertissements'][] = 'Aucune carte réseau détectée : le serveur écoutera quand même sur toutes les interfaces.';
        }

        $precedent = $etat->lire();

        try {
            $http = $ports->choisirHttp(
                ParametresMoteur::portHttpPrefere(),
                ParametresMoteur::portsHttpRepli(),
                $precedent['http_port'] ?? null,
                $httpImpose
            );

            $nombre  = $workersImpose ?? $ports->nombreWorkers(ParametresMoteur::workersAuto(), ParametresMoteur::workersNombre());
            $fastcgi = $ports->choisirFastcgi($nombre, [$http['port']], $precedent['fastcgi_ports'] ?? []);
        } catch (\Throwable $e) {
            $bilan['erreurs'][] = $e->getMessage();

            return $this->terminer($bilan);
        }

        if ($http['origine'] === 'systeme') {
            $bilan['avertissements'][] = "Aucun port habituel n'était libre : le système a choisi {$http['port']}. Les postes suivront grâce à la découverte automatique.";
        } elseif ($http['origine'] === 'repli') {
            $bilan['avertissements'][] = "Le port préféré est occupé : le port {$http['port']} sera utilisé. Les postes suivront grâce à la découverte automatique.";
        }

        $ips = [];
        foreach ($interfaces as $c) {
            if (!empty($c['ip'])) {
                $ips[] = $c['ip'];
            }
        }
        $ips = array_values(array_unique($ips));

        $contenu = null;
        if ($caddyPresent) {
            $contenu = $this->choisirCaddyfile($generateur, $caddy, $http['port'], $fastcgi, $racinePublique, $etat, $simuler, $bilan);
        }

        if ($bilan['erreurs'] === [] && $contenu !== null) {
            $nouveau = $this->construireEtat($etat, $http, $fastcgi, $ips, $caddy, $phpCgi, $racinePublique, $contenu, $opcacheDejaActif);

            $bilan['modifie'] = $precedent === null || $this->sansHorodatage($precedent) !== $this->sansHorodatage($nouveau);
            $bilan['etat']    = $nouveau;

            if (!$simuler) {
                try {
                    $etat->assurerDossiers();
                    $resultat = $generateur->installer($contenu, $etat->fichierCaddyfile());
                    $bilan['caddyfile_modifie']    = $resultat['modifie'];
                    $bilan['sauvegarde_caddyfile'] = $resultat['sauvegarde'];
                    $etat->ecrire($nouveau);
                } catch (\Throwable $e) {
                    $bilan['erreurs'][] = 'Écriture impossible : ' . $e->getMessage();
                }
            }
        }

        return $this->terminer($bilan);
    }

    private function choisirCaddyfile(GenerateurCaddyfile $generateur, string $caddy, int $portHttp, array $fastcgi, string $racine, EtatMoteur $etat, bool $simuler, array &$bilan): ?string
    {
        $journalReel       = $etat->dossierLogs() . DIRECTORY_SEPARATOR . 'caddy.log';
        $journalValidation = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cyber-manager-validation-caddy.log';
        $derniereErreur    = '';

        foreach ([true, false] as $robuste) {
            try {
                $contenu  = $generateur->generer($portHttp, $fastcgi, $racine, $journalReel, $robuste);
                $aValider = $simuler
                    ? $generateur->generer($portHttp, $fastcgi, $racine, $journalValidation, $robuste)
                    : $contenu;
            } catch (\Throwable $e) {
                $bilan['erreurs'][] = 'Caddyfile impossible à générer : ' . $e->getMessage();

                return null;
            }

            $validation = $generateur->valider($aValider, $caddy);
            if ($simuler) {
                @unlink($journalValidation);
            }

            if ($validation['valide']) {
                $bilan['tests']['caddyfile'] = ['ok' => true, 'profil' => $robuste ? 'robuste' : 'minimal'];
                if (!$robuste) {
                    $bilan['avertissements'][] = 'Caddy a refusé les options de réessai : profil minimal utilisé (' . $derniereErreur . ').';
                }

                return $contenu;
            }

            $derniereErreur = $validation['message'];
        }

        $bilan['tests']['caddyfile'] = ['ok' => false];
        $bilan['erreurs'][]          = 'Le Caddyfile est refusé par Caddy : ' . $derniereErreur;

        return null;
    }

    private function testerCaddy(string $caddy, array &$bilan): void
    {
        $r = Processus::executer([$caddy, 'version'], 15);

        if ($r['code'] !== 0) {
            $bilan['tests']['caddy'] = ['ok' => false];
            $bilan['erreurs'][]      = 'caddy.exe ne démarre pas : ' . $this->extrait($r);

            return;
        }

        $bilan['tests']['caddy'] = ['ok' => true, 'version' => trim(strtok($r['sortie'], "\n") ?: '')];
    }

    /**
     * Exécute un seul test combiné sur php-cgi.exe (version, extensions, autoload, limites d'envoi, OPcache)
     * afin de réduire fortement le temps de démarrage du serveur.
     *
     * @return bool vrai si OPcache est déjà actif dans php.ini
     */
    private function testerPhpCgiCombine(string $phpCgi, array &$bilan): bool
    {
        $autoload = base_path('vendor' . DIRECTORY_SEPARATOR . 'autoload.php');
        $script   = tempnam(sys_get_temp_dir(), 'cmchk');

        if ($script === false) {
            $bilan['erreurs'][] = 'Impossible de créer le script de contrôle PHP temporaire.';

            return false;
        }

        $codePhp = <<<'PHP'
<?php
$autoload = __AUTOLOAD__;
$req = __REQ__;
$manquantes = [];
foreach ($req as $ext) {
    if (!extension_loaded($ext)) {
        $manquantes[] = $ext;
    }
}
$bootOk = false;
if (is_file($autoload)) {
    require $autoload;
    $bootOk = true;
}
echo 'CM_JSON:' . json_encode([
    'version'    => PHP_VERSION,
    'sapi'       => PHP_SAPI,
    'zts'        => (bool) PHP_ZTS,
    'opcache'    => extension_loaded('Zend OPcache') && (bool) ini_get('opcache.enable'),
    'manquantes' => $manquantes,
    'boot'       => $bootOk,
    'upload'     => ini_get('upload_max_filesize'),
    'post'       => ini_get('post_max_size'),
]);
PHP;

        $contenuScript = str_replace(
            ['__AUTOLOAD__', '__REQ__'],
            [var_export($autoload, true), var_export(self::EXTENSIONS_REQUISES, true)],
            $codePhp
        );

        try {
            file_put_contents($script, $contenuScript);
            $r = Processus::executer([
                $phpCgi,
                '-q',
                '-d', 'display_startup_errors=On',
                '-d', 'display_errors=stderr',
                ...$this->optionsPhpBase(),
                $script,
            ], 30);
        } finally {
            @unlink($script);
        }

        $tout = $r['erreur'] . "\n" . $r['sortie'];
        if (str_contains($tout, 'Unable to load dynamic library')) {
            $bilan['tests']['php_cgi']    = ['ok' => false];
            $bilan['tests']['extensions'] = ['ok' => false, 'manquantes' => []];
            $bilan['erreurs'][]           = 'Une extension PHP du bundle ne se charge pas : ' . $this->extrait($r);

            return false;
        }

        if ($r['code'] !== 0 || !preg_match('/CM_JSON:(\{.+\})/', $r['sortie'], $m)) {
            $bilan['tests']['php_cgi'] = ['ok' => false];
            $bilan['erreurs'][]        = 'php-cgi.exe ne démarre pas correctement : ' . $this->extrait($r);

            return false;
        }

        $info = json_decode($m[1], true) ?: [];
        $ver  = (string) ($info['version'] ?? '0.0.0');

        $bilan['tests']['php_cgi'] = ['ok' => true, 'version' => "PHP {$ver} ({$info['sapi']})"];

        if (version_compare($ver, self::PHP_MINIMUM, '<')) {
            $bilan['erreurs'][] = "PHP {$ver} est trop ancien : Laravel 12 demande PHP " . self::PHP_MINIMUM . ' ou plus.';
        }
        if (!str_contains((string) ($info['sapi'] ?? ''), 'cgi')) {
            $bilan['avertissements'][] = "Ce programme ne semble pas être un php-cgi : {$info['sapi']}";
        }
        if (!empty($info['zts'])) {
            $bilan['avertissements'][] = 'Ce PHP n\'est pas une version « NTS » (Non Thread Safe) : c\'est la version recommandée pour FastCGI.';
        }

        $manquantes = (array) ($info['manquantes'] ?? []);
        $bilan['tests']['extensions'] = ['ok' => $manquantes === [], 'manquantes' => $manquantes];
        if ($manquantes !== []) {
            $bilan['erreurs'][] = 'Extensions PHP manquantes dans php-cgi : ' . implode(', ', $manquantes) . ' (à ajouter dans installer\php.ini.modele).';
        }

        $bootOk = !empty($info['boot']);
        $bilan['tests']['demarrage_laravel'] = ['ok' => $bootOk];
        if (!$bootOk) {
            $bilan['erreurs'][] = 'Laravel ne démarre pas avec ce php-cgi : vendor/autoload.php introuvable.';
        }

        $attendu = self::UPLOAD_MAX_FILESIZE . '|' . self::POST_MAX_SIZE;
        $obtenu  = ($info['upload'] ?? '') . '|' . ($info['post'] ?? '');
        $limOk   = $obtenu === $attendu;
        $bilan['tests']['limites_envoi'] = ['ok' => $limOk, 'valeurs' => $obtenu];
        if (!$limOk) {
            $bilan['avertissements'][] = "Les limites d'envoi de fichiers ne sont pas appliquées par php-cgi (obtenu « {$obtenu} », attendu « {$attendu} »).";
        }

        return !empty($info['opcache']);
    }

    private function optionsPhpBase(): array
    {
        return [
            '-d', 'upload_max_filesize=' . self::UPLOAD_MAX_FILESIZE,
            '-d', 'post_max_size=' . self::POST_MAX_SIZE,
            '-d', 'realpath_cache_size=4096K',
            '-d', 'realpath_cache_ttl=600',
        ];
    }

    private function commandeWorker(string $phpCgi, int $port, bool $opcacheDejaActif): array
    {
        $options = $this->optionsPhpBase();

        if (!$opcacheDejaActif) {
            $dll = dirname($phpCgi) . DIRECTORY_SEPARATOR . 'ext' . DIRECTORY_SEPARATOR . 'php_opcache.dll';
            if (is_file($dll)) {
                $options = array_merge($options, [
                    '-d', 'zend_extension=opcache',
                    '-d', 'opcache.enable=1',
                    '-d', 'opcache.memory_consumption=128',
                    '-d', 'opcache.interned_strings_buffer=16',
                    '-d', 'opcache.max_accelerated_files=10000',
                    '-d', 'opcache.validate_timestamps=1',
                    '-d', 'opcache.revalidate_freq=2',
                ]);
            }
        }

        return [$phpCgi, ...$options, '-b', '127.0.0.1:' . $port];
    }

    private function construireEtat(EtatMoteur $etat, array $http, array $fastcgi, array $interfaces, string $caddy, string $phpCgi, string $racinePublique, string $contenu, bool $opcacheDejaActif): array
    {
        $workers = [];
        foreach ($fastcgi as $port) {
            $workers[] = ['port' => $port, 'commande' => $this->commandeWorker($phpCgi, $port, $opcacheDejaActif)];
        }

        $udp  = ParametresResilience::portDecouverteUdp();
        $urls = [$this->url('127.0.0.1', $http['port'])];
        foreach ($interfaces as $ip) {
            $urls[] = $this->url($ip, $http['port']);
        }

        return [
            'version'          => EtatMoteur::VERSION,
            'genere_le'        => gmdate('Y-m-d\TH:i:s\Z'),
            'http_port'        => $http['port'],
            'http_origine'     => $http['origine'],
            'fastcgi_ports'    => $fastcgi,
            'workers'          => $workers,
            'env_workers'      => ['PHP_FCGI_MAX_REQUESTS' => self::FCGI_MAX_REQUESTS],
            'caddy'            => $caddy,
            'php_cgi'          => $phpCgi,
            'php_cli'          => $etat->cheminPhpCli(),
            'caddyfile'        => $etat->fichierCaddyfile(),
            'caddyfile_sha256' => hash('sha256', $contenu),
            'racine_publique'  => $racinePublique,
            'dossier_logs'     => $etat->dossierLogs(),
            'interfaces'       => $interfaces,
            'urls'             => $urls,
            'decouverte'       => [
                'udp_port'  => $udp,
                'http_port' => $http['port'],
                'arguments' => ['artisan', 'cyber:decouverte', '--http-port=' . $http['port'], '--udp-port=' . $udp],
            ],
        ];
    }

    private function sansHorodatage(array $etat): string
    {
        unset($etat['genere_le']);

        return (string) json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function url(string $hote, int $port): string
    {
        return 'http://' . $hote . ($port === 80 ? '' : ':' . $port);
    }

    private function terminer(array $bilan): int
    {
        $bilan['ok'] = $bilan['erreurs'] === [];

        if ($this->option('json')) {
            $this->line(json_encode($bilan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));

            return $bilan['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $this->line($bilan['simulation'] ? 'Préparation du moteur — SIMULATION (rien n\'est écrit)' : 'Préparation du moteur');

        foreach (['caddy' => 'Caddy', 'php_cgi' => 'php-cgi'] as $cle => $nom) {
            if (isset($bilan['tests'][$cle])) {
                $t = $bilan['tests'][$cle];
                $this->line(($t['ok'] ? '  ✓ ' : '  ✗ ') . $nom . (isset($t['version']) ? ' : ' . $t['version'] : ''));
            }
        }
        if (isset($bilan['tests']['extensions'])) {
            $this->line(($bilan['tests']['extensions']['ok'] ? '  ✓ ' : '  ✗ ') . 'Extensions PHP requises');
        }
        if (isset($bilan['tests']['demarrage_laravel'])) {
            $this->line(($bilan['tests']['demarrage_laravel']['ok'] ? '  ✓ ' : '  ✗ ') . 'Démarrage de Laravel avec php-cgi');
        }
        if (isset($bilan['tests']['caddyfile'])) {
            $t = $bilan['tests']['caddyfile'];
            $this->line(($t['ok'] ? '  ✓ ' : '  ✗ ') . 'Caddyfile validé par Caddy' . (isset($t['profil']) ? " (profil {$t['profil']})" : ''));
        }

        if ($bilan['etat'] !== null) {
            $e = $bilan['etat'];
            $this->newLine();
            $this->table(['Réglage', 'Valeur'], [
                ['Port HTTP', $e['http_port'] . ' (' . $e['http_origine'] . ')'],
                ['Workers FastCGI', count($e['fastcgi_ports']) . ' : ' . implode(', ', $e['fastcgi_ports'])],
                ['Adresses', implode("\n", $e['urls'])],
                ['Découverte UDP', (string) $e['decouverte']['udp_port']],
                ['Caddyfile', $e['caddyfile']],
                ['État', $this->option('simuler') ? 'non écrit (simulation)' : ($bilan['modifie'] ? 'mis à jour' : 'inchangé')],
            ]);
        }

        foreach ($bilan['avertissements'] as $a) {
            $this->warn("Attention : {$a}");
        }
        foreach ($bilan['erreurs'] as $erreur) {
            $this->error($erreur);
        }

        return $bilan['ok'] ? self::SUCCESS : self::FAILURE;
    }

    private function optionEntiere(string $nom, int $min, int $max): ?int
    {
        $valeur = $this->option($nom);
        if ($valeur === null || $valeur === '') {
            return null;
        }

        if (!ctype_digit((string) $valeur) || (int) $valeur < $min || (int) $valeur > $max) {
            throw new RuntimeException("--{$nom} doit être un entier entre {$min} et {$max}.");
        }

        return (int) $valeur;
    }

    private function extrait(array $r): string
    {
        if ($r['delai_depasse']) {
            return 'délai dépassé';
        }

        return mb_substr(trim($r['erreur'] !== '' ? $r['erreur'] : $r['sortie']), 0, 300);
    }
}