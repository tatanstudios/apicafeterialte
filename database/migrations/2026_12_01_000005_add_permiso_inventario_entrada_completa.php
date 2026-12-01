<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «inventario.entrada_completa»: en las entradas de inventario pone el costo, la fecha y
     * elige los motivos rápidos. Sin él (el mesero) solo escribe la cantidad y la descripción:
     * la entrada va con fecha de hoy y sin costo. Los roles que ya registraban entradas (menos
     * el mesero) lo reciben para no perder nada al actualizar.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'inventario.entrada_completa', 'guard_name' => 'api'],
            ['description' => 'Poner costo y fecha en las entradas de inventario'],
        );

        Role::where('guard_name', 'api')->where('name', '!=', 'mesero')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('inventario.registrar'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($permiso));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'inventario.entrada_completa')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
