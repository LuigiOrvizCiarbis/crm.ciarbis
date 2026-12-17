"use client"

import { useState } from "react"
import { Check, Loader2, Sparkles, X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import type { AiSuggestion } from "@/lib/api/lead-qualifier"
import { cn } from "@/lib/utils"
import { SuggestionDetails } from "./SuggestionDetails"
import { useSuggestionReview, type ReviewedOpportunity, type SettledReview } from "./useSuggestionReview"

interface AiSuggestionChipProps {
  suggestion: AiSuggestion
  currentStageName?: string | null
  opportunity: ReviewedOpportunity
  /** Se resolvió (o ya no estaba vigente): quien la muestra la saca y refleja la etapa. */
  onSettled: (result: SettledReview) => void
  className?: string
}

/**
 * Marca violeta "✨ → etapa" en la ficha del chat o la tarjeta del Kanban;
 * el motivo, la prueba y la decisión viven en el popover para no ocupar la ficha.
 */
export function AiSuggestionChip({ suggestion, currentStageName, opportunity, onSettled, className }: AiSuggestionChipProps) {
  const { t } = useTranslation()
  const canReview = usePermission("opportunities.change_stage")
  const { pendingDecision, review, dialog } = useSuggestionReview()
  const [open, setOpen] = useState(false)
  const stageName = suggestion.to_stage?.name ?? ""

  const decide = async (decision: "accept" | "reject") => {
    const result = await review(suggestion, decision, opportunity)
    if (!result) return
    setOpen(false)
    onSettled(result)
  }

  return (
    <>
      <Popover open={open} onOpenChange={setOpen}>
        <PopoverTrigger asChild>
          <button
            type="button"
            aria-label={t("leadQualifier.suggestion.chipLabel", { stage: stageName })}
            className={cn(
              "inline-flex min-w-0 max-w-full items-center gap-1 rounded-md bg-ai/10 px-1.5 py-0.5 text-[11px] font-medium text-ai outline-none transition-colors hover:bg-ai/15 focus-visible:ring-[3px] focus-visible:ring-ring/50",
              className,
            )}
          >
            <Sparkles className="size-3 shrink-0" aria-hidden="true" />
            <span aria-hidden="true">→</span>
            <span className="truncate">{stageName}</span>
          </button>
        </PopoverTrigger>
        <PopoverContent align="start" className="w-80 space-y-4">
          <SuggestionDetails suggestion={suggestion} currentStageName={currentStageName} />
          {canReview ? (
            <div className="flex gap-2">
              <Button size="sm" className="flex-1" disabled={pendingDecision !== null} onClick={() => void decide("accept")}>
                {pendingDecision === "accept" ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <Check className="size-4" aria-hidden="true" />}
                {t("leadQualifier.suggestion.accept")}
              </Button>
              <Button size="sm" variant="outline" className="flex-1" disabled={pendingDecision !== null} onClick={() => void decide("reject")}>
                {pendingDecision === "reject" ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <X className="size-4" aria-hidden="true" />}
                {t("leadQualifier.suggestion.reject")}
              </Button>
            </div>
          ) : (
            <p className="text-xs text-muted-foreground">{t("leadQualifier.suggestion.readOnly")}</p>
          )}
        </PopoverContent>
      </Popover>
      {dialog}
    </>
  )
}
