<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    // Claim "sub" del token: el id del usuario.
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    // Claims propios: el nombre viaja firmado y el cliente lo muestra sin consultar.
    public function getJWTCustomClaims(): array
    {
        return ['name' => $this->name];
    }

    public function jugadores(): HasMany
    {
        return $this->hasMany(Jugador::class);
    }
}
