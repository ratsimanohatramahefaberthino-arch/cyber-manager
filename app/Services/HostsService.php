<?php

namespace App\Services;

/**
 * Fait résoudre le nom d'accès (ex. cyber.lan) sur le PC serveur lui-même, sans intervention du gérant.
 * Bloc géré dans le fichier hosts ; boucle locale (valable quelle que soit l'adresse IP du serveur).
 * Sans droits suffisants : renvoie faux, rien ne casse (le routeur résout déjà le nom pour les autres postes).
 */
final class HostsService
{
    private const DEBUT = '# >>> Cyber Manager (auto) >>>';
    private const FIN   = '# <<< Cyber Manager (auto) <<<';

    public static function assurer(string $domaine): bool
    {
        if (DIRECTORY_SEPARATOR !== '\\') return false;
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/i', $domaine)) return false;

        $racine = getenv('SystemRoot') ?: getenv('windir');
        if (!$racine) return false;

        $fichier = $racine . '\\System32\\drivers\\etc\\hosts';
        $actuel  = @file_get_contents($fichier);
        if ($actuel === false) return false;

        $propre = preg_replace('/\R?' . preg_quote(self::DEBUT, '/') . '.*?' . preg_quote(self::FIN, '/') . '\R?/s', "\r\n", $actuel);
        $propre = rtrim((string) $propre) . "\r\n";

        $nouveau = $propre . "\r\n" . self::DEBUT . "\r\n127.0.0.1\t" . $domaine . "\r\n" . self::FIN . "\r\n";
        if ($nouveau === $actuel) return true;

        return @file_put_contents($fichier, $nouveau, LOCK_EX) !== false;
    }
}