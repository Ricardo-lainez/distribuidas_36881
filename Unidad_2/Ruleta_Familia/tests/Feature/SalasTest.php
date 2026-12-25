<?php

namespace Tests\Feature;

use App\Events\SalaActualizada;
use App\Models\Jugador;
use App\Models\Sala;
use App\Models\SolicitudIngreso;
use App\Models\User;
use App\Services\ApuestaService;
use App\Services\RondaService;
use App\Services\SalaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Entrada a salas privadas con aprobación, borrado por el dueño y borrado por desuso.
 */
class SalasTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $luis;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([SalaActualizada::class]);
        $this->freezeTime();
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->luis = User::factory()->create(['name' => 'Luis']);
    }

    private function sala(array $opciones = []): Sala
    {
        return app(SalaService::class)->crear($this->ana, ['capacidad' => 4, 'duracion_segundos' => 30, 'publica' => false, ...$opciones], 5000)->fresh();
    }

    private function como(User $usuario): static
    {
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return $this->withToken(JWTAuth::fromUser($usuario));
    }

    private function pedir(User $usuario, Sala $sala, string $monto = '20')
    {
        return $this->como($usuario)->postJson('/api/salas/unirse', ['codigo' => $sala->codigo, 'monto' => $monto]);
    }

    // Sala con dos jugadores y una ronda abierta con una apuesta.
    private function conRonda(): array
    {
        $sala = $this->sala(['publica' => true]);
        app(SalaService::class)->unirse($this->luis, $sala, 2000);
        $sala->jugadores()->update(['listo' => true]);
        $admin = $sala->jugadores()->firstOrFail();
        $ronda = app(RondaService::class)->iniciar($sala, $admin);
        app(ApuestaService::class)->apostar($admin, $ronda->id, 'rojo', 500);

        return [$sala, $ronda];
    }

    public function test_sala_privada_espera_la_aprobacion_del_dueno(): void
    {
        $sala = $this->sala();
        $this->pedir($this->luis, $sala)->assertStatus(202)->assertJsonPath('resultado', 'pendiente');
        $this->assertSame(1, $sala->jugadores()->count());
        // Mientras espera no ve nada de la mesa ni puede jugar.
        $this->getJson("/api/salas/{$sala->codigo}/estado")->assertOk()->assertExactJson(['solicitud' => 'pendiente', 'hay_administrador' => true]);
        $this->postJson("/api/salas/{$sala->codigo}/listo", ['listo' => true])->assertForbidden();

        $id = $this->como($this->ana)->getJson("/api/salas/{$sala->codigo}/estado")
            ->assertJsonPath('solicitudes.0.nombre', 'Luis')->assertJsonPath('solicitudes.0.centavos', 2000)->json('solicitudes.0.id');
        $this->postJson("/api/salas/{$sala->codigo}/solicitudes/$id/responder", ['aprobar' => true])->assertOk();
        $this->postJson("/api/salas/{$sala->codigo}/solicitudes/$id/responder", ['aprobar' => true])->assertUnprocessable();

        $this->como($this->luis)->getJson("/api/salas/{$sala->codigo}/estado")->assertJsonPath('yo.saldo_centavos', 2000)->assertJsonCount(0, 'solicitudes');
        // Ya aprobado: volver a entrar no pide otra autorización.
        $this->postJson("/api/salas/{$sala->codigo}/salir")->assertOk();
        $this->pedir($this->luis, $sala)->assertOk()->assertJsonPath('resultado', 'reingreso');
    }

    public function test_solicitud_denegada_se_puede_repetir_y_la_pendiente_cancelar(): void
    {
        $sala = $this->sala();
        $this->pedir($this->luis, $sala)->assertStatus(202);
        $solicitud = SolicitudIngreso::sole();
        $this->como($this->ana)->postJson("/api/salas/{$sala->codigo}/solicitudes/{$solicitud->id}/responder", ['aprobar' => false])->assertOk();
        $this->como($this->luis)->getJson("/api/salas/{$sala->codigo}/estado")->assertJsonPath('solicitud', 'denegada');
        $this->assertSame(1, Jugador::count());
        $this->pedir($this->luis, $sala, '35')->assertStatus(202);
        $this->assertSame([1, 3500, 'pendiente'], [SolicitudIngreso::count(), $solicitud->fresh()->saldo_centavos, $solicitud->fresh()->estado]);
        $this->postJson("/api/salas/{$sala->codigo}/solicitud/cancelar")->assertOk();
        $this->getJson("/api/salas/{$sala->codigo}/estado")->assertForbidden();
    }

    public function test_solo_el_dueno_o_el_administrador_autorizan_y_se_respeta_la_capacidad(): void
    {
        $sala = $this->sala(['capacidad' => 2]);
        $beto = User::factory()->create(['name' => 'Beto']);
        $this->pedir($this->luis, $sala)->assertStatus(202);
        $this->pedir($beto, $sala)->assertStatus(202);
        [$deLuis, $deBeto] = SolicitudIngreso::orderBy('id')->get();
        $ruta = "/api/salas/{$sala->codigo}/solicitudes";
        $this->como($beto)->postJson("$ruta/{$deBeto->id}/responder", ['aprobar' => true])->assertForbidden();
        $this->como($this->ana)->postJson("$ruta/{$deLuis->id}/responder", ['aprobar' => true])->assertOk();
        $this->como($this->luis)->postJson("$ruta/{$deBeto->id}/responder", ['aprobar' => true])->assertForbidden();
        // Sala llena: la solicitud sigue pendiente, no se pierde.
        $this->como($this->ana)->postJson("$ruta/{$deBeto->id}/responder", ['aprobar' => true])->assertUnprocessable();
        $this->assertSame('pendiente', $deBeto->fresh()->estado);
        // Una solicitud de otra sala no se puede responder desde esta.
        $otra = $this->sala();
        $this->postJson("/api/salas/{$otra->codigo}/solicitudes/{$deBeto->id}/responder", ['aprobar' => true])->assertUnprocessable();
    }

    public function test_solo_quien_creo_la_sala_la_elimina_con_todo_su_contenido(): void
    {
        [$sala, $ronda] = $this->conRonda();
        // Aunque Luis quede de administrador, no es el dueño.
        $this->como($this->luis)->postJson("/api/salas/{$sala->codigo}/eliminar")->assertForbidden();
        $this->como($this->ana)->postJson("/api/salas/{$sala->codigo}/eliminar")->assertUnprocessable();
        $this->travelTo($ronda->cierra_en->addSecond());
        app(RondaService::class)->resolver($ronda);
        $this->getJson('/api/mis-salas')->assertJsonPath('salas.0.propia', true);
        $this->postJson("/api/salas/{$sala->codigo}/salir")->assertOk();
        $this->assertNotSame($sala->administrador_id, $sala->fresh()->administrador_id);
        $this->como($this->luis)->postJson("/api/salas/{$sala->codigo}/eliminar")->assertForbidden();
        $this->como($this->ana)->postJson("/api/salas/{$sala->codigo}/eliminar")->assertOk();
        foreach (['salas', 'jugadores', 'rondas', 'apuestas', 'solicitudes_ingreso'] as $tabla) {
            $this->assertDatabaseCount($tabla, 0);
        }
        $this->assertDatabaseCount('users', 2);
        $this->getJson("/api/salas/{$sala->codigo}/estado")->assertNotFound()->assertJsonPath('message', 'Esta sala ya no existe: su dueño la eliminó o pasó mucho tiempo sin uso.');
        $this->get("/salas/{$sala->codigo}")->assertRedirect();
    }

    public function test_las_salas_se_eliminan_tras_tres_horas_sin_nadie_conectado(): void
    {
        [$vieja] = $this->conRonda();
        $enUso = $this->sala();
        $this->travel(179)->minutes();
        $this->artisan('ruleta:limpiar-salas')->assertSuccessful();
        $this->assertSame(2, Sala::count());
        // Ana sigue con esta sala abierta; la otra cumple las 3 horas.
        $enUso->jugadores()->update(['ultima_conexion' => now()]);
        $this->travel(2)->minutes();
        $this->artisan('ruleta:limpiar-salas')->assertSuccessful();
        $this->assertNull($vieja->fresh());
        $this->assertNotNull($enUso->fresh());
        $this->assertDatabaseCount('apuestas', 0);
    }

    public function test_el_login_se_limita_tras_diez_intentos_por_correo(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/login', ['email' => 'ana@x.test', 'password' => 'incorrecta1'])->assertStatus(401);
        }
        $this->postJson('/api/login', ['email' => 'ana@x.test', 'password' => 'incorrecta1'])->assertStatus(429);
    }
}
