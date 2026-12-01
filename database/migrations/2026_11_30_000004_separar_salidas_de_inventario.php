<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «inventario.registrar» era entradas y salidas juntas; ahora las salidas tienen su propio
     * permiso («inventario.salidas») para que el administrador decida por separado qué hace el
     * mesero. Quien ya podía registrar sigue pudiendo sacar (nadie pierde nada al actualizar).
     */
    public function up(): void
    {
        $salidas = Permission::firstOrCreate(
            ['name' => 'inventario.salidas', 'guard_name' => 'api'],
            ['description' => 'Registrar salidas de inventario'],
        );

        Role::where('guard_name', 'api')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('inventario.registrar'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($salidas));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'inventario.salidas')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
