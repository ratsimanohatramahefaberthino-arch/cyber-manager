<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class PersonnelController extends Controller
{
    public const ROLES = [
        'admin'     => 'Administrateur',
        'personnel' => 'Personnel / Caissier',
    ];

    public const STATUTS_COMPTE = [
        'actif'    => 'Actif',
        'suspendu' => 'Suspendu',
    ];

    private const MESSAGES = [
        'name.required'      => 'Le nom est obligatoire.',
        'name.max'           => 'Le nom ne doit pas dépasser :max caractères.',
        'email.required'     => 'L’adresse e-mail est obligatoire.',
        'email.email'        => 'L’adresse e-mail n’est pas valide.',
        'email.unique'       => 'Cette adresse e-mail est déjà utilisée.',
        'role.required'      => 'Le rôle est obligatoire.',
        'role.in'            => 'Le rôle sélectionné n’est pas valide.',
        'statut_compte.in'   => 'Le statut sélectionné n’est pas valide.',
        'password.required'  => 'Le mot de passe est obligatoire.',
        'password.min'       => 'Le mot de passe doit comporter au moins :min caractères.',
        'password.confirmed' => 'Les deux mots de passe ne sont pas identiques.',
        'telephone.max'      => 'Le téléphone ne doit pas dépasser :max caractères.',
        'notes_internes.max' => 'Les notes ne doivent pas dépasser :max caractères.',
        'avatar.image'       => 'L’avatar doit être une image.',
        'avatar.mimes'       => 'L’avatar doit être au format PNG, JPG ou WebP.',
        'avatar.max'         => 'L’avatar ne doit pas dépasser 2 Mo.',
        'avatar.dimensions'  => 'L’avatar doit mesurer au moins 64 × 64 px (et au plus 4000 × 4000 px).',
    ];

    public function index()
    {
        $utilisateurs = User::query()
            ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $nbAdmins = $this->nbAdmins();

        return view('parametres.personnel', [
            'utilisateurs'   => $utilisateurs,
            'nbAdmins'       => $nbAdmins,
            'nbPersonnels'   => max(0, $utilisateurs->count() - $nbAdmins),
            'roles'          => self::ROLES,
            'statutsCompte'  => self::STATUTS_COMPTE,
            'motDePasseMin'  => 8,
            'adminConnecte'  => auth()->user(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name'           => ['required', 'string', 'max:120'],
            // « email:rfc » seul : la vérification DNS (« dns ») refuserait tout e-mail sur un cyber sans Internet
            'email'          => ['required', 'string', 'email:rfc', 'max:190', 'unique:users,email'],
            'role'           => ['required', Rule::in(array_keys(self::ROLES))],
            'password'       => ['required', 'confirmed', $this->regleMotDePasse()],
            'telephone'      => ['nullable', 'string', 'max:30'],
            'notes_internes' => ['nullable', 'string', 'max:1000'],
            'avatar'         => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048',
                                 'dimensions:min_width=64,min_height=64,max_width=4000,max_height=4000'],
        ], self::MESSAGES);

        $user = new User();
        $user->forceFill([
            'name'              => trim($data['name']),
            'email'             => strtolower(trim($data['email'])),
            'role'              => $data['role'],
            'statut_compte'     => 'actif',
            'telephone'         => $data['telephone'] ?? null,
            'notes_internes'    => $data['notes_internes'] ?? null,
            'password'          => Hash::make($data['password']),
            'email_verified_at' => now(),
        ]);

        if ($request->hasFile('avatar')) {
            $user->avatar        = $this->enregistrerAvatar($request->file('avatar'));
            $user->avatar_maj_at = now();
        }

        $user->save();

        return redirect()->route('parametres.personnel.index')
            ->with('success', "Le compte « {$user->name} » a été créé.");
    }

    public function update(Request $request, User $utilisateur): RedirectResponse
    {
        $data = $request->validate([
            'name'           => ['required', 'string', 'max:120'],
            'email'          => ['required', 'string', 'email:rfc', 'max:190', Rule::unique('users')->ignore($utilisateur->id)],
            // « sometimes » : les champs désactivés dans le formulaire (son propre rôle/statut) ne sont pas envoyés
            'role'           => ['sometimes', Rule::in(array_keys(self::ROLES))],
            'statut_compte'  => ['sometimes', Rule::in(array_keys(self::STATUTS_COMPTE))],
            'password'       => ['nullable', 'confirmed', $this->regleMotDePasse()],
            'telephone'      => ['nullable', 'string', 'max:30'],
            'notes_internes' => ['nullable', 'string', 'max:1000'],
            'avatar'         => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048',
                                 'dimensions:min_width=64,min_height=64,max_width=4000,max_height=4000'],
        ], self::MESSAGES);

        $estMoi = $utilisateur->id === auth()->id();

        // On ne modifie jamais son propre rôle ni son propre statut
        $role   = $estMoi ? $utilisateur->role : ($data['role'] ?? $utilisateur->role);
        $statut = $estMoi ? 'actif' : ($data['statut_compte'] ?? ($utilisateur->statut_compte ?: 'actif'));

        if ($utilisateur->role === 'admin' && $role !== 'admin' && $this->nbAdmins() <= 1) {
            return back()->withErrors(['role' => 'Impossible de rétrograder le dernier administrateur du système.']);
        }
        if ($utilisateur->role === 'admin' && $statut !== 'actif' && $this->nbAdminsActifs() <= 1) {
            return back()->withErrors(['statut_compte' => 'Impossible de désactiver le dernier administrateur actif.']);
        }

        $utilisateur->name          = trim($data['name']);
        $utilisateur->email         = strtolower(trim($data['email']));
        $utilisateur->role          = $role;
        $utilisateur->statut_compte = $statut;

        if (array_key_exists('telephone', $data)) {
            $utilisateur->telephone = $data['telephone'];
        }
        if (array_key_exists('notes_internes', $data)) {
            $utilisateur->notes_internes = $data['notes_internes'];
        }
        if (!empty($data['password'])) {
            $utilisateur->password = Hash::make($data['password']);
        }

        if ($request->hasFile('avatar')) {
            if (filled($utilisateur->avatar) && Storage::disk('public')->exists($utilisateur->avatar)) {
                Storage::disk('public')->delete($utilisateur->avatar);
            }
            $utilisateur->avatar        = $this->enregistrerAvatar($request->file('avatar'));
            $utilisateur->avatar_maj_at = now();
        }

        $utilisateur->save();

        if ($statut !== 'actif') {
            $this->fermerSessions($utilisateur);
        }

        return redirect()->route('parametres.personnel.index')
            ->with('success', "Le compte « {$utilisateur->name} » a été mis à jour.");
    }

    public function destroy(User $utilisateur): RedirectResponse
    {
        if ($utilisateur->id === auth()->id()) {
            return back()->withErrors(['global' => 'Vous ne pouvez pas supprimer votre propre compte.']);
        }
        if ($utilisateur->role === 'admin' && $this->nbAdmins() <= 1) {
            return back()->withErrors(['global' => 'Impossible de supprimer le dernier administrateur du système.']);
        }

        $nom = $utilisateur->name;

        if (filled($utilisateur->avatar) && Storage::disk('public')->exists($utilisateur->avatar)) {
            Storage::disk('public')->delete($utilisateur->avatar);
        }

        $this->fermerSessions($utilisateur);
        $utilisateur->delete();

        return redirect()->route('parametres.personnel.index')
            ->with('success', "Le compte « {$nom} » a été supprimé.");
    }

    // ------------------------------------------------------------------
    // Actions appelées en JSON par la page (fetch) : elles répondent en JSON, plus par redirection
    // ------------------------------------------------------------------

    public function reinitialiserMotDePasse(Request $request, User $utilisateur)
    {
        if ($utilisateur->id === auth()->id()) {
            return $this->repondre($request, false, 'Pour modifier votre propre mot de passe, utilisez la page « Mon profil ».');
        }

        $mdpProvisoire = Str::password(10, letters: true, numbers: true, symbols: false);
        $utilisateur->password = Hash::make($mdpProvisoire);
        $utilisateur->save();
        $this->fermerSessions($utilisateur);

        $message = "Mot de passe réinitialisé pour « {$utilisateur->name} ». Nouveau mot de passe provisoire : {$mdpProvisoire}";

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message, 'mot_de_passe' => $mdpProvisoire]);
        }

        return redirect()->route('parametres.personnel.index')
            ->with('success', $message)
            ->with('mdp_provisoire', $mdpProvisoire)
            ->with('mdp_provisoire_user', $utilisateur->name);
    }

    public function deconnecterPartout(Request $request, User $utilisateur)
    {
        if ($utilisateur->id === auth()->id()) {
            return $this->repondre($request, false, 'Vous ne pouvez pas vous déconnecter vous-même par ce bouton.');
        }

        $fermees = $this->fermerSessions($utilisateur);

        $message = $fermees
            ? "Toutes les sessions de « {$utilisateur->name} » ont été fermées."
            : "Les connexions mémorisées de « {$utilisateur->name} » sont annulées. Sa session en cours se termine à sa prochaine expiration (le stockage des sessions n'est pas la base de données).";

        return $this->repondre($request, true, $message);
    }

    public function debloquer(Request $request, User $utilisateur)
    {
        $utilisateur->failed_login_attempts = 0;
        $utilisateur->locked_until          = null;
        $utilisateur->save();

        return $this->repondre($request, true, "Le compte « {$utilisateur->name} » a été débloqué.");
    }

    public function supprimerAvatar(User $utilisateur): RedirectResponse
    {
        if (filled($utilisateur->avatar) && Storage::disk('public')->exists($utilisateur->avatar)) {
            Storage::disk('public')->delete($utilisateur->avatar);
        }

        $utilisateur->avatar        = null;
        $utilisateur->avatar_maj_at = now();
        $utilisateur->save();

        return back()->with('success', 'Avatar supprimé.');
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    private function regleMotDePasse(): Password
    {
        return Password::min(8)->mixedCase()->numbers();
    }

    private function repondre(Request $request, bool $ok, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message], $ok ? 200 : 422);
        }

        return $ok
            ? redirect()->route('parametres.personnel.index')->with('success', $message)
            : back()->withErrors(['global' => $message]);
    }

    /**
     * Annule les connexions mémorisées et, si les sessions sont dans la base, les supprime.
     *
     * @return bool vrai si les sessions actives ont réellement été fermées
     */
    private function fermerSessions(User $utilisateur): bool
    {
        $utilisateur->remember_token = null;
        $utilisateur->save();

        if (config('session.driver') !== 'database') {
            return false;
        }

        try {
            DB::table(config('session.table', 'sessions'))->where('user_id', $utilisateur->id)->delete();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function enregistrerAvatar($fichier): string
    {
        $ext = strtolower($fichier->extension() ?: 'jpg');
        return $fichier->storeAs('avatars', Str::random(40) . '.' . $ext, 'public');
    }

    private function nbAdmins(): int
    {
        return User::where('role', 'admin')->count();
    }

    private function nbAdminsActifs(): int
    {
        return User::where('role', 'admin')
            ->where(function ($q) {
                $q->where('statut_compte', 'actif')->orWhereNull('statut_compte');
            })
            ->count();
    }
}