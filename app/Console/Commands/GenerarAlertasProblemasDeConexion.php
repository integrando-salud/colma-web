<?php

namespace App\Console\Commands;

use App\Services\AlertaService;
use Illuminate\Console\Command;

class GenerarAlertasProblemasDeConexion extends Command
{
    protected $signature = 'alertas:problemas-de-conexion';

    protected $description = 'Genera alertas operativas tras 14 días calendario sin un ingreso registrado en la app';

    public function handle(AlertaService $alertaService): int
    {
        $generadas = $alertaService->generarAlertasPorProblemasDeConexion();
        $this->info("Alertas generadas: {$generadas}");

        return self::SUCCESS;
    }
}
