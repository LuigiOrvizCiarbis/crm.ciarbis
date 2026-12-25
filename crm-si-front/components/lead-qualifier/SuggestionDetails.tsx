"use client"

import { useTranslation } from "@/hooks/useTranslation"
import type { AiSuggestion } from "@/lib/api/lead-qualifier"

/** Qué propone la IA, por qué y con qué prueba: lo mismo en el popover y en la cola. */
export function SuggestionDetails({ suggestion, currentStageName }: { suggestion: AiSuggestion; currentStageName?: string | null }) {
  const { t } = useTranslation()
  const hasQuote = Boolean(suggestion.evidence) && suggestion.evidence_source !== "none" && suggestion.evidence_source !== null

  return (
    <div className="space-y-3">
      <div className="space-y-0.5">
        <p className="text-sm font-semibold text-foreground">
          {t("leadQualifier.suggestion.title", { stage: suggestion.to_stage?.name ?? "" })}
        </p>
        {currentStageName && (
          <p className="text-xs text-muted-foreground">{t("leadQualifier.suggestion.currentStage", { stage: currentStageName })}</p>
        )}
      </div>

      <div className="space-y-1">
        <p className="text-xs font-medium text-muted-foreground">{t("leadQualifier.suggestion.reason")}</p>
        <p className="text-pretty text-sm text-foreground">{suggestion.reason}</p>
      </div>

      {hasQuote && (
        <figure className="space-y-1">
          <figcaption className="text-xs font-medium text-muted-foreground">
            {t(`leadQualifier.suggestion.quote.${suggestion.evidence_source}`)}
          </figcaption>
          <blockquote className="rounded-md bg-muted px-3 py-2 text-pretty text-sm text-foreground">
            “{suggestion.evidence}”
          </blockquote>
        </figure>
      )}

      <p className="text-pretty text-xs text-muted-foreground">
        {t(`leadQualifier.suggestion.confidence.${suggestion.confidence}`)}
        {suggestion.suggest_reason && (
          <>
            {" · "}
            {t("leadQualifier.suggestion.whyNotMoved", { reason: t(`leadQualifier.suggestion.suggestReason.${suggestion.suggest_reason}`) })}
          </>
        )}
      </p>
    </div>
  )
}
