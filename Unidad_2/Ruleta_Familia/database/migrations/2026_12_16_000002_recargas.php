<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Solicitudes de recarga del casino: el administrador las aprueba o las deniega.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recargas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sala_id')->constrained()->cascadeOnDelete();
            $table->foreignId('jugador_id')->constrained('jugadores')->cascadeOnDelete();
            $table->unsignedBigInteger('centavos');
            $table->string('estado', 10)->default('pendiente'); // pendiente, aprobada o denegada
            $table->foreignId('resuelta_por_id')->nullable()->constrained('jugadores')->nullOnDelete();
            $table->timestamps();
            $table->index(['sala_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recargas');
    }
};
