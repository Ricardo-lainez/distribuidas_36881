<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

// Cuentas de demostración para la defensa (solo saldo simulado).
// Cada compañero también puede crear su propia cuenta desde la página principal.
class UserSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Ana', 'Luis', 'Beto', 'Caro', 'Dani'] as $nombre) {
            User::updateOrCreate(
                ['email' => strtolower($nombre).'@ruleta.test'],
                ['name' => $nombre, 'password' => 'secreto123']
            );
        }
    }
}
