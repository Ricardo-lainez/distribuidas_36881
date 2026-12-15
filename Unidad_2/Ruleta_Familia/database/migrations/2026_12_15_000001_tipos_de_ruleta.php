<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versión familiar: tres tipos de ruleta (casino, premios, penitencias).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salas', function (Blueprint $table) {
            $table->string('tipo', 20)->default('casino');
            // Textos por color (premios o penitencias), en el orden de los colores de la sala.
            $table->json('textos')->nullable();
        });
        Schema::table('jugadores', function (Blueprint $table) {
            $table->unsignedSmallInteger('pases_venganza')->default(0);
        });
        Schema::table('rondas', function (Blueprint $table) {
            $table->string('resultado_texto', 120)->nullable();
        });
        Schema::table('apuestas', function (Blueprint $table) {
            // Penitencias admite hasta 3 personas por color: cada una ocupa un cupo (1, 2 o 3).
            // En casino y premios el cupo siempre es 1, así la base sigue impidiendo dos dueños del mismo color.
            $table->unsignedSmallInteger('cupo')->default(1);
            $table->dropUnique(['ronda_id', 'color']);
            $table->unique(['ronda_id', 'color', 'cupo']);
        });
        Schema::create('castigos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sala_id')->constrained('salas')->cascadeOnDelete();
            $table->foreignId('ronda_id')->nullable()->constrained('rondas')->nullOnDelete();
            $table->foreignId('jugador_id')->constrained('jugadores');
            $table->string('texto', 120);
            $table->string('origen', 10)->default('ruleta'); // ruleta | venganza
            $table->string('estado', 10)->default('pendiente'); // pendiente | salvado | cumplido
            $table->foreignId('aplicado_por_id')->nullable()->constrained('jugadores');
            $table->timestamps();
            $table->index(['sala_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('castigos');
        Schema::table('apuestas', function (Blueprint $table) {
            $table->dropUnique(['ronda_id', 'color', 'cupo']);
            $table->unique(['ronda_id', 'color']);
            $table->dropColumn('cupo');
        });
        Schema::table('rondas', fn (Blueprint $table) => $table->dropColumn('resultado_texto'));
        Schema::table('jugadores', fn (Blueprint $table) => $table->dropColumn('pases_venganza'));
        Schema::table('salas', fn (Blueprint $table) => $table->dropColumn(['tipo', 'textos']));
    }
};
