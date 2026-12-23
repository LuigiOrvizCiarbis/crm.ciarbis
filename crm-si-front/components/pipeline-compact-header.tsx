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
import { formatCompactCurrency, formatCurrency, type CurrencyCode } from "@/lib/currency"
import { ContactOriginFilter } from "@/components/contacts/ContactOriginFilter"
import { niceRound, valueScale, ValueRangeSlider } from "@/components/opportunities/ValueRangeSlider"
import { cn } from "@/lib/utils"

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
  /** Moneda del valor estimado: AR$, US$ o "all" (Ambas, por defecto). */
  currency: "all" | "ARS" | "USD"
  /** Rango propio de cada moneda: AR$ y US$ no se comparan. Con "Ambas" se aplican los dos. */
  valueRanges: Record<CurrencyCode, ValueRangeFilter>
  period: PipelinePeriod
  /** Con `period = custom`: AAAA-MM-DD, ambos incluidos. */
  dateFrom: string
  dateTo: string
}

/** null = sin límite de ese lado. */
export interface ValueRangeFilter {
  min: number | null
  max: number | null
}

const OPEN_RANGE: ValueRangeFilter = { min: null, max: null }

/** Las monedas cuyo rango cuenta con la moneda elegida ("all" = Ambas). */
function currenciesInScope(currency: PipelineFilters["currency"]): CurrencyCode[] {
  return currency === "all" ? ["ARS", "USD"] : [currency]
}

function hasRange(range: ValueRangeFilter): boolean {
  return range.min !== null || range.max !== null
}

export const EMPTY_PIPELINE_FILTERS: PipelineFilters = {
  search: "",
  channelScope: null,
  channelIds: "",
  originScope: null,
  origins: [],
  assignee: "all",
  currency: "all",
  valueRanges: { ARS: OPEN_RANGE, USD: OPEN_RANGE },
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
    filters.currency !== "all" || currenciesInScope(filters.currency).some((code) => hasRange(filters.valueRanges[code])),
    filters.period !== "all",
  ].filter(Boolean).length
}

export function hasActiveFilters(filters: PipelineFilters): boolean {
  return filters.search.trim() !== "" || countActiveFilters(filters) > 0
}

/** Los filtros como parámetros de la API del tablero. */
export function toBoardFilters(filters: PipelineFilters, search: string): OpportunityBoardFilters {
  const custom = filters.period === "custom"
  const scope = currenciesInScope(filters.currency)
  const bound = (code: CurrencyCode, side: "min" | "max") => {
    const value = scope.includes(code) ? filters.valueRanges[code][side] : null
    return value === null ? "" : String(value)
  }
  return {
    search,
    channel_ids: filters.channelScope === null ? "" : filters.channelIds || "0",
    origin_types: filters.originScope?.types.join(",") ?? "",
    origin_channels: filters.originScope?.channel_ids.join(",") ?? "",
    origins: filters.origins.join(","),
    assignee: filters.assignee,
    currency: filters.currency,
    value_min_ars: bound("ARS", "min"),
    value_max_ars: bound("ARS", "max"),
    value_min_usd: bound("USD", "min"),
    value_max_usd: bound("USD", "max"),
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
  const options: { value: PipelineFilters["currency"]; label: string }[] = [
    { value: "ARS", label: "AR$" },
    { value: "USD", label: "US$" },
    { value: "all", label: t("pipeline.filters.currencyBoth") },
  ]

  return (
    <div>
      <p id={`${fieldId}-currency`} className="text-sm font-medium mb-2">{t("pipeline.filters.valueRange")}</p>
      <div role="radiogroup" aria-labelledby={`${fieldId}-currency`} className="grid grid-cols-3 gap-1 rounded-lg bg-muted p-1">
        {options.map((option) => (
          <button
            key={option.value}
            type="button"
            role="radio"
            aria-checked={currency === option.value}
            onClick={() => onFiltersChange({ ...filters, currency: option.value })}
            className={cn(
              "h-9 rounded-md text-sm font-medium transition-colors md:h-8",
              currency === option.value ? "bg-background text-foreground shadow-sm" : "text-muted-foreground hover:text-foreground",
            )}
          >
            {option.label}
          </button>
        ))}
      </div>
      {currenciesInScope(currency).map((code) => (
        <CurrencyValueRange
          key={code}
          code={code}
          showTitle={currency === "all"}
          range={bounds?.[code]}
          value={filters.valueRanges[code]}
          onChange={(next) => onFiltersChange({ ...filters, valueRanges: { ...filters.valueRanges, [code]: next } })}
          fieldId={`${fieldId}-${code}`}
        />
      ))}
    </div>
  )
}

/** Deslizador, atajos y mínimo/máximo de una moneda, con sus límites y promedio reales. */
function CurrencyValueRange({
  code,
  showTitle,
  range,
  value,
  onChange,
  fieldId,
}: {
  code: CurrencyCode
  showTitle: boolean
  range: ValueRange | undefined
  value: ValueRangeFilter
  onChange: (value: ValueRangeFilter) => void
  fieldId: string
}) {
  const { t } = useTranslation()
  const parse = (raw: string): number | null => {
    if (raw.trim() === "") return null
    const number = Number(raw)
    return Number.isFinite(number) && number >= 0 ? number : null
  }

  return (
    <section className={cn("mt-3", showTitle && "rounded-lg border border-border p-3")} aria-label={CURRENCY_LABEL[code]}>
      {showTitle && <p className="text-sm font-medium">{code === "ARS" ? "AR$ (pesos)" : "US$ (dólares)"}</p>}
      {range && range.count > 0 ? (
        <>
          <ValueRangeControls
            range={range}
            currency={code}
            low={value.min}
            high={value.max}
            onChange={(min, max) => onChange({ min, max })}
          />
          <div className="mt-2 grid grid-cols-2 gap-2">
            {(["min", "max"] as const).map((side) => (
              <div key={side} className="min-w-0 space-y-1">
                <label htmlFor={`${fieldId}-${side}`} className="text-xs text-muted-foreground">
                  {t(side === "min" ? "pipeline.filters.valueMin" : "pipeline.filters.valueMax")} ({CURRENCY_LABEL[code]})
                </label>
                <Input
                  id={`${fieldId}-${side}`}
                  type="number"
                  inputMode="decimal"
                  min={Math.floor(range.min)}
                  max={Math.ceil(range.max)}
                  step="any"
                  placeholder={String(Math.round(side === "min" ? range.min : range.max))}
                  value={value[side] ?? ""}
                  onChange={(event) => onChange({ ...value, [side]: parse(event.target.value) })}
                  className="h-10 min-w-0 tabular-nums text-base md:h-9 md:text-sm"
                />
              </div>
            ))}
          </div>
          <p className="mt-1.5 text-xs text-muted-foreground">
            {t("pipeline.filters.valueBoundsHint", {
              currency: CURRENCY_LABEL[code],
              min: formatCurrency(range.min, code),
              max: formatCurrency(range.max, code),
            })}
            {range.avg !== undefined && (
              <> · {t("pipeline.filters.valueAvgHint", { count: range.count, avg: formatCurrency(range.avg, code) })}</>
            )}
          </p>
        </>
      ) : (
        <p className="mt-1.5 text-xs text-muted-foreground">{t("pipeline.filters.valueNoData", { currency: CURRENCY_LABEL[code] })}</p>
      )}
    </section>
  )
}

type ValueRange = NonNullable<OpportunityValueBounds[keyof OpportunityValueBounds]>

/**
 * Deslizador de dos puntas sobre el rango real de la moneda (logarítmico si
 * los montos están muy dispersos) más atajos por cuartiles: cada tenant ve
 * tramos armados con sus propios presupuestos, no escalas fijas.
 */
function ValueRangeControls({
  range,
  currency,
  low,
  high,
  onChange,
}: {
  range: ValueRange
  currency: CurrencyCode
  low: number | null
  high: number | null
  onChange: (low: number | null, high: number | null) => void
}) {
  const { t } = useTranslation()
  const scale = valueScale(range.min, range.max)
  const short = (value: number) => formatCompactCurrency(value, currency)

  // Cortes redondeados y sin repetidos: con pocos montos los cuartiles coinciden.
  const cuts = Array.from(new Set((range.quantiles ?? []).map(niceRound)))
    .filter((cut) => cut > range.min && cut < range.max)
    .sort((a, b) => a - b)
  const shortcuts: { label: string; low: number | null; high: number | null }[] = []
  if (cuts.length > 0) {
    shortcuts.push({ label: t("pipeline.filters.valueShortcutUpTo", { value: short(cuts[0]) }), low: null, high: cuts[0] })
    cuts.slice(1).forEach((cut, index) => {
      shortcuts.push({
        label: t("pipeline.filters.valueShortcutBetween", { from: short(cuts[index]), to: short(cut) }),
        low: cuts[index],
        high: cut,
      })
    })
    shortcuts.push({ label: t("pipeline.filters.valueShortcutFrom", { value: short(cuts[cuts.length - 1]) }), low: cuts[cuts.length - 1], high: null })
  }

  return (
    <div className="mt-3 space-y-3">
      {range.max > range.min && (
        <ValueRangeSlider
          scale={scale}
          low={low}
          high={high}
          onChange={onChange}
          format={short}
          labelLow={t("pipeline.filters.valueMin")}
          labelHigh={t("pipeline.filters.valueMax")}
        />
      )}
      {scale.log && <p className="text-[11px] text-muted-foreground">{t("pipeline.filters.valueLogScale")}</p>}
      {shortcuts.length > 0 && (
        <div className="space-y-1.5">
          <p className="text-xs text-muted-foreground">{t("pipeline.filters.valueShortcuts")}</p>
          <div className="flex flex-wrap gap-1.5">
            {[{ label: t("pipeline.filters.valueShortcutAll"), low: null, high: null }, ...shortcuts].map((shortcut) => {
              const active = shortcut.low === low && shortcut.high === high
              return (
                <button
                  key={shortcut.label}
                  type="button"
                  aria-pressed={active}
                  onClick={() => onChange(shortcut.low, shortcut.high)}
                  className={cn(
                    "h-8 rounded-full border px-3 text-xs tabular-nums transition-colors",
                    active ? "border-primary bg-primary text-primary-foreground" : "bg-transparent hover:bg-muted",
                  )}
                >
                  {shortcut.label}
                </button>
              )
            })}
          </div>
        </div>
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
