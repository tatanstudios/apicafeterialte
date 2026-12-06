<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * El mesero ya no registra ingresos ni egresos de caja por su cuenta: sigue viendo los
     * botones, pero al guardar (o anular) se pide el código de seguridad del administrador.
     * Si a un mesero en particular se le quiere dejar sin código, se le da «caja.movimientos»
     * como permiso extra.
     */
    public function up(): void
    {
        $mesero = Role::where('name', 'mesero')->where('guard_name', 'api')->first();
        if ($mesero && $mesero->hasPermissionTo('caja.movimientos')) {
            $mesero->revokePermissionTo('caja.movimientos');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('name', 'mesero')->where('guard_name', 'api')->first()?->givePermissionTo('caja.movimientos');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
