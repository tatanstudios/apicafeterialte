<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «caja.cambiar_fondo»: abrir turno con un fondo distinto al que quedó sin pedir autorización.
     * Sin él (el mesero) cambiar el fondo pide el código de seguridad del administrador.
     * Los roles que ya abrían turno (menos el mesero) lo reciben para no perder nada al actualizar.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'caja.cambiar_fondo', 'guard_name' => 'api'],
            ['description' => 'Abrir turno con un fondo distinto al que quedó, sin pedir autorización'],
        );

        Role::where('guard_name', 'api')->where('name', '!=', 'mesero')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('caja.abrir'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($permiso));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'caja.cambiar_fondo')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
