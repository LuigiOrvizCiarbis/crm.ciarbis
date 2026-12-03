"use client"

import { useId } from "react"
import { X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { useTranslation } from "@/hooks/useTranslation"
import type { AiInterventionReason } from "@/data/types"
import { AiReasonPicker } from "./AiReasonPicker"

interface AiInterventionPromptProps {
  onSubmit: (reason: AiInterventionReason, comment?: string) => void
  onDismiss: () => void
}

/**
 * Pregunta flotante sobre el composer: por qué el operador tomó una
 * conversación que venía atendiendo la IA. No roba el foco (el operador puede
 * seguir escribiendo) y se descarta con la X o con Escape.
 */
export function AiInterventionPrompt({ onSubmit, onDismiss }: AiInterventionPromptProps) {
  const { t } = useTranslation()
  const titleId = useId()

  return (
    <div className="relative h-0">
      <section
        aria-labelledby={titleId}
        onKeyDown={(event) => {
          if (event.key === "Escape") onDismiss()
        }}
        className="absolute inset-x-3 bottom-2 z-20 rounded-lg border bg-card p-3 shadow-lg animate-in fade-in-0 slide-in-from-bottom-2 motion-reduce:animate-none dark:shadow-none sm:left-auto sm:right-4 sm:w-[26rem]"
      >
        <div className="flex items-start justify-between gap-2">
          <div>
            <h2 id={titleId} className="text-sm font-medium">{t("chats.aiIntervention.title")}</h2>
            <p className="text-xs text-muted-foreground">{t("chats.aiIntervention.hint")}</p>
          </div>
          <Button type="button" variant="ghost" size="icon" className="h-7 w-7 shrink-0" aria-label={t("chats.aiIntervention.close")} onClick={onDismiss}>
            <X className="h-4 w-4" />
          </Button>
        </div>
        <AiReasonPicker onSubmit={onSubmit} />
      </section>
    </div>
  )
}
