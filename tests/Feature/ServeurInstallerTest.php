<?php

namespace Tests\Feature;

use App\Models\CyberSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ServeurInstallerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0:int,1:array<string,mixed>} */
    private function lancer(array $demande): array
    {
        $fichier = tempnam(sys_get_temp_dir(), 'dem');
        file_put_contents($fichier, json_encode($demande));

        try {
            $code = Artisan::call('serveur:installer', ['--demande' => $fichier, '--json' => true]);
            $bilan = json_decode(trim(Artisan::output()), true);
        } finally {
            @unlink($fichier);
        }

        return [$code, is_array($bilan) ? $bilan : []];
    }

    private function demandeComplete(array $surcharge = []): array
    {
        return array_merge([
            'nom_cyber'    => 'Cyber Étoile',
            'admin_nom'    => 'Rakoto Jean',
            'admin_email'  => 'gerant@cyber.mg',
            'mot_de_passe' => 'Motdepasse2026',
            'port_http'    => 8080,
        ], $surcharge);
    }

    public function test_cree_l_administrateur_avec_le_bon_role_et_un_mot_de_passe_hache(): void
    {
        [$code, $bilan] = $this->lancer($this->demandeComplete());

        $this->assertSame(0, $code, json_encode($bilan));
        $this->assertSame('cree', $bilan['admin']);

        $u = User::where('email', 'gerant@cyber.mg')->first();
        $this->assertNotNull($u);
        $this->assertSame(User::ROLE_ADMIN, $u->role);
        $this->assertNotNull($u->email_verified_at);
        $this->assertNotSame('Motdepasse2026', $u->password);
        $this->assertTrue(Hash::check('Motdepasse2026', $u->password));
    }

    public function test_enregistre_le_nom_du_cyber_le_port_et_renvoie_le_code_des_postes(): void
    {
        [, $bilan] = $this->lancer($this->demandeComplete());

        $this->assertSame('Cyber Étoile', CyberSetting::query()->where('cle', 'nom_cyber')->value('valeur'));
        $this->assertSame('Rakoto Jean', CyberSetting::query()->where('cle', 'nom_admin')->value('valeur'));
        $this->assertSame('8080', CyberSetting::query()->where('cle', 'moteur.port_http_prefere')->value('valeur'));
        $this->assertSame(8080, $bilan['port_http']);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', (string) $bilan['code_installation']);
    }

    public function test_rejouer_ne_cree_pas_de_second_admin_et_ne_change_pas_le_mot_de_passe(): void
    {
        $this->lancer($this->demandeComplete());
        $hashAvant = User::where('email', 'gerant@cyber.mg')->value('password');

        [$code, $bilan] = $this->lancer($this->demandeComplete([
            'admin_nom'    => 'Autre Personne',
            'admin_email'  => 'autre@cyber.mg',
            'mot_de_passe' => 'UnAutreMotDePasse1',
            'nom_cyber'    => 'Nom écrasé ?',
        ]));

        $this->assertSame(0, $code);
        $this->assertSame('existante', $bilan['base']);
        $this->assertSame('conserve', $bilan['admin']);
        $this->assertSame(1, User::count());
        $this->assertSame($hashAvant, User::where('email', 'gerant@cyber.mg')->value('password'));
        $this->assertSame('Cyber Étoile', CyberSetting::query()->where('cle', 'nom_cyber')->value('valeur'));
        $this->assertNotEmpty($bilan['avertissements']);
    }

    public function test_refuse_un_email_invalide(): void
    {
        [$code, $bilan] = $this->lancer($this->demandeComplete(['admin_email' => 'pas-un-email']));

        $this->assertSame(1, $code);
        $this->assertFalse($bilan['ok']);
        $this->assertSame(0, User::count());
    }

    public function test_refuse_un_mot_de_passe_trop_court(): void
    {
        [$code] = $this->lancer($this->demandeComplete(['mot_de_passe' => 'court']));

        $this->assertSame(1, $code);
        $this->assertSame(0, User::count());
    }

    public function test_refuse_des_informations_d_administrateur_incompletes(): void
    {
        [$code, $bilan] = $this->lancer(['admin_nom' => 'Rakoto Jean', 'port_http' => 80]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('incomplètes', implode(' ', $bilan['erreurs']));
    }

    public function test_base_incomplete_sans_infos_d_administrateur_ne_cree_rien(): void
    {
        [$code, $bilan] = $this->lancer(['port_http' => 8081]);

        $this->assertSame(0, $code);
        $this->assertSame('incomplete', $bilan['base']);
        $this->assertSame('absent', $bilan['admin']);
        $this->assertSame(0, User::count());
    }

    public function test_base_existante_ne_modifie_aucun_compte_mais_peut_changer_le_port(): void
    {
        $existant = new User();
        $existant->forceFill([
            'name' => 'Ancien Admin', 'email' => 'ancien@cyber.mg',
            'password' => 'AncienMotDePasse1', 'role' => User::ROLE_ADMIN,
        ])->save();

        [$code, $bilan] = $this->lancer(['port_http' => 8888]);

        $this->assertSame(0, $code);
        $this->assertSame('existante', $bilan['base']);
        $this->assertSame(1, User::count());
        $this->assertSame('8888', CyberSetting::query()->where('cle', 'moteur.port_http_prefere')->value('valeur'));
    }

    public function test_refuse_un_port_hors_limites(): void
    {
        [$code] = $this->lancer($this->demandeComplete(['port_http' => 70000]));

        $this->assertSame(1, $code);
    }
}