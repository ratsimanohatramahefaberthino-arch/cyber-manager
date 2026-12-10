<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('postes', function (Blueprint $t) {
            if (!Schema::hasColumn('postes', 'ecran_actif')) $t->boolean('ecran_actif')->nullable();
            if (!Schema::hasColumn('postes', 'ecran_vu_at')) $t->timestamp('ecran_vu_at')->nullable();
        });
    }

    public function down(): void {}
};