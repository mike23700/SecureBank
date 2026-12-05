<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_usage', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->date('day');
            // Cumul en unites mineures de la devise de reference (EUR).
            $table->bigInteger('total_amount')->default(0);
            $table->integer('tx_count')->default(0);
            $table->timestamps();

            $table->primary(['user_id', 'day']);
        });

        DB::statement('ALTER TABLE daily_usage ADD CONSTRAINT daily_usage_non_negative_check CHECK (total_amount >= 0 AND tx_count >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_usage');
    }
};
