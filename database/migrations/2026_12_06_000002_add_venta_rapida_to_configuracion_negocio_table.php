<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Qué se ve en Venta rápida: {"categorias": [ids], "productos": [ids]}.
     * null o vacío = todo el menú. Mesas siempre muestra todo.
     */
    public function up(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->json('venta_rapida')->nullable()->after('ticket_cierre');
        });
    }

    public function down(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->dropColumn('venta_rapida');
        });
    }
};
