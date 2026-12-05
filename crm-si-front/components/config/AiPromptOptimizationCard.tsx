"use client"

import { useCallback, useEffect, useState } from "react"
import Link from "next/link"
import { AlertTriangle, ExternalLink, Info, Loader2, Sparkles } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Checkbox } from "@/components/ui/checkbox"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import {
  applyPromptSuggestions,
  getPromptOptimization,
  startPromptOptimization,
  type PromptOptimizationStatus,
  type PromptSuggestion,
} from "@/lib/api/ai-prompt-optimization"

const POLL_MS = 4000

interface AiPromptOptimizationCardProps {
  /** El prompt del formulario tiene cambios sin guardar: las sugerencias se aplican sobre el guardado. */
  promptDirty: boolean
  onPromptApplied: (prompt: string) => void
}

/**
 * "Optimizar prompt": pide sugerencias a partir de las respuestas que el
 * equipo calificó o corrigió y deja aceptar cada cambio por separado.
 */
export function AiPromptOptimizationCard({ promptDirty, onPromptApplied }: AiPromptOptimizationCardProps) {
  const { addToast } = useToast()
  const { t, language } = useTranslation()
  const [status, setStatus] = useState<PromptOptimizationStatus | null>(null)
  const [loading, setLoading] = useState(true)
  const [starting, setStarting] = useState(false)
  const [applying, setApplying] = useState(false)
  // Por corrida: al llegar sugerencias nuevas vuelven a estar todas marcadas.
  const [selection, setSelection] = useState<{ runId: number; ids: Set<string> } | null>(null)

  const load = useCallback(async () => {
    const next = await getPromptOptimization()
    setStatus(next)
    setLoading(false)
  }, [])

  useEffect(() => {
    let active = true
    getPromptOptimization().then((next) => {
      if (!active) return
      setStatus(next)
      setLoading(false)
    })
    return () => {
      active = false
    }
  }, [])

  const run = status?.latest_run ?? null
  const running = run?.status === "pending"

  useEffect(() => {
    if (!running) return
    const timer = setTimeout(() => void load(), POLL_MS)
    return () => clearTimeout(timer)
  }, [running, status, load])

  const reviewable = run?.status === "completed" && !run.reviewed_at ? run : null
  const promptSuggestions = reviewable?.suggestions.filter((s) => s.kind === "prompt") ?? []
  const notes = reviewable?.suggestions.filter((s) => s.kind !== "prompt") ?? []
  const selected =
    reviewable && selection?.runId === reviewable.id
      ? selection.ids
      : new Set(promptSuggestions.map((s) => s.id))

  const toggle = (id: string, checked: boolean) => {
    if (!reviewable) return
    const ids = new Set(selected)
    if (checked) ids.add(id)
    else ids.delete(id)
    setSelection({ runId: reviewable.id, ids })
  }

  const formatDate = (iso: string) =>
    new Intl.DateTimeFormat(language === "en" ? "en-US" : "es-AR", {
      weekday: "long",
      hour: "2-digit",
      minute: "2-digit",
    }).format(new Date(iso))

  const handleStart = async () => {
    setStarting(true)
    const { data, error } = await startPromptOptimization()
    setStarting(false)
    if (!data) {
      addToast({ type: "error", title: t("common.error"), description: error })
      void load()
      return
    }
    setStatus((prev) => (prev ? { ...prev, blocked_reason: "running", latest_run: data } : prev))
  }

  const handleApply = async (accepted: string[]) => {
    if (!reviewable) return
    setApplying(true)
    const { data, error } = await applyPromptSuggestions(reviewable.id, accepted)
    setApplying(false)
    if (!data) {
      addToast({ type: "error", title: t("common.error"), description: error })
      return
    }
    if (accepted.length > 0) {
      onPromptApplied(data.system_prompt)
      addToast({ type: "success", title: t("settings.aiAssistant.optimizer.applied", { count: accepted.length }) })
    }
    setStatus((prev) => (prev ? { ...prev, latest_run: data.run } : prev))
  }

  if (loading) {
    return (
      <div className="flex items-center gap-2 rounded-lg border border-border bg-muted/20 p-4 text-sm text-muted-foreground">
        <Loader2 className="h-4 w-4 animate-spin" />
        {t("settings.aiAssistant.optimizer.loading")}
      </div>
    )
  }

  if (!status) return null

  const min = status.min_replies_with_signals
  const count = status.replies_with_signals ?? 0
  const blocked = status.blocked_reason

  return (
    <section aria-labelledby="ai-optimizer-title" className="rounded-lg border border-border bg-muted/20">
      <div className="flex flex-col gap-3 border-b border-border p-4 sm:flex-row sm:items-start sm:justify-between">
        <div className="space-y-1">
          <h3 id="ai-optimizer-title" className="text-sm font-semibold">
            {t("settings.aiAssistant.optimizer.title")}
          </h3>
          <p className="max-w-2xl text-xs leading-5 text-muted-foreground">
            {t("settings.aiAssistant.optimizer.hint", { days: status.window_days })}
          </p>
        </div>
        <Button
          type="button"
          variant="outline"
          onClick={handleStart}
          disabled={blocked !== null || starting}
          className="shrink-0"
        >
          {starting || running ? <Loader2 className="h-4 w-4 animate-spin" /> : <Sparkles className="h-4 w-4" />}
          {running ? t("settings.aiAssistant.optimizer.running") : t("settings.aiAssistant.optimizer.start")}
        </Button>
      </div>

      <div className="space-y-3 p-4">
        {blocked === "not_enough_signals" && (
          <div className="space-y-2">
            <div
              className="h-1.5 overflow-hidden rounded-full bg-muted"
              role="progressbar"
              aria-label={t("settings.aiAssistant.optimizer.progressLabel")}
              aria-valuemin={0}
              aria-valuemax={min}
              aria-valuenow={Math.min(count, min)}
            >
              <div className="h-full rounded-full bg-primary transition-[width]" style={{ width: `${Math.min((count / min) * 100, 100)}%` }} />
            </div>
            <p className="text-xs text-muted-foreground">
              {t("settings.aiAssistant.optimizer.notEnough", { count, min, days: status.window_days })}
            </p>
          </div>
        )}
        {blocked === "no_api_key" && (
          <p className="text-xs text-muted-foreground">{t("settings.aiAssistant.optimizer.noApiKey")}</p>
        )}
        {blocked === "signals_unavailable" && (
          <p className="text-xs text-muted-foreground">{t("settings.aiAssistant.optimizer.signalsUnavailable")}</p>
        )}
        {blocked === "daily_limit" && status.next_available_at && !reviewable && (
          <p className="text-xs text-muted-foreground">
            {t("settings.aiAssistant.optimizer.dailyLimit", { when: formatDate(status.next_available_at) })}
          </p>
        )}
        {running && (
          <p className="text-xs text-muted-foreground" aria-live="polite">
            {t("settings.aiAssistant.optimizer.runningHint", { count: run?.replies_with_signals ?? count })}
          </p>
        )}
        {run?.status === "failed" && !running && (
          <p role="alert" className="flex items-start gap-2 text-xs text-destructive">
            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
            {run.error ?? t("common.error")}
          </p>
        )}
        {run?.status === "completed" && run.reviewed_at && (
          <p className="text-xs text-muted-foreground">
            {t("settings.aiAssistant.optimizer.reviewed", {
              accepted: run.suggestions.filter((s) => s.decision === "accepted").length,
              total: run.suggestions.filter((s) => s.kind === "prompt").length,
            })}
          </p>
        )}

        {reviewable && reviewable.suggestions.length === 0 && (
          <p className="text-sm text-muted-foreground">{t("settings.aiAssistant.optimizer.noSuggestions")}</p>
        )}

        {promptSuggestions.length > 0 && (
          <ul className="space-y-3">
            {promptSuggestions.map((suggestion) => (
              <li key={suggestion.id} className="rounded-lg border border-border bg-background p-3">
                <div className="flex items-start gap-3">
                  <Checkbox
                    id={`suggestion-${suggestion.id}`}
                    checked={selected.has(suggestion.id)}
                    onCheckedChange={(checked) => toggle(suggestion.id, checked === true)}
                    disabled={applying}
                    className="mt-0.5"
                  />
                  <div className="min-w-0 flex-1 space-y-2">
                    <label htmlFor={`suggestion-${suggestion.id}`} className="block text-sm font-medium">
                      {suggestion.title}
                    </label>
                    <p className="text-xs leading-5 text-muted-foreground">{suggestion.problem}</p>
                    <SuggestionDiff suggestion={suggestion} />
                    <EvidenceLinks suggestion={suggestion} />
                  </div>
                </div>
              </li>
            ))}
          </ul>
        )}

        {notes.length > 0 && (
          <ul className="space-y-2">
            {notes.map((note) => (
              <li key={note.id} className="flex items-start gap-3 rounded-lg border border-border bg-background p-3">
                <Info className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                <div className="min-w-0 space-y-1">
                  <p className="text-sm font-medium">
                    <span className="mr-2 rounded-md border border-border px-1.5 py-0.5 text-xs font-normal text-muted-foreground">
                      {t(`settings.aiAssistant.optimizer.kind.${note.kind}`)}
                    </span>
                    {note.title}
                  </p>
                  <p className="text-xs leading-5 text-muted-foreground">{note.problem}</p>
                  <EvidenceLinks suggestion={note} />
                </div>
              </li>
            ))}
          </ul>
        )}

        {reviewable && reviewable.suggestions.length > 0 && (
          <div className="space-y-2">
            {promptDirty && promptSuggestions.length > 0 && (
              <p className="flex items-start gap-2 text-xs text-warning">
                <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                {t("settings.aiAssistant.optimizer.promptDirty")}
              </p>
            )}
            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
              <Button type="button" variant="ghost" onClick={() => void handleApply([])} disabled={applying}>
                {promptSuggestions.length > 0
                  ? t("settings.aiAssistant.optimizer.dismissAll")
                  : t("settings.aiAssistant.optimizer.markReviewed")}
              </Button>
              {promptSuggestions.length > 0 && (
                <Button
                  type="button"
                  onClick={() => void handleApply([...selected])}
                  disabled={applying || selected.size === 0 || promptDirty}
                >
                  {applying && <Loader2 className="h-4 w-4 animate-spin" />}
                  {t("settings.aiAssistant.optimizer.apply", { count: selected.size })}
                </Button>
              )}
            </div>
          </div>
        )}
      </div>
    </section>
  )
}

function SuggestionDiff({ suggestion }: { suggestion: PromptSuggestion }) {
  const { t } = useTranslation()
  const block = "max-h-48 overflow-y-auto whitespace-pre-wrap rounded-md border px-3 py-2 font-mono text-xs leading-5"

  return (
    <div className="grid gap-2 md:grid-cols-2">
      {suggestion.find ? (
        <div className="space-y-1">
          <p className="text-xs font-medium text-muted-foreground">{t("settings.aiAssistant.optimizer.before")}</p>
          <p className={`${block} border-border bg-muted/40 text-muted-foreground`}>{suggestion.find}</p>
        </div>
      ) : (
        <p className="text-xs text-muted-foreground md:col-span-2">{t("settings.aiAssistant.optimizer.appended")}</p>
      )}
      <div className={suggestion.find ? "space-y-1" : "space-y-1 md:col-span-2"}>
        {suggestion.find && (
          <p className="text-xs font-medium text-muted-foreground">{t("settings.aiAssistant.optimizer.after")}</p>
        )}
        <p className={`${block} border-primary/40 bg-primary/5`}>{suggestion.replace}</p>
      </div>
    </div>
  )
}

function EvidenceLinks({ suggestion }: { suggestion: PromptSuggestion }) {
  const { t } = useTranslation()
  const conversations = [...new Set(suggestion.evidence.map((e) => e.conversation_id))]

  return (
    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
      <span className="text-muted-foreground">
        {t("settings.aiAssistant.optimizer.evidence", { count: suggestion.evidence.length })}
      </span>
      {conversations.map((conversationId, index) => (
        <Link
          key={conversationId}
          href={`/chats?chat=${conversationId}`}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex items-center gap-1 text-primary underline-offset-4 hover:underline"
        >
          {t("settings.aiAssistant.optimizer.conversation", { n: index + 1 })}
          <ExternalLink className="h-3 w-3" aria-hidden="true" />
        </Link>
      ))}
    </div>
  )
}
