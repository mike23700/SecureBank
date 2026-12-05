<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Pour les tests qui verifient la logique du schema (CHECK, FK, triggers) : toute la classe s'execute avec le
 * compte proprietaire (connexion pgsql_migrator, transaction annulee en fin de test).
 *
 * Pourquoi : le compte applicatif, moins privilegie, est refuse par le REVOKE (42501) AVANT d'atteindre les
 * triggers ; seul le proprietaire permet de prouver la 2e couche de defense. Les controles de privileges
 * (compte applicatif reel) sont dans PrivilegesTest.
 *
 * La transaction annulee s'ouvre sur la connexion proprietaire (propriete ci-dessous), qui devient la connexion par defaut.
 */
trait RunsAsSchemaOwner
{
    /** @var list<string> */
    protected $connectionsToTransact = ['pgsql_migrator'];

    /** Hook appele par Laravel (setUp<NomDuTrait>) apres l'ouverture de la transaction. */
    protected function setUpRunsAsSchemaOwner(): void
    {
        DB::setDefaultConnection('pgsql_migrator');
    }
}
