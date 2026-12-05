<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\TestCase;

class ProductionGuardTest extends TestCase
{
    /** Commandes couvertes par DB::prohibitDestructiveCommands() dans cette version de Laravel. */
    private const COMMANDS = [FreshCommand::class, RefreshCommand::class, ResetCommand::class, RollbackCommand::class, WipeCommand::class];

    private function isProhibited(string $command): bool
    {
        return (new ReflectionClass($command))->getStaticPropertyValue('prohibitedFromRunning');
    }

    public function test_destructive_commands_are_prohibited_only_in_production(): void
    {
        try {
            $this->app['env'] = 'production';
            (new AppServiceProvider($this->app))->boot();
            foreach (self::COMMANDS as $command) {
                $this->assertTrue($this->isProhibited($command), $command);
            }

            $this->app['env'] = 'testing';
            (new AppServiceProvider($this->app))->boot();
            foreach (self::COMMANDS as $command) {
                $this->assertFalse($this->isProhibited($command), $command);
            }
        } finally {
            DB::prohibitDestructiveCommands(false);
        }
    }
}
