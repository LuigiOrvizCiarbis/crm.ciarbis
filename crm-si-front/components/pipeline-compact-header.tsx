"use client"

import { useEffect, useId, useState, type ReactNode } from "react"
import { Filter, Plus, Search, Settings2, Users } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
  SheetTrigger,
} from "@/components/ui/sheet"
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog"
import { PipelineStagesManager } from "@/components/pipeline-stages-manager"
import { usePermission } from "@/hooks/usePermission"
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectSeparator,
  SelectValue,
} from "@/components/ui/select"
import { useTranslation } from "@/hooks/useTranslation"
import { useIsMobile } from "@/hooks/use-mobile"
import type { Pipeline } from "@/lib/api/pipeline"
import { getUsers, type SystemUser } from "@/lib/api/users"
import { HeaderButton, HeaderSearch, PageHeader } from "@/components/shell/PageHeader"
import { ChannelScopeMenu } from "@/components/chat/ChannelScopeMenu"
import { getChannels } from "@/lib/api/channels"
import type { Channel } from "@/data/types"
import { resolveScopeChannelIds, type ChannelScope } from "@/lib/chats/channel-scope"
import type { OpportunityBoardFilters, OpportunityValueBounds } from "@/lib/api/opportunities"
import { formatCurrency } from "@/lib/currency"
import { ContactOriginFilter } from "@/components/contacts/ContactOriginFilter"

/** Períodos del filtro de fecha (última actividad), en el orden del menú. */
export const PIPELINE_PERIODS = [
  "all", "today", "week", "last_week", "month", "last_month", "last_3_months", "last_6_months", "year", "last_year", "custom",
] as const

export type PipelinePeriod = (typeof PIPELINE_PERIODS)[number]

const PERIOD_LABEL_KEYS: Record<PipelinePeriod, string> = {
  all: "pipeline.filters.dateAll",
  today: "pipeline.filters.dateToday",
  week: "pipeline.filters.dateWeek",
  last_week: "pipeline.filters.dateLastWeek",
  month: "pipeline.filters.dateMonth",
  last_month: "pipeline.filters.dateLastMonth",
  last_3_months: "pipeline.filters.dateLast3Months",
  last_6_months: "pipeline.filters.dateLast6Months",
  year: "pipeline.filters.dateYear",
  last_year: "pipeline.filters.dateLastYear",
  custom: "pipeline.filters.dateCustom",
}

export interface PipelineFilters {
  search: string
  /** Canales como en Chats: null = todos; si no, tipos enteros y/o canales sueltos. */
  channelScope: ChannelScope
  /** Los ids que resuelve `channelScope` contra los canales visibles ("1,4"); "" = todos. */
  channelIds: string
  /** Origen del contacto (canal de su primer chat u origen manual); null y [] = todos. */
  originScope: ChannelScope
  origins: number[]
  /** Id del vendedor asignado, "none" (sin asignar) o "all". */
  assignee: string
  /** Moneda del valor estimado; el rango sólo se aplica con una moneda elegida. */
  currency: "all" | "ARS" | "USD"
  valueMin: number | null
  valueMax: number | null
  /** Período de la última actividad. */
  period: PipelinePeriod
  /** Con `period = custom`: AAAA-MM-DD, ambos incluidos. */
  dateFrom: string
  dateTo: string
}

export const EMPTY_PIPELINE_FILTERS: PipelineFilters = {
  search: "",
  channelScope: null,
  channelIds: "",
  originScope: null,
  origins: [],
  assignee: "all",
  currency: "all",
  valueMin: null,
  valueMax: null,
  period: "all",
  dateFrom: "",
  dateTo: "",
}

/** Filtros del panel activos (sin contar la búsqueda, que ya está a la vista). */
export function countActiveFilters(filters: PipelineFilters): number {
  return [
    filters.channelScope !== null,
    filters.originScope !== null || filters.origins.length > 0,
    filters.assignee !== "all",
    filters.currency !== "all",
    filters.period !== "all",
  ].filter(Boolean).length
}

export function hasActiveFilters(filters: PipelineFilters): boolean {
  return filters.search.trim() !== "" || countActiveFilters(filters) > 0
}

/** Los filtros como parámetros de la API del tablero. */
export function toBoardFilters(filters: PipelineFilters, search: string): OpportunityBoardFilters {
  const withCurrency = filters.currency !== "all"
  const custom = filters.period === "custom"
  return {
    search,
    channel_ids: filters.channelScope === null ? "" : filters.channelIds || "0",
    origin_types: filters.originScope?.types.join(",") ?? "",
    origin_channels: filters.originScope?.channel_ids.join(",") ?? "",
    origins: filters.origins.join(","),
    assignee: filters.assignee,
    currency: filters.currency,
    value_min: withCurrency && filters.valueMin !== null ? String(filters.valueMin) : "",
    value_max: withCurrency && filters.valueMax !== null ? String(filters.valueMax) : "",
    // "Personalizado" sin fechas todavía no filtra.
    period: custom && !filters.dateFrom && !filters.dateTo ? "all" : filters.period,
    date_from: custom ? filters.dateFrom : "",
    date_to: custom ? filters.dateTo : "",
  }
}

interface PipelineCompactHeaderProps {
  onNewOpportunity?: () => void
  filters: PipelineFilters
  onFiltersChange: (filters: PipelineFilters) => void
  onStagesChanged?: () => void
  pipelines: Pipeline[]
  selectedPipelineId: number
  onPipelineChange: (pipelineId: number) => void
  onNewPipeline?: () => void
  /** Gestor de etapas controlado desde afuera (p. ej. al crear un pipeline vacío). */
  stagesDialogOpen?: boolean
  onStagesDialogOpenChange?: (open: boolean) => void
  /** Botón de la cola de sugerencias de IA del embudo elegido. */
  aiSuggestions?: ReactNode
  /** Mínimo y máximo reales del valor en el embudo, por moneda (los trae el tablero). */
  valueBounds?: OpportunityValueBounds | null
}

const NEW_PIPELINE_VALUE = "__new__"

export function PipelineCompactHeader({
  onNewOpportunity,
  filters,
  onFiltersChange,
  onStagesChanged,
  pipelines,
  selectedPipelineId,
  onPipelineChange,
  onNewPipeline,
  stagesDialogOpen,
  onStagesDialogOpenChange,
  aiSuggestions,
  valueBounds,
}: PipelineCompactHeaderProps) {
  const { t } = useTranslation()
  const canManageStages = usePermission("pipeline_stages.manage")
  const qualifierEnabled = Boolean(pipelines.find((pipeline) => pipeline.id === selectedPipelineId)?.ai_qualifier_mode)
  const isMobile = useIsMobile()
  // Sin lista de usuarios (p. ej. sin permiso) no se ofrece el filtro por vendedor.
  const [salespeople, setSalespeople] = useState<SystemUser[]>([])
  const activeCount = countActiveFilters(filters)
  const fieldId = useId()
  // Canales visibles para el usuario (el backend ya los recorta por permiso), como en Chats.
  const [channels, setChannels] = useState<Channel[]>([])
  const [channelsStatus, setChannelsStatus] = useState<"loading" | "error" | "ready">("loading")
  const [channelsReloadKey, setChannelsReloadKey] = useState(0)

  useEffect(() => {
    let cancelled = false
    getChannels()
      .then((items) => {
        if (cancelled) return
        setChannels(items)
        setChannelsStatus("ready")
      })
      .catch(() => {
        if (!cancelled) setChannelsStatus("error")
      })
    return () => {
      cancelled = true
    }
  }, [channelsReloadKey])

  const setChannelScope = (scope: ChannelScope): void => {
    onFiltersChange({ ...filters, channelScope: scope, channelIds: (resolveScopeChannelIds(scope, channels) ?? []).join(",") })
  }

  useEffect(() => {
    let cancelled = false
    getUsers().then((users) => {
      if (!cancelled) setSalespeople([...users].sort((a, b) => a.name.localeCompare(b.name, "es")))
    })
    return () => {
      cancelled = true
    }
  }, [])

  const setFilter = <K extends keyof PipelineFilters>(key: K, value: PipelineFilters[K]): void => {
    onFiltersChange({ ...filters, [key]: value })
  }

  // Piezas compartidas entre la barra del teléfono y el header global (sólo se monta una de las dos).
  const renderPipelineSelect = (triggerClassName: string) => (
        <Select
          value={String(selectedPipelineId)}
          onValueChange={(value) => {
            // "Nuevo pipeline" es una acción, no una opción: no cambia la selección.
            if (value === NEW_PIPELINE_VALUE) onNewPipeline?.()
            else onPipelineChange(Number(value))
          }}
        >
          <SelectTrigger className={`${triggerClassName} [&>span]:min-w-0 [&>span]:whitespace-nowrap [&>span]:text-ellipsis`} aria-label="Embudo">
            <SelectValue placeholder="Elegir embudo" />
          </SelectTrigger>
          <SelectContent>
            {pipelines.map((pipeline) => <SelectItem key={pipeline.id} value={String(pipeline.id)}>{pipeline.name}</SelectItem>)}
            {canManageStages && onNewPipeline && (
              <>
                <SelectSeparator />
                <SelectItem value={NEW_PIPELINE_VALUE} className="text-muted-foreground focus:text-foreground">
                  <span className="flex items-center gap-2">
                    <Plus className="h-3.5 w-3.5" aria-hidden="true" />
                    {t("pipeline.create.newPipeline")}
                  </span>
                </SelectItem>
              </>
            )}
          </SelectContent>
        </Select>
  )

  // `inHeader`: botón del header global (texto desde lg, si no ícono con tooltip) y, arriba del
  // panel, las sugerencias de IA, que en el header no tienen lugar propio.
  const renderFiltersSheet = (triggerClassName: string, inHeader = false) => (
        <Sheet>
          <SheetTrigger asChild>
            <Button
              variant="outline"
              size="sm"
              className={triggerClassName}
              title={t("pipeline.moreFilters")}
            >
              <Filter className={inHeader ? "h-4 w-4 lg:mr-2" : "h-4 w-4 md:mr-2"} aria-hidden="true" />
              <span className={inHeader ? "sr-only lg:not-sr-only" : "sr-only md:not-sr-only"}>{t("pipeline.moreFilters")}</span>
              {activeCount > 0 && (
                <span className={inHeader
                  ? "absolute -right-1.5 -top-1.5 flex min-w-5 items-center justify-center rounded-full bg-primary px-1 text-xs font-medium tabular-nums text-primary-foreground lg:static lg:ml-2"
                  : "absolute -right-1.5 -top-1.5 flex min-w-5 items-center justify-center rounded-full bg-primary px-1 text-xs font-medium tabular-nums text-primary-foreground md:static md:ml-2"}>
                  <span aria-hidden="true">{activeCount}</span>
                  <span className="sr-only">{t("pipeline.filters.activeCount", { count: activeCount })}</span>
                </span>
              )}
            </Button>
          </SheetTrigger>
          <SheetContent
            side={isMobile ? "bottom" : "right"}
            className={isMobile ? "max-h-[85dvh] gap-0 overflow-y-auto rounded-t-2xl pb-[max(env(safe-area-inset-bottom),1.5rem)]" : undefined}
          >
            <SheetHeader>
              <SheetTitle>{t("pipeline.filters.advancedTitle")}</SheetTitle>
              <SheetDescription>{t("pipeline.filters.advancedDesc")}</SheetDescription>
            </SheetHeader>
            <div className="mt-6 space-y-4 px-4 max-md:mt-2">
              {inHeader && aiSuggestions && <div className="flex flex-wrap items-center gap-2">{aiSuggestions}</div>}
              <div className="space-y-4">
                <div>
                  <p className="text-sm font-medium mb-2">{t("pipeline.filters.channels")}</p>
                  <div id="pipeline-filter-channel" className="[&>button]:w-full [&>button]:max-w-none">
                    <ChannelScopeMenu
                      channels={channels}
                      scope={filters.channelScope}
                      onChange={setChannelScope}
                      loading={channelsStatus === "loading"}
                      loadFailed={channelsStatus === "error"}
                      onRetry={() => {
                        setChannelsStatus("loading")
                        setChannelsReloadKey((key) => key + 1)
                      }}
                      variant="bar"
                      canManage={false}
                    />
                  </div>
                </div>
                <div>
                  <p className="text-sm font-medium mb-2">{t("contactsPage.table.origin")}</p>
                  <ContactOriginFilter
                    className="[&>button]:w-full [&>button]:max-w-none"
                    scope={filters.originScope}
                    origins={filters.origins}
                    onChange={({ originScope, origins }) => onFiltersChange({ ...filters, originScope, origins })}
                  />
                </div>
                {salespeople.length > 0 && (
                  <div>
                    <label htmlFor="pipeline-filter-salesperson" className="text-sm font-medium mb-2 block">{t("pipeline.filters.salesperson")}</label>
                    <Select value={filters.assignee} onValueChange={(value) => setFilter("assignee", value)}>
                      <SelectTrigger id="pipeline-filter-salesperson" className="text-base md:text-sm">
                        <SelectValue placeholder={t("pipeline.filters.salesperson")} />
                      </SelectTrigger>
                      <SelectContent>
                        <SalespersonOptions salespeople={salespeople} />
                      </SelectContent>
                    </Select>
                  </div>
                )}
              </div>
              <ValueFilter filters={filters} onFiltersChange={onFiltersChange} bounds={valueBounds ?? null} fieldId={fieldId} />
              <div>
                <label htmlFor="pipeline-filter-date" className="text-sm font-medium mb-2 block">{t("pipeline.filters.date")}</label>
                <Select value={filters.period} onValueChange={(value) => setFilter("period", value as PipelinePeriod)}>
                  <SelectTrigger id="pipeline-filter-date" className="text-base md:text-sm">
                    <SelectValue placeholder={t("pipeline.filters.datePeriod")} />
                  </SelectTrigger>
                  <SelectContent>
                    {PIPELINE_PERIODS.map((period) => (
                      <SelectItem key={period} value={period}>{t(PERIOD_LABEL_KEYS[period])}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {filters.period === "custom" && (
                  <div className="mt-2 grid grid-cols-2 gap-2">
                    <div className="min-w-0 space-y-1">
                      <label htmlFor={`${fieldId}-from`} className="text-xs text-muted-foreground">{t("pipeline.filters.dateFrom")}</label>
                      <Input
                        id={`${fieldId}-from`}
                        type="date"
                        value={filters.dateFrom}
                        max={filters.dateTo || undefined}
                        onChange={(event) => setFilter("dateFrom", event.target.value)}
                        className="h-10 min-w-0 text-base md:h-9 md:text-sm"
                      />
                    </div>
                    <div className="min-w-0 space-y-1">
                      <label htmlFor={`${fieldId}-to`} className="text-xs text-muted-foreground">{t("pipeline.filters.dateTo")}</label>
                      <Input
                        id={`${fieldId}-to`}
                        type="date"
                        value={filters.dateTo}
                        min={filters.dateFrom || undefined}
                        onChange={(event) => setFilter("dateTo", event.target.value)}
                        className="h-10 min-w-0 text-base md:h-9 md:text-sm"
                      />
                    </div>
                  </div>
                )}
              </div>
              <Button
                variant="outline"
                className="w-full"
                disabled={!hasActiveFilters(filters)}
                onClick={() => onFiltersChange(EMPTY_PIPELINE_FILTERS)}
              >
                {t("pipeline.filters.clear")}
              </Button>
            </div>
          </SheetContent>
        </Sheet>
  )

  const renderStagesDialog = (triggerClassName: string, inHeader = false) => canManageStages && (

          <Dialog open={stagesDialogOpen} onOpenChange={onStagesDialogOpenChange}>
            <DialogTrigger asChild>
              <Button
                variant="outline"
                size="sm"
                className={triggerClassName}
                title={t("pipeline.stages.manage")}
              >
                <Settings2 className={inHeader ? "h-4 w-4 lg:mr-2" : "h-4 w-4 2xl:mr-2"} aria-hidden="true" />
                <span className={inHeader ? "sr-only lg:not-sr-only" : "sr-only 2xl:not-sr-only"}>{t("pipeline.stages.manage")}</span>
              </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-lg">
              <DialogHeader>
                <DialogTitle>{t("pipeline.stages.manage")}</DialogTitle>
                <DialogDescription>{t("pipeline.stages.manageDesc")}</DialogDescription>
              </DialogHeader>
              <PipelineStagesManager pipelineId={selectedPipelineId} qualifierEnabled={qualifierEnabled} onStagesChanged={onStagesChanged} />
            </DialogContent>
          </Dialog>
  )

  // Teléfono: la barra de siempre (no hay header global).
  const mobileBar = (
    // Hasta xl: dos filas (título + acciones; pipeline, búsqueda y filtros).
    // Desde xl vuelve a ser una sola fila de 75px, con el orden del DOM.
    <header className="sticky top-0 z-40 flex flex-wrap items-center gap-x-2 gap-y-1 px-4 py-3 md:gap-x-4 md:px-6 lg:px-8 xl:h-[75px] xl:flex-nowrap xl:gap-4 xl:py-0 bg-background/95 backdrop-blur supports-[backdrop-filter]:bg-background/60 border-b border-border">
      <div className="contents xl:flex xl:items-center xl:gap-2 xl:min-w-fit">
        <h1 className="order-1 min-w-0 flex-1 truncate text-base font-semibold tracking-tight md:text-xl xl:order-none xl:flex-none xl:overflow-visible">
          {t("pipeline.title")}
        </h1>
        {renderPipelineSelect("order-3 h-10 min-w-0 flex-1 text-left text-base md:text-sm xl:order-none xl:h-9 xl:w-[170px] xl:flex-none")}
      </div>

      <div className="order-3 min-w-0 flex-1 xl:order-none xl:max-w-md">
        <div className="relative">
          <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" aria-hidden="true" />
          <Input
            placeholder={t("pipeline.searchPlaceholder")}
            aria-label={t("pipeline.searchPlaceholder")}
            value={filters.search}
            onChange={(e) => setFilter("search", e.target.value)}
            className="pl-9 h-10 xl:h-9"
          />
        </div>
      </div>

      <div className="order-3 flex items-center gap-2 xl:order-none">
        {/* Vendedor sólo entra en línea con pantalla ancha; si no, vive en el panel de filtros (los canales, siempre ahí). */}
        {salespeople.length > 0 && (
          <Select value={filters.assignee} onValueChange={(value) => setFilter("assignee", value)}>
            <SelectTrigger className="hidden h-9 w-[140px] 2xl:flex" aria-label={t("pipeline.filters.salesperson")}>
              <Users className="h-4 w-4 mr-2" aria-hidden="true" />
              <SelectValue placeholder={t("pipeline.filters.salesperson")} />
            </SelectTrigger>
            <SelectContent>
              <SalespersonOptions salespeople={salespeople} />
            </SelectContent>
          </Select>
        )}

        {renderFiltersSheet("relative size-10 bg-transparent md:w-auto xl:h-9")}
      </div>

      <div className="order-2 flex items-center gap-2 xl:order-none xl:ml-auto">
        {aiSuggestions}
        {renderStagesDialog("size-10 bg-transparent xl:size-9 2xl:w-auto")}
        <Button onClick={onNewOpportunity} size="sm" className="h-10 xl:h-9" aria-label={t("pipeline.newOpportunity")}>
          <Plus className="h-4 w-4 md:mr-2" aria-hidden="true" />
          <span className="md:hidden">{t("pipeline.newOpportunityShort")}</span>
          <span className="max-md:hidden">{t("pipeline.newOpportunity")}</span>
        </Button>
      </div>
      {/* Corte de línea: en pantallas angostas pasa pipeline, búsqueda y filtros a la segunda fila. */}
      <div aria-hidden="true" className="order-2 h-0 basis-full xl:hidden" />
    </header>
  )

  // Tablet y desktop: dentro del header global y nada más:
  // Embudo de ventas | embudo | Buscar leads... | Más filtros | Gestionar etapas | + Nueva oportunidad.
  // Canal, vendedor y las sugerencias de IA quedan en "Más filtros". En tablet, los botones van en ícono.
  return (
    <PageHeader
      title={t("pipeline.title")}
      afterTitle={renderPipelineSelect("h-8 w-[150px] min-w-0 shrink text-left text-sm max-lg:w-[120px]")}
      search={<HeaderSearch value={filters.search} onChange={(value) => setFilter("search", value)} placeholder={t("pipeline.searchPlaceholder")} />}
      controls={renderFiltersSheet("relative h-8 bg-transparent max-lg:w-8 max-lg:px-0", true)}
      actions={
        <>
          {renderStagesDialog("h-8 bg-transparent max-lg:w-8 max-lg:px-0", true)}
          <HeaderButton icon={Plus} label={t("pipeline.newOpportunity")} variant="default" onClick={onNewOpportunity} />
        </>
      }
      mobile={mobileBar}
    />
  )
}

const CURRENCY_LABEL = { ARS: "AR$", USD: "US$" } as const

/**
 * Valor estimado: primero la moneda (AR$ y US$ no se comparan) y después un
 * rango libre, con los mínimos y máximos reales del embudo como referencia.
 */
function ValueFilter({
  filters,
  onFiltersChange,
  bounds,
  fieldId,
}: {
  filters: PipelineFilters
  onFiltersChange: (filters: PipelineFilters) => void
  bounds: OpportunityValueBounds | null
  fieldId: string
}) {
  const { t } = useTranslation()
  const currency = filters.currency
  const range = currency !== "all" ? bounds?.[currency] : undefined
  const parse = (raw: string): number | null => {
    if (raw.trim() === "") return null
    const value = Number(raw)
    return Number.isFinite(value) && value >= 0 ? value : null
  }

  return (
    <div>
      <label htmlFor={`${fieldId}-currency`} className="text-sm font-medium mb-2 block">{t("pipeline.filters.valueRange")}</label>
      <Select
        value={currency}
        // Cambiar de moneda vacía el rango: los montos de una no valen para la otra.
        onValueChange={(value) => onFiltersChange({ ...filters, currency: value as PipelineFilters["currency"], valueMin: null, valueMax: null })}
      >
        <SelectTrigger id={`${fieldId}-currency`} className="text-base md:text-sm" aria-label={t("pipeline.filters.currency")}>
          <SelectValue placeholder={t("pipeline.filters.currency")} />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value="all">{t("pipeline.filters.currencyAll")}</SelectItem>
          <SelectItem value="ARS">AR$ (pesos)</SelectItem>
          <SelectItem value="USD">US$ (dólares)</SelectItem>
        </SelectContent>
      </Select>
      {currency === "all" ? (
        <p className="mt-1.5 text-xs text-muted-foreground">{t("pipeline.filters.valuePickCurrency")}</p>
      ) : range && range.count > 0 ? (
        <>
          <div className="mt-2 grid grid-cols-2 gap-2">
            {(["valueMin", "valueMax"] as const).map((key) => (
              <div key={key} className="min-w-0 space-y-1">
                <label htmlFor={`${fieldId}-${key}`} className="text-xs text-muted-foreground">
                  {t(key === "valueMin" ? "pipeline.filters.valueMin" : "pipeline.filters.valueMax")} ({CURRENCY_LABEL[currency]})
                </label>
                <Input
                  id={`${fieldId}-${key}`}
                  type="number"
                  inputMode="decimal"
                  min={Math.floor(range.min)}
                  max={Math.ceil(range.max)}
                  step="any"
                  placeholder={String(Math.round(key === "valueMin" ? range.min : range.max))}
                  value={filters[key] ?? ""}
                  onChange={(event) => onFiltersChange({ ...filters, [key]: parse(event.target.value) })}
                  className="h-10 min-w-0 tabular-nums text-base md:h-9 md:text-sm"
                />
              </div>
            ))}
          </div>
          <p className="mt-1.5 text-xs text-muted-foreground">
            {t("pipeline.filters.valueBoundsHint", {
              currency: CURRENCY_LABEL[currency],
              min: formatCurrency(range.min, currency),
              max: formatCurrency(range.max, currency),
            })}
          </p>
        </>
      ) : (
        <p className="mt-1.5 text-xs text-muted-foreground">{t("pipeline.filters.valueNoData", { currency: CURRENCY_LABEL[currency] })}</p>
      )}
    </div>
  )
}

function SalespersonOptions({ salespeople }: { salespeople: SystemUser[] }) {
  const { t } = useTranslation()
  return (
    <>
      <SelectItem value="all">{t("pipeline.filters.allSalespeople")}</SelectItem>
      <SelectItem value="none">{t("pipeline.filters.unassigned")}</SelectItem>
      {salespeople.map((user) => (
        <SelectItem key={user.id} value={String(user.id)}>{user.name}</SelectItem>
      ))}
    </>
  )
}
