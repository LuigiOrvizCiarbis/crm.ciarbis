<?php

use App\Models\ContactField;
use App\Support\ContactFieldRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * V5.15.2 (decisiones de Luigi del 23/12):
 *
 * - Tipo de cliente pasa a tener 8 opciones de fábrica. Donde quedó con las
 *   provisorias de V5.15.0 (Particular, Empresa, Revendedor) se reemplazan,
 *   salvo las que algún contacto ya usa, que quedan como opciones del tenant.
 *   Después se completan los fijos de todos los tenants (idempotente).
 * - contacts.customize_columns queda solo para Owner y Admin: se le saca al
 *   rol Member, que lo había recibido en V5.15.0. Los roles propios de cada
 *   tenant no se tocan (nunca lo recibieron solos).
 */
return new class extends Migration
{
    private const PROVISIONAL = ['Particular', 'Empresa', 'Revendedor'];

    public function up(): void
    {
        $factory = ContactFieldRegistry::TIPO_CLIENTE_CHOICES;

        ContactField::withoutGlobalScopes()
            ->where('key', 'tipo_cliente')
            ->where('is_system', true)
            ->get()
            ->each(function (ContactField $field) use ($factory) {
                if (array_values((array) ($field->options['choices'] ?? [])) !== self::PROVISIONAL) {
                    return;
                }

                $used = DB::table('contacts')
                    ->where('tenant_id', $field->tenant_id)
                    ->whereIn(DB::raw("custom_data ->> 'tipo_cliente'"), self::PROVISIONAL)
                    ->selectRaw("custom_data ->> 'tipo_cliente' AS v")
                    ->distinct()
                    ->pluck('v')
                    ->all();
                $keep = array_values(array_filter(self::PROVISIONAL, fn ($choice) => in_array($choice, $used, true)));

                $options = $field->options;
                // Ninguna provisoria coincide con una de fábrica: las usadas quedan como del tenant.
                $options['choices'] = [...$factory, ...$keep];
                unset($options['disabled_choices']);
                $field->options = $options;
                $field->save();
            });

        DB::table('tenants')->orderBy('id')->pluck('id')->each(
            fn ($tenantId) => ContactField::ensureFixedFor((int) $tenantId)
        );

        $permissionId = DB::table('permissions')->where('name', 'contacts.customize_columns')->value('id');
        if ($permissionId !== null) {
            DB::table('role_has_permissions')
                ->where('permission_id', $permissionId)
                ->whereIn('role_id', DB::table('roles')->where('name', 'Member')->select('id'))
                ->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        // Datos: no se vuelve a las opciones provisorias ni se reasigna el permiso.
    }
};
