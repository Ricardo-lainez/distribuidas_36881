<?php

namespace Tests\Feature;

use App\Events\SalaActualizada;
use App\Models\Jugador;
use App\Models\Sala;
use App\Services\ApuestaService;
use App\Services\RondaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class RuletaTest extends TestCase
{
    use RefreshDatabase;

    private function mesa(int $cantidad = 2): array
    {
        Event::fake([SalaActualizada::class]);
        $sala = Sala::create(['codigo' => 'ABC123', 'capacidad' => $cantidad, 'duracion_segundos' => 30]);
        $jugadores = collect();
        for ($i = 0; $i < $cantidad; $i++) {
            $jugadores->push($sala->jugadores()->create(['nombre' => 'Jugador '.$i, 'saldo_centavos' => 10000, 'listo' => true, 'ultima_conexion' => now()]));
        }
        $sala->update(['administrador_id' => $jugadores[0]->id]);

        return [$sala, $jugadores];
    }

    public function test_la_vista_de_sala_renderiza_la_configuracion_del_navegador(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->withSession(['jugador_id' => $jugadores[0]->id])
            ->get('/salas/ABC123')
            ->assertOk()
            ->assertSee('window.ruletaConfig', false)
            ->assertSee('ABC123');
    }

    public function test_crear_sala_guarda_dinero_sin_redondeo_y_al_administrador(): void
    {
        $this->post('/salas', ['nombre' => 'Andrea', 'monto' => '25.35', 'capacidad' => 4, 'duracion_segundos' => 30])->assertRedirect();
        $jugador = Jugador::firstOrFail();
        $this->assertSame(2535, $jugador->saldo_centavos);
        $this->assertSame($jugador->id, Sala::first()->administrador_id);
        $this->assertSame($jugador->id, session('jugador_id'));
    }

    public function test_ingreso_rechaza_saldo_menor_al_minimo(): void
    {
        $this->post('/salas', ['nombre' => 'Andrea', 'monto' => '4.99', 'capacidad' => 4, 'duracion_segundos' => 30])->assertSessionHasErrors('monto');
        $this->assertDatabaseCount('jugadores', 0);
    }

    public function test_no_admite_nombres_duplicados_ni_jugadores_fuera_de_capacidad(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->delete();
        $this->post('/salas/unirse', ['nombre' => 'jugador 0', 'monto' => '20', 'codigo' => 'abc123'])->assertSessionHasErrors('nombre');
        $this->post('/salas/unirse', ['nombre' => 'Invitado', 'monto' => '20', 'codigo' => $sala->codigo])->assertRedirect();
        $this->post('/salas/unirse', ['nombre' => 'Extra', 'monto' => '20', 'codigo' => $sala->codigo])->assertSessionHasErrors('codigo');
    }

    public function test_solo_el_administrador_puede_iniciar(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/iniciar')->assertForbidden();
    }

    public function test_se_necesitan_todos_los_jugadores_listos_y_conectados(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['listo' => false]);
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
        $jugadores[1]->update(['listo' => true, 'ultima_conexion' => now()->subMinute()]);
        $this->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
        $jugadores[1]->update(['ultima_conexion' => now()]);
        $this->postJson('/salas/ABC123/iniciar')->assertOk();
        $this->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
        $this->assertDatabaseCount('rondas', 1);
    }

    public function test_no_se_inicia_una_sala_incompleta(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $sala->update(['capacidad' => 4]);
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
    }

    public function test_color_exclusivo_y_una_apuesta_por_jugador_sin_doble_descuento(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $datos = ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => '5.25'];
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/apuestas', $datos)->assertOk();
        $this->postJson('/salas/ABC123/apuestas', [...$datos, 'color' => 'rojo'])->assertUnprocessable();
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/apuestas', $datos)->assertUnprocessable();
        $this->assertSame(9475, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
        $this->assertDatabaseCount('apuestas', 1);
    }

    public function test_rechaza_montos_invalidos_saldo_insuficiente_y_colores_inexistentes(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $this->withSession(['jugador_id' => $jugadores[0]->id]);
        foreach (['-1', '0', '4.99', '100.01', '5.001', 'abc', '1e4'] as $monto) {
            $this->postJson('/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => $monto])->assertUnprocessable();
        }
        $this->postJson('/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'invisible', 'monto' => '5'])->assertUnprocessable();
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
    }

    public function test_el_servidor_rechaza_apuestas_al_vencer_el_plazo_aunque_scheduler_no_haya_cerrado(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $this->travel(31)->seconds();
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => '5'])->assertUnprocessable();
        $this->assertDatabaseCount('apuestas', 0);
    }

    public function test_resolver_paga_un_solo_ganador_y_no_repite_el_pago(): void
    {
        [$sala, $jugadores] = $this->mesa(10);
        $servicio = new RondaService;
        $ronda = $servicio->iniciar($sala, $jugadores[0]);
        foreach (config('ruleta.colores') as $i => $color) {
            (new ApuestaService)->apostar($jugadores[$i], $ronda->id, $color['id'], 500);
        }
        $this->assertFalse($servicio->resolver($ronda));
        $this->travel(31)->seconds();
        $this->assertTrue($servicio->resolver($ronda));
        $ganadora = $ronda->apuestas()->where('premio_centavos', '>', 0)->firstOrFail();
        $this->assertSame(5000, $ganadora->premio_centavos);
        $this->assertSame(14500, $ganadora->jugador->saldo_centavos);
        $this->assertSame(100000, (int) Jugador::sum('saldo_centavos'));
        $this->assertFalse($servicio->resolver($ronda));
        $this->assertSame(100000, (int) Jugador::sum('saldo_centavos'));
        $this->assertSame(0, Jugador::where('listo', true)->count());
        $this->assertContains($ronda->fresh()->color_ganador, array_column(config('ruleta.colores'), 'id'));
    }

    public function test_una_ronda_sin_apuestas_tambien_se_resuelve_y_scheduler_es_repetible(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $this->travel(31)->seconds();
        $this->artisan('ruleta:resolver')->assertExitCode(0);
        $color = $ronda->fresh()->color_ganador;
        $this->artisan('ruleta:resolver')->assertExitCode(0);
        $this->assertSame($color, $ronda->fresh()->color_ganador);
        $this->assertSame(20000, (int) Jugador::sum('saldo_centavos'));
    }

    public function test_sesion_obligatoria_y_saldo_no_expuesto_a_otros(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->getJson('/salas/ABC123/estado')->assertForbidden();
        $response = $this->withSession(['jugador_id' => $jugadores[0]->id])->getJson('/salas/ABC123/estado')->assertOk();
        $response->assertJsonPath('yo.saldo_centavos', 10000);
        $this->assertArrayNotHasKey('saldo_centavos', $response->json('jugadores.1'));
    }

    public function test_no_se_puede_apostar_con_identidad_enviada_por_el_cliente(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => '5', 'jugador_id' => $jugadores[1]->id, 'saldo_centavos' => 999999])->assertOk();
        $this->assertSame(9500, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }
}
