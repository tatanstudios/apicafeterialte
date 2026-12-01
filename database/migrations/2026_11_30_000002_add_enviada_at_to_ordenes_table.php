<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cuándo se envió la primera comanda de la orden: el tiempo de la mesa corre desde
     * ahí (no desde que se abrió). Las órdenes abiertas que ya enviaron toman la hora de
     * su primera comanda o, si no tienen, la de apertura.
     */
    public function up(): void
    {
        Schema::table('ordenes', function (Blueprint $table) {
            $table->timestamp('enviada_at')->nullable()->after('abierta_at');
        });

        DB::table('ordenes')->whereExists(fn ($q) => $q->select(DB::raw(1))->from('ordenes_items')
            ->whereColumn('ordenes_items.orden_id', 'ordenes.id')->whereNotIn('ordenes_items.estado', ['pendiente', 'cancelado']))
            ->update(['enviada_at' => DB::raw('COALESCE((SELECT MIN(c.enviada_at) FROM comandas c WHERE c.orden_id = ordenes.id), ordenes.abierta_at)')]);
    }

    public function down(): void
    {
        Schema::table('ordenes', function (Blueprint $table) {
            $table->dropColumn('enviada_at');
        });
    }
};
