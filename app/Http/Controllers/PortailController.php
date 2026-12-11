<?php

namespace App\Http\Controllers;

use App\Models\CyberSetting;
use App\Models\PortailParametre;
use App\Models\Session;
use App\Services\MikroTikService;
use App\Services\MikroTikStatusService;
use App\Services\PortailConfig;
use App\Services\PortailSynchroniseur;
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

    private const CLES_CACHE_ROUTEUR = [
        'mikrotik.statut',
        'wifi_sync_etat_routeur',
        'wifi_sync_derniere_tentative',
    ];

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
                'configure'     => filled($this->reglage('mikrotik_host')),
                'connecte'      => false,
                'verrouille'    => MikroTikService::identiteVerrouillee()['actif'],
                'verrou_valide' => false,
                'identity'      => null,
                'version'       => null,
                'serial'        => null,
                'software_id'   => null,
                'model'         => null,
                'erreur'        => mb_substr($e->getMessage(), 0, 220),
                'verifie_a'     => now()->toIso8601String(),
            ];
        }
    }

    // ------------------------------------------------------------------
    // Détection non destructive, Verrouillage & Propriétaire (Règle 2 & 4)
    // ------------------------------------------------------------------

    public function detecterRouteur(Request $request): JsonResponse
    {
        try {
            $portSaisi   = (int) $request->query('port', 0);
            $portApi     = ($portSaisi >= 1 && $portSaisi <= 65535) ? $portSaisi : (int) ($this->reglage('mikrotik_port') ?: 8728);
            $hoteActuel  = $this->reglage('mikrotik_host');
            $interfaces  = ReseauService::interfaces();
            $candidats   = array_slice(ReseauService::candidatsRouteurs(), 0, 12);

            $routeurs    = [];
            $nbOuverts   = 0;
            $nbBloques   = 0;

            foreach ($candidats as $c) {
                $ip    = $c['ip'];
                $sonde = ReseauService::sonderTcp($ip, $portApi, 0.45);

                $ipLocale  = $sonde['ip_locale'] ?: $c['ip_locale'];
                $macLocale = ($ipLocale ? ReseauService::macPourIp($ipLocale) : null) ?: $c['mac_locale'];

                if ($sonde['ouvert']) {
                    $nbOuverts++;
                    $routeurs[] = [
                        'ip'          => $ip,
                        'port'        => $portApi,
                        'statut'      => 'api_ouvert',
                        'libelle'     => 'API MikroTik joignable',
                        'carte'       => $c['carte_nom'],
                        'ip_locale'   => $ipLocale,
                        'mac_locale'  => $macLocale,
                        'est_actuel'  => $hoteActuel === $ip,
                        'message'     => "Port API {$portApi} ouvert.",
                    ];
                    continue;
                }

                if ($sonde['statut'] === 'refuse') {
                    $estHotspot = ReseauService::sonderHotspotHttp($ip, 0.5);
                    if ($estHotspot) {
                        $nbBloques++;
                        $routeurs[] = [
                            'ip'         => $ip,
                            'port'       => $portApi,
                            'statut'     => 'hotspot_bloque',
                            'libelle'    => 'Bloqué par le HotSpot',
                            'carte'      => $c['carte_nom'],
                            'ip_locale'  => $ipLocale,
                            'mac_locale' => $macLocale,
                            'est_actuel' => $hoteActuel === $ip,
                            'message'    => "Le portail captif HotSpot de ce boîtier rejette l'accès API (port {$portApi}) depuis cette machine.",
                        ];
                    } elseif ($c['est_passerelle_reelle'] || $c['source'] === 'enregistre') {
                        $routeurs[] = [
                            'ip'         => $ip,
                            'port'       => $portApi,
                            'statut'     => 'api_ferme',
                            'libelle'    => 'Port API fermé',
                            'carte'      => $c['carte_nom'],
                            'ip_locale'  => $ipLocale,
                            'mac_locale' => $macLocale,
                            'est_actuel' => $hoteActuel === $ip,
                            'message'    => "Boîtier joignable mais le service API (port {$portApi}) est désactivé ou restreint dans IP > Services.",
                        ];
                    }
                    continue;
                }

                if ($c['est_passerelle_reelle'] || $c['source'] === 'enregistre') {
                    $routeurs[] = [
                        'ip'         => $ip,
                        'port'       => $portApi,
                        'statut'     => 'injoignable',
                        'libelle'    => 'Sans réponse',
                        'carte'      => $c['carte_nom'],
                        'ip_locale'  => $ipLocale,
                        'mac_locale' => $macLocale,
                        'est_actuel' => $hoteActuel === $ip,
                        'message'    => "Aucune réponse sur le port {$portApi} (équipement éteint, autre marque ou pare-feu silencieux).",
                    ];
                }
            }

            $ordre = ['api_ouvert' => 1, 'hotspot_bloque' => 2, 'api_ferme' => 3, 'injoignable' => 4];
            usort($routeurs, fn (array $a, array $b) => ($ordre[$a['statut']] ?? 9) <=> ($ordre[$b['statut']] ?? 9));

            $premierOuvert = null;
            foreach ($routeurs as $r) {
                if ($r['statut'] === 'api_ouvert') {
                    $premierOuvert = $r;
                    break;
                }
            }

            if ($nbOuverts > 1) {
                $message = "{$nbOuverts} équipements répondent sur le port API {$portApi}. Choisissez explicitement votre routeur ci-dessous puis cliquez sur « Tester et verrouiller ce routeur ».";
            } elseif ($nbOuverts === 1) {
                $message = "1 routeur MikroTik prêt détecté ({$premierOuvert['ip']}). Sélectionnez-le ci-dessous, vérifiez les identifiants puis cliquez sur « Tester et verrouiller ce routeur ».";
            } elseif ($nbBloques > 0) {
                $message = "Routeur détecté mais bloqué par son propre HotSpot : autorisez la MAC de ce serveur (ou connectez-le une fois au Wi-Fi du routeur) puis relancez le scan.";
            } else {
                $message = "Aucun routeur MikroTik joignable sur le port {$portApi} (" . count($candidats) . ' adresse(s) testée(s)).';
            }

            return response()->json([
                'succes'          => $nbOuverts > 0,
                'nb_ouverts'      => $nbOuverts,
                'nb_bloques'      => $nbBloques,
                'passerelle'      => $premierOuvert['ip'] ?? null,
                'ip_serveur'      => $premierOuvert['ip_locale'] ?? ReseauService::ipPrincipale(),
                'port_api_ouvert' => $nbOuverts > 0,
                'routeurs'        => $routeurs,
                'interfaces'      => $interfaces,
                'message'         => $message,
            ], 200, [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            return response()->json([
                'succes'     => false,
                'nb_ouverts' => 0,
                'nb_bloques' => 0,
                'passerelle' => null,
                'routeurs'   => [],
                'interfaces' => [],
                'message'    => 'Erreur de détection réseau : ' . $e->getMessage(),
            ], 200);
        }
    }

    public function verrouillerRouteur(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mikrotik_host'                => ['required', 'ipv4'],
            'mikrotik_port'                => ['nullable', 'integer', 'between:1,65535'],
            'mikrotik_user'                => ['nullable', 'string', 'max:64'],
            'mikrotik_password'            => ['nullable', 'string', 'max:128'],
            'mikrotik_password_vide'       => ['nullable', 'boolean'],
            'confirmer_changement_routeur' => ['nullable', 'boolean'],
        ], self::MESSAGES, self::ATTRIBUTS);

        $host     = trim((string) $data['mikrotik_host']);
        $port     = (int) ($data['mikrotik_port'] ?? ($this->reglage('mikrotik_port') ?: 8728));
        $user     = trim((string) ($data['mikrotik_user'] ?? ($this->reglage('mikrotik_user') ?: 'admin'))) ?: 'admin';
        $viderMdp = $request->boolean('mikrotik_password_vide');

        if ($viderMdp) {
            $password = '';
        } elseif (filled($data['mikrotik_password'] ?? null)) {
            $password = (string) $data['mikrotik_password'];
        } else {
            $password = (string) ($this->reglage('mikrotik_password', '') ?? '');
        }

        try {
            $sonde    = MikroTikService::sansVerrou([
                'host'     => $host,
                'port'     => $port,
                'user'     => $user,
                'password' => $password,
                'timeout'  => 5.0,
            ]);
            $identite = $sonde->lireIdentiteMaterielle();
        } catch (\Throwable $e) {
            return response()->json([
                'ok'      => false,
                'message' => 'Connexion au routeur impossible : ' . $e->getMessage(),
            ], 422);
        }

        $verrouActuel = MikroTikService::identiteVerrouillee();
        if ($verrouActuel['actif']
            && !MikroTikService::identiteCorrespond($verrouActuel, $identite)
            && !$request->boolean('confirmer_changement_routeur')) {
            return response()->json([
                'ok'               => false,
                'conflit_identite' => true,
                'message'          => MikroTikService::messageConflitIdentite($verrouActuel, $identite, $host),
                'detecte'          => $identite,
                'verrouille'       => $verrouActuel,
            ], 409);
        }

        CyberSetting::setReseau('mikrotik_host', $host);
        CyberSetting::setReseau('mikrotik_port', (string) $port);
        CyberSetting::setReseau('mikrotik_user', $user);
        if ($viderMdp || filled($data['mikrotik_password'] ?? null)) {
            CyberSetting::setReseau('mikrotik_password', $password);
        }

        MikroTikService::verrouillerIdentite($identite);
        $this->oublierCachesRouteur();

        $proprio = ['ok' => true, 'conflit' => false, 'mon_tag' => MikroTikService::tagServeur(), 'autre_tag' => null, 'message' => ''];
        $bypass  = ['ok' => false, 'statut' => 'non_verifie', 'mac' => null, 'message' => null];

        try {
            $mt      = MikroTikService::depuisBase(['timeout' => 5.0, 'ignorer_conflit_proprietaire' => true]);
            $proprio = $mt->verifierProprietaireRouteur(false);

            if ($proprio['ok']) {
                $bypass = $mt->assurerBypassServeur();
                $mt->actualiserUrlLoginHotspot();
            } else {
                $bypass = [
                    'ok'      => false,
                    'statut'  => 'conflit_serveur',
                    'mac'     => null,
                    'message' => $proprio['message'],
                ];
            }
        } catch (\Throwable $e) {
            $bypass = [
                'ok'      => false,
                'statut'  => 'erreur',
                'mac'     => null,
                'message' => 'Auto-bypass HotSpot non appliqué : ' . $e->getMessage(),
            ];
        }

        $verrou = MikroTikService::identiteVerrouillee();
        $msg    = 'Routeur vérifié et verrouillé : ' . MikroTikService::formaterEmpreinte($verrou) . '.';
        if (!empty($bypass['message'])) {
            $msg .= ' ' . $bypass['message'];
        }

        return response()->json([
            'ok'              => true,
            'message'         => $msg,
            'verrou'          => $verrou,
            'detecte'         => $identite,
            'bypass'          => $bypass,
            'conflit_serveur' => MikroTikService::etatConflitServeur(),
        ]);
    }

    /**
     * Action explicite du gérant : revendique la propriété de ce routeur pour ce serveur
     * (met à jour le marqueur [srv:xxxxxxxx] et relance la synchronisation complète).
     */
    public function prendreControleRouteur(): JsonResponse
    {
        $verrou = MikroTikService::identiteVerrouillee();
        if (!$verrou['actif']) {
            return response()->json([
                'ok'      => false,
                'message' => 'Verrouillez d\'abord le routeur avant d\'en prendre le contrôle.',
            ], 422);
        }

        try {
            $r = (new PortailSynchroniseur())->reconcilier(true);
            $this->oublierCachesRouteur();

            if (!$r['ok']) {
                return response()->json([
                    'ok'              => false,
                    'message'         => $r['message'],
                    'conflit_serveur' => MikroTikService::etatConflitServeur(),
                ], 422);
            }

            return response()->json([
                'ok'              => true,
                'message'         => 'Ce serveur est désormais le propriétaire actif du routeur. ' . $r['message'],
                'conflit_serveur' => MikroTikService::etatConflitServeur(),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok'              => false,
                'message'         => 'Prise de contrôle impossible : ' . $e->getMessage(),
                'conflit_serveur' => MikroTikService::etatConflitServeur(),
            ], 422);
        }
    }

    /** Déverrouille manuellement le routeur actuel pour autoriser un changement de matériel. */
    public function deverrouillerRouteur(Request $request)
    {
        MikroTikService::deverrouillerIdentite();
        $this->oublierCachesRouteur();

        $msg = 'Verrou d\'identité retiré. Vous pouvez maintenant lier et verrouiller un autre routeur.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok'              => true,
                'message'         => $msg,
                'verrou'          => MikroTikService::identiteVerrouillee(),
                'conflit_serveur' => MikroTikService::etatConflitServeur(),
            ]);
        }

        return redirect()->route('portail.admin')
            ->with('onglet', 'reseau')
            ->with('success', $msg);
    }

    // ------------------------------------------------------------------
    // Administration
    // ------------------------------------------------------------------

    public function adminIndex(Request $request)
    {
        $config     = PortailConfig::charger();
        $port       = (int) ($request->getPort() ?: 80);
        $mt         = MikroTikService::depuisBase(['timeout' => 3.0]);
        $ip         = $this->ipServeur($mt);
        $domaine    = ReseauService::domaineLocal();
        $suffixe    = ($port !== 80 ? ':' . $port : '') . '/portail';
        $interfaces = ReseauService::interfaces();

        $tarif = null;
        try {
            $tarif = $this->tarifService->tarifWifi();
        } catch (\Throwable) {
        }

        return view('portail.admin', [
            'config'         => $config,
            'polices'        => PortailConfig::POLICES,
            'logoUrl'        => $config['logo'] ? Storage::url($config['logo']) : '',
            'port'           => $port,
            'domaine'        => $domaine,
            'ipServeur'      => $ip,
            'ipManuelle'     => $this->reglage('portail_ip_serveur'),
            'interfaces'     => $interfaces,
            'urlIp'          => $ip ? 'http://' . $ip . $suffixe : null,
            'urlNom'         => $domaine ? 'http://' . $domaine . $suffixe : null,
            'tarifTexte'     => $tarif ? "{$tarif->montant_par_minute} Ar/min · minimum {$tarif->montant_minimum} Ar" : null,
            'routeur'        => $this->statutRouteurSecurise(),
            'verrou'         => MikroTikService::identiteVerrouillee(),
            'conflitServeur' => MikroTikService::etatConflitServeur(),
            'routeurConfig'  => [
                'host'                => $this->reglage('mikrotik_host'),
                'port'                => $this->reglage('mikrotik_port'),
                'user'                => $this->reglage('mikrotik_user'),
                'mot_de_passe_defini' => filled($this->reglage('mikrotik_password')),
            ],
            'sync'           => $this->etatSynchro($ip),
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

        try {
            \App\Services\HostsService::assurer(ReseauService::domaineLocal());
        } catch (\Throwable) {
        }

        $retour         = redirect()->route('portail.admin')->with('onglet', $d['onglet'] ?? 'general');
        $avertVerrou    = null;
        $routeurModifie = false;
        $nouveauVerrou  = false;

        if ($request->boolean('efface_routeur')) {
            foreach (['mikrotik_host', 'mikrotik_port', 'mikrotik_user', 'mikrotik_password'] as $k) {
                CyberSetting::setReseau($k, null);
            }
            MikroTikService::deverrouillerIdentite();
            $routeurModifie = true;
        } else {
            $hostSaisi = filled($d['mikrotik_host'] ?? null) ? trim((string) $d['mikrotik_host']) : null;

            if ($hostSaisi !== null) {
                $portSaisi = filled($d['mikrotik_port'] ?? null)
                    ? (string) (int) $d['mikrotik_port']
                    : ($this->reglage('mikrotik_port') ?: '8728');
                $userSaisi = filled($d['mikrotik_user'] ?? null)
                    ? trim((string) $d['mikrotik_user'])
                    : ($this->reglage('mikrotik_user') ?: 'admin');
                $viderMdp  = $request->boolean('mikrotik_password_vide');
                $mdpSaisi  = $d['mikrotik_password'] ?? null;

                if ($viderMdp) {
                    $passwordEffectif = '';
                    $mdpChange        = $this->reglage('mikrotik_password', '') !== '';
                } elseif (filled($mdpSaisi)) {
                    $passwordEffectif = (string) $mdpSaisi;
                    $mdpChange        = true;
                } else {
                    $passwordEffectif = (string) ($this->reglage('mikrotik_password', '') ?? '');
                    $mdpChange        = false;
                }

                $hostActuel = $this->reglage('mikrotik_host');
                $portActuel = $this->reglage('mikrotik_port') ?: '8728';
                $userActuel = $this->reglage('mikrotik_user') ?: 'admin';

                $cibleModifiee = $hostSaisi !== $hostActuel
                    || $portSaisi !== $portActuel
                    || $userSaisi !== $userActuel
                    || $mdpChange;

                $verrouActuel = MikroTikService::identiteVerrouillee();

                if ($cibleModifiee || !$verrouActuel['actif'] || $diffuser) {
                    try {
                        $sonde = MikroTikService::sansVerrou([
                            'host'     => $hostSaisi,
                            'port'     => (int) $portSaisi,
                            'user'     => $userSaisi,
                            'password' => $passwordEffectif,
                            'timeout'  => 5.0,
                        ]);
                        $identite = $sonde->lireIdentiteMaterielle();

                        if ($verrouActuel['actif']
                            && !MikroTikService::identiteCorrespond($verrouActuel, $identite)
                            && !$request->boolean('confirmer_changement_routeur')) {
                            $this->oublierCachesRouteur();

                            return $retour
                                ->with('onglet', 'reseau')
                                ->with('error', MikroTikService::messageConflitIdentite($verrouActuel, $identite, $hostSaisi)
                                    . ' Déverrouillez le routeur actuel dans l\'onglet Réseau avant d\'en changer.');
                        }

                        MikroTikService::verrouillerIdentite($identite);
                        $nouveauVerrou  = true;
                        $routeurModifie = true;
                    } catch (\Throwable $e) {
                        if ($verrouActuel['actif'] && $cibleModifiee) {
                            return $retour
                                ->with('onglet', 'reseau')
                                ->with('error', "Impossible de joindre {$hostSaisi} pour vérifier le verrou d'identité ("
                                    . $e->getMessage()
                                    . '). Réglages du routeur conservés inchangés.');
                        }

                        $avertVerrou = $diffuser
                            ? 'Identité du routeur non encore verrouillée : ' . $e->getMessage()
                            : 'Paramètres enregistrés, mais routeur injoignable pour le verrouillage (' . $e->getMessage() . ').';
                    }
                }

                CyberSetting::setReseau('mikrotik_host', $hostSaisi);
                CyberSetting::setReseau('mikrotik_port', $portSaisi);
                CyberSetting::setReseau('mikrotik_user', $userSaisi);
                if ($viderMdp || filled($mdpSaisi)) {
                    CyberSetting::setReseau('mikrotik_password', $passwordEffectif);
                }
                $routeurModifie = true;

                if ($nouveauVerrou && !$diffuser) {
                    try {
                        $mtTmp = MikroTikService::depuisBase(['timeout' => 5.0]);
                        $mtTmp->assurerBypassServeur();
                        $mtTmp->actualiserUrlLoginHotspot();
                    } catch (\Throwable) {
                    }
                }
            }
        }

        if ($routeurModifie) {
            $this->oublierCachesRouteur();
        }

        if (!$diffuser) {
            if ($avertVerrou !== null) {
                return $retour->with('warning', $avertVerrou);
            }

            return $retour->with('success', 'Réglages enregistrés avec succès.');
        }

        $portServeur = (int) ($request->getPort() ?: 80);
        $ipServeur   = $this->ipServeur(MikroTikService::depuisBase(['timeout' => 3.0]));
        $res         = $this->synchroniserRouteurComplet($ipServeur, $portServeur, ReseauService::domaineLocal(), $redemarrer);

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
     * Action explicite du gérant (« Diffuser au routeur » ou « Réinitialiser et redémarrer le HotSpot ») :
     * revendique la propriété du routeur pour ce serveur.
     *
     * @return array{ok:bool, message:string, avertissements:string[]}
     */
    private function synchroniserRouteurComplet(?string $ipServeur, int $port, string $domaine, bool $redemarrer): array
    {
        $mt = MikroTikService::depuisBase([
            'timeout'                      => 8.0,
            'ignorer_conflit_proprietaire' => true,
        ]);
        if (!$mt->estConfigure()) {
            return ['ok' => true, 'message' => 'Aucun routeur configuré : rien à diffuser.', 'avertissements' => []];
        }

        try {
            $res = $mt->appliquerPortailComplet($ipServeur, $port, $domaine, $redemarrer, revendiquerPropriete: true);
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
            'titre'                        => 'required|string|max:120',
            'titre_taille'                 => 'required|integer|between:18,36',
            'message'                      => 'required|string|max:300',
            'police'                       => ['required', Rule::in(array_keys(PortailConfig::POLICES))],
            'fond_type'                    => 'required|in:gradient,solid',
            'bouton_rayon'                 => 'required|integer|between:0,99',
            'titre_couleur'                => $hex,
            'message_couleur'              => $hex,
            'fond_couleur_1'               => $hex,
            'fond_couleur_2'               => $hex,
            'carte_couleur'                => $hex,
            'carte_texte'                  => $hex,
            'bouton_fond'                  => $hex,
            'bouton_texte'                 => $hex,
            'accent_couleur'               => $hex,
            'annonce_fond'                 => $hex,
            'annonce_texte_color'          => $hex,
            'annonce_active'               => 'nullable|in:0,1',
            'annonce_texte'                => 'nullable|string|max:150',
            'footer_texte'                 => 'nullable|string|max:200',
            'logo'                         => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048',
            'portail_domaine'              => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/i'],
            'portail_ip_serveur'           => ['nullable', 'ipv4'],
            'mikrotik_host'                => ['nullable', 'ipv4'],
            'mikrotik_port'                => 'nullable|integer|between:1,65535',
            'mikrotik_user'                => 'nullable|string|max:64',
            'mikrotik_password'            => 'nullable|string|max:128',
            'mikrotik_password_vide'       => 'nullable|boolean',
            'confirmer_changement_routeur' => 'nullable|boolean',
            'efface_routeur'               => 'nullable|boolean',
            'onglet'                       => 'nullable|in:general,design,reseau',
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
            (bool) preg_match('/(bytes|data|traffic) limit/i', $brut) => 'Le quota de données de ce ticket est épuisé.',
            (bool) preg_match('/already|simultaneous|active/i', $brut) => 'Ce compte est déjà utilisé sur un autre appareil.',
            (bool) preg_match('/disabled/i', $brut)                   => 'Ce compte est désactivé. Veuillez voir la caisse.',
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

        return !str_contains($hote, '.')
            || (bool) preg_match('/\.(local|lan)$/i', $hote)
            || strcasecmp($hote, ReseauService::domaineLocal()) === 0;
    }

    private function resoudreUrlLoginClient(Request $request): string
    {
        $lien = $request->query('link-login-only');
        if (is_string($lien) && $this->lienLoginAutorise($lien)) {
            return $lien;
        }

        $hotspotUrl = $this->reglage('mikrotik_hotspot_url');
        if ($hotspotUrl && $this->lienLoginAutorise($hotspotUrl)) {
            return $hotspotUrl;
        }

        $hote = $this->reglage('mikrotik_host');
        if ($hote && ReseauService::valide($hote)) {
            return "http://{$hote}/login";
        }

        return route('portail.login.post');
    }

    public function login(Request $request)
    {
        $loginUrl = $this->resoudreUrlLoginClient($request);
        $mac      = $this->macValide($request->query('mac'));
        $dst      = url(route('portail.dashboard', array_filter(['mac' => $mac]), false));

        $tarif = null;
        try {
            $tarif = $this->tarifService->tarifWifi();
        } catch (\Throwable) {
        }

        $config = PortailConfig::charger();
        $erreur = $request->session()->pull('portail_erreur')
            ?? $this->traduireErreur($request->query('error'));

        return response()->view('portail.login', [
            'config'        => $config,
            'logo'          => $config['logo'] ? Storage::url($config['logo']) : null,
            'login_url'     => $loginUrl,
            'dst'           => $dst,
            'erreur'        => $erreur,
            'tarif_minute'  => $tarif?->montant_par_minute,
            'tarif_minimum' => $tarif?->montant_minimum,
        ])->header('Cache-Control', 'no-store, max-age=0');
    }

    public function loginPostFallback(Request $request)
    {
        $hote       = $this->reglage('mikrotik_host');
        $hotspotUrl = $this->reglage('mikrotik_hotspot_url');

        Log::warning('Portail : POST reçu sur /portail intercepté par le garde-fou anti-405.', [
            'ip'          => $request->ip(),
            'mikrotik'    => $hote,
            'hotspot_url' => $hotspotUrl,
            'referer'     => $request->headers->get('referer'),
        ]);

        $message = ($hote || $hotspotUrl)
            ? 'Veuillez ouvrir une nouvelle page web (ou vous reconnecter au Wi-Fi) afin que le routeur transmette votre session au portail.'
            : 'Le portail Wi-Fi n\'est pas encore relié au routeur. Veuillez contacter la caisse.';

        return redirect()
            ->route('portail.login')
            ->with('portail_erreur', $message)
            ->setStatusCode(303);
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
        $ip      = $request->ip();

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