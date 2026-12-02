<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «produccion.completa»: al registrar producción elige la fecha y corrige el consumo real
     * de cada ingrediente. Sin él (el mesero) solo escribe lo planificado y lo producido: va
     * con fecha de hoy y se descuenta lo de la receta. Los roles que ya registraban producción
     * (menos el mesero) lo reciben para no perder nada al actualizar.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'produccion.completa', 'guard_name' => 'api'],
            ['description' => 'Elegir la fecha y el consumo real al registrar producción'],
        );

        Role::where('guard_name', 'api')->where('name', '!=', 'mesero')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('produccion.registrar'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($permiso));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'produccion.completa')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
