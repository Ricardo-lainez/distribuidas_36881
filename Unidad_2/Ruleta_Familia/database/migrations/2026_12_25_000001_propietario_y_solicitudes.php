<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Dueño fijo de la sala (el administrador puede cambiar si se desconecta) y
// solicitudes para entrar a las salas privadas.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salas', function (Blueprint $table) {
            $table->foreignId('propietario_id')->nullable()->constrained('users')->nullOnDelete();
        });
        // Salas ya creadas: el primer jugador siempre fue quien la creó.
        DB::statement('UPDATE salas SET propietario_id = (SELECT user_id FROM jugadores WHERE jugadores.sala_id = salas.id ORDER BY jugadores.id LIMIT 1)');
        Schema::create('solicitudes_ingreso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sala_id')->constrained('salas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('saldo_centavos')->default(0);
            $table->string('estado', 10)->default('pendiente'); // pendiente | aprobada | denegada
            $table->timestamps();
            $table->unique(['sala_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_ingreso');
        Schema::table('salas', fn (Blueprint $table) => $table->dropConstrainedForeignId('propietario_id'));
    }
};
