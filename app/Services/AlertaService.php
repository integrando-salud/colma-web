<?php

namespace App\Services;

use App\Enums\MotivoInteraccion;
use App\Models\Alerta;
use App\Models\EstadoAnimo;
use App\Models\Glucosa;
use App\Models\Paciente;
use App\Models\PresionArterial;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AlertaService
{
    public const int DIAS_HASTA_CONTACTO_ALERTA_OPERATIVA = 3;

    private const int DIAS_SIN_ACTIVIDAD_EN_SESIONES = 14;

    private const int DIAS_SIN_INGRESO = 14;

    /**
     * Devuelve las recomendaciones de seguimiento para cada motivo de alerta operativa.
     *
     * @return array<string, string> Recomendaciones indexadas por motivo de interacción.
     */
    public function recomendacionesOperativas(): array
    {
        return [
            MotivoInteraccion::NO_COMPLETA_SESIONES->value => "Contactar y preguntar si es que tiene problemas con el app o el celular o el internet. Intentar dar solución y/o motivarla a seguir usando el app.\nCompletar formulario de alerta operativa.",
            MotivoInteraccion::PROBLEMAS_CONEXION->value => "Contactar y preguntar si es que tiene problemas con el app o el celular o el internet. Intentar dar solución y/o motivarla a seguir usando el app.\nCompletar formulario de alerta operativa.",
            MotivoInteraccion::PEDIDO_AYUDA->value => "Contactar y explorar motivo del pedido de ayuda. Intentar dar solución.\nCompletar formulario de alerta operativa.",
        ];
    }

    /**
     * Calcula la fecha límite sugerida para contactar a un paciente por una alerta operativa.
     *
     * @param  CarbonInterface  $fechaBase  Fecha en la que se generó la alerta.
     */
    public function fechaContactoOperativa(CarbonInterface $fechaBase): CarbonInterface
    {
        return $fechaBase->copy()->addDays(self::DIAS_HASTA_CONTACTO_ALERTA_OPERATIVA);
    }

    /**
     * Obtiene las alertas de un paciente, agrupadas por tipo y con sus entidades precargadas.
     *
     * @return array{clinicas: LengthAwarePaginator, operativas: LengthAwarePaginator}
     */
    public function getAlertasPaciente(Paciente $paciente, bool $pendientes): array
    {
        $sufijoPagina = $pendientes ? '-pendientes' : '';

        $alertasClinicas = $this->getAlertasPacientePorTipo(
            $paciente,
            'clinica',
            $pendientes,
            "page-clinicas$sufijoPagina"
        );
        $alertasOperativas = $this->getAlertasPacientePorTipo(
            $paciente,
            'operativa',
            $pendientes,
            "page-operativas$sufijoPagina"
        );

        $this->cargarEntidades(
            $alertasClinicas->getCollection()->merge($alertasOperativas->getCollection())
        );

        return [
            'clinicas' => $alertasClinicas,
            'operativas' => $alertasOperativas,
        ];
    }

    /**
     * Obtiene y pagina las alertas de un paciente para un tipo y estado de revisión específicos.
     *
     * @param  string  $tipo  Tipo de alerta a consultar: clínica u operativa.
     * @param  bool  $pendientes  Indica si se deben obtener alertas pendientes o ya revisadas.
     * @param  string  $pageName  Nombre del parámetro de paginación para esta consulta.
     */
    private function getAlertasPacientePorTipo(
        Paciente $paciente,
        string $tipo,
        bool $pendientes,
        string $pageName,
    ): LengthAwarePaginator
    {
        $query = $paciente->alertas()
            ->with(['paciente', 'user', 'ultimaInteraccionContactada'])
            ->where('tipo', $tipo)
            ->when(
                $pendientes,
                fn ($query) => $query->whereNull('revisado'),
                fn ($query) => $query->whereNotNull('revisado')
            );

        if ($pendientes) {
            $query->orderByDesc('fecha')->orderByDesc('id');
        }

        $alertas = $query->paginate(config('app.rpp'), ['*'], $pageName);

        if ($pendientes) {
            $alertas->withQueryString();
        }

        return $alertas;
    }

    /**
     * Precarga las entidades clínicas asociadas a las alertas.
     *
     * Se consulta una vez por tipo de entidad, en lugar de una vez por alerta.
     */
    public function cargarEntidades(Collection $alertas): void
    {
        $idsPorTipo = $alertas
            ->filter(fn (Alerta $alerta) => $alerta->entidad_tipo !== null && $alerta->entidad_id !== null)
            ->groupBy('entidad_tipo')
            ->map(fn (Collection $alertasTipo) => $alertasTipo->pluck('entidad_id')->unique()->values());

        $clasesPorTipo = [
            'glucosa' => Glucosa::class,
            'presion_arterial' => PresionArterial::class,
            'estado_animo' => EstadoAnimo::class,
        ];

        $entidadesPorTipo = [];
        foreach ($clasesPorTipo as $tipo => $clase) {
            if (! $idsPorTipo->has($tipo)) {
                continue;
            }

            $entidadesPorTipo[$tipo] = $clase::query()
                ->whereKey($idsPorTipo->get($tipo))
                ->get()
                ->keyBy('id');
        }

        foreach ($alertas as $alerta) {
            $entidad = $entidadesPorTipo[$alerta->entidad_tipo][$alerta->entidad_id] ?? null;

            $alerta->setRelation(
                'entidad',
                $entidad && (int) $entidad->paciente_id === (int) $alerta->paciente_id ? $entidad : null
            );
        }
    }

    /**
     * Obtiene la entidad clínica asociada a una alerta.
     *
     * Reutiliza la relación ya cargada cuando está disponible y valida que la entidad pertenezca
     * al mismo paciente de la alerta.
     */
    public function getEntidad(Alerta $alerta): ?Model
    {
        if ($alerta->relationLoaded('entidad')) {
            return $alerta->getRelation('entidad');
        }

        $query = match ($alerta->entidad_tipo) {
            'glucosa' => Glucosa::query(),
            'presion_arterial' => PresionArterial::query(),
            'estado_animo' => EstadoAnimo::query(),
            default => null,
        };

        return $query?->where('paciente_id', $alerta->paciente_id)
            ->find($alerta->entidad_id);
    }

    /**
     * Registra una alerta operativa cuando un paciente solicita ayuda.
     *
     * Asigna la recomendación correspondiente y la fecha sugerida de contacto.
     */
    public function savePedidoAyuda(int $idPaciente)
    {
        $fecha = now();
        $recomendaciones = $this->recomendacionesOperativas();

        return Alerta::create([
            'paciente_id' => $idPaciente,
            'tipo' => 'operativa',
            'descripcion' => MotivoInteraccion::PEDIDO_AYUDA->value,
            'fecha' => $fecha,
            'fecha_contacto' => $this->fechaContactoOperativa($fecha),
            'recomendacion' => $recomendaciones[MotivoInteraccion::PEDIDO_AYUDA->value],
        ]);
    }

    public function generarAlertasPorSesionesSinIniciar(): int
    {
        $fecha = now();
        $generadas = 0;

        Paciente::query()
            ->where('activo', true)
            ->whereHas('entrenamientos', fn ($query) => $query->where('activo', true))
            ->select('id')
            ->eachById(function (Paciente $paciente) use ($fecha, &$generadas) {
                $generadas += (int) $this->registrarAlertaPorSesionesSinIniciar($paciente->id, $fecha);
            });

        return $generadas;
    }

    private function registrarAlertaPorSesionesSinIniciar(int $pacienteId, CarbonInterface $fecha): bool
    {
        return DB::transaction(function () use ($pacienteId, $fecha) {
            $paciente = Paciente::query()->where('activo', true)->lockForUpdate()->find($pacienteId);
            $entrenamiento = $paciente?->entrenamientos()->where('activo', true)->latest()->orderByDesc('id')->first();

            if (! $entrenamiento?->tratamientoVersion) {
                return false;
            }

            $inicio = $entrenamiento->fecha->copy()->startOfDay();
            $hoy = $fecha->copy()->startOfDay();
            $limite = $hoy->copy()->subDays(self::DIAS_SIN_ACTIVIDAD_EN_SESIONES);
            if ($inicio->gt($limite)) {
                return false;
            }

            $semanasHabilitadas = intdiv((int) $inicio->diffInDays($hoy), 7) + 1;
            $sesionesHabilitadas = $entrenamiento->tratamientoVersion->sesiones()
                ->where('semana', '<=', $semanasHabilitadas)
                ->has('elementos')
                ->pluck('id');

            // created_at conserva cuándo llegó el primer progreso aunque cambie el estado del elemento.
            $primerProgresoPorSesion = $entrenamiento->progresoElementos()
                ->where('progreso_elementos.paciente_id', $pacienteId)
                ->join('tratamiento_elementos', 'tratamiento_elementos.id', '=', 'progreso_elementos.tratamiento_elemento_id')
                ->whereIn('tratamiento_elementos.tratamiento_sesion_id', $sesionesHabilitadas)
                ->groupBy('tratamiento_elementos.tratamiento_sesion_id')
                ->selectRaw('MIN(progreso_elementos.created_at) AS primer_progreso')
                ->pluck('primer_progreso');

            if ($primerProgresoPorSesion->count() === $sesionesHabilitadas->count()) {
                return false;
            }

            $ultimoInicio = max($inicio->toDateTimeString(), $primerProgresoPorSesion->max() ?? '');
            if (substr($ultimoInicio, 0, 10) > $limite->toDateString()) {
                return false;
            }

            $completoSesionReciente = $entrenamiento->tratamientoVersion->sesiones()
                ->selectRaw('1')
                ->join('tratamiento_elementos as elementos', 'elementos.tratamiento_sesion_id', '=', 'tratamiento_sesiones.id')
                ->leftJoin('progreso_elementos as progreso', function (JoinClause $join) use ($entrenamiento, $pacienteId) {
                    $join->on('progreso.tratamiento_elemento_id', '=', 'elementos.id')
                        ->where('progreso.entrenamiento_id', $entrenamiento->id)
                        ->where('progreso.paciente_id', $pacienteId)
                        ->where('progreso.completado', true);
                })
                ->groupBy('tratamiento_sesiones.id')
                ->havingRaw('COUNT(progreso.id) = COUNT(*)')
                ->havingRaw('MAX(progreso.fecha_estado) BETWEEN ? AND ?', [
                    $fecha->copy()->subDays(self::DIAS_SIN_ACTIVIDAD_EN_SESIONES), $fecha,
                ])
                ->exists();

            if ($completoSesionReciente) {
                return false;
            }

            return $this->registrarAlertaOperativaDelPeriodo(
                $paciente, MotivoInteraccion::NO_COMPLETA_SESIONES, $fecha, $ultimoInicio,
            );
        }, 3);
    }

    public function generarAlertasPorProblemasDeConexion(): int
    {
        $fecha = now('UTC');
        // El límite exclusivo incluye cualquier ingreso del día que queda 14 días atrás.
        $limite = $fecha->copy()->startOfDay()->subDays(self::DIAS_SIN_INGRESO)->addDay();
        $generadas = 0;

        Paciente::query()
            ->where('activo', true)
            ->whereHas('usuario', fn ($query) => $query->withoutTrashed()->where('ultimo_acceso', '<', $limite))
            ->select('id')
            ->eachById(function (Paciente $paciente) use ($fecha, $limite, &$generadas) {
                $generadas += (int) $this->registrarAlertaPorProblemasDeConexion($paciente->id, $fecha, $limite);
            });

        return $generadas;
    }

    private function registrarAlertaPorProblemasDeConexion(int $pacienteId, CarbonInterface $fecha, CarbonInterface $limite): bool
    {
        return DB::transaction(function () use ($pacienteId, $fecha, $limite) {
            $paciente = Paciente::query()->where('activo', true)->lockForUpdate()->find($pacienteId);
            $usuario = $paciente?->usuario()
                ->withoutTrashed()
                ->whereIs(User::ROL_PACIENTE)
                ->where('ultimo_acceso', '<', $limite)
                ->lockForUpdate()
                ->first();

            if (! $usuario) {
                return false;
            }

            $primerDiaDeAlerta = $usuario->ultimo_acceso->copy()->startOfDay()->addDays(self::DIAS_SIN_INGRESO);

            return $this->registrarAlertaOperativaDelPeriodo(
                $paciente, MotivoInteraccion::PROBLEMAS_CONEXION, $fecha, $primerDiaDeAlerta->toDateTimeString(),
            );
        }, 3);
    }

    private function registrarAlertaOperativaDelPeriodo(Paciente $paciente, MotivoInteraccion $motivo, CarbonInterface $fecha, string $inicioPeriodo): bool
    {
        if ($paciente->alertas()->withTrashed()->where('tipo', 'operativa')
            ->where('descripcion', $motivo->value)->where('created_at', '>=', $inicioPeriodo)->exists()) {
            return false;
        }

        $paciente->alertas()->create([
            'tipo' => 'operativa',
            'descripcion' => $motivo->value,
            'fecha' => $fecha,
            'fecha_contacto' => $this->fechaContactoOperativa($fecha),
            'recomendacion' => $this->recomendacionesOperativas()[$motivo->value],
        ]);

        return true;
    }
}
