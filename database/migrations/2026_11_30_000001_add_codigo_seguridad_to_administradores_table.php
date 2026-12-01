<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Código de seguridad: un PIN aparte (no el de entrar a la app) con el que quien
     * tiene el permiso autoriza en la tablet de otro (anular un gasto, una venta...).
     * Quien lo tiene ya no autoriza con su PIN de entrar ni con su contraseña.
     */
    public function up(): void
    {
        Schema::table('administradores', function (Blueprint $table) {
            $table->string('codigo_seguridad')->nullable()->after('pin_actualizado_at');
            $table->timestamp('codigo_seguridad_actualizado_at')->nullable()->after('codigo_seguridad');
        });
    }

    public function down(): void
    {
        Schema::table('administradores', function (Blueprint $table) {
            $table->dropColumn(['codigo_seguridad', 'codigo_seguridad_actualizado_at']);
        });
    }
};
