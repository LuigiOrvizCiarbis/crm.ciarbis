"use client"

import { Briefcase, Check, ChevronDown, Loader2, MoreHorizontal, Plus, Trash2 } from "lucide-react"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import type { PipelineStage } from "@/lib/api/pipeline"
import type { AiSuggestion } from "@/lib/api/lead-qualifier"
import { AiSuggestionChip } from "@/components/lead-qualifier/AiSuggestionChip"
import type { SettledReview } from "@/components/lead-qualifier/useSuggestionReview"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"

export type ChatOpportunity = {
  id: number
  title: string
  value: number | string | null
  pipeline_id: number
  pipeline_stage_id: number | null
  created_at?: string | null
  updated_at?: string | null
  status?: "open" | "won" | "lost" | "archived"
  pipeline?: { id: number; name: string; is_default?: boolean } | null
  pending_ai_suggestion?: AiSuggestion | null
}

const formatOpportunityValue = (value: ChatOpportunity["value"]) => {
  const amount = Number(value)
  return amount > 0 ? `$${new Intl.NumberFormat("es-AR").format(Math.round(amount))}` : null
}

const FALLBACK_STAGE_COLOR = "var(--muted-foreground)"

const normalize = (text: string) => text.normalize("NFD").replace(/[\u0300-\u036f]/g, "").trim().toLowerCase()

/**
 * Título propio de la oportunidad, o null si es el que arma el sistema
 * ("Oportunidad - {contacto}"): dentro del chat del contacto no dice nada.
 */
const customTitle = (title: string, contactName?: string) => {
  const rest = normalize(title).replace(/^oportunidad\s*[-–—:]?\s*/, "")
  if (!rest) return null
  if (contactName && rest === normalize(contactName)) return null
  return title.trim()
}

interface ChatOpportunityRailProps {
  opportunities: ChatOpportunity[]
  stagesByPipeline: Record<number, PipelineStage[]>
  pendingOpportunityId: number | null
  /** Para ocultar el título genérico "Oportunidad - {contacto}". */
  contactName?: string
  onMove: (opportunity: ChatOpportunity, stageId: number) => void
  onNew: () => void
  /** Ausente sin permiso para borrar. */
  onDelete?: (opportunity: ChatOpportunity) => void
  /** Ausente donde las sugerencias de la IA no se muestran (p. ej. el perfil del contacto). */
  onSuggestionSettled?: (opportunity: ChatOpportunity, result: SettledReview) => void
  /** El perfil del contacto apila las fichas en vez de desplazarlas en horizontal. */
  className?: string
}

/**
 * Riel de oportunidades del chat: una ficha por oportunidad con la pista de
 * etapas de su pipeline. Cada segmento de la pista es un botón que mueve la
 * oportunidad a esa etapa; el desplegable (˅) lista todas las etapas para
 * saltar directo a cualquiera, y "…" guarda el borrado.
 */
export function ChatOpportunityRail({
  opportunities,
  stagesByPipeline,
  pendingOpportunityId,
  contactName,
  onMove,
  onNew,
  onDelete,
  onSuggestionSettled,
  className,
}: ChatOpportunityRailProps) {
  const { t } = useTranslation()
  // Dos oportunidades del mismo embudo sin título propio ni monto se veían idénticas.
  const pipelineCounts = opportunities.reduce<Record<number, number>>((counts, item) => {
    counts[item.pipeline_id] = (counts[item.pipeline_id] ?? 0) + 1
    return counts
  }, {})

  return (
    <div
      className={cn("flex min-w-0 flex-1 snap-x items-stretch gap-1.5 overflow-x-auto [scrollbar-width:none]", className)}
      aria-label={t("chats.opportunitiesOfChat")}
      role="list"
    >
      {opportunities.map((opportunity) => (
        <OpportunityTicket
          key={opportunity.id}
          opportunity={opportunity}
          stages={stagesByPipeline[opportunity.pipeline_id] ?? []}
          pending={pendingOpportunityId === opportunity.id}
          contactName={contactName}
          showSince={pipelineCounts[opportunity.pipeline_id] > 1}
          onMove={(stageId) => onMove(opportunity, stageId)}
          onDelete={onDelete ? () => onDelete(opportunity) : undefined}
          onSuggestionSettled={onSuggestionSettled ? (result) => onSuggestionSettled(opportunity, result) : undefined}
        />
      ))}
      {/* Sólo ícono: el riel ya dice que son oportunidades. */}
      <button
        type="button"
        onClick={onNew}
        title={t("chats.newOpportunity")}
        aria-label={t("chats.newOpportunity")}
        className="flex w-8 shrink-0 snap-start items-center justify-center self-center rounded-lg py-2 text-muted-foreground outline-none transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
      >
        <Plus className="h-4 w-4" aria-hidden="true" />
      </button>
    </div>
  )
}

function OpportunityTicket({
  opportunity,
  stages,
  pending,
  contactName,
  showSince,
  onMove,
  onDelete,
  onSuggestionSettled,
}: {
  opportunity: ChatOpportunity
  stages: PipelineStage[]
  pending: boolean
  contactName?: string
  showSince: boolean
  onMove: (stageId: number) => void
  onDelete?: () => void
  onSuggestionSettled?: (result: SettledReview) => void
}) {
  const { t, language } = useTranslation()
  const currentIndex = stages.findIndex((stage) => stage.id === opportunity.pipeline_stage_id)
  const current = currentIndex >= 0 ? stages[currentIndex] : undefined
  const accent = current?.color ?? FALLBACK_STAGE_COLOR
  const value = formatOpportunityValue(opportunity.value)
  const title = customTitle(opportunity.title, contactName)
  const pipelineName = opportunity.pipeline?.name ?? opportunity.title
  const since = showSince && opportunity.created_at
    ? t("chats.opportunitySince", { date: new Date(opportunity.created_at).toLocaleDateString(language, { day: "numeric", month: "short" }) })
    : null
  const details = [title, value].filter(Boolean).join(" · ") || since
  const suggestion = onSuggestionSettled ? opportunity.pending_ai_suggestion : null

  return (
    <div
      role="listitem"
      className={cn(
        "relative flex h-9 shrink-0 snap-start items-center gap-2 overflow-hidden rounded-lg border border-border/70 pl-2.5 pr-0.5 transition-opacity",
        pending && "opacity-60",
      )}
    >
      {/* El pipeline encabeza la ficha; título propio, monto o fecha van al lado, más tenues. */}
      <span className="flex min-w-0 max-w-[220px] items-center gap-1.5 text-[13px] font-medium leading-none text-foreground" title={[opportunity.title, details].filter(Boolean).join(" · ")}>
        <Briefcase className="h-3 w-3 shrink-0 text-muted-foreground" aria-hidden="true" />
        <span className="truncate">{pipelineName}</span>
        {details && <span className="min-w-0 truncate text-[11px] font-normal tabular-nums text-muted-foreground">{details}</span>}
      </span>

      <div className="flex items-center gap-[3px]" role="group" aria-label={t("chats.opportunityStageLabel")}>
        {stages.map((stage, index) => {
          const reached = currentIndex >= 0 && index <= currentIndex
          const isCurrent = index === currentIndex
          const isSuggested = suggestion?.to_stage_id === stage.id
          return (
            <button
              key={stage.id}
              type="button"
              disabled={pending || isCurrent}
              onClick={() => onMove(stage.id)}
              title={stage.name}
              aria-label={t("chats.moveOpportunityTo", { stage: stage.name })}
              aria-current={isCurrent ? "step" : undefined}
              className="group/seg rounded-sm py-1.5 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-default"
            >
              <span
                className={cn(
                  "block h-1.5 w-3 rounded-full transition-[background-color,transform] duration-300 group-hover/seg:scale-y-150 group-disabled/seg:scale-y-100",
                  !reached && "bg-border group-hover/seg:bg-muted-foreground/50",
                  isCurrent && "w-5",
                  // La etapa que propone la IA se marca sin pintarla: todavía no se alcanzó.
                  isSuggested && "ring-1 ring-ai ring-offset-1 ring-offset-background",
                )}
                style={reached ? { backgroundColor: stage.color ?? FALLBACK_STAGE_COLOR } : undefined}
              />
            </button>
          )
        })}
      </div>

      {/* Etapa actual + desplegable con todas las etapas: un clic salta directo, con la misma API que la pista. */}
      <DropdownMenu modal={false}>
        <DropdownMenuTrigger asChild>
          <button
            type="button"
            disabled={pending || stages.length === 0}
            title={t("chats.opportunityStageLabel")}
            aria-label={`${t("chats.opportunityStageLabel")}: ${current?.name ?? t("chats.select")}`}
            className="flex h-7 min-w-0 max-w-[160px] items-center gap-1.5 rounded-md px-1.5 text-[12px] font-medium outline-none transition-colors hover:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none"
          >
            {pending ? (
              <Loader2 className="h-2.5 w-2.5 shrink-0 animate-spin" aria-hidden="true" />
            ) : (
              <span aria-hidden="true" className="size-2 shrink-0 rounded-full transition-colors duration-300" style={{ backgroundColor: accent }} />
            )}
            <span className="truncate text-foreground/90">{current?.name ?? t("chats.select")}</span>
            <ChevronDown className="h-3.5 w-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
          </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="start" className="w-56">
          <DropdownMenuLabel className="truncate text-xs font-medium text-muted-foreground">{pipelineName}</DropdownMenuLabel>
          {stages.map((stage) => {
            const isCurrent = stage.id === current?.id
            return (
              <DropdownMenuItem
                key={stage.id}
                onSelect={() => {
                  if (!isCurrent) onMove(stage.id)
                }}
                aria-current={isCurrent ? "step" : undefined}
                className={cn("gap-2", isCurrent && "font-medium")}
              >
                <span aria-hidden="true" className="size-2.5 shrink-0 rounded-full" style={{ backgroundColor: stage.color ?? FALLBACK_STAGE_COLOR }} />
                <span className="min-w-0 flex-1 truncate">{stage.name}</span>
                {isCurrent && <Check className="h-4 w-4 shrink-0 text-primary" aria-hidden="true" />}
              </DropdownMenuItem>
            )
          })}
        </DropdownMenuContent>
      </DropdownMenu>

      {suggestion && onSuggestionSettled && (
        <AiSuggestionChip
          suggestion={suggestion}
          currentStageName={current?.name}
          opportunity={{ contactName: contactName ?? pipelineName, value: opportunity.value }}
          onSettled={onSuggestionSettled}
          className="max-w-[8rem] shrink-0"
        />
      )}

      {onDelete && (
        <DropdownMenu modal={false}>
          <DropdownMenuTrigger asChild>
            <button
              type="button"
              disabled={pending}
              title={t("chats.moreActions")}
              aria-label={t("chats.moreActions")}
              className="flex h-7 w-6 shrink-0 items-center justify-center rounded-md text-muted-foreground outline-none transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:opacity-30"
            >
              <MoreHorizontal className="h-4 w-4" aria-hidden="true" />
            </button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            <DropdownMenuItem
              onSelect={onDelete}
              aria-label={t("pipeline.delete.actionFor", { name: contactName ?? pipelineName })}
              className="text-destructive focus:text-destructive"
            >
              <Trash2 className="mr-2 h-4 w-4" aria-hidden="true" />
              {t("pipeline.delete.action")}
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      )}
    </div>
  )
}
