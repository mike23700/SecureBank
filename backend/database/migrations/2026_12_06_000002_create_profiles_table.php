<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->string('phone', 32)->nullable();
            $table->text('address')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('locale', 10)->default('fr');
            $table->jsonb('notification_prefs')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
