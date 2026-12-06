<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «caja.pedir_movimientos»: ve Ingreso y Egreso en su turno, pero cada uno (y anularlo) pide
     * el código de seguridad del administrador. El mesero lo recibe en lugar de «caja.movimientos»
     * (que registra sin pedir nada). A un mesero en particular se le puede dar «caja.movimientos»
     * como permiso extra para que no necesite el código.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'caja.pedir_movimientos', 'guard_name' => 'api'],
            ['description' => 'Ver Ingreso y Egreso (cada uno pide el código de seguridad del administrador)'],
        );

        $mesero = Role::where('name', 'mesero')->where('guard_name', 'api')->first();
        if ($mesero) {
            $mesero->givePermissionTo($permiso);
            if ($mesero->hasPermissionTo('caja.movimientos')) {
                $mesero->revokePermissionTo('caja.movimientos');
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('name', 'mesero')->where('guard_name', 'api')->first()?->givePermissionTo('caja.movimientos');
        Permission::where('name', 'caja.pedir_movimientos')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
