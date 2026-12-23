"use client"

import { useState } from "react"
import { Loader2 } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Textarea } from "@/components/ui/textarea"
import { cn } from "@/lib/utils"
import {
  ACTIVITY_OUTCOMES,
  ACTIVITY_TYPE_LABEL,
  OUTCOME_LABEL,
  createActivity,
  type ActivityType,
} from "@/lib/api/activities"

/** "2026-12-23T10:05" en hora local, para el input datetime-local. */
function localNow(): string {
  const now = new Date()
  now.setSeconds(0, 0)
  return new Date(now.getTime() - now.getTimezoneOffset() * 60_000).toISOString().slice(0, 16)
}

const PLACEHOLDER: Record<ActivityType, string> = {
  call: "Qué hablaron, próximo paso…",
  meeting: "Dónde fue, qué se acordó…",
  videocall: "Meet, Zoom… qué se acordó, próximo paso…",
}

/**
 * Registrar una llamada, reunión o videollamada: resultado según el tipo,
 * fecha y hora (por defecto ahora), duración opcional y comentario.
 */
export function ActivityForm({
  type,
  contactId,
  conversationId,
  opportunityId,
  onCreated,
  onCancel,
}: {
  type: ActivityType
  contactId?: number | null
  conversationId?: number | null
  /** Desde el panel del Embudo; sin ella, el back la ata a la única oportunidad abierta. */
  opportunityId?: number | null
  onCreated: () => void
  onCancel?: () => void
}) {
  const outcomes = ACTIVITY_OUTCOMES[type]
  // Sin preselección: si arrancara marcado, tocar ese mismo resultado lo desmarcaría.
  const [outcome, setOutcome] = useState<string | null>(null)
  const [when, setWhen] = useState(localNow)
  const [duration, setDuration] = useState("")
  const [comment, setComment] = useState("")
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const label = ACTIVITY_TYPE_LABEL[type]

  const save = async () => {
    setSaving(true)
    setError(null)
    try {
      const minutes = duration.trim() === "" ? null : Math.max(0, Math.round(Number(duration)))
      await createActivity({
        type,
        outcome,
        occurred_at: when ? new Date(when).toISOString() : undefined,
        duration_minutes: Number.isFinite(minutes) ? minutes : null,
        comment: comment.trim() || null,
        contact_id: contactId ?? null,
        conversation_id: conversationId ?? null,
        opportunity_id: opportunityId ?? null,
      })
      onCreated()
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : `No se pudo registrar la ${label.toLowerCase()}`)
    } finally {
      setSaving(false)
    }
  }

  return (
    <form
      className="space-y-3"
      data-testid={`activity-form-${type}`}
      onSubmit={(event) => {
        event.preventDefault()
        void save()
      }}
    >
      <div role="radiogroup" aria-label={`Resultado de la ${label.toLowerCase()}`} className="flex flex-wrap gap-1.5">
        {outcomes.map((option) => (
          <button
            key={option}
            type="button"
            role="radio"
            aria-checked={outcome === option}
            onClick={() => setOutcome(outcome === option ? null : option)}
            className={cn(
              "h-8 rounded-full border px-3 text-xs transition-colors",
              outcome === option ? "border-primary bg-primary text-primary-foreground" : "hover:bg-muted",
            )}
          >
            {OUTCOME_LABEL[option] ?? option}
          </button>
        ))}
      </div>
      <div className="grid grid-cols-[1fr_7rem] gap-2">
        <label className="min-w-0 space-y-1 text-xs text-muted-foreground">
          Fecha y hora
          <Input
            type="datetime-local"
            value={when}
            onChange={(event) => setWhen(event.target.value)}
            className="h-9 text-sm"
            disabled={saving}
          />
        </label>
        <label className="min-w-0 space-y-1 text-xs text-muted-foreground">
          Duración (min)
          <Input
            type="number"
            inputMode="numeric"
            min={0}
            max={1440}
            placeholder="Opcional"
            value={duration}
            onChange={(event) => setDuration(event.target.value)}
            className="h-9 text-sm tabular-nums"
            disabled={saving}
          />
        </label>
      </div>
      <Textarea
        value={comment}
        onChange={(event) => setComment(event.target.value)}
        placeholder={PLACEHOLDER[type]}
        aria-label={`Comentario de la ${label.toLowerCase()}`}
        rows={3}
        maxLength={5000}
        disabled={saving}
      />
      {error && <p className="text-xs text-destructive">{error}</p>}
      <div className="flex justify-end gap-2">
        {onCancel && (
          <Button type="button" size="sm" variant="ghost" onClick={onCancel} disabled={saving}>
            Cancelar
          </Button>
        )}
        <Button type="submit" size="sm" disabled={saving}>
          {saving && <Loader2 className="mr-2 size-4 animate-spin" />}
          Registrar {label.toLowerCase()}
        </Button>
      </div>
    </form>
  )
}
