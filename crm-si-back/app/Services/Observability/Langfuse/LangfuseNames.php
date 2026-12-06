<?php

namespace App\Services\Observability\Langfuse;

/**
 * Nombres estables de traces, observaciones y scores. Los evaluadores,
 * filtros y dashboards de Langfuse se configuran por nombre: cambiar uno
 * de estos valores rompe esa configuración. Un agente de laravel/ai que
 * reemplace a un provider tiene que emitir los mismos nombres.
 *
 * Los traces llevan el nombre del flujo; las observaciones, la acción que
 * hacen con el verbo primero. Sin valores dinámicos ni nombres de modelo:
 * eso va en metadata y en el atributo model.
 */
final class LangfuseNames
{
    public const AUTO_REPLY = 'ai-auto-reply';

    /** Cada llamada al modelo que redacta la respuesta al cliente (o decide derivar). */
    public const GENERATE_REPLY = 'generate-reply';

    public const SEARCH_CATALOG = 'search-catalog';

    /** Transcripción de un audio del cliente antes de responderle. */
    public const TRANSCRIBE_AUDIO = 'transcribe-audio';

    public const DOCUMENT_EXTRACTION = 'document-extraction';

    public const EXTRACT_DOCUMENT_FIELDS = 'extract-document-fields';

    public const WORKSPACE_ASSISTANT = 'workspace-assistant';

    public const GENERATE_ASSISTANT_REPLY = 'generate-assistant-reply';

    /** "Optimizar prompt": el agente que propone cambios al prompt de un tenant. */
    public const PROMPT_OPTIMIZATION = 'prompt-optimization';

    public const GENERATE_PROMPT_SUGGESTIONS = 'generate-prompt-suggestions';

    public const USER_FEEDBACK = 'user_feedback';

    /** Señales automáticas sobre una respuesta de la IA (AiQualitySignals). */
    public const HANDOFF = 'handoff';

    public const OPERATOR_INTERVENED = 'operator_intervened';

    public const BOT_DISABLED = 'bot_disabled';

    public const CONVERSATION_OUTCOME = 'conversation_outcome';

    /** Motivo que eligió el operador al intervenir (categórico, AiInterventionReason). */
    public const INTERVENTION_REASON = 'intervention_reason';

    /** Qué salió mal según el operador que calificó la respuesta con 👎 (categórico, AiInterventionReason). */
    public const FEEDBACK_REASON = 'feedback_reason';

    /** Un análisis del calificador de leads sobre un contacto (trace raíz). */
    public const LEAD_QUALIFICATION = 'lead-qualification';

    /** La llamada al modelo que decide la etapa de una oportunidad. */
    public const QUALIFY_LEAD = 'qualify-lead';

    /** Una persona aceptó (1) o rechazó (0) la sugerencia de etapa de la IA. */
    public const LEAD_STAGE_SUGGESTION = 'lead_stage_suggestion';

    /** Un movimiento automático de la IA que una persona revirtió (siempre 0). */
    public const LEAD_STAGE_AUTO_CORRECT = 'lead_stage_auto_correct';
}
