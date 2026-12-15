<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 6)->unique();
            $table->unsignedBigInteger('administrador_id')->nullable();
            $table->unsignedSmallInteger('capacidad');
            $table->unsignedSmallInteger('duracion_segundos');
            $table->timestamps();
        });
        Schema::create('jugadores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sala_id')->constrained('salas')->cascadeOnDelete();
            $table->string('nombre', 30);
            $table->bigInteger('saldo_centavos');
            $table->boolean('listo')->default(false);
            $table->timestamp('ultima_conexion');
            $table->timestamps();
            $table->unique(['sala_id', 'nombre']);
        });
        Schema::table('salas', function (Blueprint $table) {
            $table->foreign('administrador_id')->references('id')->on('jugadores');
        });
        Schema::create('rondas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sala_id')->constrained('salas')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->string('estado')->default('apostando');
            $table->timestamp('cierra_en');
            $table->string('color_ganador')->nullable();
            $table->timestamp('resuelta_en')->nullable();
            $table->timestamps();
            $table->unique(['sala_id', 'numero']);
            $table->index(['estado', 'cierra_en']);
        });
        Schema::create('apuestas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ronda_id')->constrained('rondas')->cascadeOnDelete();
            $table->foreignId('jugador_id')->constrained('jugadores');
            $table->string('color');
            $table->bigInteger('monto_centavos');
            $table->bigInteger('premio_centavos')->default(0);
            $table->timestamps();
            $table->unique(['ronda_id', 'color']);
            $table->unique(['ronda_id', 'jugador_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apuestas');
        Schema::dropIfExists('rondas');
        Schema::table('salas', fn (Blueprint $table) => $table->dropForeign(['administrador_id']));
        Schema::dropIfExists('jugadores');
        Schema::dropIfExists('salas');
    }
};
