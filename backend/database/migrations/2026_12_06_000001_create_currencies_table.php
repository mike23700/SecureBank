<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('code', 3)->primary();
            $table->string('name');
            $table->smallInteger('minor_unit');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        DB::statement('ALTER TABLE currencies ADD CONSTRAINT currencies_minor_unit_check CHECK (minor_unit BETWEEN 0 AND 4)');
        DB::statement("ALTER TABLE currencies ADD CONSTRAINT currencies_code_check CHECK (code ~ '^[A-Z]{3}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};
