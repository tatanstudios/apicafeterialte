<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bloque «por pieza»: cada opción elegida es una pieza del producto, no un extra.
 * Sodas $1.50 con 2 Uva y 2 Pepsi → «2 × Sodas · Uva» y «2 × Sodas · Pepsi» = $6.00.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grupos_modificadores', function (Blueprint $table) {
            $table->boolean('por_pieza')->default(false)->after('maximo');
        });
    }

    public function down(): void
    {
        Schema::table('grupos_modificadores', function (Blueprint $table) {
            $table->dropColumn('por_pieza');
        });
    }
};
