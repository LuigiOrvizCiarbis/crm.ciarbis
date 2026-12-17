"use client"

import { useState, type FormEvent } from "react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { useTranslation } from "@/hooks/useTranslation"
import type { AiInterventionReason } from "@/data/types"

const QUICK_REASONS: AiInterventionReason[] = ["wrong_answer", "missing_info", "customer_asked_human"]

const COMMENT_MAX_LENGTH = 500

/**
 * Motivos de un problema con una respuesta de la IA: los rápidos se eligen con
 * un clic; "Otro" abre un texto opcional.
 */
export function AiReasonPicker({ onSubmit }: { onSubmit: (reason: AiInterventionReason, comment?: string) => void }) {
  const { t } = useTranslation()
  const [writingOther, setWritingOther] = useState(false)
  const [comment, setComment] = useState("")

  const submitOther = (event: FormEvent) => {
    event.preventDefault()
    onSubmit("other", comment.trim() || undefined)
  }

  if (writingOther) {
    return (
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
    )
  }

  return (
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
  )
}
