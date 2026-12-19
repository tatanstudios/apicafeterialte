<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «No va en el ticket»: la opción sale en la comanda (cocina sabe que la salsa va aparte)
     * pero no en el ticket ni la precuenta del cliente.
     * La venta guarda esos textos en extras_ocultos para quitarlos al imprimir el ticket.
     */
    public function up(): void
    {
        Schema::table('modificadores', function (Blueprint $table) {
            $table->boolean('ocultar_ticket')->default(false)->after('exclusiva');
        });
        Schema::table('ventas_detalle', function (Blueprint $table) {
            $table->json('extras_ocultos')->nullable()->after('extras');
        });
    }

    public function down(): void
    {
        Schema::table('modificadores', function (Blueprint $table) {
            $table->dropColumn('ocultar_ticket');
        });
        Schema::table('ventas_detalle', function (Blueprint $table) {
            $table->dropColumn('extras_ocultos');
        });
    }
};
