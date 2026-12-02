"use client"

import { useId, useState, type FormEvent } from "react"
import { X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { useTranslation } from "@/hooks/useTranslation"
import type { AiInterventionReason } from "@/data/types"

const QUICK_REASONS: AiInterventionReason[] = ["wrong_answer", "missing_info", "customer_asked_human"]

const COMMENT_MAX_LENGTH = 500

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
  const [writingOther, setWritingOther] = useState(false)
  const [comment, setComment] = useState("")

  const submitOther = (event: FormEvent) => {
    event.preventDefault()
    onSubmit("other", comment.trim() || undefined)
  }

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

        {writingOther ? (
          <form onSubmit={submitOther} className="mt-2 flex gap-2">
            <Input
              autoFocus
              value={comment}
              maxLength={COMMENT_MAX_LENGTH}
              onChange={(event) => setComment(event.target.value)}
              placeholder={t("chats.aiIntervention.otherPlaceholder")}
              aria-label={t("chats.aiIntervention.otherPlaceholder")}
            />
            <Button type="submit" size="sm" className="h-9">{t("chats.aiIntervention.send")}</Button>
          </form>
        ) : (
          <div className="mt-2 flex flex-wrap gap-1.5">
            {QUICK_REASONS.map((reason) => (
              <Button key={reason} type="button" variant="outline" size="sm" onClick={() => onSubmit(reason)}>
                {t(`chats.aiIntervention.reasons.${reason}`)}
              </Button>
            ))}
            <Button type="button" variant="outline" size="sm" onClick={() => setWritingOther(true)}>
              {t("chats.aiIntervention.reasons.other")}
            </Button>
          </div>
        )}
      </section>
    </div>
  )
}
