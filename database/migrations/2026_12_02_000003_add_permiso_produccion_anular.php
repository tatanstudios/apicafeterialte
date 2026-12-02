<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «produccion.anular»: anula una producción sin pedir autorización. Sin él (el mesero)
     * la anulación pide el código de seguridad del administrador. Los roles que ya
     * registraban producción (menos el mesero) lo reciben para no perder nada al actualizar.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'produccion.anular', 'guard_name' => 'api'],
            ['description' => 'Anular producción sin pedir autorización'],
        );

        Role::where('guard_name', 'api')->where('name', '!=', 'mesero')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('produccion.registrar'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($permiso));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'produccion.anular')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
