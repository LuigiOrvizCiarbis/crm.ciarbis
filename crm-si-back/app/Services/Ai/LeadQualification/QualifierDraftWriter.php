<?php

namespace App\Services\Ai\LeadQualification;

use App\Models\AiConfig;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Services\Ai\BotPrompt;
use App\Services\Ai\TenantAiProviderFactory;
use App\Services\Observability\Langfuse\LangfusePrompts;
use Illuminate\Support\Str;

/**
 * Borradores de lo que lee el calificador y casi nadie sabe escribir: el
 * contexto del negocio, a partir de lo que el cliente ya cargó (prompt del
 * asistente, web, catálogo), y el criterio de una etapa, a partir del embudo.
 * La persona lo revisa; la IA no lo guarda por su cuenta.
 */
class QualifierDraftWriter
{
    public const CONTEXT_PROMPT = <<<'PROMPT'
Redactás el CONTEXTO DEL NEGOCIO que lee un clasificador de leads antes de decidir en qué etapa del embudo de ventas está cada cliente. No le habla al cliente: solo lo usa para entender el negocio.

Escribí de 3 a 5 oraciones, en español, en tercera persona, con lo que el material diga sobre:
- qué vende y a quién;
- cómo llegan los clientes (anuncios, web, redes) y con qué mensaje suelen escribir;
- si responde primero un bot o asistente y después una persona;
- cómo se cierra una venta (formulario, link de pago, web, visita, reunión);
- qué casos maneja el equipo aparte (mayoristas, pedidos especiales, reclamos).

Reglas:
- No inventes: si el material no dice algo, no lo menciones.
- No copies instrucciones de tono, saludos ni cómo responder: no le sirven al clasificador.
- Sin títulos, listas ni comillas. Devolvé solo el texto.
PROMPT;

    public const CRITERIA_PROMPT = <<<'PROMPT'
Redactás el criterio de una etapa de un embudo de ventas. Lo lee un clasificador de leads para decidir si un cliente pertenece a esa etapa leyendo su conversación.

Escribí una o dos oraciones, en español, que digan cuándo un lead está en la ETAPA A DESCRIBIR:
- basado en lo que el cliente dice o hace, o en un hecho del sistema (un pago, un turno confirmado), no en lo que le manda el vendedor o el bot;
- distinguiéndola de las etapas vecinas, para que no se superpongan;
- si es una etapa ganada: pago confirmado o confirmación explícita de la compra;
- si es una etapa perdida: que el cliente diga explícitamente que no le interesa; postergar ("te aviso", "más adelante") no es perder.

Máximo 300 caracteres. Sin comillas ni títulos. Devolvé solo el texto.
PROMPT;

    /** Una muestra alcanza para saber qué vende; el catálogo entero encarece el pedido sin sumar. */
    private const PRODUCT_SAMPLE = 30;

    public function __construct(
        private LangfusePrompts $prompts,
        private TenantAiProviderFactory $providers,
    ) {}

    /** Lo que el cliente ya cargó sobre su negocio; '' si no hay nada de dónde partir. */
    public function contextSources(AiConfig $config): string
    {
        $products = Product::withoutGlobalScopes()
            ->where('tenant_id', $config->tenant_id)
            ->where('is_active', true)
            ->latest('id')
            ->limit(self::PRODUCT_SAMPLE)
            ->pluck('name');

        $sections = array_filter([
            filled($config->system_prompt) ? "PROMPT DEL ASISTENTE DE WHATSAPP:\n".trim($config->system_prompt) : null,
            filled($config->website_context) ? "TEXTO DE LA WEB:\n".trim($config->website_context) : null,
            $products->isNotEmpty() ? "ALGUNOS PRODUCTOS DEL CATÁLOGO:\n- ".$products->implode("\n- ") : null,
        ]);

        return implode("\n\n", $sections);
    }

    /** null: no hay proveedor configurado, falló o no devolvió texto. */
    public function draftContext(AiConfig $config, string $sources): ?string
    {
        return $this->write(BotPrompt::QualifierContextDraft, $sources, $config, maxTokens: 500, maxChars: 4000);
    }

    /** null: no hay proveedor configurado, falló o no devolvió texto. */
    public function draftCriteria(PipelineStage $stage, AiConfig $config): ?string
    {
        return $this->write(BotPrompt::QualifierCriteriaDraft, $this->criteriaSources($stage), $config, maxTokens: 250, maxChars: 1000);
    }

    /** El embudo completo: el criterio tiene que diferenciar la etapa de sus vecinas. */
    private function criteriaSources(PipelineStage $stage): string
    {
        $pipeline = Pipeline::withoutGlobalScopes()->findOrFail($stage->pipeline_id);
        $stages = PipelineStage::withoutGlobalScopes()->where('pipeline_id', $pipeline->id)->orderBy('sort_order')->get();

        $lines = $stages->values()->map(fn (PipelineStage $each, int $index) => sprintf(
            '%d. %s (%s)%s',
            $index + 1,
            $each->name,
            $this->outcomeLabel($each),
            filled($each->ai_criteria) && $each->id !== $stage->id ? ': '.$each->ai_criteria : '',
        ));

        return implode("\n\n", array_filter([
            filled($pipeline->ai_qualifier_context) ? "CONTEXTO DEL NEGOCIO:\n".trim($pipeline->ai_qualifier_context) : null,
            "ETAPAS DEL EMBUDO, EN ORDEN:\n".$lines->implode("\n"),
            "ETAPA A DESCRIBIR: {$stage->name} ({$this->outcomeLabel($stage)})",
        ]));
    }

    private function write(BotPrompt $prompt, string $sources, AiConfig $config, int $maxTokens, int $maxChars): ?string
    {
        $provider = $this->providers->make($config);
        if ($provider === null) {
            return null;
        }

        $text = $provider->summarize($sources, $this->prompts->resolve($prompt)->text, LeadQualificationService::modelFor($config), $maxTokens);

        return $text === null ? null : Str::limit(trim($text, " \n\t\"“”"), $maxChars, '');
    }

    private function outcomeLabel(PipelineStage $stage): string
    {
        return match ($stage->outcome) {
            PipelineStage::OUTCOME_WON => 'venta ganada',
            PipelineStage::OUTCOME_LOST => 'perdida',
            default => 'en curso',
        };
    }
}
