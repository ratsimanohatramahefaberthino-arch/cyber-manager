<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServeurPreparerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        putenv('CYBER_CADDY');
        putenv('CYBER_PHP_CGI');
        parent::tearDown();
    }

    public function test_un_port_http_invalide_est_refuse(): void
    {
        $this->artisan('serveur:preparer', ['--simuler' => true, '--json' => true, '--http-port' => 'abc'])
            ->expectsOutputToContain('--http-port')
            ->assertExitCode(1);
    }

    public function test_un_nombre_de_workers_invalide_est_refuse(): void
    {
        $this->artisan('serveur:preparer', ['--simuler' => true, '--json' => true, '--workers' => '1'])
            ->expectsOutputToContain('--workers')
            ->assertExitCode(1);
    }

    public function test_un_bundle_absent_echoue_sans_rien_ecrire(): void
    {
        $absent = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cm-absent-' . bin2hex(random_bytes(4));
        putenv('CYBER_CADDY=' . $absent . DIRECTORY_SEPARATOR . 'caddy.exe');
        putenv('CYBER_PHP_CGI=' . $absent . DIRECTORY_SEPARATOR . 'php-cgi.exe');

        $this->artisan('serveur:preparer', ['--simuler' => true, '--json' => true])
            ->expectsOutputToContain('introuvable')
            ->assertExitCode(1);
    }
}