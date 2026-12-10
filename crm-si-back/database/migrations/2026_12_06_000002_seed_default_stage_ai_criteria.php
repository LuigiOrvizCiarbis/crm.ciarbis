<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Criterios de fábrica del calificador de IA para las etapas que conservan su
 * nombre de fábrica, y bloqueo de las etapas de cobro (ganada y reserva).
 *
 * La lista está congelada acá, no se lee de PipelineStage: si el blueprint del
 * modelo cambia, esta migración debe seguir haciendo lo mismo. Solo completa
 * criterios vacíos, así que no pisa nada escrito a mano.
 */
return new class extends Migration
{
    /** Nombre de fábrica (o plantilla) => criterio. */
    private const CRITERIA = [
        'Lead/Prospecto' => 'Contacto nuevo que todavía no mostró un interés concreto: saluda, hace una consulta general o llegó por un anuncio sin decir qué necesita.',
        'Interesado' => 'Mostró interés concreto: preguntó por precio, condiciones, disponibilidad o detalles de un producto o servicio puntual.',
        'Contactar {mes_siguiente}' => 'El cliente pidió explícitamente que lo contacten el mes que viene, o postergó la decisión hasta el mes siguiente.',
        '1era Reunión' => 'Se acordó una primera reunión, llamada o visita con fecha y hora, o hay un turno confirmado en la agenda.',
        '2da Reunión' => 'Ya hubo una primera reunión y se acordó una segunda: seguimiento, presentación de propuesta o demo.',
        'Negociación' => 'Recibió una propuesta o presupuesto y está discutiendo precio, condiciones, alcance o formas de pago.',
        'Cierre' => 'Aceptó la propuesta y solo faltan pasos formales: datos para facturar, contrato o medio de pago.',
        'Oferta/Adelanto/Reserva' => 'Pagó una seña, adelanto o reserva, o hay un pago confirmado en el sistema.',
        'Cliente Convertido/Ganado' => 'Completó la compra o contrató el servicio: pago total confirmado, o el cliente lo confirma de forma explícita.',
        'Partner/Colega/Proveedor' => 'No es un cliente potencial: es un proveedor, un colega, un socio o alguien que ofrece sus propios servicios.',
        'Perdido/No le interesa' => 'Dijo explícitamente que no le interesa, que eligió a otro proveedor o que no lo contacten más.',
    ];

    private const LOCKED_NAMES = ['Oferta/Adelanto/Reserva'];

    public function up(): void
    {
        foreach (self::CRITERIA as $name => $criteria) {
            DB::table('pipeline_stages')
                ->whereNull('ai_criteria')
                ->where(fn ($query) => $query->where('name', $name)->orWhere('name_template', $name))
                ->update(['ai_criteria' => $criteria]);
        }

        DB::table('pipeline_stages')
            ->where(fn ($query) => $query->where('outcome', 'won')->orWhereIn('name', self::LOCKED_NAMES))
            ->update(['ai_locked' => true]);
    }

    public function down(): void
    {
        // Cambio de datos irreversible: las columnas se van con el rollback de 2026_12_06_000001.
    }
};
