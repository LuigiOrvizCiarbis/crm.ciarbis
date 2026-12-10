"use client"

import { useCallback, useEffect, useId, useState } from "react"
import Link from "next/link"
import { Loader2, Sparkles } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Checkbox } from "@/components/ui/checkbox"
import { Skeleton } from "@/components/ui/skeleton"
import { Textarea } from "@/components/ui/textarea"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import type { Translate } from "@/lib/i18n"
import { updatePipeline, type Pipeline } from "@/lib/api/pipeline"
import {
  draftQualifierContext,
  getBackfillEstimate,
  getQualifierStats,
  QualifierApiError,
  startBackfill,
  type BackfillEstimate,
  type QualifierMode,
  type QualifierStats,
} from "@/lib/api/lead-qualifier"

const CONTEXT_MAX_LENGTH = 4000
const MODE_OPTIONS = ["off", "suggest", "auto"] as const
type ModeOption = (typeof MODE_OPTIONS)[number]

/** Clave `_one`/`_other` según `count`, como el resto del repo. */
const plural = (t: Translate, key: string, count: number, params: Record<string, string | number> = {}) =>
  t(`${key}_${count === 1 ? "one" : "other"}`, { count, ...params })

interface PipelineQualifierSettingsProps {
  pipeline: Pipeline
  canManage: boolean
  /** El embudo guardado: modo y contexto los muestra también la lista de embudos. */
  onPipelineSaved: () => void
}

/**
 * Calificación con IA de un embudo: modo, contexto del negocio, acierto y el
 * análisis inicial. No aparece si el workspace todavía no tiene la función.
 */
export function PipelineQualifierSettings({ pipeline, canManage, onPipelineSaved }: PipelineQualifierSettingsProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const headingId = useId()
  const [stats, setStats] = useState<QualifierStats | null>(null)
  const [statsFailed, setStatsFailed] = useState(false)
  const [mode, setMode] = useState<QualifierMode | null>(pipeline.ai_qualifier_mode)
  const [savedContext, setSavedContext] = useState(pipeline.ai_qualifier_context ?? "")
  const [context, setContext] = useState(savedContext)
  const [saving, setSaving] = useState(false)
  const [confirmingAuto, setConfirmingAuto] = useState(false)
  const [drafting, setDrafting] = useState(false)
  /** El texto del campo lo redactó la IA y todavía nadie lo tocó. */
  const [drafted, setDrafted] = useState(false)

  const loadStats = useCallback(() => {
    getQualifierStats(pipeline.id).then(setStats).catch(() => setStatsFailed(true))
  }, [pipeline.id])

  useEffect(() => {
    loadStats()
  }, [loadStats])

  const retryStats = () => {
    setStatsFailed(false)
    loadStats()
  }

  if (statsFailed) {
    return (
      <div role="alert" className="flex items-center justify-between gap-3 text-sm">
        <p className="text-destructive">{t("leadQualifier.settings.loadError")}</p>
        <Button variant="outline" size="sm" onClick={retryStats}>{t("pipeline.errors.retry")}</Button>
      </div>
    )
  }
  if (!stats) return <Skeleton className="h-28 w-full" />
  if (!stats.available) return null

  const save = async (changes: Parameters<typeof updatePipeline>[1]) => {
    setSaving(true)
    try {
      const updated = await updatePipeline(pipeline.id, changes)
      setMode(updated.ai_qualifier_mode)
      setSavedContext(updated.ai_qualifier_context ?? "")
      setConfirmingAuto(false)
      addToast({ type: "success", title: t("leadQualifier.settings.saved") })
      onPipelineSaved()
      loadStats()
    } catch (error) {
      addToast({ type: "error", title: t("leadQualifier.settings.saveError"), description: error instanceof Error ? error.message : undefined })
      // El acierto pudo cambiar desde que se cargó (p. ej. el backend rechazó Automático por no validado):
      // con las estadísticas frescas, el próximo intento pide la confirmación.
      loadStats()
    } finally {
      setSaving(false)
    }
  }

  const fillDraft = async () => {
    setDrafting(true)
    try {
      const draft = await draftQualifierContext(pipeline.id)
      setContext(draft)
      setDrafted(true)
      return draft
    } finally {
      setDrafting(false)
    }
  }

  // Quien prende la IA no siempre sabe qué escribir: con el contexto vacío, la IA lo redacta
  // con lo que el workspace ya tiene cargado y se guarda junto con el modo. Si no puede, se prende igual.
  const turnOn = async (changes: Parameters<typeof updatePipeline>[1]) => {
    if (mode !== null || context.trim() !== "") return save(changes)
    const draft = await fillDraft().catch(() => null)
    return save(draft ? { ...changes, ai_qualifier_context: draft } : changes)
  }

  const regenerate = () => {
    fillDraft().catch((error: unknown) =>
      addToast({ type: "error", title: t("leadQualifier.settings.draftError"), description: error instanceof Error ? error.message : undefined }),
    )
  }

  const changeMode = (option: ModeOption) => {
    const next = option === "off" ? null : option
    if (next === mode) return
    // Sin el acierto validado, Automático pide confirmación en el lugar.
    if (next === "auto" && !stats.ready_for_auto) {
      setConfirmingAuto(true)
      return
    }
    setConfirmingAuto(false)
    void turnOn({ ai_qualifier_mode: next })
  }

  // Sin key de IA se puede apagar, pero no prender.
  const cannotTurnOn = mode === null && !stats.has_ai_config

  return (
    <section aria-labelledby={headingId} className="space-y-4">
      <div className="space-y-1">
        <h4 id={headingId} className="flex items-center gap-2 text-sm font-semibold text-foreground">
          <Sparkles className="size-4 text-ai" aria-hidden="true" />
          {t("leadQualifier.settings.title")}
        </h4>
        <p className="text-pretty text-sm text-muted-foreground">{t("leadQualifier.settings.description")}</p>
      </div>

      <div className="space-y-2">
        <ToggleGroup
          type="single"
          variant="outline"
          value={mode ?? "off"}
          onValueChange={(value) => value && changeMode(value as ModeOption)}
          disabled={!canManage || saving || drafting}
          aria-label={t("leadQualifier.settings.mode")}
        >
          {MODE_OPTIONS.map((option) => (
            // El modo activo se lee como estado activo (cian), igual que la navegación.
            <ToggleGroupItem
              key={option}
              value={option}
              disabled={option !== "off" && cannotTurnOn}
              className="px-3 data-[state=on]:bg-primary/10 data-[state=on]:text-primary"
            >
              {t(`leadQualifier.settings.modes.${option}`)}
            </ToggleGroupItem>
          ))}
        </ToggleGroup>
        <p className="text-pretty text-xs text-muted-foreground">{t(`leadQualifier.settings.modeHints.${mode ?? "off"}`)}</p>
        {cannotTurnOn && (
          <p className="text-xs text-muted-foreground">
            {t("leadQualifier.settings.noAiConfig")}{" "}
            <Link href="/asistente-ia" className="font-medium text-primary underline-offset-4 hover:underline">
              {t("leadQualifier.settings.noAiConfigLink")}
            </Link>
          </p>
        )}
      </div>

      {confirmingAuto && (
        <AutoModeConfirmation saving={saving || drafting} onConfirm={() => void turnOn({ ai_qualifier_mode: "auto", acknowledge_unvalidated: true })} onCancel={() => setConfirmingAuto(false)} />
      )}

      {mode !== null && <AccuracySummary stats={stats} mode={mode} />}

      <div className="space-y-1.5">
        <label htmlFor={`${headingId}-context`} className="text-sm font-medium text-foreground">{t("leadQualifier.settings.context")}</label>
        <p className="text-pretty text-xs text-muted-foreground">{t("leadQualifier.settings.contextHint")}</p>
        <Textarea
          id={`${headingId}-context`}
          value={context}
          onChange={(event) => {
            setContext(event.target.value)
            setDrafted(false)
          }}
          maxLength={CONTEXT_MAX_LENGTH}
          rows={4}
          disabled={!canManage || saving || drafting}
          placeholder={t("leadQualifier.settings.contextPlaceholder")}
          className="max-h-64"
        />
        {drafted && <p className="text-pretty text-xs text-ai">{t("leadQualifier.settings.contextDrafted")}</p>}
        <div className="flex items-center justify-between gap-3">
          <span className="text-xs tabular-nums text-muted-foreground">{context.length} / {CONTEXT_MAX_LENGTH}</span>
          {canManage && (
            <div className="flex items-center gap-2">
              {stats.has_ai_config && (
                <Button variant="ghost" size="sm" disabled={saving || drafting} onClick={regenerate}>
                  {drafting ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <Sparkles className="size-4 text-ai" aria-hidden="true" />}
                  {t(context.trim() ? "leadQualifier.settings.contextRegenerate" : "leadQualifier.settings.contextGenerate")}
                </Button>
              )}
              <Button
                variant="outline"
                size="sm"
                disabled={saving || drafting || context.trim() === savedContext.trim()}
                onClick={() => void save({ ai_qualifier_context: context.trim() || null })}
              >
                {t("leadQualifier.settings.save")}
              </Button>
            </div>
          )}
        </div>
      </div>

      {/* La estimación y el análisis exigen administrar el embudo: quien sólo mira no los ve. */}
      {mode !== null && canManage && <InitialAnalysis pipelineId={pipeline.id} canRun={stats.has_ai_config} />}
    </section>
  )
}

function AutoModeConfirmation({ saving, onConfirm, onCancel }: { saving: boolean; onConfirm: () => void; onCancel: () => void }) {
  const { t } = useTranslation()
  const id = useId()
  const [acknowledged, setAcknowledged] = useState(false)

  return (
    <div role="group" aria-labelledby={`${id}-title`} className="space-y-3 rounded-lg border border-warning/40 bg-warning/10 p-4">
      <div className="space-y-1">
        <p id={`${id}-title`} className="text-sm font-semibold text-foreground">{t("leadQualifier.settings.autoWarningTitle")}</p>
        <p className="text-pretty text-sm text-muted-foreground">{t("leadQualifier.settings.autoWarningBody")}</p>
      </div>
      <label className="flex items-center gap-2 text-sm text-foreground">
        <Checkbox autoFocus checked={acknowledged} onCheckedChange={(checked) => setAcknowledged(checked === true)} />
        {t("leadQualifier.settings.autoAcknowledge")}
      </label>
      <div className="flex gap-2">
        <Button size="sm" disabled={!acknowledged || saving} onClick={onConfirm}>
          {saving && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
          {t("leadQualifier.settings.autoConfirm")}
        </Button>
        <Button size="sm" variant="ghost" disabled={saving} onClick={onCancel}>{t("common.cancel")}</Button>
      </div>
    </div>
  )
}

/** Cuánto acierta la IA en el embudo y cuánto falta para validar Automático. */
function AccuracySummary({ stats, mode }: { stats: QualifierStats; mode: QualifierMode }) {
  const { t } = useTranslation()
  const minRate = Math.round(stats.auto_min_accept_rate * 100)
  const missingReviews = Math.max(0, stats.auto_min_reviewed - stats.reviewed)
  const autoProgress = stats.ready_for_auto
    ? t("leadQualifier.settings.autoReady")
    : missingReviews > 0
      ? plural(t, "leadQualifier.settings.autoMissingReviews", missingReviews, { rate: minRate })
      : t("leadQualifier.settings.autoLowRate", { rate: minRate })

  return (
    <div className="space-y-0.5 text-sm">
      <p className="tabular-nums text-foreground">
        {stats.reviewed > 0
          ? plural(t, "leadQualifier.settings.accuracy", stats.reviewed, { accepted: stats.accepted, rate: Math.round((stats.accept_rate ?? 0) * 100) })
          : t("leadQualifier.settings.accuracyNone")}
      </p>
      {stats.auto_moves > 0 && (
        <p className="tabular-nums text-muted-foreground">
          {plural(t, "leadQualifier.settings.autoMoves", stats.auto_moves)} · {plural(t, "leadQualifier.settings.corrected", stats.corrected)}
        </p>
      )}
      {mode === "suggest" && <p className="text-pretty text-xs text-muted-foreground">{autoProgress}</p>}
    </div>
  )
}

/** El análisis inicial: cuánto entra, cuánto cuesta y con qué modelo, confirmado en el lugar. */
function InitialAnalysis({ pipelineId, canRun }: { pipelineId: number; canRun: boolean }) {
  const { t, language } = useTranslation()
  const { addToast } = useToast()
  const [estimate, setEstimate] = useState<BackfillEstimate | null>(null)
  const [estimateFailed, setEstimateFailed] = useState(false)
  const [confirming, setConfirming] = useState(false)
  const [starting, setStarting] = useState(false)
  const [throttledUntil, setThrottledUntil] = useState<Date | null>(null)

  const loadEstimate = useCallback(() => {
    getBackfillEstimate(pipelineId).then(setEstimate).catch(() => setEstimateFailed(true))
  }, [pipelineId])

  useEffect(() => {
    loadEstimate()
  }, [loadEstimate])

  const retryEstimate = () => {
    setEstimateFailed(false)
    loadEstimate()
  }

  const locale = language === "en" ? "en-US" : "es-AR"
  const formatTime = (date: Date) => date.toLocaleTimeString(locale, { hour: "2-digit", minute: "2-digit" })
  const runningUntil = estimate?.running_until ? new Date(estimate.running_until) : null
  const running = runningUntil !== null && runningUntil > new Date()
  const throttled = throttledUntil !== null && throttledUntil > new Date()

  const run = async () => {
    setStarting(true)
    try {
      const { queued_contacts } = await startBackfill(pipelineId)
      addToast({ type: "success", title: plural(t, "leadQualifier.settings.backfill.started", queued_contacts), description: t("leadQualifier.settings.backfill.startedDesc") })
      setConfirming(false)
      loadEstimate()
    } catch (error) {
      if (error instanceof QualifierApiError && error.code === "backfill_running") {
        setEstimate((current) => current && { ...current, running_until: error.runningUntil })
      } else if (error instanceof QualifierApiError && error.code === "backfill_throttled") {
        setThrottledUntil(new Date(Date.now() + (error.retryAfter ?? 0) * 1000))
      } else {
        addToast({ type: "error", title: t("leadQualifier.settings.backfill.error"), description: error instanceof Error ? error.message : undefined })
      }
      setConfirming(false)
    } finally {
      setStarting(false)
    }
  }

  const cost = estimate?.estimated_cost_usd != null
    ? t("leadQualifier.settings.backfill.cost", {
        cost: new Intl.NumberFormat(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(estimate.estimated_cost_usd),
        model: estimate.model ?? "",
      })
    : estimate?.model
      ? t("leadQualifier.settings.backfill.costUnknown", { model: estimate.model })
      : null

  return (
    <div className="space-y-2 border-t border-border pt-4">
      <div className="space-y-1">
        <p className="text-sm font-medium text-foreground">{t("leadQualifier.settings.backfill.title")}</p>
        <p className="text-pretty text-xs text-muted-foreground">{t("leadQualifier.settings.backfill.description")}</p>
      </div>

      {estimateFailed ? (
        <div role="alert" className="flex items-center justify-between gap-3 text-sm">
          <p className="text-destructive">{t("leadQualifier.settings.backfill.estimateError")}</p>
          <Button variant="outline" size="sm" onClick={retryEstimate}>{t("pipeline.errors.retry")}</Button>
        </div>
      ) : !estimate ? (
        <Skeleton className="h-5 w-2/3" />
      ) : estimate.opportunities === 0 ? (
        <p className="text-sm text-muted-foreground">{t("leadQualifier.settings.backfill.nothing")}</p>
      ) : (
        <p className="text-sm tabular-nums text-foreground">
          {t("leadQualifier.settings.backfill.estimate", {
            opportunities: plural(t, "leadQualifier.settings.backfill.opportunities", estimate.opportunities),
            contacts: plural(t, "leadQualifier.settings.backfill.contacts", estimate.contacts),
          })}
          {cost && <span className="text-muted-foreground"> · {cost}</span>}
        </p>
      )}

      {running && runningUntil && (
        <p className="text-xs text-muted-foreground">{t("leadQualifier.settings.backfill.running", { time: formatTime(runningUntil) })}</p>
      )}
      {throttled && throttledUntil && (
        <p className="text-xs text-muted-foreground">{t("leadQualifier.settings.backfill.throttled", { time: formatTime(throttledUntil) })}</p>
      )}

      {canRun && estimate && estimate.opportunities > 0 && (
        confirming ? (
          <div className="flex gap-2">
            <Button size="sm" disabled={starting} onClick={() => void run()}>
              {starting && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
              {t("leadQualifier.settings.backfill.confirm", { count: estimate.opportunities })}
            </Button>
            <Button size="sm" variant="ghost" disabled={starting} onClick={() => setConfirming(false)}>{t("common.cancel")}</Button>
          </div>
        ) : (
          <Button size="sm" variant="outline" disabled={running || throttled} onClick={() => setConfirming(true)}>
            {t("leadQualifier.settings.backfill.run")}
          </Button>
        )
      )}
    </div>
  )
}
