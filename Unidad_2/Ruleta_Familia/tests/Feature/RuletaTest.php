<?php

namespace Tests\Feature;

use App\Events\SalaActualizada;
use App\Exceptions\ColorOcupadoException;
use App\Exceptions\RuletaException;
use App\Exceptions\SaldoInicialInvalidoException;
use App\Exceptions\SaldoInsuficienteException;
use App\Models\Jugador;
use App\Models\Recarga;
use App\Models\Sala;
use App\Models\User;
use App\Services\ApuestaService;
use App\Services\PresenciaService;
use App\Services\RondaService;
use App\Services\SalaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class RuletaTest extends TestCase
{
    use RefreshDatabase;

    private function mesa(int $cantidad = 2): array
    {
        Event::fake([SalaActualizada::class]);
        // Hora fija: un ajuste del reloj de Docker no altera los plazos de la ronda.
        $this->freezeTime();
        $sala = Sala::create(['codigo' => 'ABC123', 'capacidad' => $cantidad, 'duracion_segundos' => 30, 'publica' => true]);
        $jugadores = collect();
        for ($i = 0; $i < $cantidad; $i++) {
            $usuario = User::factory()->create(['name' => 'Jugador '.$i, 'email' => "jugador{$i}@ruleta.test"]);
            $jugadores->push($sala->jugadores()->create(['user_id' => $usuario->id, 'nombre' => $usuario->name, 'saldo_centavos' => 10000, 'listo' => true, 'ultima_conexion' => now()]));
        }
        $sala->update(['administrador_id' => $jugadores[0]->id]);

        return [$sala, $jugadores];
    }

    // Firma un JWT para el usuario del jugador (o un User) y lo envía como Authorization: Bearer.
    private function como(Jugador|User $quien): static
    {
        $usuario = $quien instanceof User ? $quien : User::findOrFail($quien->user_id);
        // Cada petición de prueba debe leer su propio token, como en un proceso PHP nuevo.
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return $this->withToken(JWTAuth::fromUser($usuario));
    }

    public function test_la_vista_de_sala_renderiza_la_configuracion_del_navegador(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->como($jugadores[0])
            ->get('/salas/ABC123')
            ->assertOk()
            ->assertSee('window.ruletaConfig', false)
            ->assertSee('ABC123');
    }

    public function test_crear_sala_guarda_dinero_sin_redondeo_y_al_administrador(): void
    {
        $andrea = User::factory()->create(['name' => 'Andrea']);
        $this->como($andrea)->postJson('/api/salas', ['monto' => '25.35', 'capacidad' => 4, 'duracion_segundos' => 30])
            ->assertCreated()->assertJsonStructure(['codigo', 'url']);
        $jugador = Jugador::firstOrFail();
        $this->assertSame(2535, $jugador->saldo_centavos);
        $this->assertSame('Andrea', $jugador->nombre);
        $this->assertSame($andrea->id, $jugador->user_id);
        $this->assertSame($jugador->id, Sala::first()->administrador_id);
    }

    public function test_ingreso_rechaza_saldo_menor_al_minimo(): void
    {
        $this->como(User::factory()->create())->postJson('/api/salas', ['monto' => '4.99', 'capacidad' => 4, 'duracion_segundos' => 30])
            ->assertUnprocessable()->assertJsonValidationErrors('monto');
        $this->assertDatabaseCount('jugadores', 0);
    }

    public function test_un_usuario_no_se_duplica_y_se_respeta_la_capacidad(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->delete();
        $invitado = User::factory()->create(['name' => 'Invitado']);
        $this->como($invitado)->postJson('/api/salas/unirse', ['monto' => '20', 'codigo' => 'abc123'])->assertCreated();
        $this->como($invitado)->postJson('/api/salas/unirse', ['monto' => '20', 'codigo' => 'ABC123'])->assertOk();
        $this->assertDatabaseCount('jugadores', 2);
        $this->como(User::factory()->create(['name' => 'Extra']))->postJson('/api/salas/unirse', ['monto' => '20', 'codigo' => 'ABC123'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($invitado)->postJson('/api/salas/unirse', ['monto' => '20', 'codigo' => 'ZZZ999'])->assertJsonValidationErrors('codigo');
    }

    public function test_solo_el_administrador_puede_iniciar(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/iniciar')->assertForbidden();
    }

    public function test_se_necesitan_todos_los_jugadores_listos_y_conectados(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['listo' => false]);
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/iniciar')->assertUnprocessable();
        $jugadores[1]->update(['listo' => true, 'ultima_conexion' => now()->subSeconds(30)]);
        $this->postJson('/api/salas/ABC123/iniciar')->assertUnprocessable();
        $jugadores[1]->update(['ultima_conexion' => now()]);
        $this->postJson('/api/salas/ABC123/iniciar')->assertOk();
        $this->postJson('/api/salas/ABC123/iniciar')->assertUnprocessable();
        $this->assertDatabaseCount('rondas', 1);
    }

    public function test_dos_jugadores_pueden_iniciar_una_sala_de_cuatro(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $sala->update(['capacidad' => 4]);
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/iniciar')->assertOk();
    }

    public function test_hasta_dos_personas_por_color_y_varias_apuestas_por_jugador(): void
    {
        [$sala, $jugadores] = $this->mesa(3);
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $datos = ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => '5.25'];
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/apuestas', $datos)->assertOk();
        $this->postJson('/api/salas/ABC123/apuestas', [...$datos, 'color' => 'rojo', 'monto' => '8'])->assertOk();
        // El mismo jugador no repite color; una segunda persona sí puede; la tercera ya no.
        $this->postJson('/api/salas/ABC123/apuestas', $datos)->assertJsonValidationErrors(['color' => 'Ya elegiste']);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/apuestas', $datos)->assertOk();
        $this->como($jugadores[2])->postJson('/api/salas/ABC123/apuestas', $datos)->assertJsonValidationErrors(['color' => '2 personas']);
        $this->assertSame(8675, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(9475, $jugadores[1]->fresh()->saldo_centavos);
        $this->assertSame(10000, $jugadores[2]->fresh()->saldo_centavos);
        $this->assertDatabaseCount('apuestas', 3);
    }

    public function test_rechaza_montos_invalidos_saldo_insuficiente_y_colores_inexistentes(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->como($jugadores[0]);
        foreach (['-1', '0', '4.99', '100.01', '5.001', 'abc', '1e4'] as $monto) {
            $this->postJson('/api/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => $monto])->assertUnprocessable();
        }
        $this->postJson('/api/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'invisible', 'monto' => '5'])->assertUnprocessable();
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
    }

    public function test_el_servidor_rechaza_apuestas_al_vencer_el_plazo_aunque_scheduler_no_haya_cerrado(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->travel(31)->seconds();
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => '5'])->assertUnprocessable();
        $this->assertDatabaseCount('apuestas', 0);
    }

    public function test_resolver_paga_un_solo_ganador_y_no_repite_el_pago(): void
    {
        // Un jugador por cada color de la rueda casino (10 base + plateado ×2 + dorado ×3).
        $colores = (new Sala(['tipo' => 'casino']))->ruleta()->colores();
        [$sala, $jugadores] = $this->mesa(count($colores));
        $servicio = app(RondaService::class);
        $ronda = $servicio->iniciar($sala, $jugadores[0]);
        foreach ($colores as $i => $color) {
            app(ApuestaService::class)->apostar($jugadores[$i], $ronda->id, $color['id'], 500);
        }
        $this->assertFalse($servicio->resolver($ronda));
        $this->travel(31)->seconds();
        $this->assertTrue($servicio->resolver($ronda));
        $ganadora = $ronda->apuestas()->where('premio_centavos', '>', 0)->sole();
        // Gana lo mismo que se le descontó: $5 normal, $10 plateado, $15 dorado; y recupera lo apostado.
        $this->assertSame($ganadora->monto_centavos, $ganadora->premio_centavos);
        $this->assertSame(10000 + $ganadora->premio_centavos, $ganadora->jugador->saldo_centavos);
        $total = 10000 * count($colores) - (int) $ronda->apuestas()->sum('monto_centavos') + $ganadora->monto_centavos + $ganadora->premio_centavos;
        $this->assertSame($total, (int) Jugador::sum('saldo_centavos'));
        $this->assertFalse($servicio->resolver($ronda));
        $this->assertSame($total, (int) Jugador::sum('saldo_centavos'));
        $this->assertSame(0, Jugador::where('listo', true)->count());
        $this->assertContains($ronda->fresh()->color_ganador, array_column($sala->ruleta()->colores(), 'id'));
    }

    public function test_una_ronda_sin_apuestas_tambien_se_resuelve_y_scheduler_es_repetible(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->travel(31)->seconds();
        $this->artisan('ruleta:resolver')->assertExitCode(0);
        $color = $ronda->fresh()->color_ganador;
        $this->artisan('ruleta:resolver')->assertExitCode(0);
        $this->assertSame($color, $ronda->fresh()->color_ganador);
        $this->assertSame(20000, (int) Jugador::sum('saldo_centavos'));
    }

    public function test_token_obligatorio_y_saldo_no_expuesto_a_otros(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->getJson('/api/salas/ABC123/estado')->assertUnauthorized();
        $this->como(User::factory()->create())->getJson('/api/salas/ABC123/estado')->assertForbidden();
        $response = $this->como($jugadores[0])->getJson('/api/salas/ABC123/estado')->assertOk();
        $response->assertJsonPath('yo.saldo_centavos', 10000);
        $this->assertArrayNotHasKey('saldo_centavos', $response->json('jugadores.1'));
    }

    public function test_no_se_puede_apostar_con_identidad_enviada_por_el_cliente(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde', 'monto' => '5', 'jugador_id' => $jugadores[1]->id, 'saldo_centavos' => 999999])->assertOk();
        $this->assertSame(9500, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_rollback_devuelve_saldo_libera_color_y_no_paga_dos_veces(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $apuesta = app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'verde', 735);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertUnprocessable()->assertJsonValidationErrors(['apuesta' => 'no es tuya']);
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertOk();
        $this->postJson('/api/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertUnprocessable();
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
        app(ApuestaService::class)->apostar($jugadores[1], $ronda->id, 'verde', 500);
        $this->assertDatabaseCount('apuestas', 1);
    }

    public function test_varios_colores_del_mismo_jugador_se_liquidan_solo_por_el_color_ganador(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $servicio = app(RondaService::class);
        $ronda = $servicio->iniciar($sala, $jugadores[0]);
        // Hasta 3 colores por persona: $5 verde + $10 plateado + $15 dorado = $30; el cuarto se rechaza.
        foreach (['verde', 'plateado', 'dorado'] as $color) {
            app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, $color, 500);
        }
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'rojo', 'monto' => '5'])
            ->assertJsonValidationErrors(['color' => 'hasta 3 colores']);
        $this->assertSame(7000, $jugadores[0]->fresh()->saldo_centavos);
        $this->travel(31)->seconds();
        $this->assertTrue($servicio->resolver($ronda));
        $ganadora = $ronda->apuestas()->where('premio_centavos', '>', 0)->first();
        $acerto = in_array($ronda->fresh()->color_ganador, ['verde', 'plateado', 'dorado'], true);
        $this->assertSame($acerto, $ganadora !== null);
        $final = 7000 + ($ganadora ? $ganadora->monto_centavos * 2 : 0);
        $this->assertSame($final, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertFalse($servicio->resolver($ronda));
        $this->assertSame($final, $jugadores[0]->fresh()->saldo_centavos);
    }

    public function test_rollback_no_se_admite_despues_del_cierre(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $apuesta = app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'verde', 500);
        $this->travel(31)->seconds();
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertUnprocessable();
        $this->assertSame(9500, $jugadores[0]->fresh()->saldo_centavos);
    }

    public function test_al_menos_dos_jugadores_y_saldo_suficiente(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['activo' => false]);
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/iniciar')->assertUnprocessable();
        $jugadores[1]->update(['activo' => true, 'saldo_centavos' => 0]);
        $this->postJson('/api/salas/ABC123/iniciar')->assertUnprocessable();
    }

    public function test_desconexion_se_retira_30_segundos_despues_del_umbral_y_puede_volver(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['ultima_conexion' => now()->subSeconds(54)]);
        app(PresenciaService::class)->limpiarSala($sala);
        $this->assertTrue($jugadores[1]->fresh()->activo);
        $this->travel(2)->seconds();
        app(PresenciaService::class)->limpiarSala($sala);
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/volver')->assertOk();
        $this->assertTrue($jugadores[1]->fresh()->activo);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_reingreso_rechaza_sala_llena_sin_cambiar_saldo_ni_identidad(): void
    {
        [$sala, $jugadores] = $this->mesa();
        app(PresenciaService::class)->retirar($sala, $jugadores[1]);
        $sala->jugadores()->create(['nombre' => 'Nuevo', 'saldo_centavos' => 5000, 'ultima_conexion' => now()]);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/volver')->assertUnprocessable();
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_admin_quita_jugadores_y_la_salida_transfiere_el_rol(): void
    {
        [$sala, $jugadores] = $this->mesa(3);
        $jugadores[2]->update(['saldo_centavos' => 0]);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/jugadores/'.$jugadores[2]->id.'/quitar')->assertForbidden();
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/jugadores/'.$jugadores[2]->id.'/quitar')->assertOk();
        $this->assertTrue($jugadores[2]->fresh()->expulsado);
        $this->como($jugadores[2])->postJson('/api/salas/ABC123/volver')->assertUnprocessable();
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/salir')->assertOk();
        $this->assertSame($jugadores[1]->id, $sala->fresh()->administrador_id);
    }

    public function test_expulsado_no_puede_volver_ni_por_el_formulario_de_unirse(): void
    {
        [$sala, $jugadores] = $this->mesa(3);
        app(PresenciaService::class)->retirar($sala, $jugadores[2], $jugadores[0]);
        $this->como($jugadores[2]);
        $this->postJson('/api/salas/ABC123/volver')->assertUnprocessable()->assertJsonValidationErrors('sala');
        $this->postJson('/api/salas/unirse', ['codigo' => 'abc123', 'monto' => '10'])->assertUnprocessable()->assertJsonValidationErrors('sala');
        $this->assertFalse($jugadores[2]->fresh()->activo);
        $this->assertTrue($jugadores[2]->fresh()->expulsado);
        $this->assertDatabaseCount('jugadores', 3);
    }

    public function test_retirado_sin_saldo_recarga_y_vuelve_con_la_misma_identidad(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['saldo_centavos' => 0]);
        app(PresenciaService::class)->retirar($sala, $jugadores[1]);
        $this->como($jugadores[1]);
        $this->postJson('/api/salas/ABC123/volver')->assertUnprocessable()->assertJsonValidationErrors('saldo');
        $this->postJson('/api/salas/ABC123/recargar', ['monto' => '12.34'])->assertOk()->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'aprobar'));
        $this->assertSame(0, $jugadores[1]->fresh()->saldo_centavos);
        $recarga = Recarga::where('jugador_id', $jugadores[1]->id)->sole();
        $this->como($jugadores[0])->postJson("/api/salas/ABC123/recargas/{$recarga->id}/responder", ['aprobar' => true])->assertOk();
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/volver')->assertOk();
        $this->assertTrue($jugadores[1]->fresh()->activo);
        $this->assertFalse($jugadores[1]->fresh()->expulsado);
        $this->assertSame(1234, $jugadores[1]->fresh()->saldo_centavos);
        $this->assertDatabaseCount('jugadores', 2);
    }

    public function test_retirado_con_saldo_puede_volver_pero_no_reserva_plaza_al_recargar(): void
    {
        [$sala, $jugadores] = $this->mesa();
        app(PresenciaService::class)->retirar($sala, $jugadores[1]);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/volver')->assertOk();
        app(PresenciaService::class)->retirar($sala, $jugadores[1]->fresh());
        $sala->jugadores()->create(['nombre' => 'Nueva plaza', 'saldo_centavos' => 1000, 'ultima_conexion' => now()]);
        $this->postJson('/api/salas/ABC123/recargar', ['monto' => '5'])->assertOk();
        $recarga = Recarga::where('jugador_id', $jugadores[1]->id)->sole();
        $this->como($jugadores[0])->postJson("/api/salas/ABC123/recargas/{$recarga->id}/responder", ['aprobar' => true])->assertOk();
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/volver')->assertUnprocessable();
        $this->assertFalse($jugadores[1]->fresh()->activo);
        $this->assertSame(10500, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_no_se_puede_recargar_un_jugador_ajeno_a_la_sala(): void
    {
        [$sala, $jugadores] = $this->mesa();
        Sala::create(['codigo' => 'OTRA12', 'capacidad' => 2, 'duracion_segundos' => 30]);
        $this->como($jugadores[1])->postJson('/api/salas/OTRA12/recargar', ['monto' => '10'])->assertForbidden();
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_recarga_simulada_permite_continuar_y_valida_limites(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $jugadores[0]->update(['saldo_centavos' => 0, 'listo' => false]);
        $this->como($jugadores[0])->postJson('/api/salas/ABC123/recargar', ['monto' => '12.34'])->assertOk();
        $this->assertSame(1234, $jugadores[0]->fresh()->saldo_centavos);
        foreach (['-1', '4.99', '5.001', '1000000'] as $monto) {
            $this->postJson('/api/salas/ABC123/recargar', ['monto' => $monto])->assertUnprocessable();
        }
        $this->postJson('/api/salas/ABC123/listo', ['listo' => true])->assertOk();
    }

    public function test_salas_publicas_no_muestran_privadas_llenas_o_en_juego(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->get('/')->assertDontSee('ABC123');
        $sala->update(['publica' => true, 'capacidad' => 10]);
        $this->get('/')->assertSee('ABC123');
        Sala::create(['codigo' => 'VACIA1', 'capacidad' => 4, 'duracion_segundos' => 30, 'publica' => true]);
        $this->get('/')->assertDontSee('VACIA1');
        app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->get('/')->assertDontSee('ABC123');
    }

    public function test_salas_recientes_pertenecen_al_usuario_y_conservan_el_acceso(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $this->como($jugadores[0])->getJson('/api/mis-salas')->assertOk()->assertJsonPath('salas.0.codigo', 'ABC123');
        $this->como(User::factory()->create())->getJson('/api/mis-salas')->assertOk()->assertJsonCount(0, 'salas');
        $this->get('/salas/ABC123')->assertOk();
        $this->como($jugadores[0])->postJson('/api/salas/unirse', ['codigo' => 'ABC123'])->assertOk()->assertJsonPath('codigo', 'ABC123');
        $this->assertDatabaseCount('jugadores', 2);
    }

    public function test_las_apuestas_del_retirado_se_conservan_y_no_puede_seguir_apostando(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        app(ApuestaService::class)->apostar($jugadores[1], $ronda->id, 'verde', 500);
        app(PresenciaService::class)->retirar($sala, $jugadores[1], $jugadores[0]);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'rojo', 'monto' => '5'])->assertForbidden();
        $this->assertDatabaseCount('apuestas', 1);
        $this->getJson('/api/salas/ABC123/estado')->assertOk()->assertJsonPath('yo.activo', false);
    }

    public function test_excepcion_propia_deshace_la_transaccion_completa(): void
    {
        [$sala, $jugadores] = $this->mesa(3);
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'verde', 500);
        app(ApuestaService::class)->apostar($jugadores[2], $ronda->id, 'verde', 500);
        try {
            app(ApuestaService::class)->apostar($jugadores[1], $ronda->id, 'verde', 700);
            $this->fail('Se esperaba ColorOcupadoException');
        } catch (ColorOcupadoException $e) {
            $this->assertInstanceOf(RuletaException::class, $e);
            $this->assertSame('color', $e->campo());
        }
        // Atomicidad: el rechazo no dejó el saldo descontado ni una apuesta a medias.
        $this->assertSame(10000, $jugadores[1]->fresh()->saldo_centavos);
        $this->assertDatabaseCount('apuestas', 2);
    }

    public function test_excepcion_propia_responde_422_y_queda_en_el_log(): void
    {
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturn($log);
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->como($jugadores[1])
            ->postJson('/api/salas/ABC123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'rojo', 'monto' => '999'])
            ->assertUnprocessable()->assertJsonValidationErrors('monto');
        Log::shouldHaveReceived('channel')->with('ruleta')->atLeast()->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($mensaje) => str_contains($mensaje, 'SaldoInsuficienteException'))->once();
        Log::shouldHaveReceived('info')->withArgs(fn ($mensaje) => $mensaje === 'Ronda iniciada')->once();
    }

    public function test_los_servicios_se_inyectan_desde_el_contenedor(): void
    {
        $this->assertInstanceOf(RondaService::class, app(RondaService::class));
        $this->expectException(SaldoInsuficienteException::class);
        [$sala, $jugadores] = $this->mesa();
        $jugadores[1]->update(['saldo_centavos' => 0]);
        app(PresenciaService::class)->retirar($sala, $jugadores[1]);
        app(PresenciaService::class)->reincorporar($sala, $jugadores[1]);
    }

    public function test_permiso_denegado_es_excepcion_propia_403_con_log(): void
    {
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturn($log);
        [$sala, $jugadores] = $this->mesa();
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/iniciar')
            ->assertForbidden()->assertJsonPath('message', 'Solo el administrador puede iniciar una ronda.');
        Log::shouldHaveReceived('warning')->withArgs(fn ($mensaje, $contexto) => str_contains($mensaje, 'AccesoDenegadoException')
            && $contexto['usuario'] === $jugadores[1]->user_id)->once();
    }

    public function test_crear_y_unirse_pasan_por_sala_service(): void
    {
        $this->assertInstanceOf(SalaService::class, app(SalaService::class));
        $ana = User::factory()->create(['name' => 'Ana']);
        $this->como($ana)->postJson('/api/salas', ['capacidad' => 4, 'duracion_segundos' => 30, 'monto' => '2'])
            ->assertUnprocessable()->assertJsonValidationErrors('monto');
        $this->assertSame(0, Sala::count());
        $this->como($ana)->postJson('/api/salas/unirse', ['codigo' => 'NOEXIS'])
            ->assertUnprocessable()->assertJsonPath('errors.codigo.0', 'No existe una sala con ese código.');
        $sala = app(SalaService::class)->crear($ana, ['capacidad' => 2, 'duracion_segundos' => 30], 1000);
        $this->assertSame($sala->administrador_id, $sala->jugadores()->value('id'));
        $this->expectException(SaldoInicialInvalidoException::class);
        app(SalaService::class)->unirse(User::factory()->create(['name' => 'Beto']), $sala, null);
    }

    public function test_login_entrega_un_jwt_firmado_con_el_nombre_en_los_claims(): void
    {
        User::factory()->create(['name' => 'Ana', 'email' => 'ana@ruleta.test', 'password' => 'secreto123']);
        $this->postJson('/api/login', ['email' => 'ana@ruleta.test', 'password' => 'otra-clave'])->assertUnauthorized();
        $respuesta = $this->postJson('/api/login', ['email' => 'ana@ruleta.test', 'password' => 'secreto123'])
            ->assertOk()->assertJsonPath('token_type', 'bearer')->assertJsonPath('usuario', 'Ana');
        $partes = explode('.', $respuesta->json('access_token'));
        $this->assertCount(3, $partes);
        $claims = json_decode(base64_decode(strtr($partes[1], '-_', '+/')), true);
        $this->assertSame('Ana', $claims['name']);
        $this->assertArrayHasKey('exp', $claims);
        $this->withToken($respuesta->json('access_token'))->getJson('/api/me')->assertOk()->assertJsonPath('name', 'Ana');
    }

    public function test_un_token_alterado_se_rechaza_con_401(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        [$cabecera, $payload, $firma] = explode('.', JWTAuth::fromUser($ana));
        $falso = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $falso['sub'] = '999';
        $alterado = $cabecera.'.'.rtrim(strtr(base64_encode(json_encode($falso)), '+/', '-_'), '=').'.'.$firma;
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();
        $this->withToken($alterado)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_registro_crea_cuenta_con_nombre_unico_y_logout_invalida_el_token(): void
    {
        $token = $this->postJson('/api/registro', ['name' => 'Pablo', 'email' => 'pablo@ruleta.test', 'password' => 'clave-segura'])
            ->assertCreated()->json('access_token');
        $this->postJson('/api/registro', ['name' => 'pablo', 'email' => 'otro@ruleta.test', 'password' => 'clave-segura'])->assertJsonValidationErrors('name');
        $this->postJson('/api/registro', ['name' => 'Paul', 'email' => 'pablo@ruleta.test', 'password' => 'corta'])->assertJsonValidationErrors(['email', 'password']);
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_la_identidad_sale_del_token_y_no_de_otro_jugador(): void
    {
        [$sala, $jugadores] = $this->mesa();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        // Jugador 1 intenta cancelar la apuesta de Jugador 0 con su propio token: no es suya.
        $apuesta = app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'verde', 500);
        $this->como($jugadores[1])->postJson('/api/salas/ABC123/apuestas/'.$apuesta->id.'/cancelar')->assertUnprocessable();
        $this->assertDatabaseHas('apuestas', ['id' => $apuesta->id]);
    }
}
