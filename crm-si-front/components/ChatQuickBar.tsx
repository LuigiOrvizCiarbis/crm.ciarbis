"use client"

import { useState, useEffect, useCallback, useRef, useId } from "react"
import { Button } from "@/components/ui/button"
import { Skeleton } from "@/components/ui/skeleton"
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from "@/components/ui/sheet"
import { useToast } from "@/components/Toast"
import { AlertCircle, Archive, ArchiveRestore, Briefcase, ChevronDown, Flag, Loader2, Mail, MailOpen, MoreHorizontal, Plus, Tag as TagLucideIcon, UserRound } from "lucide-react"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { usePermission } from "@/hooks/usePermission"
import { fetchPipelineStages, PipelineStage } from "@/lib/api/pipeline"
import { fetchUsers } from "@/lib/api/users"
import { updateConversationStage, assignConversationUser } from "@/lib/api/conversations"
import { getOpportunities, updateOpportunityStage } from "@/lib/api/opportunities"
import type { LeadQualificationEvent } from "@/lib/api/lead-qualifier"
import { ChatOpportunityRail, type ChatOpportunity } from "@/components/ChatOpportunityRail"
import type { SettledReview } from "@/components/lead-qualifier/useSuggestionReview"
import { useTenantEvent } from "@/hooks/useTenantEvent"
import { useDeleteOpportunity } from "@/components/opportunities/useDeleteOpportunity"
import { ContactPipelineDialog } from "@/components/contact-pipeline-dialog"
import { needsSaleValue, useSaleValueGuard } from "@/components/sale-value-guard"
import type { Tag } from "@/lib/api/tags"
import { useTranslation } from "@/hooks/useTranslation"
import { TagChips } from "@/components/tags/TagChips"
import { TagPicker } from "@/components/tags/TagPicker"
import type { ContactPriority } from "@/data/types"
import { setContactPriority } from "@/lib/api/contact-priorities"
import { effectivePriority, useContactPriorities } from "@/hooks/useContactPriorities"
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select"

interface TeamUser {
  id: number
  name: string
  role: string
}

function StageDot({ color }: { color?: string }) {
  return <span aria-hidden="true" className="size-2 shrink-0 rounded-full bg-muted-foreground" style={color ? { backgroundColor: color } : undefined} />
}

/** Error compacto dentro de un control que no pudo cargar sus opciones. */
function LoadError({ message, retryLabel, onRetry }: { message: string; retryLabel: string; onRetry: () => void }) {
  return (
    <span className="inline-flex min-w-0 items-center gap-1.5 text-destructive">
      <AlertCircle className="size-3.5 shrink-0" aria-hidden="true" />
      <span className="truncate">{message}</span>
      <button
        type="button"
        onClick={onRetry}
        className="shrink-0 font-medium underline underline-offset-2 hover:no-underline focus-visible:outline-none"
      >
        {retryLabel}
      </button>
    </span>
  )
}

interface ChatQuickBarValue {
  stageId?: number
  /** Prioridad del cliente (no del chat); null o ausente cuenta como baja. */
  priorityId?: number | null
  assigneeId?: number | string
  archived?: boolean
}

interface ChatQuickBarProps {
  chatId: number
  /** Canal del chat: sólo se puede asignar a quien lo ve. */
  channelId?: number
  /** Contacto del chat; null en grupos, que no pueden tener oportunidades. */
  contact?: { id: number; name: string } | null
  value: ChatQuickBarValue
  team: TeamUser[]
  /** `undefined`: el chat quedó sin etapa (se borró la oportunidad que la definía). */
  onChangeStage: (stageId: number | undefined, stageName: string) => void
  /** La prioridad ya quedó guardada en el contacto: el padre actualiza todos sus chats. */
  onChangePriority: (priority: ContactPriority | null) => void
  onChangeAssignee: (id: number) => void
  onToggleArchive: () => void
  isUnread?: boolean
  onToggleReadStatus?: () => void
  tags?: Tag[]
  onTagsChange?: (tags: Tag[]) => void
  /** Etapas de las oportunidades del chat, cada vez que se cargan o se mueven. */
  onOpportunityStagesChange?: (chatId: number, stageIds: number[]) => void
}

// Los controles van sin borde dentro de su "pastilla"; el anillo de foco se dibuja en la pastilla.
const PILL_FOCUS_RING = "has-[:focus-visible]:border-ring has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring/50"

// Eliminado TEAM fijo: ahora se cargan usuarios reales desde API. Se mantiene posibilidad de pasar prop "team" como override.

export function ChatQuickBar({
  chatId,
  channelId,
  contact = null,
  value,
  team = [],
  onChangeStage,
  onChangePriority,
  onChangeAssignee,
  onToggleArchive,
  isUnread = false,
  onToggleReadStatus,
  tags = [],
  onTagsChange,
  onOpportunityStagesChange,
}: ChatQuickBarProps) {
  const { addToast } = useToast()
  const { t } = useTranslation()
  const { confirmSaleValue, dialog: saleValueDialog } = useSaleValueGuard()
  const fieldId = useId()
  const stageLabelId = `${fieldId}-stage`
  const priorityLabelId = `${fieldId}-priority`
  const assigneeLabelId = `${fieldId}-assignee`
  const [isTagsSheetOpen, setIsTagsSheetOpen] = useState(false)
  const [isManageSheetOpen, setIsManageSheetOpen] = useState(false)

  // Etapa del chat (pipeline predeterminado): dispara automatizaciones y filtra campañas.
  const [pipelineStages, setPipelineStages] = useState<PipelineStage[]>([])
  const [isLoadingStages, setIsLoadingStages] = useState(true)
  const [stagesFailed, setStagesFailed] = useState(false)
  // Oportunidades vinculadas al chat; cada una se mueve dentro de su propio pipeline.
  // Las oportunidades se guardan con el chat al que pertenecen: el componente
  // no se remonta al cambiar de chat y una respuesta tardía no debe mostrarse
  // (ni moverse) en otro.
  const [loadedOpportunities, setLoadedOpportunities] = useState<{ chatId: number; items: ChatOpportunity[] } | null>(null)
  const opportunities = loadedOpportunities?.chatId === chatId ? loadedOpportunities.items : []
  // Chat cuyas oportunidades (o las etapas de sus pipelines) no se pudieron cargar.
  const [opportunitiesFailedChatId, setOpportunitiesFailedChatId] = useState<number | null>(null)
  const [pipelineStagesFailed, setPipelineStagesFailed] = useState(false)
  const [pipelineStagesReloadKey, setPipelineStagesReloadKey] = useState(0)
  const currentChatIdRef = useRef(chatId)
  const [stagesByPipeline, setStagesByPipeline] = useState<Record<number, PipelineStage[]>>({})
  const [isNewOpportunityOpen, setIsNewOpportunityOpen] = useState(false)
  const [pendingOpportunityId, setPendingOpportunityId] = useState<number | null>(null)
  const [users, setUsers] = useState<TeamUser[]>([])
  const [isLoadingUsers, setIsLoadingUsers] = useState(true)
  const [usersFailed, setUsersFailed] = useState(false)

  // Helpers de normalización
  const toNumber = (v: unknown): number | undefined => {
    if (typeof v === 'number' && Number.isFinite(v)) return v
    if (typeof v === 'string') {
      const n = parseInt(v, 10)
      return Number.isFinite(n) ? n : undefined
    }
    return undefined
  }

  const loadStages = useCallback(async () => {
    setIsLoadingStages(true)
    setStagesFailed(false)
    try {
      setPipelineStages(await fetchPipelineStages())
    } catch {
      setStagesFailed(true)
    } finally {
      setIsLoadingStages(false)
    }
  }, [])

  const loadUsers = useCallback(async () => {
    setIsLoadingUsers(true)
    setUsersFailed(false)
    try {
      const fetchedUsers = await fetchUsers({ channelId })
      setUsers(fetchedUsers.map((user) => ({
        id: user.id,
        name: user.name,
        role: typeof user.role === "string"
          ? user.role
          : user.role?.name || "Vendedor",
      })))
    } catch {
      setUsersFailed(true)
    } finally {
      setIsLoadingUsers(false)
    }
  }, [channelId])

  useEffect(() => {
    void loadStages()
  }, [loadStages])

  // Al cambiar de canal cambia a quién se le puede asignar el chat.
  useEffect(() => {
    void loadUsers()
  }, [loadUsers])

  useEffect(() => {
    currentChatIdRef.current = chatId
  }, [chatId])

  // Avisa a la bandeja las etapas actuales: su filtro por etapa lee de ahí. Las archivadas no ubican al chat.
  const onOpportunityStagesChangeRef = useRef(onOpportunityStagesChange)
  useEffect(() => {
    onOpportunityStagesChangeRef.current = onOpportunityStagesChange
  })
  const opportunityStagesKey = loadedOpportunities
    ? `${loadedOpportunities.chatId}:${loadedOpportunities.items.map((item) => item.pipeline_stage_id ?? "").join(",")}`
    : ""
  useEffect(() => {
    if (!loadedOpportunities) return
    const stageIds = loadedOpportunities.items.flatMap((item) => item.pipeline_stage_id && item.status !== "archived" ? [item.pipeline_stage_id] : [])
    onOpportunityStagesChangeRef.current?.(loadedOpportunities.chatId, [...new Set(stageIds)])
    // eslint-disable-next-line react-hooks/exhaustive-deps -- sólo cuando cambian las etapas
  }, [opportunityStagesKey])

  /** Trae las oportunidades del chat; descarta la respuesta si ya se cambió de chat. */
  const fetchOpportunities = useCallback(async (targetChatId: number): Promise<ChatOpportunity[] | null> => {
    let items: ChatOpportunity[]
    try {
      items = (await getOpportunities({ conversationId: targetChatId })) as ChatOpportunity[]
    } catch {
      // Sin pisar las etapas que la bandeja ya conoce: sólo se marca el error.
      if (currentChatIdRef.current === targetChatId) setOpportunitiesFailedChatId(targetChatId)
      return null
    }
    if (currentChatIdRef.current !== targetChatId) return null
    setOpportunitiesFailedChatId(null)
    setLoadedOpportunities({ chatId: targetChatId, items })
    return items
  }, [])

  useEffect(() => {
    void fetchOpportunities(chatId)
  }, [chatId, fetchOpportunities])

  // Etapas de cada pipeline presente en las oportunidades del chat.
  const pipelineIdsKey = [...new Set(opportunities.map((item) => item.pipeline_id))].sort((a, b) => a - b).join(",")

  useEffect(() => {
    if (!pipelineIdsKey) return
    let cancelled = false
    const pipelineIds = pipelineIdsKey.split(",").map(Number)
    Promise.allSettled(
      pipelineIds.map(async (pipelineId) => {
        const stages = await fetchPipelineStages(pipelineId)
        return [...stages].sort((a, b) => a.sort_order - b.sort_order)
      }),
    ).then((results) => {
      if (cancelled) return
      setStagesByPipeline(Object.fromEntries(results.map((result, index) => (
        [pipelineIds[index], result.status === "fulfilled" ? result.value : []]
      ))))
      setPipelineStagesFailed(results.some((result) => result.status === "rejected"))
    })
    return () => {
      cancelled = true
    }
  }, [pipelineIdsKey, pipelineStagesReloadKey])

  const opportunitiesFailed = opportunitiesFailedChatId === chatId || (pipelineStagesFailed && opportunities.length > 0)
  const retryOpportunities = () => {
    if (opportunitiesFailedChatId === chatId) void fetchOpportunities(chatId)
    if (pipelineStagesFailed) setPipelineStagesReloadKey((key) => key + 1)
  }

  const handleOpportunityCreated = async () => {
    const before = new Set(opportunities.map((item) => item.id))
    const items = await fetchOpportunities(chatId)
    if (!items) return
    const created = items.find((item) => !before.has(item.id))
    // El backend ya movió la etapa del chat; reflejarlo en la barra.
    if (created?.pipeline?.is_default && created.pipeline_stage_id) {
      const chatStage = pipelineStages.find((s) => s.id === created.pipeline_stage_id)
      if (chatStage) onChangeStage(chatStage.id, chatStage.name)
    }
    addToast({ type: "success", title: t("chats.opportunityCreated"), description: created?.title ?? t("chats.opportunityLinkedToChat") })
  }

  const handleOpportunityStageChange = async (opportunity: ChatOpportunity, stageId: number) => {
    const stage = stagesByPipeline[opportunity.pipeline_id]?.find((s) => s.id === stageId)
    if (!stage || stageId === opportunity.pipeline_stage_id) return

    let value: number | undefined
    let sale: { currency?: "ARS" | "USD"; title?: string } = {}
    if (needsSaleValue(stage.outcome, opportunity.value)) {
      const decision = await confirmSaleValue(opportunity.title, { currency: opportunity.currency, title: opportunity.title })
      if (!decision) return
      value = decision.value
      if (value !== undefined) sale = { currency: decision.currency, ...(decision.title ? { title: decision.title } : {}) }
    }

    const originChatId = chatId
    setPendingOpportunityId(opportunity.id)
    updateOpportunityStage(opportunity.id, stageId, opportunity.pipeline_id, value, sale.currency, sale.title)
      .then(() => {
        setLoadedOpportunities((current) => current?.chatId === originChatId
          ? {
              ...current,
              items: current.items.map((item) => item.id === opportunity.id
                // Mover a mano vence la sugerencia en el backend sin avisar: la marca se saca acá.
                ? { ...item, pipeline_stage_id: stageId, stage_set_at: new Date().toISOString(), pending_ai_suggestion: null, ...(value !== undefined ? { value } : {}), ...sale }
                : item),
            }
          : current)
        // Si ya se cambió de chat, la etapa del chat sincronizada es del anterior.
        if (opportunity.pipeline?.is_default && currentChatIdRef.current === originChatId) onChangeStage(stageId, stage.name)
        addToast({
          type: "success",
          title: stage.outcome === "won"
            ? t("pipeline.outcomeToast.won")
            : stage.outcome === "lost" ? t("pipeline.outcomeToast.lost") : t("chats.opportunityUpdated"),
          description: `${opportunity.title} → ${stage.name}`,
        })
      })
      .catch((error) => {
        addToast({
          type: "error",
          title: t("chats.stageUpdateError"),
          description: error.message,
        })
      })
      .finally(() => setPendingOpportunityId(null))
  }

  const deletion = useDeleteOpportunity((opportunityId) => {
    const originChatId = chatId
    const deleted = opportunities.find((item) => item.id === opportunityId)
    setLoadedOpportunities((current) => current?.chatId === originChatId
      ? { ...current, items: current.items.filter((item) => item.id !== opportunityId) }
      : current)
    // El backend ya pasó la etapa del chat a la de otra oportunidad del pipeline
    // predeterminado (la última movida) o la vació: se refleja igual acá.
    if (!deleted?.pipeline?.is_default || deleted.pipeline_stage_id !== value.stageId) return
    const next = opportunities
      .filter((item) => item.id !== opportunityId && item.pipeline?.is_default && item.pipeline_stage_id)
      .sort((a, b) => (b.updated_at ?? "").localeCompare(a.updated_at ?? ""))[0]
    const nextStage = pipelineStages.find((stage) => stage.id === next?.pipeline_stage_id)
    onChangeStage(nextStage?.id, nextStage?.name ?? "")
  })

  const requestOpportunityDelete = (opportunity: ChatOpportunity) => {
    const stageName = stagesByPipeline[opportunity.pipeline_id]?.find((stage) => stage.id === opportunity.pipeline_stage_id)?.name
    deletion.requestDelete({
      id: opportunity.id,
      contactName: contact?.name ?? opportunity.title,
      summary: [opportunity.pipeline?.name, stageName].filter(Boolean).join(" · "),
      won: opportunity.status === "won",
    })
  }

  const canUpdateOpportunity = usePermission("opportunities.update")
  /** Producto y precio guardados desde el control: se reflejan sin recargar. */
  const handleProductSaved = (opportunity: ChatOpportunity, saved: { product_id: number | null; product_name: string | null; value: number | string | null }) => {
    const originChatId = chatId
    setLoadedOpportunities((current) => current?.chatId === originChatId
      ? { ...current, items: current.items.map((item) => (item.id === opportunity.id ? { ...item, ...saved } : item)) }
      : current)
  }

  /** Si se movió la oportunidad del embudo predeterminado, la etapa del chat la acompaña. */
  const followDefaultPipelineStage = (opportunity: ChatOpportunity, stageId: number | null) => {
    if (!opportunity.pipeline?.is_default || !stageId || stageId === value.stageId) return
    const chatStage = pipelineStages.find((stage) => stage.id === stageId)
    if (chatStage) onChangeStage(chatStage.id, chatStage.name)
  }

  /** Lo que la IA movió o sugirió (o resolvió otra persona) llega por tiempo real: se recargan las oportunidades. */
  const refreshAfterQualification = async (opportunityId: number) => {
    const items = await fetchOpportunities(chatId)
    const updated = items?.find((item) => item.id === opportunityId)
    if (updated) followDefaultPipelineStage(updated, updated.pipeline_stage_id)
  }

  useTenantEvent<LeadQualificationEvent>("lead-qualification.updated", (event) => {
    if (event.conversation_id === chatId) void refreshAfterQualification(event.opportunity_id)
  })

  /**
   * Decisión tomada en este chat: la respuesta ya trae cómo quedó la oportunidad,
   * así que la marca se saca al instante y no hace falta recargar (el tiempo real recarga una vez).
   */
  const handleSuggestionSettled = (opportunity: ChatOpportunity, result: SettledReview) => {
    const resolution = result.status === "resolved" ? result.resolution : null
    const originChatId = chatId
    setLoadedOpportunities((current) => current?.chatId === originChatId
      ? {
          ...current,
          items: current.items.map((item) => item.id === opportunity.id
            ? {
                ...item,
                pending_ai_suggestion: null,
                ...(resolution ? { pipeline_stage_id: resolution.pipeline_stage_id, status: resolution.status, value: resolution.value } : {}),
              }
            : item),
        }
      : current)
    if (resolution) followDefaultPipelineStage(opportunity, resolution.pipeline_stage_id)
  }

  const openNewOpportunity = () => setIsNewOpportunityOpen(true)

  const handleStageChange = async (stageId: number) => {
    // Encontrar la etapa por ID
    const stage = pipelineStages.find(s => s.id === stageId);
    if (!stage) {
      addToast({
        type: "error",
        title: t("chats.genericError"),
        description: t("chats.stageNotFound"),
      });
      return;
    }

    // Sin oportunidad todavía: el backend crea una en esta etapa. Los grupos
    // (sin contacto) no tienen oportunidades.
    let value: number | undefined
    let sale: { currency?: "ARS" | "USD"; title?: string } | undefined
    if (contact && needsSaleValue(stage.outcome, null)) {
      const decision = await confirmSaleValue(contact.name)
      if (!decision) return
      value = decision.value
      if (value !== undefined) sale = { currency: decision.currency, title: decision.title }
    }

    // Llamar a la API para actualizar (ahora con el ID numérico)
    const originChatId = chatId
    updateConversationStage(chatId, stageId, value, sale)
      .then(() => {
        // ✅ IMPORTANTE: Notificar al padre para que actualice su estado
        onChangeStage(stageId, stage.name);
        // El backend creó la oportunidad del chat: mostrarla en el riel.
        void fetchOpportunities(originChatId);

        addToast({
          type: "success",
          title: contact && stage.outcome === "won"
            ? t("pipeline.outcomeToast.won")
            : contact && stage.outcome === "lost" ? t("pipeline.outcomeToast.lost") : t("chats.stageUpdated"),
          description: `${t("chats.stageChangedTo")} ${stage.name}`,
        });
      })
      .catch((error) => {
        addToast({
          type: "error",
          title: t("chats.stageUpdateError"),
          description: error.message,
        });
      });
  };

  // Keyboard shortcuts
  useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      const tag = (e.target as HTMLElement)?.tagName
      const isInput = tag === "INPUT" || tag === "TEXTAREA" || (e.target as HTMLElement)?.isContentEditable
      if (isInput) return

      if (e.key === "e" || e.key === "E") {
        e.preventDefault()
        onToggleArchive()
        addToast({
          type: "success",
          title: value.archived ? t("chats.chatUnarchived") : t("chats.chatArchived"),
          description: value.archived ? t("chats.chatUnarchivedDesc") : t("chats.chatArchivedDesc"),
        })
      }
    }

    window.addEventListener("keydown", handleKeyDown)
    return () => window.removeEventListener("keydown", handleKeyDown)
  }, [onToggleArchive, value.archived, addToast, t])

  // Prioridades del cliente, configurables por tenant (Configuración → Prioridades y demoras).
  const { priorities, status: prioritiesStatus, reload: reloadPriorities } = useContactPriorities()
  const [isSavingPriority, setIsSavingPriority] = useState(false)
  const currentPriority = effectivePriority(priorities, value.priorityId)

  const handlePriorityChange = async (rawId: string) => {
    if (!contact) return
    const next = priorities.find((priority) => String(priority.id) === rawId)
    if (!next || next.id === currentPriority?.id) return
    setIsSavingPriority(true)
    try {
      const saved = await setContactPriority(contact.id, next.id)
      onChangePriority(saved)
      addToast({
        type: "success",
        title: t("chats.priorityUpdated"),
        description: `${t("chats.priorityChangedTo")} ${next.name}`,
      })
    } catch (error) {
      addToast({
        type: "error",
        title: t("chats.priorityUpdateError"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setIsSavingPriority(false)
    }
  }

  const renderPrioritySelect = (props: { id?: string; labelledBy?: string; className: string }) => {
    if (prioritiesStatus === "error" && priorities.length === 0) {
      return <LoadError message={t("chats.prioritiesLoadError")} retryLabel={t("chats.retry")} onRetry={() => void reloadPriorities()} />
    }
    if (priorities.length === 0) {
      return <Loader2 className="size-4 animate-spin text-muted-foreground" aria-label={t("chats.loading")} />
    }
    return (
      <select
        id={props.id}
        value={currentPriority ? String(currentPriority.id) : ""}
        onChange={(e) => void handlePriorityChange(e.target.value)}
        aria-labelledby={props.labelledBy}
        disabled={isSavingPriority}
        className={props.className}
      >
        {priorities.map((priority) => (
          <option key={priority.id} value={String(priority.id)}>
            {priority.name}
          </option>
        ))}
      </select>
    )
  }

  const handleAssigneeChange = async (assigneeId: number) => {
    const effectiveTeam = team.length ? team : users
    const assignee = effectiveTeam.find((t) => t.id === assigneeId)


    try {
      // Llamar al backend para guardar
      const response = await assignConversationUser(chatId, assigneeId)

      // Notificar al componente padre
      onChangeAssignee(assigneeId)

      addToast({
        type: "success",
        title: t("chats.chatAssigned"),
        description: `${t("chats.chatAssignedTo")} ${assignee?.name}`,
      })
    } catch (error) {
      console.error("Error asignando usuario:", error)
      addToast({
        type: "error",
        title: t("chats.assignError"),
        description: error instanceof Error ? error.message : t("chats.assignErrorDesc"),
      })
    }
  }

  const handleToggleArchive = () => {
    onToggleArchive()
    addToast({
      type: "success",
      title: value.archived ? t("chats.chatUnarchived") : t("chats.chatArchived"),
      description: value.archived ? t("chats.chatUnarchivedDesc") : t("chats.chatArchivedDesc"),
    })
  }

  return (
    // Derivados calculados para selects
    (() => {
      const effectiveTeam = team.length ? team : users
      const desktopFallbackId = effectiveTeam[0]?.id
      const selectedAssigneeId = toNumber(value.assigneeId) ?? desktopFallbackId ?? ''
      const selectedAssigneeName = effectiveTeam.find((m) => String(m.id) === String(selectedAssigneeId))?.name || t("chats.select")
      const selectedStageName = pipelineStages.find((s) => s.id === value.stageId)?.name || t("chats.select")
      const chatStageColor = pipelineStages.find((s) => s.id === value.stageId)?.color
      // Al cambiar de chat las oportunidades tardan en llegar: hasta entonces no se sabe si va el riel o la
      // etapa del chat, y mostrar uno para reemplazarlo por el otro hace saltar la barra.
      const opportunitiesLoaded = loadedOpportunities?.chatId === chatId || opportunitiesFailedChatId === chatId
      const loadingOpportunities = Boolean(contact) && !opportunitiesLoaded
      // La etapa es de la oportunidad: un grupo (sin contacto) no tiene. Con una oportunidad en el
      // pipeline predeterminado, la etapa del chat la sigue y el riel ya la muestra: el selector sobra.
      const showChatStage = Boolean(contact) && opportunitiesLoaded && !opportunities.some((item) => item.pipeline?.is_default)
      const hasOpportunities = Boolean(contact) && opportunities.length > 0
      const canCreateFirstOpportunity = Boolean(contact) && opportunitiesLoaded && !hasOpportunities

      return (
    <div className="@container border-b border-border bg-card px-2 py-1.5 sm:px-3">
      {/* Escritorio: segunda y última fila de la cabecera del chat, siempre sin scroll horizontal.
          Lo que no entra según el ancho del panel (container queries) cede en este orden:
          etiquetas visibles → íconos de los campos → leído/archivar pasan al menú "⋯" → la fila se parte en dos. */}
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5 md:@min-[30rem]:flex-nowrap" data-testid="chat-header-row2">
      {/* Etapa del chat: sólo si ninguna oportunidad del pipeline predeterminado la maneja */}
      {showChatStage && (
        <div title={t("chats.chatStageLabel")} className={`hidden min-w-0 shrink items-center gap-2 rounded-md px-2 py-1 text-[12px] text-muted-foreground hover:bg-accent md:order-1 md:inline-flex ${PILL_FOCUS_RING}`}>
          <StageDot color={chatStageColor} />
          {/* En un panel angosto la etiqueta queda para lectores y el tooltip: así la etapa entra junto a las propiedades. */}
          <span id={stageLabelId} className="sr-only @min-[56rem]:not-sr-only">{t("chats.chatStageLabel")}:</span>
          {isLoadingStages ? (
            <Loader2 className="h-3 w-3 animate-spin" />
          ) : stagesFailed ? (
            <LoadError message={t("chats.stagesLoadError")} retryLabel={t("chats.retry")} onRetry={() => void loadStages()} />
          ) : (
            <Select
              key={`${value.stageId}-${pipelineStages.length}`}
              value={value.stageId?.toString() || ""}
              onValueChange={(val) => handleStageChange(Number(val))}
            >
              <SelectTrigger
                id={`${stageLabelId}-trigger`}
                aria-labelledby={`${stageLabelId} ${stageLabelId}-trigger`}
                className="h-auto w-auto max-w-36 border-0 bg-transparent p-0 text-foreground text-sm shadow-none focus-visible:ring-0 gap-2 hover:bg-transparent data-placeholder:text-foreground"
              >
                <SelectValue placeholder={t("chats.select")} className="truncate">
                  <span className="truncate block w-full text-left">
                    {selectedStageName}
                  </span>
                </SelectValue>
              </SelectTrigger>
              <SelectContent>
                {pipelineStages.map((stage) => (
                  <SelectItem
                    key={stage.id}
                    value={String(stage.id)}
                    className="cursor-pointer"
                  >
                    <StageDot color={stage.color} />
                    {stage.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </div>
      )}

      {/* Oportunidad: una sola, compacta (dos renglones); con varias, chip "+N". En el teléfono va debajo del resumen. */}
      {loadingOpportunities && (
        <div className="order-2 flex w-full min-w-0 md:w-auto" aria-hidden="true">
          {/* Mismo alto que el control, para que la barra no cambie de tamaño al llegar. */}
          <Skeleton className="h-9 w-64 max-w-full rounded-lg" />
        </div>
      )}
      {hasOpportunities && (
        <div className="order-2 flex w-full min-w-0 md:w-auto md:shrink">
          <ChatOpportunityRail
            opportunities={opportunities}
            stagesByPipeline={stagesByPipeline}
            pendingOpportunityId={pendingOpportunityId}
            contactName={contact?.name}
            onMove={handleOpportunityStageChange}
            onNew={openNewOpportunity}
            onDelete={deletion.canDelete ? requestOpportunityDelete : undefined}
            onProductSaved={canUpdateOpportunity ? handleProductSaved : undefined}
            onSuggestionSettled={handleSuggestionSettled}
          />
        </div>
      )}

      {/* Propiedades y acciones del chat: controles livianos, sin cajas, a la derecha. */}
      <div className="order-3 hidden shrink-0 items-center gap-0.5 md:ml-auto md:flex">
        {/* El nombre del campo queda para lectores de pantalla y el tooltip. La prioridad es del cliente: un grupo no tiene. */}
        {contact && (
          <div title={t("chats.priorityLabel")} className={`inline-flex items-center gap-1.5 rounded-md px-1.5 py-1 text-[12px] text-muted-foreground hover:bg-accent ${PILL_FOCUS_RING}`}>
            <Flag className="hidden size-3.5 shrink-0 @min-[60rem]:block" aria-hidden="true" />
            <StageDot color={currentPriority?.color} />
            <span id={priorityLabelId} className="sr-only">{t("chats.priorityLabel")}</span>
            {renderPrioritySelect({ labelledBy: priorityLabelId, className: "max-w-24 truncate bg-transparent text-sm text-foreground focus-visible:outline-none @min-[52rem]:max-w-32" })}
          </div>
        )}

        <div title={t("chats.assignToLabel")} className={`inline-flex items-center gap-1.5 rounded-md px-1.5 py-1 text-[12px] text-muted-foreground hover:bg-accent ${PILL_FOCUS_RING}`}>
          <UserRound className="size-3.5 shrink-0" aria-hidden="true" />
          <span id={assigneeLabelId} className="sr-only">{t("chats.assignToLabel")}</span>
          {isLoadingUsers ? (
            <Loader2 className="h-3 w-3 animate-spin" />
          ) : usersFailed && !team.length ? (
            <LoadError message={t("chats.usersLoadError")} retryLabel={t("chats.retry")} onRetry={() => void loadUsers()} />
          ) : (
            <Select
              value={String(selectedAssigneeId)}
              onValueChange={(val) => handleAssigneeChange(Number(val))}
            >
              <SelectTrigger
                id={`${assigneeLabelId}-trigger`}
                aria-labelledby={`${assigneeLabelId} ${assigneeLabelId}-trigger`}
                className="h-auto w-auto max-w-24 border-0 bg-transparent p-0 text-foreground text-sm shadow-none focus-visible:ring-0 gap-1 hover:bg-transparent dark:bg-transparent dark:hover:bg-transparent @min-[52rem]:max-w-36"
              >
                <SelectValue placeholder={t("chats.select")} className="truncate">
                  <span className="truncate block w-full text-left">
                    {selectedAssigneeName}
                  </span>
                </SelectValue>
              </SelectTrigger>
              <SelectContent className="max-h-64 overflow-y-auto">
                {effectiveTeam.map((member) => (
                  <SelectItem key={member.id} value={String(member.id)} className="cursor-pointer">
                    {member.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </div>

        {/* Etiquetas: un chip (sólo con lugar) y el selector como ícono; la lista completa está en el selector. */}
        <div className="flex min-w-0 items-center gap-1 rounded-md px-1 py-1 hover:bg-accent">
          <TagChips tags={tags} maxVisible={1} size="sm" className="hidden min-w-0 max-w-[8rem] flex-nowrap overflow-hidden @min-[60rem]:flex" />
          <TagPicker
            target="conversation"
            targetId={chatId}
            value={tags}
            onChange={onTagsChange}
            buttonLabel=""
            compact
            className="shrink-0"
          />
        </div>

        {/* Acciones: íconos con tooltip; en paneles angostos pasan al menú "⋯". */}
        <div className="flex items-center gap-0.5">
          {canCreateFirstOpportunity && (
            <Button
              variant="ghost"
              size="sm"
              className="relative h-8 w-8 p-0 text-foreground"
              onClick={openNewOpportunity}
              title={t("chats.newOpportunity")}
              aria-label={t("chats.newOpportunity")}
            >
              <Briefcase className="w-4 h-4" />
              <Plus className="absolute bottom-1 right-1 h-2.5 w-2.5 rounded-full bg-background stroke-[3]" aria-hidden="true" />
            </Button>
          )}
          {onToggleReadStatus && (
            <Button
              variant="ghost"
              size="sm"
              className="hidden h-8 w-8 p-0 text-foreground @min-[40rem]:inline-flex"
              onClick={onToggleReadStatus}
              title={isUnread ? t("chats.markAsRead") : t("chats.markAsUnread")}
              aria-label={isUnread ? t("chats.markAsRead") : t("chats.markAsUnread")}
            >
              {isUnread ? <Mail className="w-4 h-4" /> : <MailOpen className="w-4 h-4" />}
            </Button>
          )}
          <Button
            variant="ghost"
            size="sm"
            className="hidden h-8 w-8 p-0 text-foreground @min-[40rem]:inline-flex"
            onClick={handleToggleArchive}
            title={value.archived ? t("chats.unarchiveShortcut") : t("chats.archiveShortcut")}
            aria-label={value.archived ? t("chats.unarchiveShortcut") : t("chats.archiveShortcut")}
          >
            {value.archived ? <ArchiveRestore className="w-4 h-4" aria-hidden="true" /> : <Archive className="w-4 h-4" aria-hidden="true" />}
          </Button>
          <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
              <Button
                variant="ghost"
                size="sm"
                className="h-8 w-8 p-0 text-foreground @min-[40rem]:hidden"
                title={t("chatBar.more")}
                aria-label={t("chatBar.more")}
              >
                <MoreHorizontal className="w-4 h-4" aria-hidden="true" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-52">
              {onToggleReadStatus && (
                <DropdownMenuItem onSelect={onToggleReadStatus}>
                  {isUnread ? <Mail className="mr-2 h-4 w-4" aria-hidden="true" /> : <MailOpen className="mr-2 h-4 w-4" aria-hidden="true" />}
                  {isUnread ? t("chats.markAsRead") : t("chats.markAsUnread")}
                </DropdownMenuItem>
              )}
              <DropdownMenuItem onSelect={handleToggleArchive}>
                {value.archived ? <ArchiveRestore className="mr-2 h-4 w-4" aria-hidden="true" /> : <Archive className="mr-2 h-4 w-4" aria-hidden="true" />}
                {value.archived ? t("chats.unarchiveShortcut") : t("chats.archiveShortcut")}
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      </div>

      {/* Mobile Layout: una sola fila, sin scroll horizontal.
          Tres selects a 16px (el mínimo para que iOS no haga zoom) y 40px de
          alto no entran junto a las acciones en 360px, así que la fila muestra
          un resumen tocable (etapa y prioridad) que abre la hoja "Gestionar
          chat" con los tres controles apilados y con su etiqueta visible. */}
      <div className="order-1 flex w-full items-center gap-1.5 md:hidden">
        <Sheet open={isManageSheetOpen} onOpenChange={setIsManageSheetOpen}>
          <div className={`flex min-w-0 flex-1 items-center rounded-lg border border-border bg-muted/50 ${PILL_FOCUS_RING}`}>
            <SheetTrigger asChild>
              <button
                type="button"
                className="flex h-10 w-full min-w-0 items-center gap-1.5 px-3 text-left text-base focus-visible:outline-none"
                aria-label={[
                  t("chats.manageChat"),
                  showChatStage ? `${t("chats.chatStageLabel")}: ${selectedStageName}` : null,
                  contact && currentPriority ? `${t("chats.priorityLabel")}: ${currentPriority.name}` : null,
                  `${t("chats.assignToLabel")}: ${selectedAssigneeName}`,
                ].filter(Boolean).join(". ")}
              >
                {showChatStage && <StageDot color={chatStageColor} />}
                {/* La prioridad no se recorta: si falta lugar, cede el nombre de la etapa. */}
                {showChatStage && (
                  <>
                    <span className="min-w-0 truncate text-foreground">{selectedStageName}</span>
                    <span className="shrink-0 text-muted-foreground" aria-hidden="true">·</span>
                  </>
                )}
                {contact && currentPriority && (
                  <span className="inline-flex shrink-0 items-center gap-1.5 text-foreground">
                    <StageDot color={currentPriority.color} />
                    {currentPriority.name}
                  </span>
                )}
                <ChevronDown className="ml-auto size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
              </button>
            </SheetTrigger>
          </div>
          <SheetContent
            side="bottom"
            aria-describedby={undefined}
            className="max-h-[85dvh] gap-0 overflow-y-auto rounded-t-xl px-4 pt-4 pb-[max(env(safe-area-inset-bottom),1rem)]"
          >
            <SheetHeader className="px-0 pt-0 pb-4">
              <SheetTitle>{t("chats.manageChat")}</SheetTitle>
            </SheetHeader>
            <div className="space-y-4">
              {showChatStage && (
                <div className="space-y-1.5">
                  <label htmlFor={`${stageLabelId}-mobile`} className="text-sm font-medium text-foreground">
                    {t("chats.chatStageLabel")}
                  </label>
                  <div className={`flex h-11 items-center gap-2 rounded-lg border border-border bg-muted/50 px-3 ${PILL_FOCUS_RING}`}>
                    <StageDot color={chatStageColor} />
                    {isLoadingStages ? (
                      <Loader2 className="size-4 animate-spin text-muted-foreground" aria-label={t("chats.loading")} />
                    ) : stagesFailed ? (
                      <span className="flex min-w-0 text-sm">
                        <LoadError message={t("chats.stagesLoadError")} retryLabel={t("chats.retry")} onRetry={() => void loadStages()} />
                      </span>
                    ) : (
                      <select
                        id={`${stageLabelId}-mobile`}
                        value={String(value.stageId ?? "")}
                        onChange={(e) => handleStageChange(Number(e.target.value))}
                        className="h-full w-full min-w-0 truncate bg-transparent text-base text-foreground focus-visible:outline-none"
                      >
                        {pipelineStages.map((stage) => (
                          <option key={stage.id} value={String(stage.id)}>
                            {stage.name}
                          </option>
                        ))}
                      </select>
                    )}
                  </div>
                </div>
              )}

              {contact && (
                <div className="space-y-1.5">
                  <label htmlFor={`${priorityLabelId}-mobile`} className="text-sm font-medium text-foreground">
                    {t("chats.priorityLabel")}
                  </label>
                  <div className={`flex h-11 items-center gap-2 rounded-lg border border-border bg-muted/50 px-3 ${PILL_FOCUS_RING}`}>
                    <StageDot color={currentPriority?.color} />
                    {renderPrioritySelect({
                      id: `${priorityLabelId}-mobile`,
                      className: "h-full w-full min-w-0 truncate bg-transparent text-base text-foreground focus-visible:outline-none",
                    })}
                  </div>
                </div>
              )}

              <div className="space-y-1.5">
                <label htmlFor={`${assigneeLabelId}-mobile`} className="text-sm font-medium text-foreground">
                  {t("chats.assignToLabel")}
                </label>
                <div className={`flex h-11 items-center rounded-lg border border-border bg-muted/50 px-3 ${PILL_FOCUS_RING}`}>
                  {isLoadingUsers ? (
                    <Loader2 className="size-4 animate-spin text-muted-foreground" aria-label={t("chats.loadingUsers")} />
                  ) : usersFailed && !team.length ? (
                    <span className="flex min-w-0 text-sm">
                      <LoadError message={t("chats.usersLoadError")} retryLabel={t("chats.retry")} onRetry={() => void loadUsers()} />
                    </span>
                  ) : (
                    <select
                      id={`${assigneeLabelId}-mobile`}
                      value={String(selectedAssigneeId)}
                      onChange={(e) => handleAssigneeChange(Number(e.target.value))}
                      className="h-full w-full min-w-0 truncate bg-transparent text-base text-foreground focus-visible:outline-none"
                    >
                      {effectiveTeam.map((member) => (
                        <option key={member.id} value={String(member.id)}>
                          {member.name}
                        </option>
                      ))}
                    </select>
                  )}
                </div>
              </div>
            </div>
            <Button type="button" className="mt-6 h-11 w-full" onClick={() => setIsManageSheetOpen(false)}>
              {t("chats.manageDone")}
            </Button>
          </SheetContent>
        </Sheet>

        <div className="flex shrink-0 items-center gap-0.5">
          {canCreateFirstOpportunity && (
            <Button
              variant="ghost"
              size="sm"
              className="relative h-10 w-10 rounded-lg p-0"
              onClick={openNewOpportunity}
              title={t("chats.newOpportunity")}
              aria-label={t("chats.newOpportunity")}
            >
              <Briefcase className="h-4 w-4" />
              <Plus className="absolute bottom-2 right-2 h-2.5 w-2.5 rounded-full bg-background stroke-[3]" aria-hidden="true" />
            </Button>
          )}

          <Sheet open={isTagsSheetOpen} onOpenChange={setIsTagsSheetOpen}>
            <SheetTrigger asChild>
              <Button
                variant="ghost"
                size="sm"
                className="relative h-10 w-10 rounded-lg p-0"
                title={t("chats.tagsLabel")}
                aria-label={t("chats.tagsLabel")}
              >
                <TagLucideIcon className="h-4 w-4" />
                {tags.length > 0 && (
                  <span className="absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] font-semibold leading-none text-primary-foreground">
                    {tags.length}
                  </span>
                )}
              </Button>
            </SheetTrigger>
            <SheetContent side="bottom" className="max-h-[85dvh] overflow-y-auto">
              <SheetHeader>
                <SheetTitle>{t("chats.tagsLabel")}</SheetTitle>
              </SheetHeader>
              <div className="mt-4">
                <TagPicker
                  target="conversation"
                  targetId={chatId}
                  value={tags}
                  onChange={onTagsChange}
                  variant="inline"
                />
              </div>
            </SheetContent>
          </Sheet>

          {onToggleReadStatus && (
            <Button
              variant="ghost"
              size="sm"
              className="h-10 w-10 rounded-lg p-0"
              onClick={onToggleReadStatus}
              title={isUnread ? t("chats.markAsRead") : t("chats.markAsUnread")}
              aria-label={isUnread ? t("chats.markAsRead") : t("chats.markAsUnread")}
            >
              {isUnread ? <Mail className="h-4 w-4" /> : <MailOpen className="h-4 w-4" />}
            </Button>
          )}
          <Button
            variant="ghost"
            size="sm"
            className="h-10 w-10 rounded-lg p-0"
            onClick={handleToggleArchive}
            title={value.archived ? t("chats.unarchiveShortcut") : t("chats.archiveShortcut")}
            aria-label={value.archived ? t("chats.unarchiveShortcut") : t("chats.archiveShortcut")}
          >
            <Archive className="h-4 w-4" />
          </Button>
        </div>
      </div>
      </div>

      {contact && opportunitiesFailed && (
        <div className="mt-1.5 flex items-center rounded-lg border border-destructive/30 bg-destructive/10 px-3 py-1 text-xs">
          <LoadError message={t("chats.opportunitiesLoadError")} retryLabel={t("chats.retry")} onRetry={retryOpportunities} />
        </div>
      )}

      <ContactPipelineDialog
        contact={contact}
        conversationId={chatId}
        open={isNewOpportunityOpen && Boolean(contact)}
        onOpenChange={setIsNewOpportunityOpen}
        onSaved={() => void handleOpportunityCreated()}
      />
      {saleValueDialog}
      {deletion.dialog}
    </div>
      )
    })()
  )
}
