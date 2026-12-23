<?php

namespace App\Support;

use App\Enums\ContactFieldType;

class ContactFieldRegistry
{
    /** Opciones de fábrica de Tipo de cliente, en este orden. */
    public const TIPO_CLIENTE_CHOICES = [
        'Consumidor final',
        'Responsable Inscripto',
        'Monotributista',
        'Mayorista',
        'e-commerce',
        'Distribuidor',
        'Partner',
        'Sin categoría',
    ];

    /**
     * Slugs that cannot be used as custom field keys (reserved for system columns
     * and well-known fields).
     *
     * @return list<string>
     */
    public static function reservedKeys(): array
    {
        return [
            'id',
            'tenant_id',
            'name',
            'phone',
            'email',
            'external_id',
            'source',
            'custom_data',
            'created_at',
            'updated_at',
            'deleted_at',
        ];
    }

    /**
     * Campos fijos de todo tenant: viven en custom_data con estas claves y una
     * fila de contact_fields con is_system (no se borran ni cambian de clave;
     * nombre y opciones sí se editan). Las claves son las que ya usaban los
     * tenants de prod, así que un campo propio con la misma clave pasa a ser el
     * fijo sin mover datos.
     *
     * @return list<array{key: string, label: string, type: string, options: array<string, mixed>|null}>
     */
    public static function fixed(): array
    {
        return [
            ['key' => 'apellido', 'label' => 'Apellido', 'type' => ContactFieldType::Text->value, 'options' => null],
            ['key' => 'empresa', 'label' => 'Empresa', 'type' => ContactFieldType::Text->value, 'options' => null],
            ['key' => 'rol', 'label' => 'Puesto', 'type' => ContactFieldType::Text->value, 'options' => null],
            ['key' => 'cumpleanos', 'label' => 'Cumpleaños', 'type' => ContactFieldType::Date->value, 'options' => null],
            ['key' => 'direccion', 'label' => 'Dirección', 'type' => ContactFieldType::Text->value, 'options' => null],
            // Se elige de las ciudades de referencia (GET /api/localities) o se escribe a mano.
            ['key' => 'ciudad', 'label' => 'Ciudad', 'type' => ContactFieldType::Text->value, 'options' => ['picker' => 'city']],
            [
                'key' => 'tipo_cliente',
                'label' => 'Tipo de cliente',
                'type' => ContactFieldType::Select->value,
                // De fábrica: se desactivan pero no se borran (FixedFieldChoices). El tenant suma las suyas.
                'options' => ['choices' => self::TIPO_CLIENTE_CHOICES],
            ],
        ];
    }

    /** @return list<string> */
    public static function fixedKeys(): array
    {
        return array_column(self::fixed(), 'key');
    }

    /**
     * System-managed standard fields. These live as real columns on the contacts
     * table; we expose them here so the frontend can render them uniformly with
     * tenant-defined custom fields.
     *
     * @return list<array<string, mixed>>
     */
    public static function standard(): array
    {
        return [
            [
                'key' => 'name',
                'label' => 'Nombre',
                'type' => ContactFieldType::Text->value,
                'options' => null,
                'is_required' => true,
                'is_unique' => false,
                'is_system' => true,
                'display_order' => 0,
            ],
            [
                'key' => 'phone',
                'label' => 'Teléfono',
                'type' => ContactFieldType::Phone->value,
                'options' => null,
                'is_required' => false,
                'is_unique' => false,
                'is_system' => true,
                'display_order' => 1,
            ],
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => ContactFieldType::Email->value,
                'options' => null,
                'is_required' => false,
                'is_unique' => false,
                'is_system' => true,
                'display_order' => 2,
            ],
            [
                'key' => 'source',
                'label' => 'Origen',
                'type' => ContactFieldType::Select->value,
                'options' => ['choices' => ['whatsapp', 'instagram', 'facebook', 'manual']],
                'is_required' => false,
                'is_unique' => false,
                'is_system' => true,
                'display_order' => 3,
            ],
        ];
    }
}
