<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Ruleta casino: si tiene valor, todos los jugadores empiezan con ese saldo.
// Nulo = cada quien escribe su propio saldo inicial al unirse.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salas', function (Blueprint $table) {
            $table->unsignedBigInteger('saldo_inicial_centavos')->nullable()->after('textos');
        });
    }

    public function down(): void
    {
        Schema::table('salas', function (Blueprint $table) {
            $table->dropColumn('saldo_inicial_centavos');
        });
    }
};
