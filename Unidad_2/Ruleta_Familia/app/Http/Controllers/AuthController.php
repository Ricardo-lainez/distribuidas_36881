<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Autenticación sin estado con JWT (tymon/jwt-auth, guard "api").
 * El servidor no guarda sesión: cada petición trae el token firmado con
 * JWT_SECRET en la cabecera Authorization: Bearer <token>.
 */
class AuthController extends Controller
{
    public function registro(Request $request): JsonResponse
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $datos = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:30', function (string $campo, mixed $valor, \Closure $falla) {
                // Único sin distinguir mayúsculas: "Ana" y "ana" serían el mismo jugador en la mesa.
                if (User::whereRaw('LOWER(name) = ?', [mb_strtolower((string) $valor)])->exists()) {
                    $falla('Ese nombre de jugador ya está registrado.');
                }
            }],
            'email' => ['required', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
        ], [
            'email.unique' => 'Ya existe una cuenta con ese correo.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);
        $usuario = User::create($datos);
        Log::channel('ruleta')->info('Usuario registrado', ['usuario' => $usuario->id]);

        return $this->respuestaToken(auth('api')->login($usuario), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credenciales = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        if (! $token = auth('api')->attempt($credenciales)) {
            Log::channel('ruleta')->warning('Inicio de sesión fallido', ['email' => $credenciales['email']]);

            return response()->json(['error' => 'Credenciales inválidas', 'message' => 'Correo o contraseña incorrectos.'], 401);
        }

        return $this->respuestaToken($token);
    }

    public function me(): JsonResponse
    {
        return response()->json(auth('api')->user()->only(['id', 'name', 'email']));
    }

    public function refresh(): JsonResponse
    {
        return $this->respuestaToken(auth('api')->refresh());
    }

    // Invalida el token en la lista negra de jwt-auth (cache).
    public function logout(): JsonResponse
    {
        auth('api')->logout();

        return response()->json(['mensaje' => 'Sesión cerrada correctamente']);
    }

    private function respuestaToken(string $token, int $estado = 200): JsonResponse
    {
        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60,
            'usuario' => auth('api')->setToken($token)->user()->name,
        ], $estado);
    }
}
