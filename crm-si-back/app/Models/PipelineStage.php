<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PipelineStage extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'pipeline_id',
        'name',
        'name_template',
        'color',
        'sort_order',
        'is_default',
        'win_probability',
        'outcome',
        'ai_criteria',
        'ai_locked',
    ];

    protected $casts = [
        'win_probability' => 'integer',
        'ai_locked' => 'boolean',
    ];

    public const NEXT_MONTH_PLACEHOLDER = '{mes_siguiente}';

    public const OUTCOME_WON = 'won';

    public const OUTCOME_LOST = 'lost';

    // Hardcodeados para no depender de los datos de locale de Carbon.
    private const MONTH_NAMES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
        5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
        9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    /**
     * Etapas por defecto del pipeline predeterminado: [nombre o plantilla,
     * color, resultado que fija a sus oportunidades (null = en curso),
     * criterio del calificador de IA, si la IA tiene prohibido moverla].
     */
    private const DEFAULT_STAGES = [
        ['Lead/Prospecto', '#3beaf7', null, 'Contacto nuevo que todavía no mostró un interés concreto: saluda, hace una consulta general o llegó por un anuncio sin decir qué necesita.', false],
        ['Interesado', '#e6fd72', null, 'Mostró interés concreto: preguntó por precio, condiciones, disponibilidad o detalles de un producto o servicio puntual.', false],
        ['Contactar '.self::NEXT_MONTH_PLACEHOLDER, '#e6fd72', null, 'El cliente pidió explícitamente que lo contacten el mes que viene, o postergó la decisión hasta el mes siguiente.', false],
        ['1era Reunión', '#fcdc69', null, 'Se acordó una primera reunión, llamada o visita con fecha y hora, o hay un turno confirmado en la agenda.', false],
        ['2da Reunión', '#dfc35d', null, 'Ya hubo una primera reunión y se acordó una segunda: seguimiento, presentación de propuesta o demo.', false],
        ['Negociación', '#e4992f', null, 'Recibió una propuesta o presupuesto y está discutiendo precio, condiciones, alcance o formas de pago.', false],
        ['Cierre', '#9dff8a', null, 'Aceptó la propuesta y solo faltan pasos formales: datos para facturar, contrato o medio de pago.', false],
        ['Oferta/Adelanto/Reserva', '#78e25a', null, 'Pagó una seña, adelanto o reserva, o hay un pago confirmado en el sistema.', true],
        ['Cliente Convertido/Ganado', '#5be17d', self::OUTCOME_WON, 'Completó la compra o contrató el servicio: pago total confirmado, o el cliente lo confirma de forma explícita.', true],
        ['Partner/Colega/Proveedor', '#bb3bf7', null, 'No es un cliente potencial: es un proveedor, un colega, un socio o alguien que ofrece sus propios servicios.', false],
        ['Perdido/No le interesa', '#fe165b', self::OUTCOME_LOST, 'Dijo explícitamente que no le interesa, que eligió a otro proveedor o que no lo contacten más.', false],
    ];

    /**
     * Reemplaza {mes_siguiente} por el nombre del mes siguiente, con la zona
     * horaria de la app (America/Argentina/Buenos_Aires), no la del tenant.
     */
    public static function renderNameTemplate(string $template, ?CarbonInterface $now = null): string
    {
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone(config('app.timezone'));
        // startOfMonth() antes de addMonth() evita el desborde del día 31.
        $month = $now->startOfMonth()->addMonth()->month;

        return str_replace(self::NEXT_MONTH_PLACEHOLDER, self::MONTH_NAMES[$month], $template);
    }

    /**
     * Etapas por defecto en orden, listas para insertar (todas las filas con
     * las mismas claves, como exige insert()).
     *
     * @return list<array{name: string, name_template: ?string, color: string, sort_order: int, is_default: bool, outcome: ?string, ai_criteria: string, ai_locked: bool}>
     */
    public static function defaultBlueprint(): array
    {
        $stages = [];
        foreach (self::DEFAULT_STAGES as $i => [$label, $color, $outcome, $criteria, $locked]) {
            $templated = str_contains($label, self::NEXT_MONTH_PLACEHOLDER);
            $stages[] = [
                'name' => $templated ? self::renderNameTemplate($label) : $label,
                'name_template' => $templated ? $label : null,
                'color' => $color,
                'sort_order' => $i + 1,
                'is_default' => $i === 0,
                'outcome' => $outcome,
                'ai_criteria' => $criteria,
                'ai_locked' => $locked,
            ];
        }

        return $stages;
    }

    /** Resultado (won/lost) que la etapa fija a sus oportunidades; null = en curso. */
    public static function outcomeOf(?int $stageId): ?string
    {
        if ($stageId === null) {
            return null;
        }

        return static::withoutGlobalScopes()->whereKey($stageId)->value('outcome');
    }

    protected static function booted(): void
    {
        static::creating(function (PipelineStage $stage): void {
            if (! $stage->pipeline_id && $stage->tenant_id) {
                $stage->pipeline_id = Pipeline::defaultFor($stage->tenant_id)->id;
            }
        });

        // Una etapa ganada cierra la venta: nace bloqueada para la IA salvo que
        // el alta diga lo contrario. El paso a ganada en una edición lo resuelve
        // PipelineStageController::update, que sabe si el usuario mandó ai_locked.
        static::creating(function (PipelineStage $stage): void {
            if ($stage->outcome === self::OUTCOME_WON && ! array_key_exists('ai_locked', $stage->getAttributes())) {
                $stage->ai_locked = true;
            }
        });
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }
}
