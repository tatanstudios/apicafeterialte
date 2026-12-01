<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Si el producto sale en la lista «Por comprar» del cierre de turno cuando queda en su
     * mínimo. Apagado: sigue avisando de stock bajo (campana, Inventario) pero no sale en el cierre.
     */
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->boolean('en_lista_compras')->default(true)->after('imprime_comanda');
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropColumn('en_lista_compras');
        });
    }
};
