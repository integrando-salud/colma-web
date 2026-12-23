<?php

namespace Tests\Feature;

use App\Enums\MotivoInteraccion;
use App\Enums\MotivoReprogramacion;
use App\Http\Resources\Dashboard\PacienteListResource;
use App\Http\Resources\Dashboard\PacienteResource;
use App\Models\Alerta;
use App\Models\Diagnostico;
use App\Models\Entrenamiento;
use App\Models\EstadoAnimo;
use App\Models\Glucosa;
use App\Models\Interaccion;
use App\Models\Meta;
use App\Models\Paciente;
use App\Models\Pais;
use App\Models\PresionArterial;
use App\Models\TratamientoVersion;
use App\Models\User;
use App\Services\PacienteService;
use App\Services\UsuarioService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class PacienteServiceTest extends TestCase
{
    use RefreshDatabase;

    private PacienteService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->service = app(PacienteService::class);
    }

    public function test_query_get_pacientes_filtra_y_conserva_la_fecha_proxima_al_ordenar(): void
    {
        $usuario = $this->crearUsuario('operador');
        $usuario->assign(User::ROL_SUPERUSUARIO);
        $this->actingAs($usuario);
        $paciente = $this->crearPaciente(['nombre' => 'Ana', 'apellido' => 'Paz']);
        $this->crearInteraccion($paciente, ['nueva_fecha_contacto' => '2026-03-10']);

        $resultado = $this->service->queryGetPacientes([
            'nombre' => 'Ana', 'orderBy' => 'ingresos', 'orderDir' => 'ASC',
        ])->firstOrFail();

        $this->assertSame($paciente->id, $resultado->id);
        $this->assertSame('2026-03-10', substr((string) $resultado->nueva_fecha_contacto, 0, 10));
        $this->assertSame(
            $this->service->queryGetPacientes(['orderBy' => 'id; DROP TABLE pacientes', 'orderDir' => 'invalid'])->toSql(),
            $this->service->queryGetPacientes(['orderBy' => 'id_externo', 'orderDir' => 'desc'])->toSql(),
        );
    }

    public function test_query_get_pacientes_ordena_por_fecha_de_inicio_en_ambos_sentidos(): void
    {
        $usuario = $this->crearUsuario('operador-fechas');
        $usuario->assign(User::ROL_SUPERUSUARIO);
        $this->actingAs($usuario);

        $reciente = $this->crearPaciente(['fecha_enrolamiento' => '2026-08-11', 'id_externo' => '001']);
        $antiguo = $this->crearPaciente(['fecha_enrolamiento' => '2025-10-24', 'id_externo' => '004']);
        $intermedio = $this->crearPaciente(['fecha_enrolamiento' => '2025-11-30', 'id_externo' => '002']);
        $mismaFecha = $this->crearPaciente(['fecha_enrolamiento' => '2025-11-30', 'id_externo' => '003']);

        $ordenAscendente = [$antiguo->id, $intermedio->id, $mismaFecha->id, $reciente->id];

        foreach (['asc', 'desc'] as $direccion) {
            $ids = [];

            foreach ([1, 2] as $pagina) {
                $resultado = $this->service->queryGetPacientes([
                    'orderBy' => 'fecha_enrolamiento', 'orderDir' => $direccion,
                ])->paginate(2, ['*'], 'page', $pagina);

                $ids = array_merge($ids, $resultado->getCollection()->pluck('id')->all());
            }

            $this->assertSame(
                $direccion === 'asc' ? $ordenAscendente : array_reverse($ordenAscendente),
                $ids,
            );
        }
    }

    public function test_query_get_pacientes_busca_por_nombre_completo_e_id_externo(): void
    {
        $usuario = $this->crearUsuario('operador');
        $usuario->assign(User::ROL_SUPERUSUARIO);
        $this->actingAs($usuario);
        $paciente = $this->crearPaciente([
            'nombre' => 'Ana María',
            'apellido' => 'Paz Gómez',
            'id_externo' => 'RED-CAP-123',
        ]);

        $porNombreCompleto = $this->service->queryGetPacientes(['nombre' => 'Ana María Paz Gómez'])->get();
        $porIdExterno = $this->service->queryGetPacientes(['nombre' => 'RED-CAP-123'])->get();

        $this->assertSame([$paciente->id], $porNombreCompleto->pluck('id')->all());
        $this->assertSame([$paciente->id], $porIdExterno->pluck('id')->all());
    }

    public function test_store_paciente_crea_y_actualiza_el_paciente_usuario_y_diagnosticos(): void
    {
        $diagnostico = Diagnostico::create(['nombre' => 'Diabetes', 'activo' => true]);
        $datos = $this->datosPaciente(['diagnosticos' => [$diagnostico->id]]);

        $paciente = $this->service->storePaciente($datos);
        $this->assertSame('1990-02-01', $paciente->fecha_nacimiento->toDateString());
        $this->assertDatabaseHas('users', ['id' => $paciente->user_id, 'email' => $datos['email']]);
        $this->assertSame([$diagnostico->id], $paciente->diagnosticos->pluck('id')->all());

        $this->service->storePaciente(array_merge($datos, [
            'id' => $paciente->id, 'nombre' => 'Nombre actualizado', 'diagnosticos' => [], 'password' => null,
        ]));

        $this->assertDatabaseHas('pacientes', ['id' => $paciente->id, 'nombre' => 'Nombre actualizado']);
        $this->assertCount(0, $paciente->fresh()->diagnosticos);
    }

    public function test_get_datos_clinicos_combina_mediciones_y_respeta_el_rango(): void
    {
        $pais = Pais::create(['nombre' => 'Argentina', 'codigo' => 'AR', 'activo' => true]);
        $usuario = $this->crearUsuario('datos-clinicos');
        $usuario->pais()->associate($pais);
        $usuario->save();
        $this->actingAs($usuario);

        $paciente = $this->crearPaciente(['fecha_enrolamiento' => '2026-01-01']);
        Glucosa::create($this->datosGlucosa($paciente, '2026-02-01 08:00:00'));
        PresionArterial::create(array_merge(
            $this->datosPresion($paciente, '2026-02-02 09:00:00'),
            ['fecha_usuario' => '2026-01-15 13:05:00'],
        ));
        Glucosa::create($this->datosGlucosa($paciente, '2025-12-31 08:00:00'));

        $registros = $this->service->getDatosClinicos($paciente->id, 10, '01/02/2026', '02/02/2026');

        $this->assertSame(2, $registros->total());
        $this->assertSame('01/02/2026 05:00 AM', $registros->items()[0]['fecha']);
        $this->assertSame(90, $registros->items()[0]['glucosa_valor']);
        $this->assertSame('15/01/2026 10:05 AM', $registros->items()[1]['fecha']);
        $this->assertSame(110, $registros->items()[1]['presion_sistolica']);
    }

    public function test_cambiar_estado_alterna_el_valor_activo(): void
    {
        $paciente = $this->crearPaciente(['activo' => true]);
        $this->assertTrue($this->service->cambiarEstado($paciente));
        $this->assertFalse($paciente->fresh()->activo);
    }

    public function test_get_fechas_proximos_contactos_combina_y_formatea_las_fuentes(): void
    {
        $paciente = $this->crearPaciente();
        $this->crearInteraccion($paciente, ['nueva_fecha_contacto' => '2026-03-03', 'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS]);
        $this->crearAlerta($paciente, ['fecha_contacto' => '2026-03-02']);

        $fechas = $this->service->getFechasProximosContactos($paciente);

        $this->assertSame('02/03/2026', $fechas[0]['fecha']);
        $this->assertSame('Alerta clínica', $fechas[0]['motivo']);
        $this->assertSame('Seguimiento mensual 1', $fechas[1]['motivo']);
    }

    public function test_los_proximos_contactos_de_entrenamientos_inactivos_no_se_muestran(): void
    {
        $usuario = $this->crearUsuario('operador-entrenamiento-inactivo');
        $usuario->assign(User::ROL_SUPERUSUARIO);
        $this->actingAs($usuario);
        $paciente = $this->crearPaciente();
        $entrenamientoInactivo = $this->crearEntrenamiento($paciente, ['activo' => false]);
        $this->crearInteraccion($paciente, [
            'entrenamiento_id' => $entrenamientoInactivo->id,
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS,
            'nueva_fecha_contacto' => '2026-03-01',
        ]);
        $this->crearInteraccion($paciente, [
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS,
            'nueva_fecha_contacto' => '2026-03-02',
        ]);

        $this->assertSame(
            ['2026-03-02'],
            $this->service->getFechasProximosContactosProgramados($paciente)
                ->pluck('fecha')
                ->map->toDateString()
                ->all(),
        );
        $this->assertSame('2026-03-02', substr((string) $this->service->getFechaProximoContacto($paciente), 0, 10));
        $this->assertSame('2026-03-02', substr((string) $this->service->queryGetPacientes()->firstOrFail()->nueva_fecha_contacto, 0, 10));

        $this->service->cargarRelacionesParaResource($paciente);
        $recurso = (new PacienteListResource($paciente))->resolve();

        $this->assertSame('02/03/2026', $recurso['fecha_proximo_contacto']);
        $this->assertSame([
            ['fecha' => '02/03/2026', 'motivo' => 'Seguimiento mensual 1'],
        ], $recurso['proximos_contactos']);
    }

    public function test_los_proximos_contactos_de_entrenamiento_muestran_la_siguiente_etapa(): void
    {
        $paciente = $this->crearPaciente();
        $entrenamiento = $this->crearEntrenamiento($paciente);

        $this->crearInteraccion($paciente, [
            'fecha' => '2026-01-01',
            'motivo' => MotivoInteraccion::AGENDAR_CITA_ENTRENAMIENTO,
            'fecha_cita' => '2026-03-01',
            'nueva_fecha_contacto' => '2026-03-01',
        ]);
        $this->crearInteraccion($paciente, [
            'fecha' => '2026-01-02',
            'entrenamiento_id' => $entrenamiento->id,
            'motivo' => MotivoInteraccion::CITA_ENTRENAMIENTO,
            'nueva_fecha_contacto' => '2026-03-02',
        ]);
        $this->crearInteraccion($paciente, [
            'fecha' => '2026-01-03',
            'entrenamiento_id' => $entrenamiento->id,
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS,
            'nueva_fecha_contacto' => '2026-03-03',
        ]);

        foreach (range(1, 5) as $numero) {
            $this->crearInteraccion($paciente, [
                'fecha' => "2026-01-0".($numero + 3),
                'entrenamiento_id' => $entrenamiento->id,
                'motivo' => MotivoInteraccion::SEGUIMIENTO_MENSUAL,
                'nueva_fecha_contacto' => "2026-03-0".($numero + 3),
            ]);
        }

        $this->crearInteraccion($paciente, [
            'fecha' => '2026-01-09',
            'entrenamiento_id' => $entrenamiento->id,
            'motivo' => MotivoInteraccion::AGENDAR_CITA_FINAL,
            'fecha_cita' => '2026-03-09',
            'nueva_fecha_contacto' => '2026-03-09',
        ]);

        $motivos = collect($this->service->getFechasProximosContactos($paciente, 10))
            ->pluck('motivo')
            ->all();

        $this->assertSame([
            'Cita de entrenamiento',
            'Seguimiento 2 semanas luego del entrenamiento',
            'Seguimiento mensual 1',
            'Seguimiento mensual 2',
            'Seguimiento mensual 3',
            'Seguimiento mensual 4',
            'Seguimiento mensual 5',
            'Agendar cita final',
            'Cita final',
        ], $motivos);
    }

    public function test_los_proximos_contactos_del_piloto_finalizan_despues_del_tercer_seguimiento_mensual(): void
    {
        $paciente = $this->crearPaciente();
        $entrenamiento = $this->crearEntrenamiento($paciente, ['seguimientos_mensuales' => 3]);

        foreach (range(1, 3) as $numero) {
            $this->crearInteraccion($paciente, [
                'fecha' => "2026-01-0$numero",
                'entrenamiento_id' => $entrenamiento->id,
                'motivo' => MotivoInteraccion::SEGUIMIENTO_MENSUAL,
                'nueva_fecha_contacto' => "2026-03-0$numero",
            ]);
        }

        $motivos = collect($this->service->getFechasProximosContactos($paciente, 10))
            ->pluck('motivo')
            ->all();

        $this->assertSame([
            'Seguimiento mensual 2',
            'Seguimiento mensual 3',
            'Agendar cita final',
        ], $motivos);

        $this->assertSame(
            'Agendar cita final',
            MotivoInteraccion::SEGUIMIENTO_MENSUAL->siguienteMotivoContacto(3, $entrenamiento->seguimientos_mensuales),
        );
    }

    public function test_la_cita_de_entrenamiento_programada_se_usa_como_proximo_contacto(): void
    {
        $usuario = $this->crearUsuario('operador-citas');
        $usuario->assign(User::ROL_SUPERUSUARIO);
        $this->actingAs($usuario);
        $paciente = $this->crearPaciente();
        $this->crearInteraccion($paciente, [
            'contactado' => true,
            'fecha' => '2026-07-08',
            'motivo' => MotivoInteraccion::AGENDAR_CITA_ENTRENAMIENTO,
            'fecha_cita' => '2026-07-09',
            'nueva_fecha_contacto' => '2026-07-09',
        ]);

        $this->assertSame('2026-07-09', substr((string) $this->service->getFechaProximoContacto($paciente), 0, 10));
        $this->assertSame('2026-07-09', substr((string) $this->service->queryGetPacientes()->firstOrFail()->nueva_fecha_contacto, 0, 10));

        $this->service->cargarRelacionesParaResource($paciente);
        $detalle = (new PacienteResource($paciente))->resolve();

        $this->assertSame('09/07/2026', $detalle['fecha_proximo_contacto']);
        $this->assertSame('09/07/2026', $detalle['proximos_contactos'][0]['fecha']);
        $this->assertCount(1, $detalle['proximos_contactos']);
    }

    public function test_un_seguimiento_anticipado_avanza_la_ventana_en_listado_detalle_y_dashboard(): void
    {
        $this->travelTo(Carbon::parse('2026-11-03 15:00:00'));
        $promotor = $this->crearUsuario('promotor-seguimiento');
        $promotor->assign(User::ROL_PROMOTOR);
        $this->withoutVite()->actingAs($promotor);

        $paciente = $this->crearPaciente(['promotor_id' => $promotor->id]);
        $entrenamiento = $this->crearEntrenamiento($paciente, [
            'fecha' => '2026-10-21',
            'seguimientos_mensuales' => 3,
            'seguimiento_dos_semanas_inicio' => '2026-11-04',
            'seguimiento_dos_semanas_fin' => '2026-11-11',
            'llamada_mensual_1_inicio' => '2026-11-18',
            'llamada_mensual_1_fin' => '2026-12-02',
            'llamada_mensual_2_inicio' => '2026-12-16',
        ]);
        $this->crearInteraccion($paciente, [
            'contactado' => true,
            'entrenamiento_id' => $entrenamiento->id,
            'fecha' => '2026-10-21',
            'motivo' => MotivoInteraccion::CITA_ENTRENAMIENTO,
            'nueva_fecha_contacto' => '2026-11-04',
        ]);
        $otroEntrenamiento = $this->crearEntrenamiento($paciente, ['activo' => false]);
        $this->crearInteraccion($paciente, [
            'contactado' => true,
            'seguimiento_entrenamiento_id' => $otroEntrenamiento->id,
            'etapa_seguimiento' => 0,
            'fecha' => '2026-01-15',
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS,
        ]);
        $this->assertSame('2026-11-04', $this->service->getFechaProximoContacto($paciente));

        $datos = [
            'paciente_id' => $paciente->id,
            'id_entrenamiento' => $entrenamiento->id,
            'etapa_seguimiento' => 0,
            'contactado' => true,
            'fecha' => '03/11/2026',
            'hora' => '15:00',
            'modalidad' => Interaccion::MODALIDADES[0],
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS->value,
            'seguimiento_pregunta_a' => 'No',
            'nueva_fecha_contacto' => '17/11/2026',
        ];
        $this->post(route('interacciones.store'), array_replace($datos, [
            'id_entrenamiento' => $otroEntrenamiento->id,
        ]))->assertSessionHasErrors('motivo');
        $this->post(route('interacciones.store'), $datos)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard.pacientes.interacciones', $paciente));

        $seguimiento = $paciente->interacciones()->latest('id')->firstOrFail();
        $this->assertSame($entrenamiento->id, $seguimiento->seguimiento_entrenamiento_id);
        $this->assertSame(0, $seguimiento->etapa_seguimiento);
        $this->assertSame('2026-11-03', $seguimiento->fecha->toDateString());
        $this->assertSame('2026-11-18', $seguimiento->nueva_fecha_contacto->toDateString());

        $this->getJson(route('ajax.paciente.entrenamientoActual', $paciente))
            ->assertOk()
            ->assertJsonPath('etapas_pendientes.0.etapa', 1)
            ->assertJsonPath('etapas_pendientes.0.fecha', '18/11/2026');

        $this->crearInteraccion($paciente, [
            'contactado' => true,
            'fecha' => '2026-11-20',
            'motivo' => MotivoInteraccion::PEDIDO_AYUDA,
        ]);
        $otroPaciente = $this->crearPaciente(['promotor_id' => $promotor->id]);
        $this->crearAlerta($otroPaciente, ['fecha_contacto' => '2026-11-17']);

        foreach (['dashboard.pacientes.index', 'dashboard.index'] as $ruta) {
            $this->get(route($ruta, ['orderBy' => 'fecha_proximo_contacto', 'orderDir' => 'asc']))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('pacientes.data.0.id', $otroPaciente->id)
                    ->where('pacientes.data.1.id', $paciente->id)
                    ->where('pacientes.data.1.fecha_proximo_contacto', '18/11/2026')
                    ->where('pacientes.data.1.proximos_contactos.0.motivo', 'Seguimiento mensual 1')
                    ->etc());
        }

        $this->get(route('dashboard.pacientes.edit', $paciente))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('paciente.fecha_proximo_contacto', '18/11/2026')
                ->where('paciente.proximos_contactos.0.fecha', '18/11/2026')
                ->where('paciente.proximos_contactos.0.motivo', 'Seguimiento mensual 1')
                ->etc());

        $operador = $this->crearUsuario('operador-seguimiento');
        $operador->assign(User::ROL_SUPERUSUARIO);
        $this->actingAs($operador)->post(route('interacciones.store'), array_replace($datos, [
            'id' => $seguimiento->id,
            'contactado' => false,
            'motivo_reprogramacion' => MotivoReprogramacion::NO_RESPONDE->value,
            'nueva_fecha_contacto' => '05/11/2026',
        ]))->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard.pacientes.interacciones', $paciente));

        $this->assertSame('2026-11-05', $this->service->getFechaProximoContacto($paciente));
    }

    public function test_reprogramar_una_etapa_respeta_los_intentos_y_conserva_las_ventanas(): void
    {
        $this->travelTo(Carbon::parse('2026-11-04 15:00:00'));
        $promotor = $this->crearUsuario('promotor-reprogramacion');
        $promotor->assign(User::ROL_PROMOTOR);
        $paciente = $this->crearPaciente(['promotor_id' => $promotor->id]);
        $entrenamiento = $this->crearEntrenamiento($paciente, [
            'fecha' => '2026-10-21',
            'seguimiento_dos_semanas_inicio' => '2026-11-04',
            'seguimiento_dos_semanas_fin' => '2026-11-11',
            'llamada_mensual_1_inicio' => '2026-11-18',
            'llamada_mensual_1_fin' => '2026-12-02',
            'llamada_mensual_2_inicio' => '2026-12-16',
        ]);
        $ventanas = $entrenamiento->fresh()->getAttributes();
        $this->withoutVite()->actingAs($promotor);
        $this->assertSame(1, app(UsuarioService::class)->countPacientesConContactosPendientes($promotor->id));

        $datos = [
            'paciente_id' => $paciente->id,
            'id_entrenamiento' => $entrenamiento->id,
            'etapa_seguimiento' => 0,
            'contactado' => true,
            'fecha' => '04/11/2026',
            'hora' => '14:00',
            'modalidad' => Interaccion::MODALIDADES[0],
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS->value,
            'seguimiento_pregunta_a' => 'No',
        ];
        $ruta = route('interacciones.store');
        $this->getJson(route('ajax.paciente.entrenamientoActual', $paciente))
            ->assertJsonPath('etapa_editable_al_crear', 1);
        $alta = $datos + ['etapa_reprogramada' => 1, 'nueva_fecha_contacto' => '20/11/2026'];
        $this->post($ruta, array_replace($alta, ['etapa_reprogramada' => 2]))
            ->assertSessionHasErrors('nueva_fecha_contacto');
        $this->post($ruta, $alta)->assertSessionHasNoErrors()->assertSessionHas('success');
        $seguimiento = $paciente->interacciones()->sole();
        $this->assertSame(1, $seguimiento->etapa_reprogramada);
        $this->assertSame('2026-11-20', $this->service->getFechaProximoContacto($paciente));
        $operador = $this->crearUsuario('operador-reprogramacion');
        $operador->assign(User::ROL_SUPERUSUARIO);
        $this->actingAs($operador);
        $edicion = $datos + ['id' => $seguimiento->id, 'etapa_reprogramada' => 1, 'nueva_fecha_contacto' => '21/11/2026'];
        $this->post($ruta, $edicion)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post($ruta, $datos + ['id' => $seguimiento->id, 'observaciones' => 'Corrección'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2026-11-21', $this->service->getFechaProximoContacto($paciente));
        $this->getJson(route('ajax.paciente.entrenamientoActual', $paciente))
            ->assertJsonPath('seguimiento_editable_id', $seguimiento->id)
            ->assertJsonPath('etapas_pendientes.0.fecha', '21/11/2026')
            ->assertJsonPath('etapas_pendientes.1.fecha', '16/12/2026');

        $this->post($ruta, array_replace($edicion, ['nueva_fecha_contacto' => null]))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2026-11-18', $this->service->getFechaProximoContacto($paciente));
        $this->post($ruta, $edicion)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->travelTo(Carbon::parse('2026-11-21 15:00:00'));
        $mensual = array_replace($datos, [
            'motivo' => MotivoInteraccion::SEGUIMIENTO_MENSUAL->value,
            'etapa_seguimiento' => 1,
            'fecha' => '21/11/2026',
        ]);
        $intento = array_replace($mensual, [
            'contactado' => false,
            'motivo_reprogramacion' => MotivoReprogramacion::NO_RESPONDE->value,
            'nueva_fecha_contacto' => '23/11/2026',
        ]);
        $this->post($ruta, $intento)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2026-11-23', $this->service->getFechaProximoContacto($paciente));
        $this->post($ruta, array_replace($intento, ['nueva_fecha_contacto' => '25/11/2026']))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2026-11-25', substr($this->service->queryGetPacientes()->sole()->nueva_fecha_contacto, 0, 10));
        $this->get(route('dashboard.pacientes.edit', $paciente))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('paciente.fecha_proximo_contacto', '25/11/2026')
            ->where('paciente.proximos_contactos.0.motivo', 'Seguimiento mensual 1')->etc());
        $paciente->interacciones()->latest('id')->firstOrFail()->delete();
        $this->assertSame('2026-11-23', $this->service->getFechaProximoContacto($paciente));

        $this->post($ruta, $mensual)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2026-12-16', $this->service->getFechaProximoContacto($paciente));
        $this->post($ruta, $edicion)->assertSessionHasErrors('nueva_fecha_contacto');
        $this->assertSame($ventanas, $entrenamiento->fresh()->getAttributes());
    }

    public function test_la_migracion_recupera_solo_reprogramaciones_de_intentos_no_efectivos(): void
    {
        $migracion = require database_path('migrations/2026_12_17_000000_add_etapa_reprogramada_to_interacciones.php');
        $migracion->down();
        $paciente = $this->crearPaciente();
        $entrenamiento = $this->crearEntrenamiento($paciente, ['llamada_mensual_1_inicio' => '2026-01-29']);
        $datos = [
            'seguimiento_entrenamiento_id' => $entrenamiento->id,
            'etapa_seguimiento' => 1,
            'nueva_fecha_contacto' => '2026-02-03',
        ];
        $intento = $this->crearInteraccion($paciente, $datos);
        $efectivo = $this->crearInteraccion($paciente, array_replace($datos, [
            'contactado' => true,
            'etapa_seguimiento' => 0,
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS,
        ]));

        $migracion->up();
        $this->assertSame(1, $intento->fresh()->etapa_reprogramada);
        $this->assertNull($efectivo->fresh()->etapa_reprogramada);
        $this->assertSame('2026-02-03', $this->service->getFechaProximoContacto($paciente));
    }

    public function test_la_migracion_vincula_el_seguimiento_historico_y_conserva_su_fecha_guardada(): void
    {
        $migracion = require database_path('migrations/2026_11_20_000000_link_follow_up_interactions_to_training_stages.php');
        $migracion->down();

        $paciente = $this->crearPaciente();
        $entrenamiento = $this->crearEntrenamiento($paciente, [
            'fecha' => '2026-10-21',
            'seguimiento_dos_semanas_inicio' => '2026-11-04',
            'seguimiento_dos_semanas_fin' => '2026-11-11',
            'llamada_mensual_1_inicio' => '2026-11-18',
            'llamada_mensual_1_fin' => '2026-12-02',
        ]);
        $this->crearInteraccion($paciente, [
            'contactado' => true,
            'entrenamiento_id' => $entrenamiento->id,
            'fecha' => '2026-10-21',
            'motivo' => MotivoInteraccion::CITA_ENTRENAMIENTO,
            'nueva_fecha_contacto' => '2026-11-04',
        ]);
        $seguimiento = $this->crearInteraccion($paciente, [
            'contactado' => true,
            'fecha' => '2026-11-03',
            'motivo' => MotivoInteraccion::SEGUIMIENTO_DOS_SEMANAS,
            'nueva_fecha_contacto' => '2026-11-17',
        ]);

        $migracion->up();

        $seguimiento->refresh();
        $this->assertSame($entrenamiento->id, $seguimiento->seguimiento_entrenamiento_id);
        $this->assertSame(0, $seguimiento->etapa_seguimiento);
        $this->assertSame('2026-11-17', $seguimiento->nueva_fecha_contacto->toDateString());
        $this->assertSame('2026-11-18', $this->service->getFechaProximoContacto($paciente));
    }

    public function test_get_fechas_proximos_contactos_programados_excluye_las_ya_contactadas(): void
    {
        $paciente = $this->crearPaciente();
        $this->crearInteraccion($paciente, ['nueva_fecha_contacto' => '2026-03-01']);
        $this->crearInteraccion($paciente, ['contactado' => true, 'fecha' => '2026-03-02']);
        $pendiente = $this->crearInteraccion($paciente, ['nueva_fecha_contacto' => '2026-03-04']);

        $fechas = $this->service->getFechasProximosContactosProgramados($paciente);

        $this->assertSame([$pendiente->nueva_fecha_contacto->toDateString()], $fechas->pluck('fecha')->map->toDateString()->all());
    }

    public function test_get_fechas_proximos_contactos_alertas_devuelve_solo_las_pendientes(): void
    {
        $paciente = $this->crearPaciente();
        $pendiente = $this->crearAlerta($paciente, ['fecha_contacto' => '2026-03-01', 'tipo' => 'operativa']);
        $this->crearAlerta($paciente, ['fecha_contacto' => '2026-02-01', 'revisado' => now()]);

        $fechas = $this->service->getFechasProximosContactosAlertas($paciente);

        $this->assertSame([$pendiente->id], $fechas->pluck('id')->all());
        $this->assertSame('Alerta operativa', $fechas->first()->motivo);
    }

    public function test_una_alerta_reprogramada_no_duplica_el_proximo_contacto_y_conserva_la_fecha_en_su_interaccion(): void
    {
        $paciente = $this->crearPaciente();
        $alerta = $this->crearAlerta($paciente, [
            'tipo' => 'operativa',
            'fecha_contacto' => '2026-03-03',
        ]);
        $interaccion = $this->crearInteraccion($paciente, [
            'alerta_id' => $alerta->id,
            'motivo' => MotivoInteraccion::PEDIDO_AYUDA,
            'nueva_fecha_contacto' => '2026-03-03',
        ]);

        $this->assertCount(0, $this->service->getFechasProximosContactosProgramados($paciente));
        $this->assertSame([
            ['fecha' => '03/03/2026', 'motivo' => 'Alerta operativa'],
        ], $this->service->getFechasProximosContactos($paciente));
        $this->assertSame('2026-03-03', $interaccion->fresh()->nueva_fecha_contacto?->toDateString());

        $this->service->cargarRelacionesParaResource($paciente);
        $detalle = (new PacienteResource($paciente))->resolve();

        $this->assertSame([
            ['fecha' => '03/03/2026', 'motivo' => 'Alerta operativa'],
        ], $detalle['proximos_contactos']);
    }

    public function test_get_fecha_proximo_contacto_elige_la_mas_cercana(): void
    {
        $paciente = $this->crearPaciente();
        $this->crearInteraccion($paciente, ['nueva_fecha_contacto' => '2026-03-03']);
        $this->crearAlerta($paciente, ['fecha_contacto' => '2026-03-02']);

        $this->assertSame('2026-03-02', substr((string) $this->service->getFechaProximoContacto($paciente), 0, 10));
    }

    public function test_resource_normaliza_la_fecha_y_limita_la_clave_al_listado(): void
    {
        $paciente = $this->crearPaciente(['clave' => Crypt::encryptString('clave-visible-en-modal')]);
        $this->crearAlerta($paciente, ['fecha_contacto' => '2026-03-02']);
        $this->service->cargarRelacionesParaResource($paciente);

        $detalle = (new PacienteResource($paciente))->resolve();
        $listado = (new PacienteListResource($paciente))->resolve();

        $this->assertSame('02/03/2026', $detalle['fecha_proximo_contacto']);
        $this->assertArrayNotHasKey('clave', $detalle);
        $this->assertSame('clave-visible-en-modal', $listado['clave']);
    }

    public function test_resource_cuenta_solo_las_metas_cumplidas_del_entrenamiento_activo(): void
    {
        $paciente = $this->crearPaciente();
        $version = TratamientoVersion::create([
            'pais' => 'AR',
            'tipo' => 'HTA',
            'hash' => hash('sha256', 'metas-resource-'.$paciente->id),
        ]);
        $sesion = $version->sesiones()->create(['semana' => 1, 'sesion' => 1]);
        $elementoMetas = $sesion->elementos()->create([
            'tipo' => 'METAS',
            'orden' => 0,
            'contenido' => ['type' => 'METAS'],
        ]);
        $entrenamientoActivo = $this->crearEntrenamiento($paciente, ['tratamiento_version_id' => $version->id]);
        $entrenamientoInactivo = $this->crearEntrenamiento($paciente, ['activo' => false, 'tratamiento_version_id' => $version->id]);

        $this->crearMeta($paciente, $entrenamientoActivo, $elementoMetas->id, 1, true);
        $this->crearMeta($paciente, $entrenamientoActivo, $elementoMetas->id, 2, false);
        $this->crearMeta($paciente, $entrenamientoInactivo, $elementoMetas->id, 1, true);

        $this->service->cargarRelacionesParaResource($paciente);
        $detalle = (new PacienteResource($paciente))->resolve();

        $this->assertSame(1, $detalle['metas_cumplidas']);
    }

    public function test_get_fecha_proximo_contacto_programado_devuelve_la_primera_pendiente(): void
    {
        $paciente = $this->crearPaciente();
        $this->crearInteraccion($paciente, ['nueva_fecha_contacto' => '2026-03-01']);
        $this->crearInteraccion($paciente, ['contactado' => true, 'fecha' => '2026-03-02']);
        $this->crearInteraccion($paciente, ['nueva_fecha_contacto' => '2026-03-04']);

        $this->assertSame('2026-03-04', substr((string) $this->service->getFechaProximoContactoProgramado($paciente), 0, 10));
    }

    public function test_get_fecha_proximo_contacto_alerta_devuelve_la_primera_pendiente(): void
    {
        $paciente = $this->crearPaciente();
        $this->crearAlerta($paciente, ['fecha_contacto' => '2026-03-03']);
        $this->crearAlerta($paciente, ['fecha_contacto' => '2026-03-01']);

        $this->assertSame('2026-03-01', substr((string) $this->service->getFechaProximoContactoAlerta($paciente), 0, 10));
    }

    public function test_get_entrenamiento_actual_devuelve_el_ultimo_activo(): void
    {
        $paciente = $this->crearPaciente();
        $this->crearEntrenamiento($paciente, ['activo' => true, 'created_at' => '2026-01-01 00:00:00']);
        $actual = $this->crearEntrenamiento($paciente, ['activo' => true, 'created_at' => '2026-01-02 00:00:00']);
        $this->crearEntrenamiento($paciente, ['activo' => false, 'created_at' => '2026-01-03 00:00:00']);

        $this->assertSame($actual->id, $this->service->getEntrenamientoActual($paciente)?->id);
    }

    public function test_resetear_datos_paciente_test_elimina_sus_datos_y_rechaza_otros_pacientes(): void
    {
        $paciente = $this->crearPaciente(['test' => true]);
        Glucosa::create($this->datosGlucosa($paciente, '2026-01-01 08:00:00'));
        PresionArterial::create($this->datosPresion($paciente, '2026-01-01 08:00:00'));
        EstadoAnimo::create(array_merge(['paciente_id' => $paciente->id, 'valor' => 9, 'fecha_registro' => now(), 'fecha_usuario' => now(), 'fecha_sincronizacion' => now()], array_fill_keys(array_map(fn (int $numero) => "pregunta_$numero", range(1, 9)), 1)));
        $this->crearInteraccion($paciente);
        $this->crearAlerta($paciente);
        $this->crearEntrenamiento($paciente);

        $this->service->resetearDatosPacienteTest($paciente);
        $this->assertDatabaseCount('glucosa', 0);
        $this->assertSoftDeleted('interacciones', ['paciente_id' => $paciente->id]);
        $this->expectException(\Exception::class);
        $this->service->resetearDatosPacienteTest($this->crearPaciente(['test' => false]));
    }

    public function test_crear_paciente_test_generates_a_persisted_test_patient(): void
    {
        Diagnostico::create(['nombre' => 'Activo', 'activo' => true]);

        $paciente = $this->service->crearPacienteTest();

        $this->assertInstanceOf(Paciente::class, $paciente);
        $this->assertTrue($paciente->test);
        $this->assertMatchesRegularExpression('/^[0-9]{8}$/', $paciente->documento);
        $this->assertSame($paciente->documento, $paciente->usuario->documento);
        $this->assertSame($paciente->documento, Crypt::decryptString($paciente->clave));
    }

    public function test_crear_paciente_test_genera_documentos_numericos_distintos_con_pacientes_heredados(): void
    {
        $heredado = $this->crearPaciente(['test' => true, 'documento' => 'test-2']);

        $primero = $this->service->crearPacienteTest();
        $segundo = $this->service->crearPacienteTest();

        $this->assertInstanceOf(Paciente::class, $primero);
        $this->assertInstanceOf(Paciente::class, $segundo);
        $this->assertMatchesRegularExpression('/^[0-9]{8}$/', $primero->documento);
        $this->assertMatchesRegularExpression('/^[0-9]{8}$/', $segundo->documento);
        $this->assertNotSame($primero->documento, $segundo->documento);
        $this->assertSame('test-2', $heredado->fresh()->documento);
    }

    private function crearUsuario(string $sufijo): User
    {
        return User::create(['nombre' => "Usuario $sufijo", 'sexo' => 'F', 'documento' => "USR-$sufijo", 'email' => "$sufijo@example.test", 'password' => 'secret']);
    }

    private function crearPaciente(array $atributos = []): Paciente
    {
        static $numero = 0;
        $numero++;

        return Paciente::create(array_merge([
            'nombre' => 'Paciente', 'apellido' => (string) $numero, 'fecha_nacimiento' => '1980-01-01', 'sexo' => 'F', 'documento' => "PAC-$numero", 'telefono' => '123456', 'email' => "paciente$numero@example.test", 'direccion' => 'Calle 1', 'fecha_enrolamiento' => '2026-01-01', 'activo' => true,
        ], $atributos));
    }

    private function datosPaciente(array $atributos = []): array
    {
        return array_merge(['nombre' => 'Ana', 'apellido' => 'Paz', 'fecha_nacimiento' => '01/02/1990', 'sexo' => 'F', 'documento' => '12345678', 'telefono' => '123456', 'email' => 'ana@example.test', 'direccion' => 'Calle 1', 'fecha_enrolamiento' => '03/04/2026', 'password' => 'secreto', 'diagnosticos' => []], $atributos);
    }

    private function crearInteraccion(Paciente $paciente, array $atributos = []): Interaccion
    {
        return Interaccion::create(array_merge(['paciente_id' => $paciente->id, 'user_id' => $this->crearUsuario(uniqid())->id, 'contactado' => false, 'fecha' => '2026-02-01', 'hora' => '09:00', 'modalidad' => 'Llamada por teléfono / WhatsApp', 'motivo' => MotivoInteraccion::SEGUIMIENTO_MENSUAL, 'nueva_fecha_contacto' => null], $atributos));
    }

    private function crearAlerta(Paciente $paciente, array $atributos = []): Alerta
    {
        return Alerta::create(array_merge(['paciente_id' => $paciente->id, 'tipo' => 'clinica', 'descripcion' => 'Alerta', 'fecha' => '2026-02-01', 'fecha_contacto' => null], $atributos));
    }

    private function crearEntrenamiento(Paciente $paciente, array $atributos = []): Entrenamiento
    {
        $entrenamiento = Entrenamiento::create(array_merge(['paciente_id' => $paciente->id, 'fecha' => '2026-01-01', 'activo' => true], array_fill_keys(array_keys(Entrenamiento::DIAS_SUMA), '2026-01-01'), $atributos));

        if (isset($atributos['created_at'])) {
            $entrenamiento->created_at = $atributos['created_at'];
            $entrenamiento->save();
        }

        return $entrenamiento;
    }

    private function crearMeta(Paciente $paciente, Entrenamiento $entrenamiento, int $tratamientoElementoId, int $idApp, bool $metaCumplida): Meta
    {
        return Meta::create([
            'paciente_id' => $paciente->id,
            'entrenamiento_id' => $entrenamiento->id,
            'tratamiento_elemento_id' => $tratamientoElementoId,
            'id_meta' => $idApp,
            'tipo_actividad' => 'Caminata',
            'actividad' => 'Caminar 30 minutos',
            'lugar' => 'Parque',
            'meta_cumplida' => $metaCumplida,
            'fecha_registro' => '2026-01-01 08:00:00',
            'fecha_usuario' => '2026-01-01 08:00:00',
            'fecha_sincronizacion' => '2026-01-01 08:00:00',
            'fecha_objetivo' => '2026-01-02 08:00:00',
        ]);
    }

    private function datosGlucosa(Paciente $paciente, string $fecha): array
    {
        return ['paciente_id' => $paciente->id, 'valor_mgdl' => 90, 'ayuno' => true, 'fecha_registro' => $fecha, 'fecha_usuario' => $fecha, 'fecha_sincronizacion' => $fecha];
    }

    private function datosPresion(Paciente $paciente, string $fecha): array
    {
        return ['paciente_id' => $paciente->id, 'presion_sistolica' => 110, 'presion_diastolica' => 70, 'fecha_registro' => $fecha, 'fecha_usuario' => $fecha, 'fecha_sincronizacion' => $fecha];
    }
}
