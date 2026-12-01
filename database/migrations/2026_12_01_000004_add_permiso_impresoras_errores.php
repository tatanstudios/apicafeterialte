<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «impresoras.errores»: ver las impresiones con error y reintentarlas, sin configurar
     * impresoras. El mesero lo recibe para reintentar si una comanda o ticket no salió.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(
            ['name' => 'impresoras.errores', 'guard_name' => 'api'],
            ['description' => 'Ver y reintentar impresiones con error'],
        );

        Role::where('guard_name', 'api')->where('name', 'mesero')->first()?->givePermissionTo($permiso);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'impresoras.errores')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
