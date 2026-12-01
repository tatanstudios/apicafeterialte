<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Listado de compras: los productos que puede comprar quien no tiene «compras.completa»
     * (el mesero). Sin ese permiso la compra va con fecha de hoy y Crédito fiscal.
     * «compras.listado» maneja el listado. Los roles que ya registraban compras (menos el
     * mesero) reciben «compras.completa» para no perder nada al actualizar.
     */
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->boolean('en_listado_compras')->default(false)->after('en_lista_compras');
        });

        $completa = Permission::firstOrCreate(
            ['name' => 'compras.completa', 'guard_name' => 'api'],
            ['description' => 'Comprar cualquier producto, con cualquier fecha y documento'],
        );
        Permission::firstOrCreate(
            ['name' => 'compras.listado', 'guard_name' => 'api'],
            ['description' => 'Manejar el listado de productos que se pueden comprar'],
        );

        Role::where('guard_name', 'api')->where('name', '!=', 'mesero')->get()
            ->filter(fn (Role $rol) => $rol->hasPermissionTo('compras.gestionar'))
            ->each(fn (Role $rol) => $rol->givePermissionTo($completa));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', ['compras.completa', 'compras.listado'])->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::table('productos', function (Blueprint $table) {
            $table->dropColumn('en_listado_compras');
        });
    }
};
