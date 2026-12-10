<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $colonnes = [
            'role'                           => fn (Blueprint $t) => $t->string('role', 20)->default('personnel'),
            'statut_compte'                  => fn (Blueprint $t) => $t->string('statut_compte', 20)->default('actif'),
            'telephone'                      => fn (Blueprint $t) => $t->string('telephone', 30)->nullable(),
            'notes_internes'                 => fn (Blueprint $t) => $t->text('notes_internes')->nullable(),
            'avatar'                         => fn (Blueprint $t) => $t->string('avatar')->nullable(),
            'avatar_maj_at'                  => fn (Blueprint $t) => $t->timestamp('avatar_maj_at')->nullable(),
            'last_login_at'                  => fn (Blueprint $t) => $t->timestamp('last_login_at')->nullable(),
            'last_login_ip'                  => fn (Blueprint $t) => $t->string('last_login_ip', 45)->nullable(),
            'failed_login_attempts'          => fn (Blueprint $t) => $t->unsignedInteger('failed_login_attempts')->default(0),
            'locked_until'                   => fn (Blueprint $t) => $t->timestamp('locked_until')->nullable(),
            'verification_code'              => fn (Blueprint $t) => $t->string('verification_code', 10)->nullable(),
            'verification_code_expires_at'   => fn (Blueprint $t) => $t->timestamp('verification_code_expires_at')->nullable(),
            'reset_password_code'            => fn (Blueprint $t) => $t->string('reset_password_code', 10)->nullable(),
            'reset_password_code_expires_at' => fn (Blueprint $t) => $t->timestamp('reset_password_code_expires_at')->nullable(),
        ];

        foreach ($colonnes as $nom => $definition) {
            if (!Schema::hasColumn('users', $nom)) {
                Schema::table('users', fn (Blueprint $table) => $definition($table));
            }
        }
    }

    public function down(): void
    {
        // Volontairement vide : ces colonnes sont utilisées par l'application, on ne les retire jamais.
    }
};