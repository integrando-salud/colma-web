<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interacciones', function (Blueprint $table) {
            $table->unsignedTinyInteger('etapa_reprogramada')->nullable();
        });

        // Antes de esta migración sólo los intentos fallidos admitían una fecha manual.
        DB::table('interacciones')
            ->whereNotNull('seguimiento_entrenamiento_id')
            ->whereNotNull('nueva_fecha_contacto')
            ->where('contactado', false)
            ->update(['etapa_reprogramada' => DB::raw('etapa_seguimiento')]);
    }

    public function down(): void
    {
        Schema::table('interacciones', function (Blueprint $table) {
            $table->dropColumn('etapa_reprogramada');
        });
    }
};
