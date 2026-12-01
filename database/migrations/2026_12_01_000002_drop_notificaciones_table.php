<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Se quitan los avisos de stock (campana «Avisos»): lo que hay que comprar sale en el
     * ticket de cierre («Por comprar») y en Inventario › En su mínimo.
     */
    public function up(): void
    {
        Schema::dropIfExists('notificaciones');
    }

    public function down(): void
    {
        Schema::create('notificaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('administradores')->cascadeOnDelete();
            $table->string('tipo', 40);
            $table->string('titulo', 150);
            $table->string('mensaje', 500)->nullable();
            $table->foreignId('producto_id')->nullable()->constrained('productos')->cascadeOnDelete();
            $table->string('enlace', 200)->nullable();
            $table->timestamp('leida_at')->nullable();
            $table->timestamps();

            $table->index(['usuario_id', 'leida_at']);
            $table->index(['usuario_id', 'tipo', 'producto_id']);
        });
    }
};
