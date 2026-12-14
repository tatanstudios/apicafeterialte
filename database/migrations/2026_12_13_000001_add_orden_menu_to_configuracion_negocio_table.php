<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orden de los botones del menú de inicio de la tablet, elegido por el administrador en Ajustes.
 * Lista de claves de módulo (['turno', 'mesas', ...]); null = el orden de fábrica.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->json('orden_menu')->nullable()->after('venta_rapida');
        });
    }

    public function down(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->dropColumn('orden_menu');
        });
    }
};
