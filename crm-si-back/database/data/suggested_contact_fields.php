<?php

/*
 * Campos de contacto sugeridos por rubro (datos, no código).
 *
 * Para sumar un rubro: agregar una entrada con su key, label y campos, y
 * volver a correr ReferenceDataSeeder (es idempotente; también corre en cada
 * deploy con ProductionSeeder). No hace falta tocar back ni front.
 *
 * - 'key' de cada campo: único entre TODOS los rubros (es la key del campo
 *   que se crea en el CRM del tenant).
 * - 'type': cualquier tipo de ContactFieldType (select, multi_select, text…).
 * - Las opciones se muestran en el orden en que están acá.
 * - Un campo de texto con options.picker = 'zone' se carga eligiendo
 *   ciudad y después barrio (tablas localities / neighborhoods); si la ciudad
 *   no tiene barrios cargados, el barrio se escribe a mano.
 */

return [
    [
        'key' => 'inmobiliaria',
        'label' => 'Inmobiliaria',
        'fields' => [
            [
                'key' => 'tipo_cliente',
                'label' => 'Tipo cliente',
                'type' => 'select',
                'options' => ['choices' => ['busca alquilar', 'propietario alquila', 'busca comprar', 'propietario vende']],
            ],
            [
                'key' => 'tipo_propiedad',
                'label' => 'Tipo propiedad',
                'type' => 'select',
                'options' => ['choices' => ['Departamento', 'PH', 'Dúplex', 'Casa', 'Chalet', 'Desarrollo Pozo', 'Lote']],
            ],
            [
                'key' => 'cuenta_con',
                'label' => 'Cuenta con',
                'type' => 'select',
                'options' => ['choices' => ['Sólo $$', '$$ + Crédito Hip.', 'Permuta + $$']],
            ],
            [
                'key' => 'busca',
                'label' => 'Busca',
                'type' => 'select',
                'options' => ['choices' => [
                    'A estrenar',
                    'Desarrollo Pozo',
                    'Permuta menor valor',
                    'Permuta + $$',
                    'Hasta 100k U$D',
                    'Hasta 250k U$D',
                    'Hasta 500k U$D',
                ]],
            ],
            [
                'key' => 'busca_zona',
                'label' => 'Busca zona',
                'type' => 'text',
                'options' => ['picker' => 'zone'],
                'description' => 'Primero la ciudad y después el barrio de esa ciudad.',
            ],
        ],
    ],
    [
        'key' => 'automotriz',
        'label' => 'Automotriz',
        'fields' => [
            [
                'key' => 'tipo_vehiculo',
                'label' => 'Tipo vehículo',
                'type' => 'select',
                'options' => ['choices' => ['Auto', 'SUV', 'Utilitario', 'Pick-UP', 'Moto']],
            ],
            [
                'key' => 'cuenta_con_vehiculo',
                'label' => 'Cuenta con',
                'type' => 'select',
                'options' => ['choices' => ['Sólo $$', '$$ + usado']],
            ],
            [
                'key' => 'busca_financiacion',
                'label' => 'Busca',
                'type' => 'select',
                'options' => ['choices' => ['100% financiado', '70% financiado', '50% financiado', 'Crédito Prendario', 'contado']],
            ],
        ],
    ],
];
