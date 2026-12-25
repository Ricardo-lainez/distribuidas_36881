<?php

namespace Tests\Feature;

use App\Events\SalaActualizada;
use App\Models\Castigo;
use App\Models\Jugador;
use App\Models\Recarga;
use App\Models\Sala;
use App\Models\User;
use App\Services\ApuestaService;
use App\Services\RondaService;
use App\Services\Tipos\RuletaCasino;
use App\Services\Tipos\RuletaPenitencias;
use App\Services\Tipos\RuletaPremios;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Versión familiar: ruleta casino con plateado/dorado, ruleta de premios y ruleta de penitencias.
 */
class FamiliaTest extends TestCase
{
    use RefreshDatabase;

    private const PREMIOS = ['Postre extra', 'Elegir la película', 'No lavar platos', 'Un abrazo grupal'];

    private const PENITENCIAS = ['Contar un chiste', 'Cantar una canción', 'Bailar 30 segundos'];

    private function mesa(string $tipo, int $cantidad = 2, ?array $textos = null): array
    {
        Event::fake([SalaActualizada::class]);
        // Hora fija: un ajuste del reloj de Docker no altera los plazos de la ronda.
        $this->freezeTime();
        $sala = Sala::create(['codigo' => 'FAM123', 'capacidad' => 10, 'duracion_segundos' => 30, 'tipo' => $tipo, 'textos' => $textos]);
        $jugadores = collect();
        for ($i = 0; $i < $cantidad; $i++) {
            $usuario = User::factory()->create(['name' => 'Familiar '.$i, 'email' => "familiar{$i}@ruleta.test"]);
            $jugadores->push($sala->jugadores()->create([
                'user_id' => $usuario->id, 'nombre' => $usuario->name, 'listo' => true, 'ultima_conexion' => now(),
                'saldo_centavos' => $tipo === 'casino' ? 10000 : 0,
            ]));
        }
        $sala->update(['administrador_id' => $jugadores[0]->id]);

        return [$sala->fresh(), $jugadores];
    }

    private function como(Jugador|User $quien): static
    {
        $usuario = $quien instanceof User ? $quien : User::findOrFail($quien->user_id);
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return $this->withToken(JWTAuth::fromUser($usuario));
    }

    public function test_casino_tiene_doce_colores_y_dorado_cobra_y_paga_el_triple(): void
    {
        [$sala, $jugadores] = $this->mesa('casino');
        $tipo = $sala->ruleta();
        $this->assertInstanceOf(RuletaCasino::class, $tipo);
        $this->assertCount(12, $tipo->colores());
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $dorado = app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'dorado', 500);
        $plateado = app(ApuestaService::class)->apostar($jugadores[1], $ronda->id, 'plateado', 500);
        $this->assertSame(1500, $dorado->monto_centavos);
        $this->assertSame(1000, $plateado->monto_centavos);
        $this->assertSame(8500, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(9000, $jugadores[1]->fresh()->saldo_centavos);
        // $5 al dorado descuenta $15; al acertar recupera los $15 y gana $15.
        $tipo->liquidar($ronda, 'dorado', $ronda->apuestas()->where('color', 'dorado')->get());
        $this->assertSame(1500, $dorado->fresh()->premio_centavos);
        $this->assertSame(11500, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(9000, $jugadores[1]->fresh()->saldo_centavos);
    }

    public function test_casino_dos_personas_aciertan_el_mismo_color_y_cada_una_gana_lo_suyo(): void
    {
        [$sala, $jugadores] = $this->mesa('casino', 3);
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $primera = app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'amarillo', 1000);
        app(ApuestaService::class)->apostar($jugadores[1], $ronda->id, 'amarillo', 700);
        // Si la primera cancela, su cupo queda libre para otra persona.
        app(ApuestaService::class)->cancelar($jugadores[0], $primera->id);
        app(ApuestaService::class)->apostar($jugadores[2], $ronda->id, 'amarillo', 1000);
        $sala->ruleta()->liquidar($ronda, 'amarillo', $ronda->apuestas()->where('color', 'amarillo')->orderBy('cupo')->get());
        // $7 apostados: recupera $7 y gana $7. $10 apostados: recupera $10 y gana $10.
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
        $this->assertSame(10700, $jugadores[1]->fresh()->saldo_centavos);
        $this->assertSame(11000, $jugadores[2]->fresh()->saldo_centavos);
    }

    public function test_recarga_en_casino_espera_la_aprobacion_del_administrador(): void
    {
        [, $jugadores] = $this->mesa('casino', 3);
        [$admin, $luis, $beto] = $jugadores;
        $this->como($luis)->postJson('/api/salas/FAM123/recargar', ['monto' => '20'])->assertOk();
        $this->postJson('/api/salas/FAM123/recargar', ['monto' => '20'])->assertJsonValidationErrors(['monto' => 'esperando']);
        $this->assertSame(10000, $luis->fresh()->saldo_centavos);
        $recarga = Recarga::where('jugador_id', $luis->id)->sole();
        $this->getJson('/api/salas/FAM123/estado')->assertJsonPath('mi_recarga.estado', 'pendiente')->assertJsonCount(0, 'recargas');
        $this->como($admin)->getJson('/api/salas/FAM123/estado')->assertJsonPath('recargas.0.nombre', 'Familiar 1')->assertJsonPath('recargas.0.centavos', 2000);

        // Otro jugador no puede aprobar; el administrador sí, y solo una vez.
        $this->como($beto)->postJson("/api/salas/FAM123/recargas/{$recarga->id}/responder", ['aprobar' => true])->assertForbidden();
        $this->como($admin)->postJson("/api/salas/FAM123/recargas/{$recarga->id}/responder", ['aprobar' => true])->assertOk();
        $this->postJson("/api/salas/FAM123/recargas/{$recarga->id}/responder", ['aprobar' => true])->assertUnprocessable();
        $this->assertSame(12000, $luis->fresh()->saldo_centavos);

        // Una denegada no suma; la del administrador se aplica directo.
        $this->como($beto)->postJson('/api/salas/FAM123/recargar', ['monto' => '50'])->assertOk();
        $otra = Recarga::where('jugador_id', $beto->id)->sole();
        $this->como($admin)->postJson("/api/salas/FAM123/recargas/{$otra->id}/responder", ['aprobar' => false])->assertOk();
        $this->assertSame(10000, $beto->fresh()->saldo_centavos);
        $this->assertSame('denegada', $otra->fresh()->estado);
        $this->postJson('/api/salas/FAM123/recargar', ['monto' => '10'])->assertOk()->assertJsonPath('mensaje', 'Saldo simulado recargado.');
        $this->assertSame(11000, $admin->fresh()->saldo_centavos);
    }

    public function test_casino_rechaza_dorado_si_el_triple_supera_el_saldo_y_el_rollback_devuelve_el_triple(): void
    {
        [$sala, $jugadores] = $this->mesa('casino');
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->como($jugadores[0])->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'dorado', 'monto' => '40'])
            ->assertUnprocessable()->assertJsonValidationErrors(['monto' => '3 veces']);
        $apuesta = app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'dorado', 1000);
        $this->assertSame(7000, $jugadores[0]->fresh()->saldo_centavos);
        app(ApuestaService::class)->cancelar($jugadores[0], $apuesta->id);
        $this->assertSame(10000, $jugadores[0]->fresh()->saldo_centavos);
    }

    public function test_casino_con_saldo_igual_todos_empiezan_con_el_saldo_del_creador(): void
    {
        [$ana, $luis, $beto] = [User::factory()->create(['name' => 'Ana']), User::factory()->create(['name' => 'Luis']), User::factory()->create(['name' => 'Beto'])];
        $base = ['tipo' => 'casino', 'publica' => true, 'capacidad' => 4, 'duracion_segundos' => 30];
        $igual = $this->como($ana)->postJson('/api/salas', [...$base, 'saldo_igual' => true, 'monto' => '50'])->assertCreated()->json('codigo');
        // Luis no escribe saldo y Beto intenta poner otro: los dos reciben los $50 del creador.
        $this->como($luis)->postJson('/api/salas/unirse', ['codigo' => $igual])->assertCreated();
        $this->como($beto)->postJson('/api/salas/unirse', ['codigo' => $igual, 'monto' => '900'])->assertCreated();
        $sala = Sala::where('codigo', $igual)->firstOrFail();
        $this->assertSame([5000, 5000, 5000], $sala->jugadores()->orderBy('id')->pluck('saldo_centavos')->all());
        $this->como($luis)->getJson("/api/salas/{$igual}/estado")->assertJsonPath('sala.saldo_igual', true)->assertJsonPath('sala.saldo_inicial_centavos', 5000);

        // Modo libre (por defecto): cada quien pone el suyo y es obligatorio.
        $libre = $this->como($ana)->postJson('/api/salas', [...$base, 'monto' => '50'])->assertCreated()->json('codigo');
        $this->como($luis)->postJson('/api/salas/unirse', ['codigo' => $libre])->assertJsonValidationErrors('monto');
        $this->como($luis)->postJson('/api/salas/unirse', ['codigo' => $libre, 'monto' => '20'])->assertCreated();
        $this->assertSame(2000, Sala::where('codigo', $libre)->firstOrFail()->jugadores()->where('user_id', $luis->id)->value('saldo_centavos'));
        $this->assertNull(Sala::where('codigo', $libre)->value('saldo_inicial_centavos'));
    }

    public function test_crear_sala_de_premios_valida_de_4_a_10_premios_y_no_pide_saldo(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $base = ['tipo' => 'premios', 'capacidad' => 6, 'duracion_segundos' => 30];
        $this->como($ana)->postJson('/api/salas', [...$base, 'textos' => ['Uno', 'Dos', 'Tres']])->assertJsonValidationErrors('textos');
        $this->como($ana)->postJson('/api/salas', [...$base, 'textos' => array_fill(0, 11, 'Premio')])->assertJsonValidationErrors('textos');
        $this->como($ana)->postJson('/api/salas', [...$base, 'textos' => ['Uno', '', 'Tres', 'Cuatro']])->assertJsonValidationErrors('textos.1');
        $codigo = $this->como($ana)->postJson('/api/salas', [...$base, 'textos' => self::PREMIOS])->assertCreated()->json('codigo');
        $sala = Sala::where('codigo', $codigo)->firstOrFail();
        $this->assertSame('premios', $sala->tipo);
        $this->assertSame(0, $sala->jugadores()->first()->saldo_centavos);
        $this->assertSame(self::PREMIOS, array_column($sala->ruleta()->colores(), 'texto'));
        // Es privada (visibilidad por defecto): queda esperando la aprobación del dueño.
        $this->como(User::factory()->create())->postJson('/api/salas/unirse', ['codigo' => $codigo])->assertStatus(202);
    }

    public function test_premios_un_color_por_jugador_un_dueno_por_color_y_un_solo_ganador(): void
    {
        [$sala, $jugadores] = $this->mesa('premios', 3, self::PREMIOS);
        $ronda = $this->como($jugadores[0])->postJson('/api/salas/FAM123/iniciar')->assertOk();
        $ronda = $sala->rondas()->firstOrFail();
        $this->como($jugadores[0])->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde'])->assertOk();
        $this->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'rojo'])->assertJsonValidationErrors(['color' => 'un color']);
        $this->como($jugadores[1])->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde'])->assertJsonValidationErrors('color');
        $this->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'morado'])->assertJsonValidationErrors('color');
        $this->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'rojo'])->assertOk();
        $this->assertSame(0, $jugadores[0]->fresh()->saldo_centavos);

        $this->travel(31)->seconds();
        $this->assertTrue(app(RondaService::class)->resolver($ronda));
        $ronda->refresh();
        $indice = array_search($ronda->color_ganador, ['verde', 'rojo', 'azul', 'amarillo'], true);
        $this->assertNotFalse($indice);
        $this->assertSame(self::PREMIOS[$indice], $ronda->resultado_texto);
        $this->assertLessThanOrEqual(1, $ronda->apuestas()->where('color', $ronda->color_ganador)->count());
        $this->como($jugadores[2])->getJson('/api/salas/FAM123/estado')->assertOk()
            ->assertJsonPath('sala.tipo', 'premios')->assertJsonPath('sala.usa_dinero', false)
            ->assertJsonPath('ronda.resultado_texto', self::PREMIOS[$indice])->assertJsonCount(4, 'sala.colores');
    }

    public function test_premios_no_usa_recargas_y_el_admin_edita_entre_rondas(): void
    {
        [$sala, $jugadores] = $this->mesa('premios', 2, self::PREMIOS);
        $this->como($jugadores[0])->postJson('/api/salas/FAM123/recargar', ['monto' => '10'])->assertJsonValidationErrors('monto');
        $nuevos = ['Helado', 'Pizza', 'Cine', 'Parque', 'Juego de mesa'];
        $this->como($jugadores[1])->postJson('/api/salas/FAM123/configurar', ['textos' => $nuevos])->assertForbidden();
        $this->como($jugadores[0])->postJson('/api/salas/FAM123/configurar', ['textos' => $nuevos])->assertOk();
        $this->assertCount(5, $sala->fresh()->ruleta()->colores());
        app(RondaService::class)->iniciar($sala, $jugadores[0]);
        $this->como($jugadores[0])->postJson('/api/salas/FAM123/configurar', ['textos' => self::PREMIOS])->assertJsonValidationErrors('textos');
    }

    public function test_penitencias_tiene_dorado_al_final_y_hasta_tres_personas_por_color(): void
    {
        [$sala, $jugadores] = $this->mesa('penitencias', 5, self::PENITENCIAS);
        $colores = $sala->ruleta()->colores();
        $this->assertInstanceOf(RuletaPenitencias::class, $sala->ruleta());
        $this->assertCount(4, $colores);
        $this->assertSame(['dorado', RuletaPenitencias::PASE], [end($colores)['id'], end($colores)['texto']]);
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        foreach ([0, 1, 2] as $i) {
            $this->assertSame($i + 1, app(ApuestaService::class)->apostar($jugadores[$i], $ronda->id, 'verde', 0)->cupo);
        }
        $this->como($jugadores[3])->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'verde'])
            ->assertJsonValidationErrors(['color' => '3 personas']);
        $this->como($jugadores[0])->postJson('/api/salas/FAM123/apuestas', ['ronda_id' => $ronda->id, 'color' => 'rojo'])
            ->assertJsonValidationErrors('color');
        $this->assertDatabaseCount('apuestas', 3);
    }

    public function test_penitencia_se_asigna_a_todos_los_del_color_y_dorado_da_pases(): void
    {
        [$sala, $jugadores] = $this->mesa('penitencias', 4, self::PENITENCIAS);
        $tipo = $sala->ruleta();
        $ronda = app(RondaService::class)->iniciar($sala, $jugadores[0]);
        app(ApuestaService::class)->apostar($jugadores[0], $ronda->id, 'rojo', 0);
        app(ApuestaService::class)->apostar($jugadores[1], $ronda->id, 'rojo', 0);
        app(ApuestaService::class)->apostar($jugadores[2], $ronda->id, 'dorado', 0);
        $tipo->liquidar($ronda, 'rojo', $ronda->apuestas()->where('color', 'rojo')->get());
        $this->assertSame(2, Castigo::where('texto', 'Cantar una canción')->where('estado', 'pendiente')->count());
        $tipo->liquidar($ronda, 'dorado', $ronda->apuestas()->where('color', 'dorado')->get());
        $this->assertSame(1, $jugadores[2]->fresh()->pases_venganza);
        $this->assertSame(0, $jugadores[3]->fresh()->pases_venganza);
    }

    public function test_pase_de_venganza_cobra_o_salva_y_se_gasta(): void
    {
        [$sala, $jugadores] = $this->mesa('penitencias', 3, self::PENITENCIAS);
        $jugadores[2]->update(['pases_venganza' => 2]);
        Castigo::create(['sala_id' => $sala->id, 'jugador_id' => $jugadores[1]->id, 'texto' => 'Contar un chiste']);

        $this->como($jugadores[0])->postJson('/api/salas/FAM123/venganza', ['accion' => 'cobrar', 'jugador_id' => $jugadores[1]->id])
            ->assertJsonValidationErrors(['venganza' => 'No tienes pases']);
        $this->como($jugadores[2])->postJson('/api/salas/FAM123/venganza', ['accion' => 'cobrar', 'jugador_id' => $jugadores[2]->id])
            ->assertJsonValidationErrors('venganza');
        $this->como($jugadores[2])->postJson('/api/salas/FAM123/venganza', ['accion' => 'cobrar', 'jugador_id' => $jugadores[0]->id, 'penitencia' => 2])
            ->assertOk()->assertJsonPath('mensaje', 'Cobraste a Familiar 0: Bailar 30 segundos');
        $this->assertDatabaseHas('castigos', ['jugador_id' => $jugadores[0]->id, 'origen' => 'venganza', 'aplicado_por_id' => $jugadores[2]->id]);
        $this->como($jugadores[2])->postJson('/api/salas/FAM123/venganza', ['accion' => 'salvar', 'jugador_id' => $jugadores[1]->id])->assertOk();
        $this->assertDatabaseHas('castigos', ['jugador_id' => $jugadores[1]->id, 'estado' => 'salvado']);
        $this->assertSame(0, $jugadores[2]->fresh()->pases_venganza);
        $this->como($jugadores[2])->postJson('/api/salas/FAM123/venganza', ['accion' => 'salvar', 'jugador_id' => $jugadores[0]->id])
            ->assertJsonValidationErrors('venganza');
    }

    public function test_penitencia_cumplida_la_marca_el_admin_o_quien_la_recibio(): void
    {
        [$sala, $jugadores] = $this->mesa('penitencias', 3, self::PENITENCIAS);
        $castigo = Castigo::create(['sala_id' => $sala->id, 'jugador_id' => $jugadores[1]->id, 'texto' => 'Contar un chiste']);
        $this->como($jugadores[2])->postJson("/api/salas/FAM123/castigos/{$castigo->id}/cumplido")->assertForbidden();
        $this->como($jugadores[0])->postJson("/api/salas/FAM123/castigos/{$castigo->id}/cumplido")->assertOk();
        $this->assertSame('cumplido', $castigo->fresh()->estado);
        $this->como($jugadores[0])->getJson('/api/salas/FAM123/estado')->assertJsonPath('castigos.0.estado', 'cumplido');
    }

    public function test_penitencias_valida_de_3_a_11_textos_mas_el_dorado(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $base = ['tipo' => 'penitencias', 'capacidad' => 12, 'duracion_segundos' => 30];
        $this->como($ana)->postJson('/api/salas', [...$base, 'textos' => ['Uno', 'Dos']])->assertJsonValidationErrors('textos');
        $this->como($ana)->postJson('/api/salas', [...$base, 'textos' => array_fill(0, 12, 'X')])->assertJsonValidationErrors('textos');
        $codigo = $this->como($ana)->postJson('/api/salas', [...$base, 'textos' => config('ruleta.penitencias_sugeridas')])->assertCreated()->json('codigo');
        $this->assertCount(RuletaPenitencias::MAX_COLORES, Sala::where('codigo', $codigo)->firstOrFail()->ruleta()->colores());
        $this->assertSame(RuletaPremios::MAX_COLORES, count(config('ruleta.premios_sugeridos')));
    }
}
