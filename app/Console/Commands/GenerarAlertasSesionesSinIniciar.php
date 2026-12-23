<?php

namespace App\Console\Commands;

use App\Services\AlertaService;
use Illuminate\Console\Command;

class GenerarAlertasSesionesSinIniciar extends Command
{
    protected $signature = 'alertas:sesiones-sin-iniciar';

    protected $description = 'Genera alertas operativas tras 14 días sin registrar progreso en una sesión nueva';

    public function handle(AlertaService $alertaService): int
    {
        $generadas = $alertaService->generarAlertasPorSesionesSinIniciar();
        $this->info("Alertas generadas: {$generadas}");

        return self::SUCCESS;
    }
}
