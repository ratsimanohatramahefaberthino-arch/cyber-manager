<?php

namespace App\Http\Controllers;

use App\Models\Parametre;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WifiAlarmController extends Controller
{
    private const CLE_ENABLED = 'wifi_alarm_enabled';
    private const CLE_VOLUME  = 'wifi_alarm_volume';
    private const CLE_SOUND   = 'wifi_alarm_sound';
    private const CLE_DUREE   = 'wifi_alarm_duration';
    private const CLE_TAILLE  = 'wifi_alarm_max_size';   // stocké en Mo (1 à 10)

    /**
     * Les sons personnalisés vivent dans storage/app/sons (ProgramData en production) :
     * seul emplacement inscriptible par le service, conservé lors des mises à jour.
     * Ils sont servis par la route wifi.alarme.son.lire (jamais depuis public/).
     */
    private const DOSSIER_STOCKAGE = 'app/sons';

    /**
     * Valeur stockée dans CLE_SOUND :
     *   ''                  → bip classique (synthétisé côté navigateur)
     *   'builtin:carillon'  → autre son intégré
     *   'mon-son-2026.mp3'  → fichier présent dans storage/app/sons/
     */
    private const PREFIXE_INTEGRE = 'builtin:';

    public const SONS_INTEGRES = ['bip-classique', 'carillon', 'urgent'];

    /** Extension réelle (déduite ou originale) → extension de stockage autorisée. */
    private const EXTENSIONS = [
        'mp3' => 'mp3', 'mpga' => 'mp3',
        'wav' => 'wav', 'wave' => 'wav',
        'ogg' => 'ogg', 'oga'  => 'ogg',
        'm4a' => 'm4a', 'mp4'  => 'm4a',
        'aac' => 'aac',
    ];

    /** Type MIME imposé à la lecture (on ne fait jamais confiance au contenu du fichier). */
    private const TYPES_MIME = [
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
    ];

    // -----------------------------------------------------------------
    // Stockage (aucun chemin en dur : tout dérive de storage_path())
    // -----------------------------------------------------------------

    private static function dossierSons(): string
    {
        return storage_path(self::DOSSIER_STOCKAGE);
    }

    /** Dossier des sons, créé au besoin. Renvoie null s'il est inutilisable. */
    private static function dossierSonsPret(): ?string
    {
        $dossier = self::dossierSons();

        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            Log::error('Sons d\'alarme : dossier de stockage inutilisable', ['dossier' => $dossier]);
            return null;
        }

        if (!is_writable($dossier)) {
            Log::error('Sons d\'alarme : dossier de stockage non inscriptible', ['dossier' => $dossier]);
            return null;
        }

        return $dossier;
    }

    /** Nom de fichier sûr (aucun séparateur, extension autorisée) : bloque toute traversée de dossier. */
    private static function nomValide(string $nom): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_\-]{1,100}\.(mp3|wav|ogg|m4a|aac)$/', $nom);
    }

    private static function cheminSon(string $nom): string
    {
        return self::dossierSons() . DIRECTORY_SEPARATOR . $nom;
    }

    /** URL relative (sans hôte ni port) ; pas d'extension dans le chemin, donc jamais traitée comme fichier statique. */
    private static function urlSon(string $nom): string
    {
        return route('wifi.alarme.son.lire', ['nom' => $nom], false);
    }

    // -----------------------------------------------------------------
    // Lecture des réglages (partagée avec WifiController)
    // -----------------------------------------------------------------

    /** Taille max d'un son en Mo. Convertit à la volée l'ancienne valeur en Ko, sans écrire en base. */
    public static function tailleMaxMo(): int
    {
        $v = (int) Parametre::get(self::CLE_TAILLE, '10');

        if ($v > 10) {
            $v = (int) round($v / 1024);
        }

        return max(1, min(10, $v));
    }

    public static function reglagesActuels(): array
    {
        $valeur  = (string) Parametre::get(self::CLE_SOUND, '');
        $integre = 'bip-classique';
        $fichier = null;

        if (str_starts_with($valeur, self::PREFIXE_INTEGRE)) {
            $id = substr($valeur, strlen(self::PREFIXE_INTEGRE));
            if (in_array($id, self::SONS_INTEGRES, true)) {
                $integre = $id;
            }
        } elseif ($valeur !== '') {
            // Sécurité : le fichier personnalisé doit exister réellement
            if (self::nomValide($valeur) && is_file(self::cheminSon($valeur))) {
                $fichier = $valeur;
            }
        }

        return [
            'enabled'        => Parametre::get(self::CLE_ENABLED, '1') === '1',
            'volume'         => max(0, min(100, (int) Parametre::get(self::CLE_VOLUME, '70'))),
            'duree_secondes' => max(0, min(600, (int) Parametre::get(self::CLE_DUREE, '0'))),
            'taille_max_mo'  => self::tailleMaxMo(),
            'son_nom'        => $fichier,
            'son_url'        => $fichier ? self::urlSon($fichier) : null,
            'son_builtin'    => $integre,
        ];
    }

    // -----------------------------------------------------------------
    // Endpoints
    // -----------------------------------------------------------------

    public function index(): JsonResponse
    {
        return response()->json(self::reglagesActuels() + [
            'sons_uploades' => $this->listerSonsUploades(),
        ]);
    }

    public function reglages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled'        => ['required', 'boolean'],
            'volume'         => ['required', 'integer', 'min:0', 'max:100'],
            'duree_secondes' => ['required', 'integer', 'min:0', 'max:600'],
            'taille_max_mo'  => ['required', 'integer', 'min:1', 'max:10'],
        ]);

        Parametre::set(self::CLE_ENABLED, $data['enabled'] ? '1' : '0');
        Parametre::set(self::CLE_VOLUME,  (string) $data['volume']);
        Parametre::set(self::CLE_DUREE,   (string) $data['duree_secondes']);
        Parametre::set(self::CLE_TAILLE,  (string) $data['taille_max_mo']);

        return response()->json(['ok' => true]);
    }

    /** Lecture d'un son personnalisé (accepte les requêtes Range : l'avance rapide du lecteur fonctionne). */
    public function lire(Request $request)
    {
        $nom = (string) $request->query('nom', '');

        if (!self::nomValide($nom) || !is_file(self::cheminSon($nom))) {
            abort(404);
        }

        $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));

        return response()->file(self::cheminSon($nom), [
            'Content-Type'           => self::TYPES_MIME[$ext] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, max-age=86400',   // le nom contient la date : un fichier ne change jamais
        ]);
    }

    public function uploader(Request $request): JsonResponse
    {
        try {
            $tailleMaxMo = self::tailleMaxMo();

            if (!$request->hasFile('son')) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Aucun fichier reçu ou le fichier dépasse la limite configurée sur le serveur web.',
                ], 422);
            }

            $fichier = $request->file('son');

            if (!$fichier->isValid()) {
                $codeErreur = $fichier->getError();
                $message = match ($codeErreur) {
                    UPLOAD_ERR_INI_SIZE   => "Le fichier dépasse la taille maximale autorisée par PHP (upload_max_filesize).",
                    UPLOAD_ERR_FORM_SIZE  => "Le fichier dépasse la taille maximale autorisée par le formulaire.",
                    UPLOAD_ERR_PARTIAL    => "Le fichier n'a été que partiellement téléchargé.",
                    UPLOAD_ERR_NO_FILE    => "Aucun fichier n'a été transmis.",
                    UPLOAD_ERR_NO_TMP_DIR => "Dossier temporaire manquant sur le serveur.",
                    UPLOAD_ERR_CANT_WRITE => "Échec de l'écriture du fichier sur le disque du serveur.",
                    default               => "Erreur lors du transfert du fichier (code {$codeErreur}).",
                };
                return response()->json(['ok' => false, 'message' => $message], 422);
            }

            if ($fichier->getSize() > ($tailleMaxMo * 1024 * 1024)) {
                return response()->json([
                    'ok' => false,
                    'message' => "Le fichier dépasse la taille maximale de {$tailleMaxMo} Mo.",
                ], 422);
            }

            // Résolution tolérante de l'extension : contenu détecté, sinon extension d'origine
            $extClient = strtolower($fichier->getClientOriginalExtension());
            $guessExt  = null;
            try {
                $guessExt = strtolower((string) $fichier->guessExtension());
            } catch (\Throwable $e) {}

            $ext = self::EXTENSIONS[$guessExt] ?? self::EXTENSIONS[$extClient] ?? null;

            if ($ext === null) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Format non accepté. Utilisez un fichier MP3, WAV, OGG, M4A ou AAC.',
                ], 422);
            }

            $base = pathinfo($fichier->getClientOriginalName(), PATHINFO_FILENAME);
            $base = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $base) ?: 'son';
            $base = mb_substr($base, 0, 60);
            $nom  = $base . '-' . now()->format('YmdHis') . '-' . Str::lower(Str::random(4)) . '.' . $ext;

            $dossier = self::dossierSonsPret();
            if ($dossier === null) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Impossible d\'accéder au dossier de stockage des sons. Le détail est dans le journal du serveur.',
                ], 500);
            }

            $fichier->move($dossier, $nom);

            if (!is_file(self::cheminSon($nom))) {
                throw new \RuntimeException('Le fichier n\'a pas été écrit sur le disque.');
            }

            return response()->json([
                'ok'  => true,
                'nom' => $nom,
                'url' => self::urlSon($nom),
            ]);
        } catch (\Throwable $e) {
            Log::error('WifiAlarmController::uploader — ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'ok' => false,
                'message' => 'Erreur lors de l\'enregistrement du son : ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Choisit le son actif : un son intégré (bip-classique, carillon, urgent)
     * ou un fichier uploadé. '__default__' = bip classique.
     */
    public function choisirSon(Request $request): JsonResponse
    {
        $data = $request->validate(['nom' => ['required', 'string', 'max:255']]);
        $nom  = basename($data['nom']);

        if ($nom === '__default__') {
            $nom = 'bip-classique';
        }

        if (in_array($nom, self::SONS_INTEGRES, true)) {
            Parametre::set(self::CLE_SOUND, $nom === 'bip-classique' ? '' : self::PREFIXE_INTEGRE . $nom);
            return response()->json(['ok' => true]);
        }

        if (!self::nomValide($nom) || !is_file(self::cheminSon($nom))) {
            return response()->json(['ok' => false, 'message' => 'Fichier introuvable sur le serveur.'], 404);
        }

        Parametre::set(self::CLE_SOUND, $nom);

        return response()->json(['ok' => true]);
    }

    public function supprimerSon(Request $request): JsonResponse
    {
        $data = $request->validate(['nom' => ['required', 'string', 'max:255']]);
        $nom  = basename($data['nom']);

        if (!self::nomValide($nom)) {
            return response()->json(['ok' => false, 'message' => 'Fichier non autorisé.'], 422);
        }

        $chemin = self::cheminSon($nom);
        if (is_file($chemin)) {
            @unlink($chemin);
        }

        if (Parametre::get(self::CLE_SOUND) === $nom) {
            Parametre::set(self::CLE_SOUND, '');
        }

        return response()->json(['ok' => true]);
    }

    /** Réinitialise les réglages (ne touche PAS aux fichiers de storage/app/sons/). */
    public function reinitialiser(): JsonResponse
    {
        Parametre::set(self::CLE_ENABLED, '1');
        Parametre::set(self::CLE_VOLUME,  '70');
        Parametre::set(self::CLE_DUREE,   '0');
        Parametre::set(self::CLE_TAILLE,  '10');
        Parametre::set(self::CLE_SOUND,   '');

        return response()->json(['ok' => true]);
    }

    // -----------------------------------------------------------------

    private function listerSonsUploades(): array
    {
        $dossier = self::dossierSons();
        if (!is_dir($dossier)) return [];

        $sons = [];
        foreach (scandir($dossier) ?: [] as $f) {
            if (!self::nomValide($f) || !is_file(self::cheminSon($f))) continue;

            $sons[] = [
                'nom' => $f,
                'url' => self::urlSon($f),
            ];
        }

        usort($sons, fn ($a, $b) => strcmp($a['nom'], $b['nom']));

        return $sons;
    }
}