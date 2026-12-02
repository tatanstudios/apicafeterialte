<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «produccion.cantidades»: al registrar producción cambia lo planificado y lo producido.
     * Sin él (el mesero) solo elige la receta y registra una tanda: lo que rinde la receta.
     * Los roles que ya registraban producción (menos el mesero) lo reciben para no perder nada.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'produccion.cantidades', 'guard_name' => 'api'],
            ['description' => 'Cambiar lo planificado y lo producido al registrar producción'],
        );

        Role::where('guard_name', 'api')->where('name', '!=', 'mesero')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('produccion.registrar'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($permiso));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'produccion.cantidades')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
