<?php

namespace App\Enums;

/**
 * Qué es el contacto para el negocio. Valores fijos del sistema: los reportes,
 * los filtros y la IA necesitan que "Cliente" signifique lo mismo en todos los
 * tenants.
 */
enum ContactType: string
{
    case Lead = 'lead';
    case Customer = 'customer';
    case Other = 'other';
}
