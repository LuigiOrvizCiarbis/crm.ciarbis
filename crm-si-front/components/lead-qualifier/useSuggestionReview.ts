"use client"

import { useCallback, useState } from "react"
import { useToast } from "@/components/Toast"
import { needsSaleValue, useSaleValueGuard } from "@/components/sale-value-guard"
import { useTranslation } from "@/hooks/useTranslation"
import {
  acceptSuggestion,
  QualifierApiError,
  rejectSuggestion,
  type AiSuggestion,
  type SuggestionResolution,
} from "@/lib/api/lead-qualifier"

export type ReviewDecision = "accept" | "reject"

/**
 * Se resolvió, o ya no estaba vigente (alguien la resolvió o el lead cambió de
 * etapa): en ambos casos quien la muestra la saca.
 */
export type SettledReview =
  | { status: "resolved"; resolution: SuggestionResolution }
  | { status: "stale" }

/** La oportunidad de la sugerencia: el nombre va en los avisos y el monto decide si hay que pedirlo. */
export interface ReviewedOpportunity {
  contactName: string
  value: number | string | null | undefined
}

/**
 * Aceptar o rechazar una sugerencia de la IA, con su aviso. Aceptar hacia una
 * etapa Ganado pide antes el monto de la venta, como cualquier movimiento a
 * mano; `dialog` se renderiza en el componente que usa el hook.
 */
export function useSuggestionReview() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const { confirmSaleValue, dialog } = useSaleValueGuard()
  const [pendingDecision, setPendingDecision] = useState<ReviewDecision | null>(null)

  /** null: no cambió nada (canceló el monto o falló el guardado) y la sugerencia sigue. */
  const review = useCallback(async (suggestion: AiSuggestion, decision: ReviewDecision, opportunity: ReviewedOpportunity): Promise<SettledReview | null> => {
    let saleValue: number | undefined
    if (decision === "accept" && needsSaleValue(suggestion.to_stage?.outcome, opportunity.value)) {
      const sale = await confirmSaleValue(opportunity.contactName)
      if (!sale) return null
      saleValue = sale.value
    }

    setPendingDecision(decision)
    try {
      const resolution = decision === "accept" ? await acceptSuggestion(suggestion.id, saleValue) : await rejectSuggestion(suggestion.id)
      addToast(decision === "accept"
        ? { type: "success", title: t("leadQualifier.suggestion.accepted", { stage: suggestion.to_stage?.name ?? "" }), description: opportunity.contactName }
        : { type: "success", title: t("leadQualifier.suggestion.rejected"), description: t("leadQualifier.suggestion.rejectedDesc", { name: opportunity.contactName }) })
      return { status: "resolved", resolution }
    } catch (error) {
      if (error instanceof QualifierApiError && error.code === "suggestion_not_pending") {
        addToast({ type: "warning", title: t("leadQualifier.suggestion.stale"), description: t("leadQualifier.suggestion.staleDesc") })
        return { status: "stale" }
      }
      addToast({ type: "error", title: t("leadQualifier.suggestion.error"), description: error instanceof Error ? error.message : undefined })
      return null
    } finally {
      setPendingDecision(null)
    }
  }, [addToast, confirmSaleValue, t])

  return { pendingDecision, review, dialog }
}
