<?php

namespace Database\Seeders\Staging;

/**
 * Datos ficticios (rioplatenses) para el StagingSeeder.
 *
 * Nada de esto corresponde a personas, teléfonos ni cuentas reales: los
 * teléfonos se generan, los mails usan example.com y los ids de Meta llevan el
 * prefijo fake_.
 */
final class Catalog
{
    public const TENANT_NAME = 'Distribuidora Sur Hogar (Staging Demo)';

    public const TIMEZONE = 'America/Argentina/Buenos_Aires';

    public const PASSWORD = 'Staging2026!';

    public const BUSINESS = 'Sur Hogar';

    /** email => [nombre, rol spatie, puesto] */
    public const USERS = [
        'owner@staging.bims' => ['Martín Ferreyra', 'Owner', 'Dueño'],
        'admin@staging.bims' => ['Carla Benítez', 'Admin', 'Administración'],
        'vendedor1@staging.bims' => ['Lucas Gómez', 'Member', 'Vendedor'],
        'vendedor2@staging.bims' => ['Sofía Romero', 'Member', 'Vendedora'],
        'vendedor3@staging.bims' => ['Nicolás Acosta', 'Member', 'Vendedor'],
        'vendedor4@staging.bims' => ['Valentina Sosa', 'Member', 'Vendedora / Postventa'],
    ];

    /**
     * key => [tipo, nombre, chats, perfil de guion, vendedores con acceso (1..4)]
     * perfil: ventas | postventa | mayorista | instagram | facebook
     */
    public const CHANNELS = [
        'wa_caba' => ['whatsapp', 'WhatsApp Ventas CABA', 150, 'ventas', [1]],
        'wa_sur' => ['whatsapp', 'WhatsApp Ventas Zona Sur', 150, 'ventas', [2]],
        'wa_oeste' => ['whatsapp', 'WhatsApp Ventas Zona Oeste', 150, 'ventas', [3]],
        'wa_postventa' => ['whatsapp', 'WhatsApp Postventa y Service', 150, 'postventa', [4]],
        'wa_mayoristas' => ['whatsapp', 'WhatsApp Mayoristas', 150, 'mayorista', [4, 1]],
        'ig_main' => ['instagram', 'Instagram @surhogar.demo', 48, 'instagram', [1, 3]],
        'ig_outlet' => ['instagram', 'Instagram @surhogar.outlet', 42, 'instagram', [3]],
        'fb_page' => ['facebook', 'Facebook Sur Hogar', 45, 'facebook', [2]],
    ];

    /** Archivos de media/ que se copian al disco public. key => [archivo, mime] */
    public const MEDIA = [
        'img_aire' => ['producto-aire-split.jpg', 'image/jpeg'],
        'img_heladera' => ['producto-heladera.jpg', 'image/jpeg'],
        'img_lavarropas' => ['producto-lavarropas.jpg', 'image/jpeg'],
        'img_tv' => ['producto-smart-tv.jpg', 'image/jpeg'],
        'img_cliente' => ['foto-cliente-equipo.jpg', 'image/jpeg'],
        'img_comprobante' => ['foto-comprobante.png', 'image/png'],
        'stk_feliz' => ['sticker-feliz.webp', 'image/webp'],
        'stk_amor' => ['sticker-amor.webp', 'image/webp'],
        'stk_ok' => ['sticker-ok.webp', 'image/webp'],
        'pdf_catalogo' => ['catalogo-verano-2027.pdf', 'application/pdf'],
        'pdf_presupuesto' => ['presupuesto-demo.pdf', 'application/pdf'],
        'pdf_garantia' => ['manual-garantia.pdf', 'application/pdf'],
        'aud_1' => ['nota-de-voz-1.ogg', 'audio/ogg'],
        'aud_2' => ['nota-de-voz-2.ogg', 'audio/ogg'],
    ];

    /** key => [nombre, precio ARS, imagen|null, nombre corto] */
    public const PRODUCTS = [
        'aire' => ['Aire Split Inverter 3000 frigorías', 1249000, 'img_aire', 'aire de 3000'],
        'aire45' => ['Aire Split Inverter 4500 frigorías', 1689000, 'img_aire', 'aire de 4500'],
        'heladera' => ['Heladera No Frost 390 L', 1519000, 'img_heladera', 'heladera no frost'],
        'lavarropas' => ['Lavarropas automático 8 kg', 989000, 'img_lavarropas', 'lavarropas de 8 kg'],
        'tv' => ['Smart TV 55" 4K', 949000, 'img_tv', 'smart de 55'],
        'ventilador' => ['Ventilador de pie 20"', 89900, null, 'ventilador de pie'],
        'microondas' => ['Microondas 25 L con grill', 239000, null, 'microondas'],
        'freezer' => ['Freezer horizontal 300 L', 1099000, null, 'freezer'],
        'cocina' => ['Cocina 4 hornallas 56 cm', 699000, null, 'cocina'],
    ];

    public const FIRST_NAMES = [
        'Juan', 'María', 'Lucía', 'Carlos', 'Florencia', 'Matías', 'Agustina', 'Federico', 'Camila', 'Diego',
        'Julieta', 'Santiago', 'Micaela', 'Gonzalo', 'Rocío', 'Pablo', 'Antonella', 'Facundo', 'Belén', 'Ezequiel',
        'Paula', 'Leandro', 'Mariana', 'Hernán', 'Natalia', 'Sebastián', 'Gabriela', 'Tomás', 'Victoria', 'Ramiro',
        'Silvina', 'Alejandro', 'Daniela', 'Germán', 'Carolina', 'Maximiliano', 'Romina', 'Emiliano', 'Lorena', 'Damián',
        'Graciela', 'Jorge', 'Norma', 'Héctor', 'Susana', 'Rubén', 'Marcela', 'Osvaldo', 'Patricia', 'Claudio',
        'Milagros', 'Thiago', 'Abril', 'Bautista', 'Brenda', 'Franco', 'Celeste', 'Lautaro', 'Yanina', 'Ignacio',
    ];

    public const LAST_NAMES = [
        'González', 'Rodríguez', 'Fernández', 'López', 'Martínez', 'García', 'Pérez', 'Gómez', 'Sánchez', 'Romero',
        'Díaz', 'Álvarez', 'Torres', 'Ruiz', 'Ramírez', 'Flores', 'Acosta', 'Benítez', 'Medina', 'Herrera',
        'Suárez', 'Aguirre', 'Giménez', 'Gutiérrez', 'Pereyra', 'Rojas', 'Molina', 'Castro', 'Ortiz', 'Silva',
        'Núñez', 'Luna', 'Juárez', 'Cabrera', 'Ríos', 'Morales', 'Godoy', 'Ferreyra', 'Domínguez', 'Vera',
        'Peralta', 'Ledesma', 'Sosa', 'Quiroga', 'Vázquez', 'Ibáñez', 'Rossi', 'Bianchi', 'Russo', 'Colombo',
    ];

    /** [localidad, área telefónica] */
    public const CITIES = [
        ['Palermo', '11'], ['Caballito', '11'], ['Flores', '11'], ['Villa Urquiza', '11'], ['Belgrano', '11'],
        ['Almagro', '11'], ['Boedo', '11'], ['Villa Crespo', '11'], ['Saavedra', '11'], ['Mataderos', '11'],
        ['Quilmes', '11'], ['Lanús', '11'], ['Avellaneda', '11'], ['Banfield', '11'], ['Lomas de Zamora', '11'],
        ['Adrogué', '11'], ['Berazategui', '11'], ['Temperley', '11'], ['Morón', '11'], ['Ramos Mejía', '11'],
        ['Castelar', '11'], ['Haedo', '11'], ['San Justo', '11'], ['Ituzaingó', '11'], ['Merlo', '11'],
        ['Moreno', '11'], ['San Isidro', '11'], ['Tigre', '11'], ['Pilar', '11'], ['La Plata', '221'],
        ['Mar del Plata', '223'], ['Rosario', '341'], ['Córdoba', '351'], ['Mendoza', '261'], ['Tucumán', '381'],
    ];

    /** [nombre, color, tipo] */
    public const TAGS = [
        ['Cliente VIP', '#f59e0b', 'contact'],
        ['Mayorista', '#8b5cf6', 'contact'],
        ['Consulta precio', '#3b82f6', null],
        ['Reclamo', '#ef4444', null],
        ['Envío al interior', '#14b8a6', null],
        ['Pagó seña', '#22c55e', null],
        ['Cuotas', '#0ea5e9', null],
        ['Vino por Instagram Ads', '#ec4899', null],
        ['Recompra', '#84cc16', 'contact'],
        ['No contactar', '#64748b', 'contact'],
    ];

    public const NOTES = [
        'Prefiere que lo llamen a la tarde, después de las 17.',
        'Pidió factura A. Pasó el CUIT por chat.',
        'Cliente recurrente: compró una heladera en octubre.',
        'Vive en {city}. Acordamos envío sin cargo si cierra esta semana.',
        'Está comparando con otra casa de electro. Ojo con el precio.',
        'Quiere pagar mitad transferencia y mitad tarjeta.',
        'Edificio con portero: coordinar entrega en horario de oficina.',
        'Le ofrecimos instalación con 15% off. Quedó en confirmar.',
        'Tuvo un problema con la entrega anterior, tratarlo con cuidado.',
        'Referido por otro cliente (cuñado).',
        'Pidió que no le escribamos los domingos.',
        'Consultó por financiación con Mercado Pago, le pasamos las cuotas.',
    ];

    /** [tipo de tarea, plantilla de nombre] */
    public const TASKS = [
        ['seguimiento', 'Seguimiento a {name}: quedó en confirmar el {product}'],
        ['llamado', 'Llamar a {name} por el {product}'],
        ['propuesta', 'Enviar presupuesto formal a {name}'],
        ['visita', 'Visita técnica en {city} ({name})'],
        ['reunion', 'Reunión en el local con {name}'],
        ['seguimiento', 'Confirmar fecha de entrega con {name}'],
        ['soporte', 'Revisar reclamo de garantía de {name}'],
        ['llamado', 'Recordarle a {name} que vence la promo de cuotas'],
    ];

    public const PROBLEMS = [
        'no enfría como el primer día',
        'hace un ruido raro cuando arranca',
        'me llegó con un golpe en la puerta',
        'tira agua por abajo',
        'no prende el display',
        'el control remoto no funciona',
    ];

    public const WEEKDAYS = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    public const MONTHS = [
        1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
        'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre',
    ];

    public static function price(int|float $amount): string
    {
        return '$ '.number_format((float) $amount, 0, ',', '.');
    }

    public static function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }

    /** @param array<string|int, int> $weights */
    public static function weighted(array $weights): string|int
    {
        $total = array_sum($weights);
        $roll = mt_rand(1, $total);
        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $key;
            }
        }

        return array_key_first($weights);
    }

    public static function chance(float $probability): bool
    {
        return mt_rand() / mt_getrandmax() < $probability;
    }

    /**
     * Teléfono argentino en formato wa_id (549 + área + abonado, 13 dígitos),
     * único por índice: (i % 5, i * 104729 mod 10^7) no se repite para i < 10^7.
     */
    public static function waPhone(int $index, string $area): string
    {
        $localDigits = 10 - strlen($area);
        $tail = str_pad((string) (($index * 104729) % (10 ** ($localDigits - 1))), $localDigits - 1, '0', STR_PAD_LEFT);

        return '549'.$area.(2 + $index % 5).$tail;
    }

    /** 5491145678901 -> +54 9 11 4567-8901 */
    public static function prettyPhone(string $waPhone): string
    {
        $area = str_starts_with(substr($waPhone, 3), '11') ? '11' : substr($waPhone, 3, 3);
        $local = substr($waPhone, 3 + strlen($area));

        return '+54 9 '.$area.' '.substr($local, 0, -4).'-'.substr($local, -4);
    }

    public static function slug(string $text): string
    {
        $text = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ñ' => 'n']);

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
    }
}
