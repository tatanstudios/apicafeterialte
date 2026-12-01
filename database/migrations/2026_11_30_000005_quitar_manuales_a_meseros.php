<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * El cliente pidió que la sección Manuales solo la vea el administrador: se le quita
     * «manuales.ver» al rol mesero (el seeder de permisos solo agrega, no quita). Si luego
     * se le vuelve a dar en Roles y permisos (o a una persona como permiso extra), se respeta.
     */
    public function up(): void
    {
        $rol = Role::where('name', 'mesero')->where('guard_name', 'api')->first();
        $permiso = Permission::where('name', 'manuales.ver')->where('guard_name', 'api')->first();

        if ($rol && $permiso && $rol->hasPermissionTo($permiso)) {
            $rol->revokePermissionTo($permiso);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        $rol = Role::where('name', 'mesero')->where('guard_name', 'api')->first();
        if ($rol && Permission::where('name', 'manuales.ver')->where('guard_name', 'api')->exists()) {
            $rol->givePermissionTo('manuales.ver');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
