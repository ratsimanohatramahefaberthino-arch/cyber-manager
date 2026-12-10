<?php

namespace App\Http\Controllers;

use App\Models\CyberSetting;
use App\Models\PortailParametre;
use App\Models\Session;
use App\Services\MikroTikService;
use App\Services\MikroTikStatusService;
use App\Services\PortailConfig;
use App\Services\ReseauService;
use App\Services\TarifService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class PortailController extends Controller
{
    private const MESSAGES = [
        'required'        => 'Le champ « :attribute » est obligatoire.',
        'regex'           => 'Le champ « :attribute » n\'a pas un format valide.',
        'in'              => 'Le choix « :attribute » n\'est pas valide.',
        'integer'         => '« :attribute » doit être un nombre entier.',
        'between.numeric' => '« :attribute » doit être compris entre :min et :max.',
        'max.string'      => '« :attribute » est trop long (:max caractères au plus).',
        'max.file'        => 'Le logo est trop lourd (2 Mo au plus).',
        'image'           => 'Le logo doit être une image.',
        'mimes'           => 'Le logo doit être un fichier PNG, JPG ou WebP.',
        'uploaded'        => 'Le logo n\'a pas pu être envoyé.',
        'ipv4'            => '« :attribute » doit être une adresse IPv4 valide (ex : 192.168.1.10).',
    ];

    private const ATTRIBUTS = [
        'titre'               => 'Titre',
        'titre_taille'        => 'Taille du titre',
        'message'             => 'Message de bienvenue',
        'police'              => 'Police',
        'fond_type'           => 'Type de fond',
        'bouton_rayon'        => 'Arrondi du bouton',
        'footer_texte'        => 'Texte sous le bouton',
        'annonce_texte'       => 'Texte de l\'annonce',
        'logo'                => 'Logo',
        'titre_couleur'       => 'Couleur du titre',
        'message_couleur'     => 'Couleur du message',
        'fond_couleur_1'      => 'Fond principal',
        'fond_couleur_2'      => 'Halo du fond',
        'carte_couleur'       => 'Fond de la carte',
        'carte_texte'         => 'Texte de la carte',
        'bouton_fond'         => 'Fond du bouton',
        'bouton_texte'        => 'Texte du bouton',
        'accent_couleur'      => 'Couleur d\'accent',
        'annonce_fond'        => 'Fond de la bannière',
        'annonce_texte_color' => 'Texte de la bannière',
        'portail_domaine'     => 'Nom de la page',
        'portail_ip_serveur'  => 'Adresse de ce PC',
        'mikrotik_host'       => 'Adresse du routeur',
        'mikrotik_port'       => 'Port du routeur',
        'mikrotik_user'       => 'Utilisateur du routeur',
        'mikrotik_password'   => 'Mot de passe du routeur',
    ];

    private const CLES_CACHE_ROUTEUR = ['mikrotik.statut', 'wifi_sync_etat_routeur', 'wifi_sync_derniere_tentative'];

    public function __construct(
        private MikroTikService $mikroTik,
        private TarifService $tarifService,
        private MikroTikStatusService $statutRouteur,
    ) {}

    public static function parametresParDefaut(): array
    {
        return PortailConfig::defauts();
    }

    // ------------------------------------------------------------------
    // Petits utilitaires « jamais d'erreur 500 » (Règle 3)
    // ------------------------------------------------------------------

    private function reglage(string $cle, ?string $defaut = null): ?string
    {
        try {
            return CyberSetting::reseau($cle, $defaut);
        } catch (\Throwable) {
            return $defaut;
        }
    }

    private function oublierCachesRouteur(): void
    {
        foreach (self::CLES_CACHE_ROUTEUR as $cle) {
            try {
                Cache::forget($cle);
            } catch (\Throwable) {
            }
        }
    }

    private function statutRouteurSecurise(): array
    {
        try {
            return $this->statutRouteur->obtenir();
        } catch (\Throwable $e) {
            return [
                'configure' => filled($this->reglage('mikrotik_host')),
                'connecte'  => false,
                'identity'  => null,
                'version'   => null,
                'erreur'    => mb_substr($e->getMessage(), 0, 200),
                'verifie_a' => now()->toIso8601String(),
            ];
        }
    }

    // ------------------------------------------------------------------
    // Détection
    // ------------------------------------------------------------------

    /**
     * Détecte l'adresse IP du MikroTik sur toutes les cartes réseau physiques.
     * Les candidats viennent des passerelles réelles et des sous-réseaux réels (masque réel : classe A, B ou C).
     */
    public function detecterRouteur(): JsonResponse
    {
        try {
            $portApi    = (int) ($this->reglage('mikrotik_port') ?: 8728);
            $interfaces = ReseauService::interfaces();
            $candidats  = ReseauService::candidatsPasserelles();

            $trouve        = null;
            $ipServeurFace = null;

            foreach ($candidats as $ipCandidat) {
                if (ReseauService::testerPort($ipCandidat, $portApi, 0.4)) {
                    $trouve        = $ipCandidat;
                    $ipServeurFace = ReseauService::ipFaisantFaceA($trouve, $portApi, 0.5);
                    break;
                }
            }

            if (!$ipServeurFace) {
                $ipServeurFace = ReseauService::ipPrincipale();
            }

            return response()->json([
                'succes'          => (bool) $trouve,
                'passerelle'      => $trouve,
                'ip_serveur'      => $ipServeurFace,
                'port_api_ouvert' => (bool) $trouve,
                'interfaces'      => $interfaces,
                'message'         => $trouve
                    ? "Routeur MikroTik détecté à l'adresse {$trouve} (port API {$portApi} ouvert). Saisissez ensuite l'utilisateur et le mot de passe."
                    : "Aucun routeur MikroTik trouvé avec le port {$portApi} ouvert sur vos cartes réseau actives ("
                        . count($candidats) . ' adresse(s) testée(s)).',
            ], 200, [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            return response()->json([
                'succes'     => false,
                'passerelle' => null,
                'message'    => 'Erreur de détection réseau : ' . $e->getMessage(),
                'interfaces' => [],
            ], 200);
        }
    }

    // ------------------------------------------------------------------
    // Administration
    // ------------------------------------------------------------------

    public function adminIndex(Request $request)
    {
        $config     = PortailConfig::charger();
        $port       = (int) ($request->getPort() ?: 80);
        $ip         = $this->ipServeur(new MikroTikService());
        $domaine    = ReseauService::domaineLocal();
        $suffixe    = ($port !== 80 ? ':' . $port : '') . '/portail';
        $interfaces = ReseauService::interfaces();

        $tarif = null;
        try {
            $tarif = $this->tarifService->tarifWifi();
        } catch (\Throwable) {
        }

        return view('portail.admin', [
            'config'        => $config,
            'polices'       => PortailConfig::POLICES,
            'logoUrl'       => $config['logo'] ? Storage::url($config['logo']) : '',
            'port'          => $port,
            'domaine'       => $domaine,
            'ipServeur'     => $ip,
            'ipManuelle'    => $this->reglage('portail_ip_serveur'),
            'interfaces'    => $interfaces,
            'urlIp'         => $ip ? 'http://' . $ip . $suffixe : null,
            'urlNom'        => $domaine ? 'http://' . $domaine . $suffixe : null,
            'tarifTexte'    => $tarif ? "{$tarif->montant_par_minute} Ar/min · minimum {$tarif->montant_minimum} Ar" : null,
            'routeur'       => $this->statutRouteurSecurise(),
            'routeurConfig' => [
                'host'                => $this->reglage('mikrotik_host'),
                'port'                => $this->reglage('mikrotik_port'),
                'user'                => $this->reglage('mikrotik_user'),
                'mot_de_passe_defini' => filled($this->reglage('mikrotik_password')),
            ],
            'sync'          => $this->etatSynchro($ip),
        ]);
    }

    public function adminSave(Request $request)
    {
        return $this->traiter($request, $request->boolean('diffuser'), false);
    }

    /** Bouton « Réinitialiser et redémarrer le HotSpot » : enregistre, diffuse ET relance le HotSpot. */
    public function configurerRouteur(Request $request)
    {
        return $this->traiter($request, true, true);
    }

    public function adminResetDefaults()
    {
        $defauts = PortailConfig::defauts();
        unset($defauts['logo']);
        PortailConfig::enregistrer($defauts);

        return redirect()->route('portail.admin')
            ->with('onglet', 'design')
            ->with('success', 'Textes et couleurs remis comme à l\'origine.');
    }

    private function traiter(Request $request, bool $diffuser, bool $redemarrer)
    {
        $d = $request->validate($this->regles(), self::MESSAGES, self::ATTRIBUTS);

        $valeurs = [];
        foreach (PortailConfig::CHAMPS as $cle) {
            $valeurs[$cle] = $d[$cle] ?? ($cle === 'annonce_active' ? '0' : '');
        }

        $ancienLogo  = PortailParametre::get('logo');
        $nouveauLogo = $ancienLogo;
        if ($request->hasFile('logo')) {
            $nouveauLogo = $request->file('logo')->store('portail', 'public');
        } elseif ($request->boolean('supprimer_logo')) {
            $nouveauLogo = null;
        }
        $valeurs['logo'] = $nouveauLogo;

        PortailConfig::enregistrer($valeurs);

        if ($ancienLogo && $ancienLogo !== $nouveauLogo) {
            Storage::disk('public')->delete($ancienLogo);
        }

        $domaineSaisi = strtolower(trim((string) ($d['portail_domaine'] ?? '')));
        if ($domaineSaisi !== '') {
            CyberSetting::setReseau('portail_domaine', $domaineSaisi);
        }
        CyberSetting::setReseau('portail_ip_serveur', filled($d['portail_ip_serveur'] ?? null) ? $d['portail_ip_serveur'] : null);
        try { \App\Services\HostsService::assurer(ReseauService::domaineLocal()); } catch (\Throwable) {}

        $routeurModifie = false;
        if ($request->boolean('efface_routeur')) {
            foreach (['mikrotik_host', 'mikrotik_port', 'mikrotik_user', 'mikrotik_password'] as $k) {
                CyberSetting::setReseau($k, null);
            }
            $routeurModifie = true;
        } else {
            foreach (['mikrotik_host', 'mikrotik_port', 'mikrotik_user', 'mikrotik_password'] as $k) {
                if (filled($d[$k] ?? null)) {
                    CyberSetting::setReseau($k, (string) $d[$k]);
                    $routeurModifie = true;
                }
            }
        }

        if ($routeurModifie) {
            $this->oublierCachesRouteur();
        }

        $retour = redirect()->route('portail.admin')->with('onglet', $d['onglet'] ?? 'general');

        if (!$diffuser) {
            return $retour->with('success', 'Réglages enregistrés avec succès.');
        }

        $portServeur = (int) ($request->getPort() ?: 80);
        $ipServeur   = $this->ipServeur(new MikroTikService());

        $res = $this->synchroniserRouteurComplet($ipServeur, $portServeur, ReseauService::domaineLocal(), $redemarrer);

        if (!$res['ok']) {
            return $retour->with('error', 'Réglages enregistrés, mais PAS appliqués au routeur. ' . $res['message']);
        }

        $message = 'Réglages enregistrés. ' . $res['message'];
        if (!empty($res['avertissements'])) {
            $message .= ' Attention : ' . implode(' | ', $res['avertissements']);
        }

        return $retour->with('success', $message);
    }

    /**
     * Synchronisation complète avec le routeur. Le résultat est celui des étapes RÉELLES :
     * un seul échec critique (connexion refusée, redirection non écrite…) rend le résultat négatif.
     *
     * @return array{ok:bool, message:string, avertissements:string[]}
     */
    private function synchroniserRouteurComplet(?string $ipServeur, int $port, string $domaine, bool $redemarrer): array
    {
        $mt = new MikroTikService(['timeout' => 8.0]);

        if (!$mt->estConfigure()) {
            return ['ok' => true, 'message' => 'Aucun routeur configuré : rien à diffuser.', 'avertissements' => []];
        }

        try {
            $res = $mt->appliquerPortailComplet($ipServeur, $port, $domaine, $redemarrer);
        } catch (\Throwable $e) {
            Log::error('PortailController::synchroniserRouteurComplet : ' . $e->getMessage());
            $res = [
                'ok'             => false,
                'message'        => $e->getMessage(),
                'etapes'         => [['nom' => 'Synchronisation', 'ok' => false, 'critique' => true, 'detail' => $e->getMessage()]],
                'avertissements' => [],
            ];
        }

        try {
            CyberSetting::setReseau('portail_sync_ok', $res['ok'] ? '1' : '0');
            CyberSetting::setReseau('portail_sync_at', now()->toIso8601String());
            CyberSetting::setReseau('portail_sync_message', $res['message']);
            CyberSetting::setReseau('portail_sync_detail', json_encode($res['etapes'] ?? [], JSON_UNESCAPED_UNICODE));
            if ($res['ok']) {
                CyberSetting::setReseau('portail_ip_synchronisee', $ipServeur);
            }
        } catch (\Throwable) {
        }

        if (!$res['ok']) {
            Log::warning('Synchronisation routeur échouée : ' . $res['message']);
        }

        $this->oublierCachesRouteur();

        return [
            'ok'             => $res['ok'],
            'message'        => $res['message'],
            'avertissements' => $res['avertissements'] ?? [],
        ];
    }

    private function regles(): array
    {
        $hex = ['required', 'regex:/^#[0-9a-fA-F]{6}$/'];

        return [
            'titre'               => 'required|string|max:120',
            'titre_taille'        => 'required|integer|between:18,36',
            'message'             => 'required|string|max:300',
            'police'              => ['required', Rule::in(array_keys(PortailConfig::POLICES))],
            'fond_type'           => 'required|in:gradient,solid',
            'bouton_rayon'        => 'required|integer|between:0,99',
            'titre_couleur'       => $hex,
            'message_couleur'     => $hex,
            'fond_couleur_1'      => $hex,
            'fond_couleur_2'      => $hex,
            'carte_couleur'       => $hex,
            'carte_texte'         => $hex,
            'bouton_fond'         => $hex,
            'bouton_texte'        => $hex,
            'accent_couleur'      => $hex,
            'annonce_fond'        => $hex,
            'annonce_texte_color' => $hex,
            'annonce_active'      => 'nullable|in:0,1',
            'annonce_texte'       => 'nullable|string|max:150',
            'footer_texte'        => 'nullable|string|max:200',
            'logo'                => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048',

            'portail_domaine'     => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/i'],
            'portail_ip_serveur'  => ['nullable', 'ipv4'],
            'mikrotik_host'       => ['nullable', 'ipv4'],
            'mikrotik_port'       => 'nullable|integer|between:1,65535',
            'mikrotik_user'       => 'nullable|string|max:64',
            'mikrotik_password'   => 'nullable|string|max:128',
            'efface_routeur'      => 'nullable|boolean',
            'onglet'              => 'nullable|in:general,design,reseau',
        ];
    }

    private function etatSynchro(?string $ipActuelle): array
    {
        $date = null;
        try {
            $at   = $this->reglage('portail_sync_at');
            $date = $at ? Carbon::parse($at) : null;
        } catch (\Throwable) {
        }

        $ipSync = $this->reglage('portail_ip_synchronisee');

        $etapes = [];
        $brut   = $this->reglage('portail_sync_detail');
        if ($brut) {
            $decode = json_decode($brut, true);
            $etapes = is_array($decode) ? $decode : [];
        }

        return [
            'jamais'          => $date === null,
            'ok'              => $this->reglage('portail_sync_ok') === '1',
            'il_y_a'          => $date?->locale('fr')->diffForHumans(),
            'message'         => $this->reglage('portail_sync_message'),
            'etapes'          => $etapes,
            'ip_synchronisee' => $ipSync,
            'ip_changee'      => ($ipSync && $ipActuelle && $ipSync !== $ipActuelle),
        ];
    }

    private function ipServeur(MikroTikService $mt): ?string
    {
        $manuelle = $this->reglage('portail_ip_serveur');
        if ($manuelle && ReseauService::valide($manuelle)) {
            return $manuelle;
        }

        try {
            $ip = $mt->detecterIpLocaleVersRouteur();
            if ($ip && ReseauService::valide($ip)) {
                return $ip;
            }
        } catch (\Throwable) {
        }

        return ReseauService::ipPrincipale();
    }

    // ------------------------------------------------------------------
    // Pages publiques du portail (clients)
    // ------------------------------------------------------------------

    private function macValide(?string $mac): ?string
    {
        if (!$mac) return null;
        $mac = strtoupper(str_replace('-', ':', trim($mac)));
        return preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac) ? $mac : null;
    }

    private function traduireErreur(?string $brut): ?string
    {
        if (!$brut) return null;
        return match (true) {
            (bool) preg_match('/invalid (username|password)/i', $brut) => 'Identifiant ou mot de passe incorrect.',
            (bool) preg_match('/(uptime|time) limit/i', $brut)         => 'Le temps accordé à ce ticket est épuisé.',
            (bool) preg_match('/(bytes|data|traffic) limit/i', $brut)  => 'Le quota de données de ce ticket est épuisé.',
            (bool) preg_match('/already|simultaneous|active/i', $brut) => 'Ce compte est déjà utilisé sur un autre appareil.',
            (bool) preg_match('/disabled/i', $brut)                    => 'Ce compte est désactivé. Veuillez voir la caisse.',
            default => 'Connexion refusée. Vérifiez vos identifiants.',
        };
    }

    private function lienLoginAutorise(string $url): bool
    {
        $p = parse_url($url);
        if (!$p || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
            return false;
        }

        $hote = $p['host'];

        if (filter_var($hote, FILTER_VALIDATE_IP)) {
            return !filter_var($hote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        // Nom local : sans point, en .local / .lan, ou le nom d'accès choisi par le gérant
        return !str_contains($hote, '.')
            || (bool) preg_match('/\.(local|lan)$/i', $hote)
            || strcasecmp($hote, ReseauService::domaineLocal()) === 0;
    }

    public function login(Request $request)
    {
        $hote     = $this->reglage('mikrotik_host');
        $loginUrl = $hote ? "http://{$hote}/login" : url('/portail');
        $lien     = $request->query('link-login-only');

        if (is_string($lien) && $this->lienLoginAutorise($lien)) {
            $loginUrl = $lien;
        }

        $mac = $this->macValide($request->query('mac'));
        $dst = url(route('portail.dashboard', array_filter(['mac' => $mac]), false));

        $tarif = null;
        try {
            $tarif = $this->tarifService->tarifWifi();
        } catch (\Throwable) {
        }
        $config = PortailConfig::charger();

        return response()->view('portail.login', [
            'config'        => $config,
            'logo'          => $config['logo'] ? Storage::url($config['logo']) : null,
            'login_url'     => $loginUrl,
            'dst'           => $dst,
            'erreur'        => $this->traduireErreur($request->query('error')),
            'tarif_minute'  => $tarif?->montant_par_minute,
            'tarif_minimum' => $tarif?->montant_minimum,
        ])->header('Cache-Control', 'no-store, max-age=0');
    }

    public function dashboard(Request $request)
    {
        $mac = $this->macValide($request->query('mac'));

        $tarif = null;
        try {
            $tarif = $this->tarifService->tarifWifi();
        } catch (\Throwable) {
        }
        $config = PortailConfig::charger();

        return response()->view('portail.dashboard', [
            'mac'           => $mac,
            'mikrotik_ip'   => $this->reglage('mikrotik_host'),
            'config'        => $config,
            'logo'          => $config['logo'] ? Storage::url($config['logo']) : null,
            'tarif_minute'  => $tarif?->montant_par_minute ?? 20,
            'tarif_minimum' => $tarif?->montant_minimum ?? 300,
        ])->header('Cache-Control', 'no-store, max-age=0');
    }

    public function apiStats(Request $request): JsonResponse
    {
        $macNorm = $this->macValide($request->query('mac'));
        $ip = $request->ip();

        $session = Session::query()
            ->where('type_session', 'wifi')
            ->where(function ($q) use ($macNorm, $ip) {
                if ($macNorm) {
                    $q->where('client_mac', $macNorm);
                } else {
                    $q->where('client_ip', $ip);
                }
            })
            ->orderByDesc('id')
            ->first();

        $tarif   = $session?->tarif ?: $this->tarifService->tarifWifi();
        $parMin  = max(1, (int) ($tarif->montant_par_minute ?? 20));
        $minimum = (int) ($tarif->montant_minimum ?? 300);

        if (!$session) {
            try {
                $filtre = $macNorm ? ['mac-address' => $macNorm] : ['address' => $ip];
                $active = Cache::remember("mt_active_{$macNorm}_{$ip}", 2, function () use ($filtre) {
                    return $this->mikroTik->queryFiltered('/ip/hotspot/active/print', $filtre)[0] ?? null;
                });

                if (!$active) {
                    return response()->json(['connected' => false, 'terminee' => false])->header('Cache-Control', 'no-store');
                }

                $sec     = $this->parseUptime($active['uptime'] ?? '0s');
                $min     = intdiv($sec, 60);
                $montant = $tarif ? $this->tarifService->montantPourMinutes($min, $tarif) : max($min * $parMin, $minimum);

                return response()->json([
                    'connected'        => true,
                    'en_pause'         => false,
                    'terminee'         => false,
                    'uptime'           => $sec,
                    'bytes_down'       => (int) ($active['bytes-out'] ?? 0),
                    'bytes_up'         => (int) ($active['bytes-in'] ?? 0),
                    'montant'          => $montant,
                    'minimum_applique' => ($min * $parMin) < $minimum,
                    'tarif_minute'     => $parMin,
                    'tarif_minimum'    => $minimum,
                ])->header('Cache-Control', 'no-store');
            } catch (\Throwable) {
                return response()->json(['error' => 'Routeur injoignable'], 503)->header('Cache-Control', 'no-store');
            }
        }

        $secondes = $session->secondesConsommees();
        $minutes  = intdiv($secondes, 60);
        $montant  = $tarif ? $this->tarifService->montantPourMinutes($minutes, $tarif) : max($minutes * $parMin, $minimum);

        return response()->json([
            'connected'        => $session->estConnecte(),
            'en_pause'         => $session->estEnPause() || $session->estDeconnecte(),
            'terminee'         => $session->estTermine(),
            'uptime'           => $secondes,
            'bytes_down'       => (int) $session->volume_entree,
            'bytes_up'         => (int) $session->volume_sortie,
            'montant'          => $montant,
            'minimum_applique' => $minimum > 0 && ($minutes * $parMin) < $minimum,
            'tarif_minute'     => $parMin,
            'tarif_minimum'    => $minimum,
        ])->header('Cache-Control', 'no-store');
    }

    private function parseUptime(string $uptime): int
    {
        $t = 0;
        if (preg_match('/(\d+)w/', $uptime, $m)) $t += (int) $m[1] * 604800;
        if (preg_match('/(\d+)d/', $uptime, $m)) $t += (int) $m[1] * 86400;
        if (preg_match('/(\d+)h/', $uptime, $m)) $t += (int) $m[1] * 3600;
        if (preg_match('/(\d+)m(?!s)/', $uptime, $m)) $t += (int) $m[1] * 60;
        if (preg_match('/(\d+)s/', $uptime, $m)) $t += (int) $m[1];
        return $t;
    }
}