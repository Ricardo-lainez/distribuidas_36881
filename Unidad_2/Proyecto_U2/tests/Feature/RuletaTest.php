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
        $this->flushSession();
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
        $jugadores[1]->update(['listo' => true, 'ultima_conexion' => now()->subSeconds(30)]);
        $this->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
        $jugadores[1]->update(['ultima_conexion' => now()]);
        $this->postJson('/salas/ABC123/iniciar')->assertOk();
        $this->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
        $this->assertDatabaseCount('rondas', 1);
    }

    public function test_dos_jugadores_pueden_iniciar_una_sala_de_cuatro(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $sala->update(['capacidad' => 4]);
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/iniciar')->assertOk();
    }

    public function test_color_exclusivo_y_varias_apuestas_por_jugador(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $datos = ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => '5.25'];
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/apuestas', $datos)->assertOk();
        $this->postJson('/salas/ABC123/apuestas', [...$datos, 'color' => 'rojo', 'monto' => '8'])->assertOk();
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/apuestas', $datos)->assertUnprocessable();
        $this->assertSame(8675, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
        $this->assertDatabaseCount('apuestas', 2);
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

    public function test_rollback_devuelve_saldo_libera_color_y_no_paga_dos_veces(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $apuesta = (new ApuestaService)->apostar($jugadores[0], $ronda->id, 'verde', 735);
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertNotFound();
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertOk();
        $this->postJson('/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertNotFound();
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
        (new ApuestaService)->apostar($jugadores[1], $ronda->id, 'verde', 500);
        $this->assertDatabaseCount('apuestas', 1);
    }

    public function test_varios_colores_del_mismo_jugador_se_liquidan_solo_por_el_color_ganador(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $servicio = new RondaService;
        $ronda = $servicio->iniciar($sala, $jugadores[0]);
        foreach (config('ruleta.colores') as $color) {
            (new ApuestaService)->apostar($jugadores[0], $ronda->id, $color['id'], 500);
        }
        $this->assertSame(5000, $jugadores[0]->fresh()->saldo_centavos);
        $this->travel(31)->seconds();
        $this->assertTrue($servicio->resolver($ronda));
        $this->assertSame(1, $ronda->apuestas()->where('premio_centavos', '>', 0)->count());
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertFalse($servicio->resolver($ronda));
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
    }

    public function test_rollback_no_se_admite_despues_del_cierre(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        $apuesta = (new ApuestaService)->apostar($jugadores[0], $ronda->id, 'verde', 500);
        $this->travel(31)->seconds();
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertUnprocessable();
        $this->assertSame(9500, $jugadores[0]->fresh()->saldo_centavos);
    }

    public function test_al_menos_dos_jugadores_y_saldo_suficiente(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['activo' => false]);
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
        $jugadores[1]->update(['activo' => true, 'saldo_centavos' => 0]);
        $this->postJson('/salas/ABC123/iniciar')->assertUnprocessable();
    }

    public function test_desconexion_se_retira_30_segundos_despues_del_umbral_y_puede_volver(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['ultima_conexion' => now()->subSeconds(54)]);
        (new RondaService)->limpiarSala($sala);
        $this->assertTrue($jugadores[1]->fresh()->activo);
        $this->travel(2)->seconds();
        (new RondaService)->limpiarSala($sala);
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/volver')->assertOk();
        $this->assertTrue($jugadores[1]->fresh()->activo);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_reingreso_rechaza_sala_llena_sin_cambiar_saldo_ni_identidad(): void
    {
        [$sala, $jugadores] = $this->mesa();
        (new RondaService)->retirar($sala, $jugadores[1]);
        $sala->jugadores()->create(['nombre' => 'Nuevo', 'saldo_centavos' => 5000, 'ultima_conexion' => now()]);
        $this->withSession(['jugadores_salas' => [$sala->id => $jugadores[1]->id]])->postJson('/salas/ABC123/volver')->assertUnprocessable();
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_admin_quita_jugadores_y_la_salida_transfiere_el_rol(): void
    {
        [$sala, $jugadores] = $this->mesa(3);
        $jugadores[2]->update(['saldo_centavos' => 0]);
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/jugadores/'.$jugadores[2]->id.'/quitar')->assertForbidden();
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/jugadores/'.$jugadores[2]->id.'/quitar')->assertOk();
        $this->assertTrue($jugadores[2]->fresh()->expulsado);
        $this->withSession(['jugador_id' => $jugadores[2]->id])->postJson('/salas/ABC123/volver')->assertUnprocessable();
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/salir')->assertOk();
        $this->assertSame($jugadores[1]->id, $sala->fresh()->administrador_id);
    }

    public function test_retirado_sin_saldo_recarga_y_vuelve_con_la_misma_identidad(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['saldo_centavos' => 0]);
        (new RondaService)->retirar($sala, $jugadores[1], $jugadores[0]);
        $this->withSession(['jugador_id' => $jugadores[1]->id]);
        $this->postJson('/salas/ABC123/volver')->assertUnprocessable()->assertJsonValidationErrors('saldo');
        $this->postJson('/salas/ABC123/recargar', ['monto' => '12.34'])->assertOk();
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->postJson('/salas/ABC123/volver')->assertOk();
        $this->assertTrue($jugadores[1]->fresh()->activo);
        $this->assertFalse($jugadores[1]->fresh()->expulsado);
        $this->assertSame(1234, $jugadores[1]->fresh()->saldo_centavos);
        $this->assertDatabaseCount('jugadores', 2);
    }

    public function test_retirado_con_saldo_puede_volver_pero_no_reserva_plaza_al_recargar(): void
    {
        [$sala, $jugadores] = $this->mesa();
        (new RondaService)->retirar($sala, $jugadores[1], $jugadores[0]);
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/volver')->assertOk();
        (new RondaService)->retirar($sala, $jugadores[1]->fresh(), $jugadores[0]);
        $sala->jugadores()->create(['nombre' => 'Nueva plaza', 'saldo_centavos' => 1000, 'ultima_conexion' => now()]);
        $this->postJson('/salas/ABC123/recargar', ['monto' => '5'])->assertOk();
        $this->postJson('/salas/ABC123/volver')->assertUnprocessable();
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->assertSame(10500, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_no_se_puede_recargar_un_jugador_ajeno_a_la_sala(): void
    {
        [$sala, $jugadores] = $this->mesa();
        Sala::create(['codigo' => 'OTRA12', 'capacidad' => 2, 'duracion_segundos' => 30]);
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/OTRA12/recargar', ['monto' => '10'])->assertForbidden();
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_recarga_simulada_permite_continuar_y_valida_limites(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[0]->update(['saldo_centavos' => 0, 'listo' => false]);
        $this->withSession(['jugador_id' => $jugadores[0]->id])->postJson('/salas/ABC123/recargar', ['monto' => '12.34'])->assertOk();
        $this->assertSame(1234, $jugadores[0]->fresh()->saldo_centavos);
        foreach (['-1', '4.99', '5.001', '1000000'] as $monto) {
            $this->postJson('/salas/ABC123/recargar', ['monto' => $monto])->assertUnprocessable();
        }
        $this->postJson('/salas/ABC123/listo', ['listo' => true])->assertOk();
    }

    public function test_salas_publicas_no_muestran_privadas_llenas_o_en_juego(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->get('/')->assertDontSee('ABC123');
        $sala->update(['publica' => true, 'capacidad' => 10]);
        $this->get('/')->assertSee('ABC123');
        (new RondaService)->iniciar($sala, $jugadores[0]);
        $this->get('/')->assertDontSee('ABC123');
    }

    public function test_salas_recientes_pertenecen_a_la_sesion_y_conservan_el_acceso(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->withSession(['jugadores_salas' => [$sala->id => $jugadores[0]->id]])->get('/')->assertSee('ABC123');
        $this->get('/salas/ABC123')->assertOk();
        $this->post('/salas/unirse', ['codigo' => 'ABC123'])->assertRedirect('/salas/ABC123');
        $this->assertDatabaseCount('jugadores', 2);
    }

    public function test_las_apuestas_del_retirado_se_conservan_y_no_puede_seguir_apostando(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = (new RondaService)->iniciar($sala, $jugadores[0]);
        (new ApuestaService)->apostar($jugadores[1], $ronda->id, 'verde', 500);
        (new RondaService)->retirar($sala, $jugadores[1], $jugadores[0]);
        $this->withSession(['jugador_id' => $jugadores[1]->id])->postJson('/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'rojo', 'monto' => '5'])->assertForbidden();
        $this->assertDatabaseCount('apuestas', 1);
        $this->getJson('/salas/ABC123/estado')->assertOk()->assertJsonPath('yo.activo', false);
    }
}
