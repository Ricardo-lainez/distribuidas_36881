<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Cada jugador pertenece a un usuario autenticado con JWT.
// Los jugadores anteriores (identificados por sesión) quedan con user_id nulo.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unique('name');
        });
        Schema::table('jugadores', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('sala_id')->constrained('users');
            $table->unique(['sala_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('jugadores', function (Blueprint $table) {
            $table->dropUnique(['sala_id', 'user_id']);
            $table->dropConstrainedForeignId('user_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });
    }
};
