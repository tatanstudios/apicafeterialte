<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «caja.contar_cierre»: escribir el efectivo contado al cerrar turno. Sin él (el mesero) el turno
     * se cierra con el efectivo esperado (2026-12-07, pedido del cliente).
     * Los roles que ya cerraban turno (menos el mesero) lo reciben para no perder nada al actualizar.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'caja.contar_cierre', 'guard_name' => 'api'],
            ['description' => 'Escribir el efectivo contado al cerrar turno (sin él se cierra con el esperado)'],
        );

        Role::where('guard_name', 'api')->where('name', '!=', 'mesero')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('caja.cerrar'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($permiso));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'caja.contar_cierre')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
