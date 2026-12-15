<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salas', function (Blueprint $table) {
            $table->boolean('publica')->default(false);
        });
        Schema::table('jugadores', function (Blueprint $table) {
            $table->boolean('activo')->default(true);
            $table->boolean('expulsado')->default(false);
        });
        Schema::table('apuestas', function (Blueprint $table) {
            $table->dropUnique(['ronda_id', 'jugador_id']);
            $table->index(['ronda_id', 'jugador_id']);
        });
    }

    public function down(): void
    {
        Schema::table('apuestas', function (Blueprint $table) {
            $table->dropIndex(['ronda_id', 'jugador_id']);
            $table->unique(['ronda_id', 'jugador_id']);
        });
        Schema::table('jugadores', fn (Blueprint $table) => $table->dropColumn(['activo', 'expulsado']));
        Schema::table('salas', fn (Blueprint $table) => $table->dropColumn('publica'));
    }
};
