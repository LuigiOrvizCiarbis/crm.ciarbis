"use client"

import { useState } from "react"
import { Check, ChevronDown, Loader2, MoreHorizontal, Package, Plus, Trash2 } from "lucide-react"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Popover, PopoverAnchor, PopoverContent } from "@/components/ui/popover"
import type { PipelineStage } from "@/lib/api/pipeline"
import type { AiSuggestion } from "@/lib/api/lead-qualifier"
import { AiSuggestionChip } from "@/components/lead-qualifier/AiSuggestionChip"
import type { SettledReview } from "@/components/lead-qualifier/useSuggestionReview"
import { OpportunityProductForm, type OpportunityProductValue } from "@/components/opportunities/OpportunityProductForm"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"

export type ChatOpportunity = {
  id: number
  title: string
  value: number | string | null
  /** Moneda del valor (AR$ por defecto). */
  currency?: "ARS" | "USD" | null
  pipeline_id: number
  pipeline_stage_id: number | null
  product_id?: number | null
  product_name?: string | null
  /** Cuándo entró a la etapa actual; null si nunca se movió (vale la fecha de alta). */
  stage_set_at?: string | null
  created_at?: string | null
  updated_at?: string | null
  status?: "open" | "won" | "lost" | "archived"
  pipeline?: { id: number; name: string; is_default?: boolean } | null
  pending_ai_suggestion?: AiSuggestion | null
}

const FALLBACK_STAGE_COLOR = "var(--muted-foreground)"

export const formatOpportunityValue = (value: ChatOpportunity["value"], currency?: ChatOpportunity["currency"]) => {
  const amount = Number(value)
  return amount > 0 ? `${currency === "USD" ? "US$" : "$"}${new Intl.NumberFormat("es-AR").format(Math.round(amount))}` : null
}

/** dd/mm/aa, como lo lee el equipo ("desde 17/12/26"). */
const formatShortDate = (iso: string) => {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return null
  const pad = (n: number) => String(n).padStart(2, "0")
  return `${pad(date.getDate())}/${pad(date.getMonth() + 1)}/${String(date.getFullYear()).slice(-2)}`
}

/** La que representa al chat: la abierta movida más recientemente; si no hay abiertas, la primera. */
export function primaryChatOpportunity(opportunities: ChatOpportunity[]): ChatOpportunity | undefined {
  const recency = (item: ChatOpportunity) => item.stage_set_at ?? item.updated_at ?? item.created_at ?? ""
  const open = opportunities.filter((item) => (item.status ?? "open") === "open")
  const pool = open.length > 0 ? open : opportunities
  return [...pool].sort((a, b) => recency(b).localeCompare(recency(a)))[0]
}

interface ChatOpportunityRailProps {
  opportunities: ChatOpportunity[]
  stagesByPipeline: Record<number, PipelineStage[]>
  pendingOpportunityId: number | null
  contactName?: string
  onMove: (opportunity: ChatOpportunity, stageId: number) => void
  onNew: () => void
  /** Ausente sin permiso para borrar. */
  onDelete?: (opportunity: ChatOpportunity) => void
  /** Ausente sin permiso para editar: el "…" no ofrece producto y precio. */
  onProductSaved?: (opportunity: ChatOpportunity, saved: OpportunityProductValue) => void
  /** Ausente donde las sugerencias de la IA no se muestran (p. ej. el perfil del contacto). */
  onSuggestionSettled?: (opportunity: ChatOpportunity, result: SettledReview) => void
  className?: string
}

/**
 * Control compacto de la oportunidad del chat, en dos renglones cortos:
 * a la izquierda la pista de etapas con el embudo debajo; a la derecha la
 * etapa actual (con desplegable para saltar a cualquiera) y desde cuándo está
 * ahí. El "…" guarda producto y precio, nueva oportunidad y borrar. Con varias
 * abiertas se ve una sola (la principal) y un chip "+N" para cambiar.
 */
export function ChatOpportunityRail({
  opportunities,
  stagesByPipeline,
  pendingOpportunityId,
  contactName,
  onMove,
  onNew,
  onDelete,
  onProductSaved,
  onSuggestionSettled,
  className,
}: ChatOpportunityRailProps) {
  const { t } = useTranslation()
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [productOpen, setProductOpen] = useState(false)

  const primary = primaryChatOpportunity(opportunities)
  const opportunity = opportunities.find((item) => item.id === selectedId) ?? primary
  if (!opportunity) return null

  const stages = stagesByPipeline[opportunity.pipeline_id] ?? []
  const pending = pendingOpportunityId === opportunity.id
  const currentIndex = stages.findIndex((stage) => stage.id === opportunity.pipeline_stage_id)
  const current = currentIndex >= 0 ? stages[currentIndex] : undefined
  const accent = current?.color ?? FALLBACK_STAGE_COLOR
  const pipelineName = opportunity.pipeline?.name ?? opportunity.title
  const price = formatOpportunityValue(opportunity.value, opportunity.currency)
  const productSummary = [opportunity.product_name, price].filter(Boolean).join(" · ")
  const sinceIso = opportunity.stage_set_at ?? opportunity.created_at ?? null
  const since = sinceIso ? formatShortDate(sinceIso) : null
  const suggestion = onSuggestionSettled ? opportunity.pending_ai_suggestion : null
  const others = opportunities.length - 1
  const stageName = current?.name ?? t("chats.select")

  return (
    <Popover open={productOpen} onOpenChange={setProductOpen}>
      <PopoverAnchor asChild>
        <div
          className={cn("flex min-w-0 items-center gap-1 rounded-lg border border-border/70 py-0.5 pl-2 pr-0.5", pending && "opacity-60", className)}
          role="group"
          aria-label={t("oppControl.label", { pipeline: pipelineName })}
          data-testid="chat-opportunity-control"
          data-opportunity-id={opportunity.id}
        >
          {/* Izquierda: pista de etapas y, debajo, el embudo (y producto · precio si se cargaron). */}
          <div className="flex min-w-0 shrink flex-col justify-center gap-0.5">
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
                    onClick={() => onMove(opportunity, stage.id)}
                    title={stage.name}
                    aria-label={t("chats.moveOpportunityTo", { stage: stage.name })}
                    aria-current={isCurrent ? "step" : undefined}
                    className="group/seg rounded-sm py-0.5 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-default"
                  >
                    <span
                      className={cn(
                        "block h-1.5 w-2.5 rounded-full transition-[background-color,transform] duration-300 group-hover/seg:scale-y-150 group-disabled/seg:scale-y-100",
                        !reached && "bg-border group-hover/seg:bg-muted-foreground/50",
                        isCurrent && "w-4",
                        isSuggested && "ring-1 ring-ai ring-offset-1 ring-offset-background",
                      )}
                      style={reached ? { backgroundColor: stage.color ?? FALLBACK_STAGE_COLOR } : undefined}
                    />
                  </button>
                )
              })}
            </div>
            {/* Un clic en el embudo abre producto y precio (si se puede editar). */}
            {onProductSaved ? (
              <button
                type="button"
                onClick={() => setProductOpen(true)}
                disabled={pending}
                title={t("oppControl.product.menu")}
                aria-label={`${t("oppControl.product.menu")}: ${[pipelineName, productSummary].filter(Boolean).join(" · ")}`}
                className="max-w-[13rem] truncate rounded-sm text-left text-[11px] leading-3 text-muted-foreground outline-none hover:text-foreground hover:underline hover:decoration-dotted hover:underline-offset-2 focus-visible:ring-[3px] focus-visible:ring-ring/50"
                data-testid="chat-opportunity-pipeline"
              >
                {pipelineName}
                {productSummary
                  ? <span className="tabular-nums text-foreground/70"> · {productSummary}</span>
                  : <span className="text-muted-foreground/70"> · {t("oppControl.product.add")}</span>}
              </button>
            ) : (
              <span
                className="max-w-[13rem] truncate text-[11px] leading-3 text-muted-foreground"
                title={[pipelineName, productSummary].filter(Boolean).join(" · ")}
                data-testid="chat-opportunity-pipeline"
              >
                {pipelineName}
                {productSummary && <span className="tabular-nums text-foreground/70"> · {productSummary}</span>}
              </span>
            )}
          </div>

          {/* Derecha: etapa actual con desplegable y, debajo, desde cuándo. */}
          <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
              <button
                type="button"
                disabled={pending || stages.length === 0}
                title={t("chats.opportunityStageLabel")}
                aria-label={`${t("chats.opportunityStageLabel")}: ${stageName}`}
                className="flex min-w-0 shrink-0 flex-col items-start justify-center rounded-md px-1.5 py-0.5 text-left outline-none transition-colors hover:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none"
              >
                <span className="flex max-w-[9.5rem] items-center gap-1 text-[12px] font-medium leading-4">
                  {pending ? (
                    <Loader2 className="size-2.5 shrink-0 animate-spin" aria-hidden="true" />
                  ) : (
                    <span aria-hidden="true" className="size-2 shrink-0 rounded-full" style={{ backgroundColor: accent }} />
                  )}
                  <span className="truncate text-foreground/90">{stageName}</span>
                  <ChevronDown className="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
                </span>
                {since && (
                  <span className="pl-3 text-[10.5px] leading-3 tabular-nums text-muted-foreground" data-testid="chat-opportunity-since">
                    {t("oppControl.since", { date: since })}
                  </span>
                )}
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
                      if (!isCurrent) onMove(opportunity, stage.id)
                    }}
                    aria-current={isCurrent ? "step" : undefined}
                    className={cn("gap-2", isCurrent && "font-medium")}
                  >
                    <span aria-hidden="true" className="size-2.5 shrink-0 rounded-full" style={{ backgroundColor: stage.color ?? FALLBACK_STAGE_COLOR }} />
                    <span className="min-w-0 flex-1 truncate">{stage.name}</span>
                    {isCurrent && <Check className="size-4 shrink-0 text-primary" aria-hidden="true" />}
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
              onSettled={(result) => onSuggestionSettled(opportunity, result)}
              className="max-w-[7rem] shrink-0"
            />
          )}

          {/* Varias oportunidades: una sola a la vista y un chip para cambiar. */}
          {others > 0 && (
            <DropdownMenu modal={false}>
              <DropdownMenuTrigger asChild>
                <button
                  type="button"
                  title={t("oppControl.switchHint")}
                  aria-label={t("oppControl.switch", { count: others })}
                  className="flex h-5 shrink-0 items-center rounded-full border border-border bg-muted/60 px-1.5 text-[11px] font-semibold tabular-nums text-muted-foreground outline-none transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
                >
                  +{others}
                </button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" className="w-72">
                <DropdownMenuLabel className="text-xs font-medium text-muted-foreground">{t("chats.opportunitiesOfChat")}</DropdownMenuLabel>
                {opportunities.map((item) => {
                  const itemStage = (stagesByPipeline[item.pipeline_id] ?? []).find((stage) => stage.id === item.pipeline_stage_id)
                  const itemPrice = formatOpportunityValue(item.value, item.currency)
                  const isShown = item.id === opportunity.id
                  return (
                    <DropdownMenuItem key={item.id} onSelect={() => setSelectedId(item.id)} className="items-start gap-2" aria-current={isShown ? "true" : undefined}>
                      <span aria-hidden="true" className="mt-1.5 size-2 shrink-0 rounded-full" style={{ backgroundColor: itemStage?.color ?? FALLBACK_STAGE_COLOR }} />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm">
                          {item.pipeline?.name ?? item.title} · {itemStage?.name ?? "—"}
                        </span>
                        {(item.product_name || itemPrice) && (
                          <span className="block truncate text-xs tabular-nums text-muted-foreground">
                            {[item.product_name, itemPrice].filter(Boolean).join(" · ")}
                          </span>
                        )}
                      </span>
                      {isShown && <Check className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden="true" />}
                    </DropdownMenuItem>
                  )
                })}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={onNew}>
                  <Plus className="mr-2 size-4" aria-hidden="true" />
                  {t("chats.newOpportunity")}
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          )}

          <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
              <button
                type="button"
                disabled={pending}
                title={t("oppControl.moreActions")}
                aria-label={t("oppControl.moreActions")}
                className="flex h-7 w-6 shrink-0 items-center justify-center rounded-md text-muted-foreground outline-none transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:opacity-30"
              >
                <MoreHorizontal className="size-4" aria-hidden="true" />
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-52">
              {onProductSaved && (
                <DropdownMenuItem onSelect={() => setProductOpen(true)}>
                  <Package className="mr-2 size-4" aria-hidden="true" />
                  {t("oppControl.product.menu")}
                </DropdownMenuItem>
              )}
              <DropdownMenuItem onSelect={onNew}>
                <Plus className="mr-2 size-4" aria-hidden="true" />
                {t("chats.newOpportunity")}
              </DropdownMenuItem>
              {onDelete && (
                <>
                  <DropdownMenuSeparator />
                  <DropdownMenuItem
                    onSelect={() => onDelete(opportunity)}
                    aria-label={t("pipeline.delete.actionFor", { name: contactName ?? pipelineName })}
                    className="text-destructive focus:text-destructive"
                  >
                    <Trash2 className="mr-2 size-4" aria-hidden="true" />
                    {t("pipeline.delete.action")}
                  </DropdownMenuItem>
                </>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      </PopoverAnchor>
      {onProductSaved && (
        <PopoverContent align="start" className="w-72" onOpenAutoFocus={(event) => event.preventDefault()}>
          {productOpen && (
            <OpportunityProductForm
              key={opportunity.id}
              opportunityId={opportunity.id}
              initial={{ product_id: opportunity.product_id ?? null, product_name: opportunity.product_name ?? null, value: opportunity.value, currency: opportunity.currency ?? null }}
              onSaved={(saved) => {
                onProductSaved(opportunity, saved)
                setProductOpen(false)
              }}
              onCancel={() => setProductOpen(false)}
            />
          )}
        </PopoverContent>
      )}
    </Popover>
  )
}
