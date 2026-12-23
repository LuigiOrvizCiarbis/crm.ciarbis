"use client"

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from "react"
import { useRouter } from "next/navigation"
import { Card, CardContent } from "@/components/ui/card"
import { EmptyState } from "@/components/EmptyState"
import { formatCompactCurrency, resolveCurrency, type CurrencyCode } from "@/lib/currency"
import { SaleAmountFields, editableOpportunityTitle } from "@/components/opportunities/SaleAmountFields"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { usePermission } from "@/hooks/usePermission"
import { StatStrip } from "@/components/ui/stat-strip"
import { Badge, LeadScoreBadge } from "@/components/Badges"
import { ContactAvatar } from "@/components/contact-avatar"
import { PlatformIcon } from "@/components/chat/PlatformIcon"
import { Button } from "@/components/ui/button"
import { useToast } from "@/components/Toast"
import { useDndAccessibility } from "@/hooks/useDndAccessibility"
import { useIsMobile } from "@/hooks/use-mobile"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet"
import { NewTaskModal } from "@/components/tasks/NewTaskModal"
import { useAuthStore } from "@/store/useAuthStore"
import { fetchPipelineStages } from "@/lib/api/pipeline"
import { getOpportunityBoard, getOpportunityBoardColumn, updateOpportunityStage, updateOpportunityValue, type OpportunityValueBounds } from "@/lib/api/opportunities"
import { needsSaleValue, useSaleValueGuard } from "@/components/sale-value-guard"
import { EMPTY_PIPELINE_FILTERS, hasActiveFilters, toBoardFilters, type PipelineFilters } from "@/components/pipeline-compact-header"
import { Phone, Mail, Calendar, Clock, Loader2, TrendingUp, MessageSquare, ArrowRightLeft, Check, Columns3, CheckCircle2, AlertCircle, Trash2 } from "lucide-react"
import { useDeleteOpportunity } from "@/components/opportunities/useDeleteOpportunity"
import { OpportunityPanel } from "@/components/opportunities/OpportunityPanel"
import { AiSuggestionChip } from "@/components/lead-qualifier/AiSuggestionChip"
import type { SettledReview } from "@/components/lead-qualifier/useSuggestionReview"
import type { AiSuggestion, LeadQualificationEvent } from "@/lib/api/lead-qualifier"
import { useTenantEvent } from "@/hooks/useTenantEvent"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import {
  DndContext,
  DragOverlay,
  closestCenter,
  pointerWithin,
  KeyboardSensor,
  MouseSensor,
  TouchSensor,
  useDroppable,
  useSensor,
  useSensors,
  type DragStartEvent,
  type DragEndEvent,
  type DragCancelEvent,
} from "@dnd-kit/core"
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"
import { formatDistanceToNow } from "date-fns"
import { es } from "date-fns/locale"
import { channelChipClass } from "@/lib/utils/channelHelpers"

interface Opportunity {
  id: number
  conversation_id?: number | string | null
  title: string
  status: "open" | "won" | "lost" | "archived"
  source_type: "manual" | "conversation"
  source?: string | null
  channel_type?: number | string | null
  value?: string | number | null
  /** Moneda del valor; sin ella, pesos. */
  currency?: CurrencyCode | null
  notes?: string | null
  last_activity_at: string | null
  pipeline_stage_id: number | null
  assigned_to?: number | null
  contact: {
    id: number | string
    name: string
    phone: string | null
    email?: string | null
    source?: string | null
    avatar_url?: string | null
    channel_type?: number | string | null
  }
  conversation?: {
    id: number
    last_message_content?: string | null
    last_message_at?: string | null
    channel?: {
      id: number
      name: string
      type: number
    } | null
  } | null
  /** Venta informada a Meta; solo existe si el chat vino de un anuncio y la oportunidad se ganó. */
  meta_purchase_event?: {
    status: "pending" | "sending" | "sent" | "failed"
    error: string | null
    sent_at: string | null
  } | null
  pending_ai_suggestion?: AiSuggestion | null
}

// Motivos que guarda el backend como código; los demás son el mensaje de Meta.
const META_ERROR_MESSAGES: Record<string, string> = {
  missing_channel_credentials: "El canal de WhatsApp no tiene credenciales guardadas: reconectalo.",
}

/** Si la venta llegó a Meta. El motivo de un error se ve al pasar el puntero o enfocar la línea. */
function MetaSaleStatus({ event }: { event: NonNullable<Opportunity["meta_purchase_event"]> }) {
  if (event.status === "sent") {
    return (
      <p className="flex items-center gap-1 text-xs text-success">
        <CheckCircle2 className="size-3 shrink-0" aria-hidden="true" />
        <span className="truncate">
          Venta informada a Meta{event.sent_at ? ` · ${formatShortDate(event.sent_at)}` : ""}
        </span>
      </p>
    )
  }

  if (event.status === "failed") {
    const reason = (event.error && META_ERROR_MESSAGES[event.error]) || event.error || "Meta no aceptó la venta."
    return (
      <Tooltip>
        <TooltipTrigger asChild>
          <p tabIndex={0} className="flex items-center gap-1 text-xs text-destructive outline-none focus-visible:underline">
            <AlertCircle className="size-3 shrink-0" aria-hidden="true" />
            <span className="truncate">No se pudo informar la venta a Meta</span>
            <span className="sr-only">: {reason}</span>
          </p>
        </TooltipTrigger>
        <TooltipContent className="max-w-xs text-pretty">{reason}</TooltipContent>
      </Tooltip>
    )
  }

  return (
    <p className="flex items-center gap-1 text-xs text-muted-foreground">
      <Loader2 className="size-3 shrink-0 animate-spin motion-reduce:animate-none" aria-hidden="true" />
      <span className="truncate">Informando la venta a Meta…</span>
    </p>
  )
}

interface PipelineStage {
  id: number
  name: string
  sort_order: number
  color?: string | null
  outcome?: "won" | "lost" | null
}

interface Column {
  id: number
  title: string
  /** Las tarjetas cargadas; puede haber más en la base (ver `total`). */
  opportunities: Opportunity[]
  color: string
  outcome?: PipelineStage["outcome"]
  /** Totales de la columna contados en la base, con los filtros aplicados. */
  total: number
  /** Suma por moneda: AR$ y US$ no se suman entre sí. */
  valueByCurrency: Record<CurrencyCode, number>
  wonCount: number
}

const OUTCOME_BADGES: Partial<Record<Opportunity["status"], { variant: "success" | "error"; label: string }>> = {
  won: { variant: "success", label: "Ganada" },
  lost: { variant: "error", label: "Perdida" },
}

interface StageMoveContextValue {
  /** Etapas destino posibles: todas las columnas menos "Sin asignar" (id 0). */
  stages: Pick<Column, "id" | "title" | "color">[]
  /** En teléfono el selector es una hoja inferior a nivel tablero; en escritorio, un menú por tarjeta. */
  isMobile: boolean
  openMoveSheet: (opportunity: Opportunity) => void
  moveOpportunity: (opportunityId: number, destColumnId: number) => Promise<void>
  /** Saca la sugerencia de la IA de la tarjeta y, si se aceptó, la lleva a su etapa. */
  settleSuggestion: (opportunity: Opportunity, result: SettledReview) => void
  /** Abre el panel lateral de la oportunidad (clic en desktop, toque corto en el celular). */
  openPanel: (opportunity: Opportunity) => void
  /** Guarda valor y moneda desde la tarjeta; ausente sin permiso para editar. */
  saveValue?: (opportunity: Opportunity, value: number | null, currency: CurrencyCode, title: string) => Promise<boolean>
}

const StageMoveContext = createContext<StageMoveContextValue | null>(null)

function toStageId(value: number | string | null | undefined) {
  if (value === null || value === undefined || value === "") return null

  const numericValue = Number(value)
  return Number.isNaN(numericValue) ? null : numericValue
}

function getOpportunityScore(opportunity: Opportunity): number {
  if (opportunity.status === "won") return 92
  if (opportunity.status === "lost" || opportunity.status === "archived") return 28

  const hasRecentActivity = Boolean(opportunity.last_activity_at)
  const hasConversation = Boolean(opportunity.conversation)
  const hasValue = Number(opportunity.value || 0) > 0

  return 45 + (hasRecentActivity ? 15 : 0) + (hasConversation ? 15 : 0) + (hasValue ? 10 : 0)
}

function getOpportunityProbability(opportunity: Opportunity): number {
  if (opportunity.status === "won") return 100
  if (opportunity.status === "lost" || opportunity.status === "archived") return 0

  return Math.min(getOpportunityScore(opportunity), 85)
}

function formatShortDate(value: string | null | undefined): string {
  if (!value) return "Sin fecha"

  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return "Sin fecha"

  return date.toLocaleDateString("es-ES", { month: "short", day: "numeric" })
}

const getColumnDropId = (columnId: number) => `column-${columnId}`

function normalizeSource(value: number | string | null | undefined): string | null {
  if (value === null || value === undefined || value === "") return null

  const normalizedValue = String(value).toLowerCase()
  const sourceMap: Record<string, string> = {
    "1": "whatsapp",
    whatsapp: "whatsapp",
    "2": "instagram",
    instagram: "instagram",
    "3": "facebook",
    facebook: "facebook",
    "8": "manual",
    manual: "manual",
  }

  return sourceMap[normalizedValue] ?? normalizedValue
}

const sourceLabelMap: Record<string, string> = {
  whatsapp: "WhatsApp",
  instagram: "Instagram",
  facebook: "Facebook",
  manual: "Manual",
}

function getOpportunitySource(opportunity: Opportunity): { label: string; className: string; platform: string } {
  const channel = opportunity.conversation?.channel
  if (channel) {
    return {
      label: channel.name,
      className: channelChipClass(channel.type),
      platform: normalizeSource(channel.type) ?? "manual",
    }
  }

  const source = normalizeSource(
    opportunity.contact.source ?? opportunity.contact.channel_type ?? opportunity.source ?? opportunity.channel_type
  )

  return {
    label: source ? sourceLabelMap[source] ?? source : "Manual",
    className: channelChipClass(source),
    platform: source ?? "manual",
  }
}

// Botones de ícono de la tarjeta: compactos con mouse, blanco de 40px en pantallas táctiles.
const iconActionClassName = "h-6 w-6 p-0 pointer-coarse:size-10"

function OpportunityCard({
  opportunity,
  isDragging = false,
  isOverlay = false,
  onScheduleMeeting,
  onDelete,
}: {
  opportunity: Opportunity
  isDragging?: boolean
  isOverlay?: boolean
  onScheduleMeeting?: (opportunity: Opportunity) => void
  /** Ausente sin permiso para borrar. */
  onDelete?: (opportunity: Opportunity) => void
}) {
  const router = useRouter()
  const lastActivityText = opportunity.last_activity_at
    ? formatDistanceToNow(new Date(opportunity.last_activity_at), { locale: es, addSuffix: true })
    : "Sin actividad"

  const { label: sourceLabel, className: sourceClassName, platform: sourcePlatform } = getOpportunitySource(opportunity)
  const valueFormatted = opportunity.value
    ? formatCompactCurrency(Number(opportunity.value), resolveCurrency(opportunity.currency))
    : "—"
  const outcomeBadge = OUTCOME_BADGES[opportunity.status]
  const probability = getOpportunityProbability(opportunity)
  const score = getOpportunityScore(opportunity)
  const referenceDate = opportunity.conversation?.last_message_at || opportunity.last_activity_at
  const activityOwner = opportunity.source_type === "conversation" ? "Conversación" : sourceLabel
  const conversationId = opportunity.conversation?.id ?? opportunity.conversation_id

  const openConversation = () => {
    if (conversationId) router.push(`/chats?chat=${conversationId}`)
  }
  const openPanel = useContext(StageMoveContext)?.openPanel

  return (
    <Card
      className={`transition-[box-shadow,transform,opacity] border-border/60 max-md:gap-0 max-md:py-0 ${
        isOverlay ? "rotate-1 shadow-2xl ring-1 ring-primary/20 cursor-grabbing" : "hover:shadow-md hover:border-border cursor-grab active:cursor-grabbing"
      } ${isDragging ? "opacity-40 scale-[0.98]" : "opacity-100"}`}
      // Clic (o toque corto) en cualquier parte libre de la tarjeta: abre el panel.
      // Los botones, enlaces y el editor de valor (en portal) siguen haciendo lo suyo.
      onClick={(event) => {
        if (isOverlay || !openPanel) return
        const target = event.target as HTMLElement
        if (target.closest("button, a, input, textarea, select, [role='dialog'], [data-radix-popper-content-wrapper]")) return
        openPanel(opportunity)
      }}
      data-testid="opportunity-card"
    >
      <CardContent className="p-4">
        <div className="flex items-start justify-between gap-2">
          <button
            type="button"
            onClick={() => openPanel?.(opportunity)}
            className="flex items-center gap-2 flex-1 min-w-0 rounded-md text-left cursor-pointer hover:bg-muted/60 active:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-background"
            title="Abrir oportunidad"
          >
            <ContactAvatar
              contactId={opportunity.contact.id}
              name={opportunity.contact.name}
              imageUrl={opportunity.contact.avatar_url}
              className="w-8 h-8 shrink-0"
              fallbackClassName="text-xs bg-cyan-500/15 text-cyan-400 font-semibold"
            />
            <span className="min-w-0 flex-1">
              <span className="block font-medium text-sm truncate">{opportunity.contact.name}</span>
              <span className="block text-xs text-muted-foreground truncate">{opportunity.title}</span>
            </span>
          </button>
          <div className="flex items-center gap-1 shrink-0">
            <LeadScoreBadge score={score} />
          </div>
        </div>

        <div className="space-y-2 mt-3">
          <div className="flex items-center justify-between gap-2">
            <div className="flex min-w-0 items-center gap-1">
              <Badge variant="default" className={`inline-flex items-center gap-1 text-xs max-w-[9rem] ${sourceClassName}`}>
                <PlatformIcon type={sourcePlatform} className="size-3.5 shrink-0" aria-hidden="true" />
                <span className="truncate">{sourceLabel}</span>
              </Badge>
              {outcomeBadge && (
                <Badge variant={outcomeBadge.variant} size="sm" className="shrink-0">
                  {outcomeBadge.label}
                </Badge>
              )}
            </div>
            <OpportunityValue opportunity={opportunity} formatted={valueFormatted} disabled={isOverlay} />
          </div>

          <div className="flex items-center justify-between gap-2 text-xs">
            <div className="flex items-center gap-1">
              <TrendingUp className="w-3 h-3 text-success" />
              <span className="font-medium">{probability}%</span>
            </div>
            <div className="flex items-center gap-1 text-muted-foreground">
              <Clock className="w-3 h-3 shrink-0" />
              <span>{formatShortDate(referenceDate)}</span>
            </div>
          </div>

          {opportunity.meta_purchase_event && <MetaSaleStatus event={opportunity.meta_purchase_event} />}

          <CardSuggestion opportunity={opportunity} />

          <div className="flex items-center gap-2 text-xs text-muted-foreground">
            <span className="truncate">{lastActivityText}</span>
            <span>•</span>
            <span>{activityOwner}</span>
          </div>

          {opportunity.notes && (
            <p className="line-clamp-2 text-xs text-muted-foreground">{opportunity.notes}</p>
          )}

          <div className="flex flex-wrap items-center gap-1 pointer-coarse:gap-0">
            <Button
              variant="ghost"
              size="sm"
              className="h-8 min-h-10 gap-2 px-2 text-muted-foreground hover:text-foreground pointer-coarse:gap-1.5 pointer-coarse:has-[>svg]:px-1.5"
              disabled={!conversationId}
              onClick={openConversation}
              title={conversationId ? "Abrir conversación" : "Sin conversación"}
            >
              <MessageSquare className="w-3.5 h-3.5" />
              <span className="text-xs">{conversationId ? "Abrir chat" : "Sin chat"}</span>
            </Button>
            {opportunity.contact.phone && (
              <Button variant="ghost" size="sm" className={iconActionClassName} asChild>
                <a href={`tel:${opportunity.contact.phone}`} aria-label={`Llamar a ${opportunity.contact.name}`}>
                  <Phone className="w-3 h-3" aria-hidden="true" />
                </a>
              </Button>
            )}
            {opportunity.contact.email && (
              <Button variant="ghost" size="sm" className={iconActionClassName} asChild>
                <a href={`mailto:${opportunity.contact.email}`} aria-label={`Escribir a ${opportunity.contact.name}`}>
                  <Mail className="w-3 h-3" aria-hidden="true" />
                </a>
              </Button>
            )}
            <Button
              variant="ghost"
              size="sm"
              className={iconActionClassName}
              disabled={!onScheduleMeeting}
              onClick={() => onScheduleMeeting?.(opportunity)}
              title="Agendar reunión"
              aria-label={`Agendar reunión con ${opportunity.contact.name}`}
            >
              <Calendar className="w-3 h-3" aria-hidden="true" />
            </Button>
            <MoveToStageButton opportunity={opportunity} />
            {onDelete && (
              <Button
                variant="ghost"
                size="sm"
                className={`${iconActionClassName} ml-auto text-muted-foreground hover:bg-destructive/10 hover:text-destructive`}
                onClick={() => onDelete(opportunity)}
                title="Eliminar oportunidad"
                aria-label={`Eliminar la oportunidad de ${opportunity.contact.name}`}
              >
                <Trash2 className="w-3 h-3" aria-hidden="true" />
              </Button>
            )}
          </div>
        </div>
      </CardContent>
    </Card>
  )
}

/** Valor estimado de la tarjeta; con permiso, se edita ahí mismo (qué compra, monto y AR$ / US$). */
function OpportunityValue({ opportunity, formatted, disabled }: { opportunity: Opportunity; formatted: string; disabled?: boolean }) {
  const context = useContext(StageMoveContext)
  const [open, setOpen] = useState(false)
  const [amount, setAmount] = useState<number | null>(null)
  const [currency, setCurrency] = useState<CurrencyCode>("ARS")
  const [title, setTitle] = useState("")
  const [saving, setSaving] = useState(false)
  const saveValue = context?.saveValue
  const display = <span className="text-sm font-bold text-foreground tabular-nums">{formatted}</span>
  if (!saveValue || disabled) return display

  return (
    <Popover
      open={open}
      onOpenChange={(next) => {
        if (next) {
          setAmount(opportunity.value === null || opportunity.value === undefined || opportunity.value === "" ? null : Number(opportunity.value))
          setCurrency(resolveCurrency(opportunity.currency))
          setTitle(editableOpportunityTitle(opportunity.title))
        }
        setOpen(next)
      }}
    >
      <PopoverTrigger asChild>
        <button
          type="button"
          className="rounded-sm px-1 -mx-1 hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
          title="Editar valor estimado"
          aria-label={`Valor estimado de ${opportunity.contact.name}: ${formatted}. Editar`}
        >
          {display}
        </button>
      </PopoverTrigger>
      {/* El contenido va en un portal pero sus eventos suben por React hasta la tarjeta: sin esto,
          seleccionar texto o mantener apretado acá arrastraría la tarjeta. */}
      <PopoverContent
        align="end"
        className="w-80"
        onMouseDown={(event) => event.stopPropagation()}
        onTouchStart={(event) => event.stopPropagation()}
      >
        <form
          className="space-y-3"
          onSubmit={async (event) => {
            event.preventDefault()
            setSaving(true)
            const ok = await saveValue(opportunity, amount, currency, title)
            setSaving(false)
            if (ok) setOpen(false)
          }}
        >
          <p className="text-sm font-medium">Valor estimado</p>
          <SaleAmountFields
            title={title}
            onTitleChange={setTitle}
            amount={amount}
            onAmountChange={setAmount}
            currency={currency}
            onCurrencyChange={setCurrency}
            disabled={saving}
          />
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" size="sm" onClick={() => setOpen(false)} disabled={saving}>Cancelar</Button>
            <Button type="submit" size="sm" disabled={saving}>
              {saving && <Loader2 className="size-3.5 animate-spin" aria-hidden="true" />}
              Guardar
            </Button>
          </div>
        </form>
      </PopoverContent>
    </Popover>
  )
}

function CardSuggestion({ opportunity }: { opportunity: Opportunity }) {
  const context = useContext(StageMoveContext)
  const suggestion = opportunity.pending_ai_suggestion
  if (!suggestion || !context) return null

  return (
    <AiSuggestionChip
      suggestion={suggestion}
      currentStageName={context.stages.find((stage) => stage.id === opportunity.pipeline_stage_id)?.title}
      opportunity={{ contactName: opportunity.contact.name, value: opportunity.value }}
      onSettled={(result) => context.settleSuggestion(opportunity, result)}
      className="py-1 text-xs"
    />
  )
}

function MoveToStageButton({ opportunity }: { opportunity: Opportunity }) {
  const context = useContext(StageMoveContext)
  if (!context || context.stages.length === 0) return null

  const { stages, isMobile, openMoveSheet, moveOpportunity } = context
  const label = `Mover a ${opportunity.contact.name} a otra etapa`

  if (isMobile) {
    return (
      <Button
        variant="ghost"
        size="sm"
        className={iconActionClassName}
        aria-label={label}
        aria-haspopup="dialog"
        title="Mover a etapa"
        onClick={() => openMoveSheet(opportunity)}
      >
        <ArrowRightLeft className="w-3 h-3" aria-hidden="true" />
      </Button>
    )
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="sm" className={iconActionClassName} aria-label={label} title="Mover a etapa">
          <ArrowRightLeft className="w-3 h-3" aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-56">
        <DropdownMenuLabel>Mover a etapa</DropdownMenuLabel>
        <DropdownMenuSeparator />
        {stages.map((stage) => {
          const isCurrent = stage.id === opportunity.pipeline_stage_id
          return (
            <DropdownMenuItem
              key={stage.id}
              disabled={isCurrent}
              onSelect={() => void moveOpportunity(opportunity.id, stage.id)}
            >
              <span
                className="size-2.5 shrink-0 rounded-full"
                style={{ backgroundColor: resolveColumnColor(stage.color) }}
                aria-hidden="true"
              />
              <span className="flex-1 truncate">{stage.title}</span>
              {isCurrent && (
                <>
                  <Check className="text-muted-foreground" aria-hidden="true" />
                  <span className="sr-only">(etapa actual)</span>
                </>
              )}
            </DropdownMenuItem>
          )
        })}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

function isTouchDevice(): boolean {
  return typeof window !== "undefined" && window.matchMedia("(pointer: coarse)").matches
}

function SortableOpportunityCard({
  opportunity,
  onScheduleMeeting,
  onDelete,
}: {
  opportunity: Opportunity
  onScheduleMeeting: (opportunity: Opportunity) => void
  onDelete?: (opportunity: Opportunity) => void
}) {
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({
    id: opportunity.id.toString(),
  })

  const style = {
    transform: CSS.Transform.toString(transform),
    transition,
    opacity: isDragging ? 0.5 : 1,
  }
  // Toda la tarjeta es el agarre, también en el teléfono (mantener apretado y arrastrar, como en
  // Trello). El teclado sólo arranca el arrastre con la tarjeta enfocada: Enter o espacio sobre
  // "Abrir chat" o el valor no deben levantarla.
  const { onKeyDown, ...pointerListeners } = listeners ?? {}

  return (
    <div
      ref={setNodeRef}
      style={style}
      {...attributes}
      {...pointerListeners}
      aria-label={`Oportunidad de ${opportunity.contact.name}. Arrastrá o usá espacio para moverla de etapa`}
      onKeyDown={(event) => {
        if (event.target === event.currentTarget) onKeyDown?.(event)
      }}
      // Sin menú de "copiar / compartir" del sistema al mantener apretado.
      className="select-none touch-manipulation rounded-xl outline-none [-webkit-touch-callout:none] focus-visible:ring-2 focus-visible:ring-primary"
      onContextMenu={(event) => {
        if (isTouchDevice()) event.preventDefault()
      }}
    >
      <OpportunityCard
        opportunity={opportunity}
        isDragging={isDragging}
        onScheduleMeeting={onScheduleMeeting}
        onDelete={onDelete}
      />
    </div>
  )
}

const COLUMN_COLOR_MAP: Record<string, string> = {
  "bg-blue-500": "#3B82F6",
  "bg-cyan-500": "#06B6D4",
  "bg-indigo-500": "#6366F1",
  "bg-purple-500": "#8B5CF6",
  "bg-violet-500": "#8B5CF6",
  "bg-pink-500": "#EC4899",
  "bg-amber-500": "#F59E0B",
  "bg-yellow-500": "#EAB308",
  "bg-orange-500": "#F97316",
  "bg-emerald-500": "#10B981",
  "bg-green-500": "#22C55E",
  "bg-red-500": "#EF4444",
  "bg-teal-500": "#14B8A6",
  "bg-lime-500": "#84CC16",
}

function resolveColumnColor(color: string | null | undefined): string {
  if (!color) return "#3B82F6"
  if (color.startsWith("#")) return color
  return COLUMN_COLOR_MAP[color] ?? "#3B82F6"
}

function getStageHeadingId(stageId: number): string {
  return `kanban-stage-${stageId}-title`
}

function KanbanColumn({
  column,
  onScheduleMeeting,
  onDelete,
  onLoadMore,
  loadingMore,
}: {
  column: Column
  onScheduleMeeting: (opportunity: Opportunity) => void
  onDelete?: (opportunity: Opportunity) => void
  onLoadMore: (columnId: number) => void
  loadingMore: boolean
}) {
  const { setNodeRef, isOver } = useDroppable({
    id: getColumnDropId(column.id),
  })

  const { opportunities } = column
  const avgProb = column.total > 0 ? Math.round((column.wonCount / column.total) * 100) : 0
  const remaining = column.total - opportunities.length
  const stripeColor = resolveColumnColor(column.color)

  return (
    // Teléfono: columna casi a pantalla completa con un asomo de la siguiente, imantada al deslizar;
    // la cabecera queda fija y las tarjetas scrollean dentro de la columna.
    // La cabecera queda fija y las tarjetas scrollean dentro de la columna (también en escritorio):
    // así el título de cada etapa y la barra horizontal del tablero siempre están a la vista.
    // Teléfono: columna casi a pantalla completa con un asomo de la siguiente, imantada al deslizar.
    <div
      data-stage-id={column.id}
      className="flex min-h-0 flex-1 min-w-80 flex-col max-md:w-[min(20rem,calc(100vw-3.5rem))] max-md:min-w-0 max-md:flex-none max-md:snap-start"
    >
      <Card className={`flex min-h-0 flex-1 flex-col gap-0 py-0 bg-muted/20 overflow-hidden transition-colors ${isOver ? "ring-2 ring-primary/30 bg-primary/5" : ""}`}>
        <div className="h-1.5 w-full shrink-0" style={{ backgroundColor: stripeColor }} />
        <CardContent className="flex min-h-0 flex-1 flex-col p-4 pb-0 max-md:p-2 max-md:pb-0">
          <div className="flex items-center gap-2 mb-2 max-md:px-1 max-md:pt-1">
            <div className="w-3 h-3 rounded-full" style={{ backgroundColor: stripeColor }} />
            <h3
              id={getStageHeadingId(column.id)}
              tabIndex={-1}
              aria-label={`Etapa ${column.title}`}
              className="font-semibold flex-1 truncate rounded-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
              {column.title}
            </h3>
            <Badge variant="default" className="ml-1 shrink-0">
              {column.total}
            </Badge>
          </div>

          <div className="space-y-1 mb-4 max-md:mb-3 max-md:px-1">
            <p className="text-sm font-medium tabular-nums">{formatCurrencyTotals(column.valueByCurrency)}</p>
            <p className="text-xs text-muted-foreground">Prob. promedio: {avgProb}%</p>
          </div>

          <SortableContext items={opportunities.map((item) => item.id.toString())} strategy={verticalListSortingStrategy}>
            <div
              ref={setNodeRef}
              className={`min-h-0 flex-1 space-y-2 overflow-y-auto overscroll-contain rounded-md border border-transparent pb-4 transition-colors max-md:pb-2 ${
                isOver ? "bg-primary/5 border-primary/30" : ""
              }`}
            >
              {opportunities.map((opportunity) => (
                <SortableOpportunityCard key={opportunity.id} opportunity={opportunity} onScheduleMeeting={onScheduleMeeting} onDelete={onDelete} />
              ))}

              {opportunities.length === 0 && (
                <div className={`flex items-center justify-center h-32 text-sm rounded-md border border-dashed ${
                  isOver ? "border-primary/40 text-primary" : "border-border text-muted-foreground"
                }`}>
                  <span className="md:hidden">Sin oportunidades</span>
                  <span className="max-md:hidden">Arrastrá leads acá</span>
                </div>
              )}

              {remaining > 0 && (
                <Button
                  variant="ghost"
                  size="sm"
                  className="w-full text-muted-foreground"
                  disabled={loadingMore}
                  onClick={() => onLoadMore(column.id)}
                >
                  {loadingMore && <Loader2 className="size-3.5 animate-spin" aria-hidden="true" />}
                  Cargar más ({remaining})
                </Button>
              )}
            </div>
          </SortableContext>
        </CardContent>
      </Card>
    </div>
  )
}

interface KanbanBoardProps {
  refreshKey?: number
  pipelineId: number
  /** Filtros del encabezado; los aplica el backend, así los totales son los reales. */
  filters?: PipelineFilters
  onClearFilters?: () => void
  /** Abre el gestor de etapas; sin él el estado vacío no ofrece acción (falta permiso). */
  onManageStages?: () => void
  /** Etapa a mostrar y enfocar al cargar (deep link `?etapa=`); se atiende una sola vez por valor. */
  focusStageId?: number | null
  /** Se llama tras atender `focusStageId`, exista o no la etapa, para que la página limpie la URL. */
  onStageFocusHandled?: () => void
  /** Mínimo y máximo reales del valor por moneda, para el filtro de valor del encabezado. */
  onValueBoundsChange?: (bounds: OpportunityValueBounds | null) => void
}

const NO_VALUE: Record<CurrencyCode, number> = { ARS: 0, USD: 0 }

/** Suma un monto a la moneda que corresponde (sin moneda, pesos). */
function addValue(totals: Record<CurrencyCode, number>, opportunity: Pick<Opportunity, "value" | "currency">, sign: number): Record<CurrencyCode, number> {
  const code = resolveCurrency(opportunity.currency)
  return { ...totals, [code]: totals[code] + sign * Number(opportunity.value || 0) }
}

/** "$48k · US$3.2k": cada moneda por su lado; sin montos, "$0". */
function formatCurrencyTotals(totals: Record<CurrencyCode, number>): string {
  const parts = (["ARS", "USD"] as const).filter((code) => totals[code] !== 0).map((code) => formatCompactCurrency(totals[code], code))
  return parts.length > 0 ? parts.join(" · ") : formatCompactCurrency(0)
}

// Suma (1) o resta (-1) una tarjeta a los totales de su columna.
function countCard(column: Column, opportunity: Opportunity, sign: 1 | -1): Pick<Column, "total" | "valueByCurrency" | "wonCount"> {
  return {
    total: column.total + sign,
    valueByCurrency: addValue(column.valueByCurrency, opportunity, sign),
    wonCount: column.wonCount + (opportunity.status === "won" ? sign : 0),
  }
}

// Saca la oportunidad de su columna y la pone al final de otra; sirve para mover y para deshacer.
function relocateOpportunity(columns: Column[], opportunity: Opportunity, fromId: number, toId: number): Column[] {
  const previous = columns.find((col) => col.id === fromId)?.opportunities.find((item) => item.id === opportunity.id) ?? opportunity
  return columns.map((col) => {
    if (col.id === fromId) {
      return { ...col, ...countCard(col, previous, -1), opportunities: col.opportunities.filter((item) => item.id !== opportunity.id) }
    }
    if (col.id === toId) return { ...col, ...countCard(col, opportunity, 1), opportunities: [...col.opportunities, opportunity] }
    return col
  })
}

// Estado que derivó el backend; mueve la tarjeta entre ganadas y no ganadas en el total de su columna.
function setOpportunityStatus(columns: Column[], opportunityId: number, status: Opportunity["status"]): Column[] {
  return columns.map((col) => {
    const current = col.opportunities.find((item) => item.id === opportunityId)
    if (!current || current.status === status) return col
    const wonDelta = (status === "won" ? 1 : 0) - (current.status === "won" ? 1 : 0)
    return {
      ...col,
      wonCount: col.wonCount + wonDelta,
      opportunities: col.opportunities.map((item) => (item.id === opportunityId ? { ...item, status } : item)),
    }
  })
}

interface QualificationChange {
  opportunityId: number
  stageId: number | null
  status: Opportunity["status"]
  suggestion: AiSuggestion | null
  /** El monto que se cargó al aceptar hacia Ganado; ausente si no cambió. */
  value?: Opportunity["value"]
}

/** Refleja una decisión de la IA en la tarjeta: etapa, estado y sugerencia pendiente. */
function applyQualification(columns: Column[], change: QualificationChange): Column[] {
  const source = columns.find((col) => col.opportunities.some((item) => item.id === change.opportunityId))
  const current = source?.opportunities.find((item) => item.id === change.opportunityId)
  if (!source || !current) return columns

  const valueChange = change.value !== undefined ? { value: change.value } : {}
  const destId = change.stageId ?? 0
  if (destId !== source.id && columns.some((col) => col.id === destId)) {
    const moved = { ...current, ...valueChange, pipeline_stage_id: change.stageId, status: change.status, pending_ai_suggestion: change.suggestion }
    return relocateOpportunity(columns, moved, source.id, destId)
  }

  return setOpportunityStatus(columns, change.opportunityId, change.status).map((col) => (col.id === source.id
    ? { ...col, opportunities: col.opportunities.map((item) => (item.id === change.opportunityId ? { ...item, ...valueChange, pending_ai_suggestion: change.suggestion } : item)) }
    : col))
}

function normalizeOpportunity(opportunity: Opportunity): Opportunity {
  return { ...opportunity, pipeline_stage_id: toStageId(opportunity.pipeline_stage_id) }
}

const FALLBACK_COLORS = ["bg-blue-500", "bg-yellow-500", "bg-orange-500", "bg-green-500", "bg-purple-500"]

/** Un valor ya asentado (se dejó de escribir): cada cambio vuelve a pedir el tablero. */
function useSettled<T>(value: T): T {
  const [settled, setSettled] = useState(value)
  useEffect(() => {
    const timer = setTimeout(() => setSettled(value), 300)
    return () => clearTimeout(timer)
  }, [value])
  return settled
}

export function KanbanBoard({
  refreshKey = 0,
  pipelineId,
  filters = EMPTY_PIPELINE_FILTERS,
  onClearFilters,
  onManageStages,
  focusStageId = null,
  onStageFocusHandled,
  onValueBoundsChange,
}: KanbanBoardProps) {
  const [columns, setColumns] = useState<Column[]>([])
  // Embudo al que pertenecen las columnas cargadas; `columns` queda desfasado mientras llega el siguiente.
  const [loadedPipelineId, setLoadedPipelineId] = useState<number | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  // Totales del embudo con los filtros aplicados, contados en la base.
  const [summary, setSummary] = useState<{ total: number; valueByCurrency: Record<CurrencyCode, number> }>({ total: 0, valueByCurrency: NO_VALUE })
  // Promedio por moneda entre las que tienen valor, según el último pedido del tablero.
  const [avgByCurrency, setAvgByCurrency] = useState<Record<CurrencyCode, number>>(NO_VALUE)
  const [loadingMoreColumnId, setLoadingMoreColumnId] = useState<number | null>(null)
  const [activeOpportunityId, setActiveOpportunityId] = useState<number | null>(null)
  // Oportunidad para la que se está agendando una reunión desde su tarjeta.
  const [meetingOpportunity, setMeetingOpportunity] = useState<Opportunity | null>(null)
  const currentUser = useAuthStore((state) => state.user)
  const { addToast } = useToast()
  const { confirmSaleValue, dialog: saleValueDialog } = useSaleValueGuard()
  const isMobile = useIsMobile()
  // Oportunidad cuyo destino se elige en la hoja inferior (sólo teléfono).
  const [movingOpportunity, setMovingOpportunity] = useState<Opportunity | null>(null)
  // Oportunidad abierta en el panel lateral; se lee del tablero para ver al instante etapa y valor nuevos.
  const [panelOpportunityId, setPanelOpportunityId] = useState<number | null>(null)
  // Al soltar un arrastre el navegador puede disparar un clic: no tiene que abrir el panel.
  const lastDragEndRef = useRef(0)
  const router = useRouter()
  const deletion = useDeleteOpportunity((opportunityId) => {
    const deleted = columns.flatMap((col) => col.opportunities).find((item) => item.id === opportunityId)
    if (!deleted) return
    setColumns((prev) => prev.map((col) => (col.opportunities.some((item) => item.id === opportunityId)
      ? { ...col, ...countCard(col, deleted, -1), opportunities: col.opportunities.filter((item) => item.id !== opportunityId) }
      : col)))
    setSummary((prev) => ({ total: prev.total - 1, valueByCurrency: addValue(prev.valueByCurrency, deleted, -1) }))
  })
  const requestDelete = (opportunity: Opportunity) => {
    const column = columns.find((col) => col.opportunities.some((item) => item.id === opportunity.id))
    deletion.requestDelete({
      id: opportunity.id,
      contactName: opportunity.contact.name,
      summary: column?.title ?? opportunity.title,
      won: opportunity.status === "won",
    })
  }

  // Mouse: arrastra al mover 8 px (un clic corto sigue siendo un clic).
  // Táctil: mantener apretado 250 ms y arrastrar; un toque corto abre y deslizar sin esperar scrollea.
  const sensors = useSensors(
    useSensor(MouseSensor, {
      activationConstraint: {
        distance: 8,
      },
    }),
    useSensor(TouchSensor, {
      activationConstraint: {
        delay: 250,
        tolerance: 6,
      },
    }),
    useSensor(KeyboardSensor, {
      coordinateGetter: sortableKeyboardCoordinates,
    }),
  )

  const dndAccessibility = useDndAccessibility(
    (id) => {
      const opportunity = columns.flatMap((column) => column.opportunities).find((item) => item.id === Number(id))
      return opportunity ? opportunity.contact?.name : undefined
    },
    (id) => {
      const overId = String(id)
      const column = overId.startsWith("column-")
        ? columns.find((col) => col.id === Number(overId.replace("column-", "")))
        : columns.find((col) => col.opportunities.some((item) => item.id === Number(overId)))
      return column?.title
    },
  )

  // Búsqueda, montos y fechas se tipean: el tablero se pide cuando se dejan de tocar.
  const settledKey = useSettled(JSON.stringify(toBoardFilters(filters, filters.search.trim())))
  const boardFilters = useMemo(() => JSON.parse(settledKey) as ReturnType<typeof toBoardFilters>, [settledKey])
  // Sólo vale la última respuesta: un filtro nuevo deja vieja a la anterior.
  const requestIdRef = useRef(0)
  const loadedPipelineIdRef = useRef<number | null>(null)

  const fetchPipelineData = useCallback(async () => {
    const requestId = ++requestIdRef.current
    // Filtrar el mismo embudo deja el tablero a la vista mientras llega la respuesta.
    if (loadedPipelineIdRef.current !== pipelineId) setLoading(true)
    setError(null)

    try {
      const [stages, board] = await Promise.all([
        fetchPipelineStages(pipelineId),
        getOpportunityBoard<Opportunity>(pipelineId, boardFilters),
      ])
      if (requestId !== requestIdRef.current) return

      const byStage = new Map(board.columns.map((column) => [column.stage_id, column]))
      const toColumn = (id: number, title: string, color: string, outcome: PipelineStage["outcome"] = null): Column => {
        const data = byStage.get(id)
        return {
          id,
          title,
          color,
          outcome,
          total: data?.total ?? 0,
          valueByCurrency: {
            ARS: Number(data?.value_by_currency?.ARS ?? data?.value_sum ?? 0),
            USD: Number(data?.value_by_currency?.USD ?? 0),
          },
          wonCount: data?.won_count ?? 0,
          opportunities: (data?.opportunities ?? []).map(normalizeOpportunity),
        }
      }

      const columnsData = stages.map((stage: PipelineStage, index: number) => toColumn(
        Number(stage.id),
        stage.name,
        stage.color || FALLBACK_COLORS[index % FALLBACK_COLORS.length],
        stage.outcome ?? null,
      ))
      const unassigned = toColumn(0, "Sin asignar", "bg-gray-500")
      if (unassigned.total > 0 || columnsData.length === 0) columnsData.unshift(unassigned)

      setColumns(columnsData)
      setSummary({
        total: board.summary.total,
        valueByCurrency: {
          ARS: Number(board.summary.value_by_currency?.ARS ?? board.summary.value_sum ?? 0),
          USD: Number(board.summary.value_by_currency?.USD ?? 0),
        },
      })
      setAvgByCurrency({
        ARS: Number(board.summary.value_avg_by_currency?.ARS ?? 0),
        USD: Number(board.summary.value_avg_by_currency?.USD ?? 0),
      })
      onValueBoundsChange?.(board.value_bounds ?? null)
      loadedPipelineIdRef.current = pipelineId
      setLoadedPipelineId(pipelineId)
    } catch (err) {
      if (requestId !== requestIdRef.current) return
      setError(err instanceof Error ? err.message : "Revisá tu conexión e intentá de nuevo.")
    } finally {
      if (requestId === requestIdRef.current) setLoading(false)
    }
  }, [pipelineId, boardFilters, onValueBoundsChange])

  useEffect(() => {
    fetchPipelineData()
  }, [fetchPipelineData, refreshKey])

  const loadMore = useCallback(async (columnId: number) => {
    const column = columns.find((col) => col.id === columnId)
    if (!column) return
    setLoadingMoreColumnId(columnId)
    try {
      const items = await getOpportunityBoardColumn<Opportunity>(pipelineId, columnId, column.opportunities.length, boardFilters)
      setColumns((prev) => prev.map((col) => {
        if (col.id !== columnId) return col
        const known = new Set(col.opportunities.map((item) => item.id))
        return { ...col, opportunities: [...col.opportunities, ...items.map(normalizeOpportunity).filter((item) => !known.has(item.id))] }
      }))
    } catch {
      addToast({ type: "error", title: "No se pudieron cargar más oportunidades", description: "Intentá de nuevo." })
    } finally {
      setLoadingMoreColumnId(null)
    }
  }, [columns, pipelineId, boardFilters, addToast])

  // Recuerda la última etapa atendida para no volver a desplazar el tablero en cada recarga de datos.
  const handledFocusStageIdRef = useRef<number | null>(null)
  useEffect(() => {
    if (!focusStageId) {
      handledFocusStageIdRef.current = null
      return
    }
    // Hasta que lleguen las columnas de este embudo, las del anterior siguen en pantalla.
    if (loading || loadedPipelineId !== pipelineId || handledFocusStageIdRef.current === focusStageId) return
    handledFocusStageIdRef.current = focusStageId

    const heading = document.getElementById(getStageHeadingId(focusStageId))
    const column = heading?.closest<HTMLElement>("[data-stage-id]")
    if (heading && column) {
      const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches
      column.scrollIntoView({ behavior: reduceMotion ? "auto" : "smooth", inline: "center", block: "nearest" })
      // preventScroll: el foco no debe pisar el desplazamiento suave ya iniciado.
      heading.focus({ preventScroll: true })
    }
    onStageFocusHandled?.()
  }, [loading, loadedPipelineId, pipelineId, focusStageId, onStageFocusHandled])

  const filtersHideAll = summary.total === 0 && hasActiveFilters(filters)

  const activeOpportunity =
    activeOpportunityId === null
      ? null
      : columns.flatMap((column) => column.opportunities).find((item) => item.id === activeOpportunityId) ?? null

  // Camino único para cambiar de etapa: lo usan el arrastre y la acción "Mover a etapa".
  const moveOpportunity = useCallback(
    async (opportunityId: number, destColumnId: number) => {
      const sourceColumn = columns.find((col) => col.opportunities.some((item) => item.id === opportunityId))
      const destColumn = columns.find((col) => col.id === destColumnId)
      if (!sourceColumn || !destColumn || sourceColumn.id === destColumn.id) return

      const sourceOpportunity = sourceColumn.opportunities.find((item) => item.id === opportunityId)
      if (!sourceOpportunity) return
      // "Sin asignar" no es una etapa real: no se puede mover hacia ahí.
      if (destColumn.id === 0) return

      let value: number | undefined
      let currency: CurrencyCode | undefined
      let saleTitle: string | undefined
      if (needsSaleValue(destColumn.outcome, sourceOpportunity.value)) {
        const decision = await confirmSaleValue(sourceOpportunity.contact.name, { currency: sourceOpportunity.currency, title: sourceOpportunity.title })
        if (!decision) return
        value = decision.value
        currency = value !== undefined ? decision.currency : undefined
        saleTitle = decision.title
      }

      // Optimista: la tarjeta queda en destino mientras guarda y vuelve si el servidor falla.
      // Mover a mano vence la sugerencia en el backend sin avisar: la marca se saca acá.
      const movedOpportunity = {
        ...sourceOpportunity,
        pipeline_stage_id: destColumn.id,
        pending_ai_suggestion: null,
        ...(value !== undefined ? { value } : {}),
        ...(currency ? { currency } : {}),
        ...(saleTitle ? { title: saleTitle } : {}),
      }
      setColumns((prev) => relocateOpportunity(prev, movedOpportunity, sourceColumn.id, destColumn.id))

      try {
        const updated = await updateOpportunityStage(opportunityId, destColumn.id, pipelineId, value, currency, saleTitle)
        // El estado lo deriva el backend de la etapa (Ganado/Perdido cierran, salir reabre).
        const status: Opportunity["status"] = updated?.status ?? sourceOpportunity.status
        setColumns((prev) => setOpportunityStatus(prev, opportunityId, status))
        if (value !== undefined) {
          setSummary((prev) => ({ ...prev, valueByCurrency: addValue(addValue(prev.valueByCurrency, sourceOpportunity, -1), movedOpportunity, 1) }))
        }
        const title =
          status === "won" && sourceOpportunity.status !== "won"
            ? "Oportunidad ganada"
            : status === "lost" && sourceOpportunity.status !== "lost"
              ? "Oportunidad perdida"
              : "Oportunidad movida"
        addToast({
          type: "success",
          title,
          description: `${sourceOpportunity.contact.name} pasó a ${destColumn.title}.`,
        })
      } catch {
        setColumns((prev) => relocateOpportunity(prev, sourceOpportunity, destColumn.id, sourceColumn.id))
        addToast({
          type: "error",
          title: "No se pudo mover la oportunidad",
          description: `${sourceOpportunity.contact.name} volvió a ${sourceColumn.title}. Intentá de nuevo.`,
        })
      }
    },
    [columns, pipelineId, addToast, confirmSaleValue]
  )

  const settleSuggestion = useCallback((opportunity: Opportunity, result: SettledReview) => {
    // Vencida: la etapa pudo cambiarla otra persona (llega por tiempo real); sólo se saca la marca.
    if (result.status === "stale") {
      setColumns((prev) => prev.map((col) => (col.opportunities.some((item) => item.id === opportunity.id)
        ? { ...col, opportunities: col.opportunities.map((item) => (item.id === opportunity.id ? { ...item, pending_ai_suggestion: null } : item)) }
        : col)))
      return
    }
    const { resolution } = result
    setColumns((prev) => applyQualification(prev, {
      opportunityId: opportunity.id,
      stageId: resolution.pipeline_stage_id,
      status: resolution.status,
      suggestion: null,
      value: resolution.value,
    }))
    // Igual que al mover a mano: el monto cargado al ganar suma al total del embudo.
    setSummary((prev) => ({
      ...prev,
      valueByCurrency: addValue(addValue(prev.valueByCurrency, opportunity, -1), { value: resolution.value, currency: opportunity.currency }, 1),
    }))
  }, [])

  const canEditValue = usePermission("opportunities.update")
  const saveValue = useCallback(async (opportunity: Opportunity, value: number | null, currency: CurrencyCode, title: string) => {
    try {
      const trimmed = title.trim()
      const saved = await updateOpportunityValue(opportunity.id, { value, currency, ...(trimmed ? { title: trimmed } : {}) })
      const next = { value: saved.value ?? value, currency: resolveCurrency(saved.currency ?? currency), title: saved.title ?? opportunity.title }
      setColumns((prev) => prev.map((col) => {
        const current = col.opportunities.find((item) => item.id === opportunity.id)
        if (!current) return col
        return {
          ...col,
          valueByCurrency: addValue(addValue(col.valueByCurrency, current, -1), next, 1),
          opportunities: col.opportunities.map((item) => (item.id === opportunity.id ? { ...item, ...next } : item)),
        }
      }))
      setSummary((prev) => ({ ...prev, valueByCurrency: addValue(addValue(prev.valueByCurrency, opportunity, -1), next, 1) }))
      addToast({ type: "success", title: "Valor guardado" })
      return true
    } catch (error) {
      addToast({ type: "error", title: "No se pudo guardar el valor", description: error instanceof Error ? error.message : "Intentá de nuevo." })
      return false
    }
  }, [addToast])

  // Lo que la IA mueve o sugiere (y lo que otra persona resuelve) aparece sin recargar.
  useTenantEvent<LeadQualificationEvent>("lead-qualification.updated", (event) => {
    if (event.pipeline_id !== pipelineId) return
    setColumns((prev) => applyQualification(prev, {
      opportunityId: event.opportunity_id,
      stageId: event.pipeline_stage_id,
      status: event.status,
      suggestion: event.pending_ai_suggestion,
    }))
  })

  const stageMoveContext = useMemo<StageMoveContextValue>(
    () => ({
      stages: columns.filter((col) => col.id !== 0).map(({ id, title, color }) => ({ id, title, color })),
      isMobile,
      openMoveSheet: setMovingOpportunity,
      moveOpportunity,
      settleSuggestion,
      openPanel: (opportunity: Opportunity) => {
        if (Date.now() - lastDragEndRef.current < 400) return
        setPanelOpportunityId(opportunity.id)
      },
      saveValue: canEditValue ? saveValue : undefined,
    }),
    [columns, isMobile, moveOpportunity, settleSuggestion, canEditValue, saveValue]
  )

  const panelOpportunity = panelOpportunityId === null
    ? null
    : columns.flatMap((column) => column.opportunities).find((item) => item.id === panelOpportunityId) ?? null

  function handleDragStart(event: DragStartEvent) {
    setActiveOpportunityId(parseInt(String(event.active.id), 10))
  }

  function handleDragCancel(_event: DragCancelEvent) {
    lastDragEndRef.current = Date.now()
    setActiveOpportunityId(null)
  }

  async function handleDragEnd(event: DragEndEvent) {
    const { active, over } = event
    lastDragEndRef.current = Date.now()
    setActiveOpportunityId(null)

    if (!over) return

    const activeId = parseInt(active.id as string)
    const overId = String(over.id)
    const destinationColumnId = overId.startsWith("column-")
      ? parseInt(overId.replace("column-", ""))
      : undefined

    const sourceColumn = columns.find((col) => col.opportunities.some((item) => item.id === activeId))
    const destColumn = columns.find(
      (col) =>
        col.id === destinationColumnId ||
        col.opportunities.some((item) => item.id === parseInt(overId))
    )

    if (!sourceColumn || !destColumn) return

    if (sourceColumn.id !== destColumn.id) {
      await moveOpportunity(activeId, destColumn.id)
      return
    }

    const sourceIndex = sourceColumn.opportunities.findIndex((item) => item.id === activeId)
    const destIndex = sourceColumn.opportunities.findIndex((item) => item.id === parseInt(overId))

    if (destIndex >= 0 && sourceIndex !== destIndex) {
      setColumns((prevColumns) =>
        prevColumns.map((col) => {
          if (col.id !== sourceColumn.id) return col
          return {
            ...col,
            opportunities: arrayMove(col.opportunities, sourceIndex, destIndex),
          }
        })
      )
    }
  }

  if (loading) {
    return (
      <div role="status" className="flex items-center justify-center py-12">
        <Loader2 className="w-8 h-8 animate-spin text-muted-foreground" aria-hidden="true" />
        <span className="sr-only">Cargando embudo</span>
      </div>
    )
  }

  if (error) {
    return (
      <div role="alert" className="text-center py-12">
        <p className="font-medium text-destructive">No se pudo cargar el embudo.</p>
        <p className="mt-1 mb-4 text-sm text-muted-foreground">{error}</p>
        <Button onClick={fetchPipelineData} variant="outline">
          Reintentar
        </Button>
      </div>
    )
  }

  const hasStages = columns.some((col) => col.id !== 0)
  if (!hasStages && summary.total === 0 && !hasActiveFilters(filters)) {
    return (
      <EmptyState
        icon={Columns3}
        title="Este embudo no tiene etapas"
        description={
          onManageStages
            ? "Creá las etapas para empezar a mover oportunidades por el tablero."
            : "Pedile a un administrador que configure las etapas de este embudo."
        }
        action={onManageStages ? { label: "Configurar etapas", onClick: onManageStages } : undefined}
      />
    )
  }

  // Sin "Etapas del pipeline": las columnas ya están a la vista.
  // AR$ y US$ por separado: no se convierten ni se promedian juntos.
  const kpis = [
    { value: summary.total, label: "Total de oportunidades" },
    {
      value: formatCompactCurrency(summary.valueByCurrency.ARS, "ARS"),
      label: "Valor en AR$",
      detail: avgByCurrency.ARS > 0 ? `Promedio ${formatCompactCurrency(avgByCurrency.ARS, "ARS")}` : undefined,
    },
    ...(summary.valueByCurrency.USD !== 0
      ? [{
          value: formatCompactCurrency(summary.valueByCurrency.USD, "USD"),
          label: "Valor en US$",
          detail: avgByCurrency.USD > 0 ? `Promedio ${formatCompactCurrency(avgByCurrency.USD, "USD")}` : undefined,
        }]
      : []),
  ]

  return (
    <div className="flex min-h-0 flex-1 flex-col gap-6 max-md:gap-3">
      <StatStrip stats={kpis} />

      {filtersHideAll && (
        <div role="status" className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-muted/40 px-4 py-3 text-sm">
          <p className="text-muted-foreground">Ninguna oportunidad coincide con los filtros.</p>
          {onClearFilters && (
            <Button variant="outline" size="sm" onClick={onClearFilters}>
              Limpiar filtros
            </Button>
          )}
        </div>
      )}

      <StageMoveContext.Provider value={stageMoveContext}>
        <DndContext
          sensors={sensors}
          accessibility={dndAccessibility}
          collisionDetection={(args) => {
            const pointerIntersections = pointerWithin(args)
            if (pointerIntersections.length > 0) {
              return pointerIntersections
            }

            return closestCenter(args)
          }}
          onDragStart={handleDragStart}
          onDragCancel={handleDragCancel}
          onDragEnd={handleDragEnd}
        >
          {/* Alto fijo (el que queda en pantalla): la barra horizontal queda siempre abajo, a la vista. */}
          <div className="flex min-h-0 flex-1 gap-6 overflow-x-auto pb-2 max-md:-mx-4 max-md:snap-x max-md:snap-mandatory max-md:scroll-px-4 max-md:gap-3 max-md:px-4 max-md:pb-1">
            {columns.map((column) => (
              <KanbanColumn
                key={column.id}
                column={column}
                onScheduleMeeting={setMeetingOpportunity}
                onDelete={deletion.canDelete ? requestDelete : undefined}
                onLoadMore={loadMore}
                loadingMore={loadingMoreColumnId === column.id}
              />
            ))}
          </div>
          <DragOverlay dropAnimation={null}>
            {activeOpportunity ? <OpportunityCard opportunity={activeOpportunity} isOverlay /> : null}
          </DragOverlay>
        </DndContext>
      </StageMoveContext.Provider>

      <Sheet
        open={movingOpportunity !== null}
        onOpenChange={(open) => {
          if (!open) setMovingOpportunity(null)
        }}
      >
        <SheetContent side="bottom" className="max-h-[85dvh] gap-0 overflow-y-auto rounded-t-2xl pb-[env(safe-area-inset-bottom)]">
          <SheetHeader className="pb-1">
            <SheetTitle className="text-base">Mover a etapa</SheetTitle>
            <SheetDescription className="truncate text-left text-xs">
              {movingOpportunity ? `${movingOpportunity.contact.name}: ${movingOpportunity.title}` : ""}
            </SheetDescription>
          </SheetHeader>
          <div className="flex flex-col px-2 pb-6">
            {movingOpportunity && stageMoveContext.stages.map((stage) => {
              const isCurrent = stage.id === movingOpportunity.pipeline_stage_id
              return (
                <button
                  key={stage.id}
                  type="button"
                  disabled={isCurrent}
                  aria-current={isCurrent ? "true" : undefined}
                  className="flex min-h-12 items-center gap-3 rounded-lg px-3 text-left text-sm transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-default disabled:hover:bg-transparent"
                  onClick={() => {
                    const { id } = movingOpportunity
                    setMovingOpportunity(null)
                    void moveOpportunity(id, stage.id)
                  }}
                >
                  <span
                    className="size-3 shrink-0 rounded-full"
                    style={{ backgroundColor: resolveColumnColor(stage.color) }}
                    aria-hidden="true"
                  />
                  <span className="flex-1 truncate font-medium">{stage.title}</span>
                  {isCurrent && (
                    <span className="flex items-center gap-1 text-xs text-muted-foreground">
                      <Check className="size-4" aria-hidden="true" />
                      Etapa actual
                    </span>
                  )}
                </button>
              )
            })}
          </div>
        </SheetContent>
      </Sheet>

      <OpportunityPanel
        opportunity={panelOpportunity}
        stages={stageMoveContext.stages}
        isMobile={isMobile}
        resolveStageColor={resolveColumnColor}
        onClose={() => setPanelOpportunityId(null)}
        onMoveStage={moveOpportunity}
        onSaveValue={canEditValue && panelOpportunity
          ? (value, currency, title) => saveValue(panelOpportunity, value, currency, title)
          : undefined}
        onOpenChat={(conversationId) => router.push(`/chats?chat=${conversationId}`)}
      />

      {saleValueDialog}
      {deletion.dialog}

      {meetingOpportunity && (
        <NewTaskModal
          key={meetingOpportunity.id}
          open
          onOpenChange={(open) => {
            if (!open) setMeetingOpportunity(null)
          }}
          onCreateTask={() => undefined}
          prefilledData={{
            type: "reunion",
            name: `Reunión con ${meetingOpportunity.contact.name}`,
            relationType: "pipeline",
            relationId: String(meetingOpportunity.id),
            relationLabel: meetingOpportunity.title || meetingOpportunity.contact.name,
            lockRelation: true,
            ...(meetingOpportunity.contact.email ? { meetingGuestEmail: meetingOpportunity.contact.email } : {}),
            ...(currentUser ? { assigneeId: String(currentUser.id) } : {}),
          }}
        />
      )}
    </div>
  )
}
