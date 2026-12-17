<?php

namespace App\Services\Ai;

use App\Ai\Agents\PromptOptimizer;
use App\Services\Ai\LeadQualification\LeadQualifierPrompt;
use App\Services\Ai\LeadQualification\QualifierDraftWriter;
use App\Services\AiReplyService;

/**
 * Prompts de la IA comunes a todos los tenants que se editan en Langfuse
 * (Prompts): las reglas del bot de WhatsApp, el calificador de leads y las
 * instrucciones del optimizador de prompts. El valor es el nombre del prompt
 * allá: cambiarlo crea un prompt nuevo y pierde el historial de versiones.
 */
enum BotPrompt: string
{
    case DefaultSystemPrompt = 'whatsapp-bot/default-system-prompt';
    case HistoryOverrideRule = 'whatsapp-bot/history-override-rule';
    case HandoffRule = 'whatsapp-bot/handoff-rule';
    case VoiceNoteRule = 'whatsapp-bot/voice-note-rule';
    case LocationRule = 'whatsapp-bot/location-rule';
    case LeadQualifierSystemPrompt = 'lead-qualifier/system-prompt';
    case QualifierContextDraft = 'lead-qualifier/context-draft';
    case QualifierCriteriaDraft = 'lead-qualifier/criteria-draft';
    case PromptOptimizer = 'prompt-optimizer/instructions';

    /**
     * Texto del código: se usa mientras Langfuse no tenga una versión
     * sincronizada y es el texto inicial con el que se crea el prompt allá.
     */
    public function fallback(): string
    {
        return match ($this) {
            self::DefaultSystemPrompt => AiReplyService::DEFAULT_SYSTEM_PROMPT,
            self::HistoryOverrideRule => AiReplyService::HISTORY_OVERRIDE_RULE,
            self::HandoffRule => AiReplyService::HANDOFF_RULE,
            self::VoiceNoteRule => AiReplyService::VOICE_NOTE_RULE,
            self::LocationRule => AiReplyService::LOCATION_RULE,
            self::LeadQualifierSystemPrompt => LeadQualifierPrompt::SYSTEM_PROMPT,
            self::QualifierContextDraft => QualifierDraftWriter::CONTEXT_PROMPT,
            self::QualifierCriteriaDraft => QualifierDraftWriter::CRITERIA_PROMPT,
            self::PromptOptimizer => PromptOptimizer::DEFAULT_INSTRUCTIONS,
        };
    }
}
