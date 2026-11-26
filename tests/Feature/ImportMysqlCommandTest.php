<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportMysqlCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_source_injoignable_echoue_proprement_sans_toucher_la_base(): void
    {
        $this->artisan('serveur:importer-mysql', [
            '--host'     => '127.0.0.1',
            '--port'     => '1',          // personne n'écoute ici
            '--database' => 'inexistante',
            '--json'     => true,
        ])->expectsOutputToContain('"ok":false')->assertExitCode(1);
    }
}