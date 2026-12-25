"use client"

import { useCallback, useEffect, useRef, useState } from "react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Textarea } from "@/components/ui/textarea"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { useToast } from "@/components/Toast"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { useDndAccessibility } from "@/hooks/useDndAccessibility"
import {
  fetchPipelineStages,
  createPipelineStage,
  updatePipelineStage,
  deletePipelineStage,
  reorderPipelineStages,
  type PipelineStage,
} from "@/lib/api/pipeline"
import { draftStageCriteria } from "@/lib/api/lead-qualifier"
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog"
import {
  DndContext,
  KeyboardSensor,
  PointerSensor,
  closestCenter,
  useSensor,
  useSensors,
  type DragEndEvent,
} from "@dnd-kit/core"
import {
  SortableContext,
  arrayMove,
  sortableKeyboardCoordinates,
  useSortable,
  verticalListSortingStrategy,
} from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { GripVertical, Loader2, Lock, LockOpen, Plus, Sparkles, Trash2 } from "lucide-react"
import { cn } from "@/lib/utils"

interface PipelineStagesManagerProps {
  pipelineId: number
  /** El embudo convierte en cliente: quedarse sin etapa Ganado pide confirmación. */
  convertsToCustomer?: boolean
  /** Con la calificación con IA activa, cada etapa suma su criterio y su candado. */
  qualifierEnabled?: boolean
  onStagesChanged?: () => void
}

const DEFAULT_NEW_COLOR = "#3B82F6"

// Edición inline: el borde aparece al pasar o enfocar, el texto se lee como valor.
const INLINE_INPUT = "h-8 border-transparent bg-transparent shadow-none hover:border-border focus-visible:border-ring dark:bg-transparent"
// Mismo trato para el criterio, que crece con el texto en vez de tener alto fijo.
const INLINE_TEXTAREA = "min-h-8 resize-none border-transparent bg-transparent px-3 py-1.5 text-[13px] shadow-none hover:border-border focus-visible:border-ring md:text-[13px] dark:bg-transparent placeholder:text-muted-foreground/70"

/** Criterio vacío se guarda como null: la etapa queda sin criterio y la IA sólo sugiere. */
function normalizeCriteria(criteria: string | null): string | null {
  return criteria?.trim() || null
}

/** "" deja la etapa sin probabilidad; cualquier otro valor se acota a 0..100. */
function parseProbability(raw: string): number | null {
  const digits = raw.replace(/\D/g, "")
  return digits === "" ? null : Math.min(100, Number(digits))
}

function SortableStageRow({
  stage,
  canManage,
  qualifierEnabled,
  onNameChange,
  onColorChange,
  onProbabilityChange,
  onCriteriaChange,
  onOutcomeChange,
  onLockToggle,
  onSuggestCriteria,
  draftingCriteria,
  onCommit,
  onDelete,
  saving,
}: {
  stage: PipelineStage
  canManage: boolean
  qualifierEnabled: boolean
  onNameChange: (id: number, name: string) => void
  onColorChange: (id: number, color: string) => void
  onProbabilityChange: (id: number, probability: number | null) => void
  onCriteriaChange: (id: number, criteria: string) => void
  onOutcomeChange: (stage: PipelineStage, outcome: PipelineStage["outcome"]) => void
  onLockToggle: (stage: PipelineStage) => void
  onSuggestCriteria: (stage: PipelineStage) => void
  /** La IA está redactando el criterio de esta etapa. */
  draftingCriteria: boolean
  onCommit: (stage: PipelineStage) => void
  onDelete: (stage: PipelineStage) => void
  saving: boolean
}) {
  const { t } = useTranslation()
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({
    id: stage.id.toString(),
    disabled: !canManage,
  })

  const style = {
    transform: CSS.Transform.toString(transform),
    transition,
    opacity: isDragging ? 0.5 : 1,
  }

  return (
    <div ref={setNodeRef} style={style} className="space-y-1 bg-background py-3">
      <div
        // En mobile el resultado y el borrar bajan a una segunda línea para que el
        // nombre conserve un ancho editable.
        className="flex flex-wrap items-center gap-x-3 gap-y-2 sm:flex-nowrap"
      >
        {canManage && (
          <button
            type="button"
            className="cursor-grab rounded-sm text-muted-foreground touch-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring active:cursor-grabbing"
            aria-label={t("pipeline.stages.reorderAria", { name: stage.name })}
            {...attributes}
            {...listeners}
          >
            <GripVertical className="h-4 w-4" aria-hidden="true" />
          </button>
        )}

        <input
          type="color"
          value={stage.color || DEFAULT_NEW_COLOR}
          disabled={!canManage || saving}
          onChange={(e) => onColorChange(stage.id, e.target.value)}
          onBlur={() => onCommit(stage)}
          className="h-8 w-8 shrink-0 cursor-pointer rounded border border-border bg-transparent p-0.5 disabled:cursor-not-allowed"
          aria-label={t("pipeline.stages.colorAria", { name: stage.name })}
        />

        <Input
          value={stage.name}
          disabled={!canManage || saving}
          onChange={(e) => onNameChange(stage.id, e.target.value)}
          onBlur={() => onCommit(stage)}
          className={`${INLINE_INPUT} min-w-[6rem] flex-1`}
          aria-label={t("pipeline.stages.nameAria")}
        />

        <div className="relative w-[4.5rem] shrink-0">
          <Input
            inputMode="numeric"
            value={stage.win_probability ?? ""}
            placeholder="—"
            disabled={!canManage || saving}
            onChange={(e) => onProbabilityChange(stage.id, parseProbability(e.target.value))}
            onBlur={() => onCommit(stage)}
            className={`${INLINE_INPUT} pr-6 text-right tabular-nums placeholder:text-muted-foreground/60`}
            aria-label={t("pipeline.stages.probabilityAria", { name: stage.name })}
          />
          <span
            aria-hidden="true"
            className={`pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 text-xs ${stage.win_probability == null ? "text-muted-foreground/60" : "text-muted-foreground"}`}
          >
            %
          </span>
        </div>

        <Select
          value={stage.outcome ?? "none"}
          disabled={!canManage || saving}
          onValueChange={(value) => onOutcomeChange(stage, value === "none" ? null : (value as "won" | "lost"))}
        >
          <SelectTrigger className="h-8 w-[7.5rem] shrink-0 max-sm:ml-auto" aria-label={t("pipeline.stages.outcomeAria", { name: stage.name })}>
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="none">{t("pipeline.stages.outcomeNone")}</SelectItem>
            <SelectItem value="won">{t("pipeline.stages.outcomeWon")}</SelectItem>
            <SelectItem value="lost">{t("pipeline.stages.outcomeLost")}</SelectItem>
          </SelectContent>
        </Select>

        {canManage && (
          <Button
            variant="ghost"
            size="icon"
            className="h-8 w-8 text-muted-foreground hover:text-destructive"
            disabled={saving}
            onClick={() => onDelete(stage)}
            aria-label={t("pipeline.stages.deleteAria", { name: stage.name })}
          >
            <Trash2 className="size-4" aria-hidden="true" />
          </Button>
        )}
      </div>
      {qualifierEnabled && (
        // Alineado con el nombre: el criterio se lee como parte de la etapa.
        <div className={cn("flex items-start gap-2", canManage ? "sm:pl-[4.5rem]" : "sm:pl-11")}>
          <Textarea
            value={stage.ai_criteria ?? ""}
            rows={1}
            maxLength={1000}
            disabled={!canManage || saving || draftingCriteria}
            placeholder={t("leadQualifier.stages.criteriaPlaceholder")}
            onChange={(e) => onCriteriaChange(stage.id, e.target.value)}
            onBlur={() => onCommit(stage)}
            aria-label={t("leadQualifier.stages.criteriaAria", { name: stage.name })}
            className={INLINE_TEXTAREA}
          />
          {canManage && (
            <Tooltip>
              <TooltipTrigger asChild>
                <Button
                  variant="ghost"
                  size="icon"
                  className="h-8 w-8 shrink-0 text-ai"
                  disabled={saving || draftingCriteria}
                  aria-label={t("leadQualifier.stages.suggestCriteria", { name: stage.name })}
                  onClick={() => onSuggestCriteria(stage)}
                >
                  {draftingCriteria ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <Sparkles className="size-4" aria-hidden="true" />}
                </Button>
              </TooltipTrigger>
              <TooltipContent className="max-w-xs text-pretty">{t("leadQualifier.stages.suggestCriteriaHint")}</TooltipContent>
            </Tooltip>
          )}
          <Tooltip>
            <TooltipTrigger asChild>
              <Button
                variant="ghost"
                size="icon"
                className={cn("h-8 w-8 shrink-0", stage.ai_locked ? "text-foreground" : "text-muted-foreground")}
                disabled={!canManage || saving}
                aria-pressed={stage.ai_locked}
                aria-label={t(stage.ai_locked ? "leadQualifier.stages.unlock" : "leadQualifier.stages.lock", { name: stage.name })}
                onClick={() => onLockToggle(stage)}
              >
                {stage.ai_locked ? <Lock className="size-4" aria-hidden="true" /> : <LockOpen className="size-4" aria-hidden="true" />}
              </Button>
            </TooltipTrigger>
            <TooltipContent className="max-w-xs text-pretty">
              {t(stage.ai_locked ? "leadQualifier.stages.lockedHint" : "leadQualifier.stages.unlockedHint")}
            </TooltipContent>
          </Tooltip>
        </div>
      )}
    </div>
  )
}

export function PipelineStagesManager({ pipelineId, qualifierEnabled = false, convertsToCustomer = false, onStagesChanged }: PipelineStagesManagerProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const canManage = usePermission("pipeline_stages.manage")

  const [stages, setStages] = useState<PipelineStage[]>([])
  const [loading, setLoading] = useState(true)
  const [loadError, setLoadError] = useState(false)
  const [saving, setSaving] = useState(false)
  const [newName, setNewName] = useState("")
  const [newColor, setNewColor] = useState(DEFAULT_NEW_COLOR)
  const [stageToDelete, setStageToDelete] = useState<PipelineStage | null>(null)
  const [draftingStageId, setDraftingStageId] = useState<number | null>(null)

  // Cambio de resultado que dejaría al embudo sin etapa Ganado, a la espera de confirmación.
  const [pendingOutcome, setPendingOutcome] = useState<{ stage: PipelineStage; outcome: PipelineStage["outcome"] } | null>(null)

  /** Es la única etapa Ganado de un embudo que convierte en cliente. */
  const isLastWonStage = (stage: PipelineStage) =>
    convertsToCustomer && stage.outcome === "won" && stages.filter((s) => s.outcome === "won").length === 1

  // Snapshot del valor guardado en backend, para evitar persistir si no hubo cambios.
  const savedValues = useRef<Map<number, Pick<PipelineStage, "name" | "color" | "win_probability" | "outcome" | "ai_criteria" | "ai_locked">>>(new Map())

  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 8 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates })
  )
  const dndAccessibility = useDndAccessibility((id) => {
    const name = stages.find((stage) => stage.id.toString() === String(id))?.name
    return name ? t("pipeline.stages.reorderTarget", { name }) : undefined
  })

  const fetchStages = useCallback(async () => {
    setLoading(true)
    setLoadError(false)
    try {
      const data = await fetchPipelineStages(pipelineId)
      const sorted = [...data].sort((a, b) => a.sort_order - b.sort_order)
      savedValues.current = new Map(
        sorted.map((s) => [s.id, { name: s.name, color: s.color, win_probability: s.win_probability, outcome: s.outcome, ai_criteria: s.ai_criteria, ai_locked: s.ai_locked }])
      )
      setStages(sorted)
    } catch {
      setLoadError(true)
    } finally {
      setLoading(false)
    }
  }, [pipelineId])

  useEffect(() => {
    fetchStages()
  }, [fetchStages])

  const handleNameChangeLocal = (id: number, name: string) => {
    setStages((prev) => prev.map((s) => (s.id === id ? { ...s, name } : s)))
  }

  const handleColorChangeLocal = (id: number, color: string) => {
    setStages((prev) => prev.map((s) => (s.id === id ? { ...s, color } : s)))
  }

  const handleProbabilityChangeLocal = (id: number, probability: number | null) => {
    setStages((prev) => prev.map((s) => (s.id === id ? { ...s, win_probability: probability } : s)))
  }

  const handleCriteriaChangeLocal = (id: number, criteria: string) => {
    setStages((prev) => prev.map((s) => (s.id === id ? { ...s, ai_criteria: criteria } : s)))
  }

  const persistStage = async (stage: PipelineStage) => {
    const saved = savedValues.current.get(stage.id)
    const name = stage.name.trim()
    if (!name) {
      fetchStages()
      return
    }
    const criteria = normalizeCriteria(stage.ai_criteria)
    if (
      saved &&
      saved.name === name &&
      saved.color === stage.color &&
      saved.win_probability === stage.win_probability &&
      saved.outcome === stage.outcome &&
      saved.ai_criteria === criteria &&
      saved.ai_locked === stage.ai_locked
    ) {
      return
    }

    // Solo los campos que cambiaron: el snapshot puede tener un nombre viejo (p.ej.
    // el backend renombró "Contactar <mes>") y mandarlo cortaría la plantilla.
    const changes: Parameters<typeof updatePipelineStage>[1] = {}
    if (!saved || saved.name !== name) changes.name = name
    if (!saved || saved.color !== stage.color) changes.color = stage.color
    if (!saved || saved.win_probability !== stage.win_probability) changes.win_probability = stage.win_probability
    if (!saved || saved.outcome !== stage.outcome) changes.outcome = stage.outcome
    if (!saved || saved.ai_criteria !== criteria) changes.ai_criteria = criteria
    if (!saved || saved.ai_locked !== stage.ai_locked) changes.ai_locked = stage.ai_locked

    setSaving(true)
    try {
      const updated = await updatePipelineStage(stage.id, changes)
      // Pasar a Ganado bloquea la etapa para la IA: el candado vuelve del backend.
      const persisted = {
        name: updated.name,
        color: updated.color,
        win_probability: updated.win_probability,
        outcome: updated.outcome,
        ai_criteria: updated.ai_criteria,
        ai_locked: updated.ai_locked,
      }
      savedValues.current.set(stage.id, persisted)
      setStages((prev) => prev.map((s) => (s.id === updated.id ? { ...s, ...persisted } : s)))
      onStagesChanged?.()
    } catch {
      addToast({
        type: "error",
        title: t("pipeline.stages.errorTitle"),
        description: t("pipeline.stages.errorUpdate"),
      })
      fetchStages()
    } finally {
      setSaving(false)
    }
  }

  // Un select no tiene un blur útil: el cambio de resultado se guarda al instante.
  const handleOutcomeChange = (stage: PipelineStage, outcome: PipelineStage["outcome"]) => {
    if (outcome !== "won" && isLastWonStage(stage)) {
      setPendingOutcome({ stage, outcome })
      return
    }
    applyOutcome(stage, outcome)
  }

  const applyOutcome = (stage: PipelineStage, outcome: PipelineStage["outcome"]) => {
    const next = { ...stage, outcome }
    setStages((prev) => prev.map((s) => (s.id === stage.id ? next : s)))
    void persistStage(next)
  }

  // Como el resultado, el candado se guarda al instante.
  const handleLockToggle = (stage: PipelineStage) => {
    const next = { ...stage, ai_locked: !stage.ai_locked }
    setStages((prev) => prev.map((s) => (s.id === stage.id ? next : s)))
    void persistStage(next)
  }

  // El criterio sugerido reemplaza al que había y se guarda como cualquier edición.
  const handleSuggestCriteria = async (stage: PipelineStage) => {
    setDraftingStageId(stage.id)
    try {
      const next = { ...stage, ai_criteria: await draftStageCriteria(stage.id) }
      setStages((prev) => prev.map((s) => (s.id === stage.id ? next : s)))
      await persistStage(next)
    } catch (error) {
      addToast({ type: "error", title: t("leadQualifier.stages.suggestError"), description: error instanceof Error ? error.message : undefined })
    } finally {
      setDraftingStageId(null)
    }
  }

  const handleAdd = async () => {
    const name = newName.trim()
    if (!name) return

    setSaving(true)
    try {
      await createPipelineStage({ pipeline_id: pipelineId, name, color: newColor })
      setNewName("")
      setNewColor(DEFAULT_NEW_COLOR)
      await fetchStages()
      onStagesChanged?.()
      addToast({
        type: "success",
        title: t("pipeline.stages.createdTitle"),
        description: name,
      })
    } catch {
      addToast({
        type: "error",
        title: t("pipeline.stages.errorTitle"),
        description: t("pipeline.stages.errorCreate"),
      })
    } finally {
      setSaving(false)
    }
  }

  const handleConfirmDelete = async () => {
    if (!stageToDelete) return

    setSaving(true)
    try {
      await deletePipelineStage(stageToDelete.id)
      setStages((prev) => prev.filter((s) => s.id !== stageToDelete.id))
      onStagesChanged?.()
      addToast({
        type: "success",
        title: t("pipeline.stages.deletedTitle"),
        description: stageToDelete.name,
      })
    } catch (error) {
      addToast({
        type: "error",
        title: t("pipeline.stages.errorTitle"),
        description: error instanceof Error ? error.message : t("pipeline.stages.errorDelete"),
      })
    } finally {
      setSaving(false)
      setStageToDelete(null)
    }
  }

  const handleDragEnd = async (event: DragEndEvent) => {
    const { active, over } = event
    if (!over || active.id === over.id) return

    const oldIndex = stages.findIndex((s) => s.id.toString() === active.id)
    const newIndex = stages.findIndex((s) => s.id.toString() === over.id)
    if (oldIndex < 0 || newIndex < 0) return

    const reordered = arrayMove(stages, oldIndex, newIndex)
    setStages(reordered)

    const payload = reordered.map((s, index) => ({ id: s.id, sort_order: index + 1 }))
    setSaving(true)
    try {
      await reorderPipelineStages(pipelineId, payload)
      onStagesChanged?.()
    } catch {
      addToast({
        type: "error",
        title: t("pipeline.stages.errorTitle"),
        description: t("pipeline.stages.errorReorder"),
      })
      fetchStages()
    } finally {
      setSaving(false)
    }
  }

  if (loading) {
    return (
      <div className="flex items-center justify-center py-8">
        <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" aria-hidden="true" />
      </div>
    )
  }

  if (loadError) {
    return (
      <div role="alert" className="space-y-3 py-6 text-center">
        <p className="text-sm text-destructive">{t("pipeline.stages.errorLoad")}</p>
        <Button variant="outline" size="sm" onClick={() => void fetchStages()}>
          {t("pipeline.errors.retry")}
        </Button>
      </div>
    )
  }

  return (
    <div className="space-y-4">
      {stages.length > 0 && (
        <div className="space-y-2">
          <p className="text-pretty text-xs text-muted-foreground">{t("pipeline.stages.outcomeHint")}</p>
          {/* Títulos de columna: los campos ya tienen aria-label propio. */}
          <div aria-hidden="true" className="hidden items-center justify-end gap-3 text-xs font-medium text-muted-foreground sm:flex">
            <span className="w-[4.5rem] pr-2 text-right">{t("pipeline.stages.probabilityColumn")}</span>
            <span className="w-[7.5rem] pl-3">{t("pipeline.stages.outcomeColumn")}</span>
            {canManage && <span className="w-8" />}
          </div>
        </div>
      )}
      <DndContext sensors={sensors} accessibility={dndAccessibility} collisionDetection={closestCenter} onDragEnd={handleDragEnd}>
        <SortableContext
          items={stages.map((s) => s.id.toString())}
          strategy={verticalListSortingStrategy}
        >
          <div className="divide-y divide-border border-y border-border">
            {stages.map((stage) => (
              <SortableStageRow
                key={stage.id}
                stage={stage}
                canManage={canManage}
                qualifierEnabled={qualifierEnabled}
                saving={saving}
                onNameChange={handleNameChangeLocal}
                onColorChange={handleColorChangeLocal}
                onProbabilityChange={handleProbabilityChangeLocal}
                onCriteriaChange={handleCriteriaChangeLocal}
                onOutcomeChange={handleOutcomeChange}
                onLockToggle={handleLockToggle}
                onSuggestCriteria={(target) => void handleSuggestCriteria(target)}
                draftingCriteria={draftingStageId === stage.id}
                onCommit={persistStage}
                onDelete={setStageToDelete}
              />
            ))}
            {stages.length === 0 && (
              <p className="py-4 text-sm text-muted-foreground">
                {t("pipeline.stages.empty")}
              </p>
            )}
          </div>
        </SortableContext>
      </DndContext>

      {canManage && (
        <div className="flex items-center gap-2">
          <input
            type="color"
            value={newColor}
            onChange={(e) => setNewColor(e.target.value)}
            className="h-9 w-9 shrink-0 cursor-pointer rounded border border-border bg-transparent p-0.5"
            aria-label={t("pipeline.stages.newColorAria")}
          />
          <Input
            value={newName}
            onChange={(e) => setNewName(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter") handleAdd()
            }}
            placeholder={t("pipeline.stages.namePlaceholder")}
            className="h-9 flex-1"
            disabled={saving}
          />
          <Button onClick={handleAdd} size="sm" className="h-9" disabled={saving || !newName.trim()}>
            {saving ? <Loader2 className="mr-1 h-4 w-4 animate-spin" aria-hidden="true" /> : <Plus className="mr-1 h-4 w-4" aria-hidden="true" />}
            {t("pipeline.stages.add")}
          </Button>
        </div>
      )}

      {canManage && stages.length > 0 && (
        <div className="space-y-1 text-pretty text-xs text-muted-foreground">
          <p>{t("pipeline.stages.editHint")}</p>
          <p>{t("pipeline.stages.probabilityHint")}</p>
          {qualifierEnabled && <p>{t("leadQualifier.stages.hint")}</p>}
        </div>
      )}

      <AlertDialog open={stageToDelete !== null} onOpenChange={(open) => !open && setStageToDelete(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("pipeline.stages.deleteTitle")}</AlertDialogTitle>
            <AlertDialogDescription>
              {t("pipeline.stages.deleteConfirm", { name: stageToDelete?.name ?? "" })}
              {stageToDelete && isLastWonStage(stageToDelete) && <> {t("pipeline.stages.lastWonWarning")}</>}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{t("common.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              // Queda abierto mientras borra: el cierre llega en el finally.
              onClick={(event) => {
                event.preventDefault()
                void handleConfirmDelete()
              }}
              disabled={saving}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}
              {t("common.delete")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      <AlertDialog open={pendingOutcome !== null} onOpenChange={(open) => !open && setPendingOutcome(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("pipeline.stages.lastWonTitle")}</AlertDialogTitle>
            <AlertDialogDescription>
              {t("pipeline.stages.lastWonBody", { name: pendingOutcome?.stage.name ?? "" })} {t("pipeline.stages.lastWonWarning")}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{t("common.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={() => {
                if (pendingOutcome) applyOutcome(pendingOutcome.stage, pendingOutcome.outcome)
                setPendingOutcome(null)
              }}
            >
              {t("pipeline.stages.lastWonConfirm")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  )
}
