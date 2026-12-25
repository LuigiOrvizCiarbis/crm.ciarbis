"use client"

import { useEffect, useState } from "react"
import { differenceInCalendarDays, format, parseISO } from "date-fns"
import { PanelSection } from "@/components/dashboard/PanelSection"
import { Button } from "@/components/ui/button"
import { DataTable, type DataTableColumn } from "@/components/ui/data-table"
import { Skeleton } from "@/components/ui/skeleton"
import { StatStrip } from "@/components/ui/stat-strip"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { useTranslation } from "@/hooks/useTranslation"
import {
  getDashboardSellers,
  type DashboardFilters,
  type DashboardPeriodo,
  type DashboardSellerBucket,
  type DashboardSellerRow,
  type DashboardSellers,
  type SellerGranularity,
} from "@/lib/api/dashboard"

const GRANULARITIES: { value: SellerGranularity; labelKey: string }[] = [
  { value: "dia", labelKey: "dashboard.sellers.day" },
  { value: "semana", labelKey: "dashboard.sellers.week" },
  { value: "quincena", labelKey: "dashboard.sellers.fortnight" },
  { value: "mes", labelKey: "dashboard.sellers.month" },
]

type ContactKind = "replied" | "initiated"

/** Switch de la tabla por período: quién inició el contacto (SellerReport::kindOf). */
const CONTACT_KINDS: { value: ContactKind; labelKey: string; hintKey: string }[] = [
  { value: "replied", labelKey: "dashboard.sellers.kindReplied", hintKey: "dashboard.sellers.repliedHint" },
  { value: "initiated", labelKey: "dashboard.sellers.kindInitiated", hintKey: "dashboard.sellers.initiatedHint" },
]

/** Igual que SellerReport::MAX_DAY_BUCKETS: con más días el backend agrupa por semana. */
const MAX_DAY_BUCKETS = 62

/** Agrupación que mejor se lee para cada período: pocas columnas sin perder detalle. */
function defaultGranularity(periodo: DashboardPeriodo | undefined): SellerGranularity {
  if (periodo === "este-trimestre" || periodo === "ultimos-3-meses" || periodo === "ultimos-6-meses") return "semana"
  if (periodo === "este-ano" || periodo === "ano-pasado" || periodo === "historico") return "mes"
  return "dia"
}

const monthYear = new Intl.DateTimeFormat("es-AR", { month: "short", year: "numeric" })

/**
 * Fechas en hora local: las claves son días calendario, no instantes.
 * dd/MM con date-fns: Intl con es-AR no rellena el día ("1/12").
 */
function formatBucket(bucket: DashboardSellerBucket, granularity: SellerGranularity): string {
  const start = parseISO(bucket.start)
  if (granularity === "dia") return format(start, "dd/MM")
  if (granularity === "mes") return monthYear.format(start)
  return `${format(start, "dd/MM")}–${format(parseISO(bucket.end), "dd/MM")}`
}

const count = (value: number) => value.toLocaleString("es-AR")
const percent = (value: number) => `${value.toLocaleString("es-AR", { maximumFractionDigits: 1 })}%`

export function SellerPerformance({ filters }: { filters: DashboardFilters }) {
  const { t } = useTranslation()
  const [granularity, setGranularity] = useState<SellerGranularity>(() => defaultGranularity(filters.periodo))
  const [granularityPeriodo, setGranularityPeriodo] = useState(filters.periodo)
  // Al cambiar el período vuelve a la agrupación sugerida, en el mismo render que el filtro nuevo
  // para no pedir dos veces.
  if (granularityPeriodo !== filters.periodo) {
    setGranularityPeriodo(filters.periodo)
    setGranularity(defaultGranularity(filters.periodo))
  }
  const [data, setData] = useState<DashboardSellers | null>(null)
  const [loading, setLoading] = useState(false)
  const [failed, setFailed] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [contactKind, setContactKind] = useState<ContactKind>("replied")

  useEffect(() => {
    let cancelled = false
    setLoading(true)
    setFailed(false)
    getDashboardSellers(filters, granularity)
      .then((result) => { if (!cancelled) setData(result) })
      .catch(() => { if (!cancelled) setFailed(true) })
      .finally(() => { if (!cancelled) setLoading(false) })
    return () => {
      cancelled = true
    }
  }, [filters, granularity, reloadKey])

  const sellerName = (row: DashboardSellerRow) => row.name ?? t("dashboard.sellers.unknownUser")
  const numeric = "tabular-nums"

  const renderBody = () => {
    if (failed) {
      return (
        <div role="alert" className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
          {t("dashboard.errors.sellersFailed")}
          <Button variant="outline" size="sm" onClick={() => setReloadKey((key) => key + 1)}>
            {t("dashboard.errors.retry")}
          </Button>
        </div>
      )
    }
    if (!data) {
      return (
        <div className="space-y-3">
          {[0, 1, 2].map((row) => <Skeleton key={row} className="h-6 w-full" />)}
        </div>
      )
    }
    if (data.sellers.length === 0) return <p className="text-sm text-muted-foreground">{t("dashboard.sellers.empty")}</p>

    const { stages, buckets, sellers, totals } = data
    // Durante el pedido muestra lo elegido; después, la agrupación que aplicó el backend.
    const shownGranularity = loading ? granularity : data.granularity
    const selected = sellers.find((row) => row.user_id === selectedId) ?? sellers[0]
    const selectedName = sellerName(selected)
    const multiplePipelines = new Set(stages.map((stage) => stage.pipeline_id)).size > 1

    const rankingColumns: DataTableColumn<DashboardSellerRow>[] = [
      { id: "rank", header: t("dashboard.sellers.rank"), className: numeric, cell: (row) => row.rank },
      { id: "seller", header: t("dashboard.sellers.seller"), rowHeader: true, cell: sellerName },
      { id: "attended", header: t("dashboard.sellers.attended"), align: "right", className: numeric, cell: (row) => count(row.attended) },
      { id: "won", header: t("dashboard.sellers.won"), align: "right", className: numeric, cell: (row) => count(row.won) },
      { id: "lost", header: t("dashboard.sellers.lost"), align: "right", className: numeric, cell: (row) => count(row.lost) },
      { id: "effectiveness", header: t("dashboard.sellers.effectiveness"), align: "right", className: numeric, cell: (row) => percent(row.effectiveness) },
    ]

    const series = (row: DashboardSellerRow) => (contactKind === "initiated" ? row.initiated : row.replied) ?? []
    const seriesTotal = (row: DashboardSellerRow) => (contactKind === "initiated" ? row.initiated_total : row.replied_total) ?? 0
    const respondedColumns: DataTableColumn<DashboardSellerRow>[] = [
      { id: "seller", header: t("dashboard.sellers.seller"), rowHeader: true, cell: sellerName },
      ...buckets.map((bucket, index): DataTableColumn<DashboardSellerRow> => ({
        id: `bucket-${bucket.key}`,
        header: formatBucket(bucket, data.granularity),
        align: "right",
        className: numeric,
        cell: (row) => count(series(row)[index] ?? 0),
      })),
      { id: "total", header: t("dashboard.sellers.total"), align: "right", className: numeric, cell: (row) => count(seriesTotal(row)) },
    ]
    // Sólo quien tiene algo de lo elegido; el más activo primero.
    const byKind = sellers.filter((row) => seriesTotal(row) > 0).sort((a, b) => seriesTotal(b) - seriesTotal(a))
    // Días calendario del rango según el backend (claves yyyy-MM-dd, sin zona horaria).
    const rangeDays = differenceInCalendarDays(parseISO(buckets[buckets.length - 1].end), parseISO(buckets[0].start)) + 1
    const dayUnavailable = rangeDays > MAX_DAY_BUCKETS

    const funnelRows = stages.map((stage, index) => ({
      stage,
      count: selected.funnel[index]?.count ?? 0,
      percent: selected.funnel[index]?.percent ?? 0,
      firstOfPipeline: index === 0 || stages[index - 1].pipeline_id !== stage.pipeline_id,
    }))
    const withoutStagePercent = selected.attended > 0 ? Math.round((selected.without_stage / selected.attended) * 1000) / 10 : 0

    return (
      <div className="space-y-6">
        <StatStrip
          stats={[
            { label: t("dashboard.sellers.teamAttended"), value: count(totals.attended) },
            { label: t("dashboard.sellers.teamWon"), value: count(totals.won) },
            { label: t("dashboard.sellers.teamEffectiveness"), value: percent(totals.effectiveness) },
          ]}
        />

        <div className="grid gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
          <DataTable
            className="-mx-3"
            variant="plain"
            density="compact"
            minTableWidth="32rem"
            columns={rankingColumns}
            data={sellers}
            getRowId={(row) => String(row.user_id)}
            getRowLabel={sellerName}
            onRowClick={(row) => setSelectedId(row.user_id)}
            activeRowId={String(selected.user_id)}
          />

          <div>
            <h3 className="text-sm font-medium">{t("dashboard.sellers.funnelTitle", { name: selectedName })}</h3>
            <p className="mt-1 text-xs text-muted-foreground">{t("dashboard.sellers.funnelHint")}</p>
            <figure className="mt-4">
              <ul
                role="img"
                aria-label={t("dashboard.sellers.funnelLabel", { name: selectedName, attended: selected.attended })}
                className="space-y-3"
              >
                <li>
                  <FunnelBar label={t("dashboard.sellers.attended")} count={selected.attended} percent={100} barClass="bg-chart-2" />
                </li>
                {funnelRows.map((row) => (
                  <li key={row.stage.id}>
                    {multiplePipelines && row.firstOfPipeline && (
                      <p className="mb-2 text-xs text-muted-foreground">{row.stage.pipeline_name}</p>
                    )}
                    <FunnelBar
                      label={row.stage.name}
                      count={row.count}
                      percent={row.percent}
                      barClass={row.stage.outcome === "won" ? "bg-chart-3" : row.stage.outcome === "lost" ? "bg-chart-4" : "bg-chart-2"}
                    />
                  </li>
                ))}
                {selected.without_stage > 0 && (
                  <li>
                    <FunnelBar label={t("dashboard.sellers.withoutStage")} count={selected.without_stage} percent={withoutStagePercent} barClass="bg-chart-2" />
                  </li>
                )}
              </ul>
              <table className="sr-only">
                <thead>
                  <tr>
                    <th scope="col">{t("dashboard.sellers.funnelTitle", { name: selectedName })}</th>
                    <th scope="col">{t("dashboard.sellers.attended")}</th>
                    <th scope="col">%</th>
                  </tr>
                </thead>
                <tbody>
                  <tr>
                    <td>{t("dashboard.sellers.attended")}</td>
                    <td>{selected.attended}</td>
                    <td>{percent(100)}</td>
                  </tr>
                  {funnelRows.map((row) => (
                    <tr key={row.stage.id}>
                      <td>{multiplePipelines ? `${row.stage.pipeline_name} · ${row.stage.name}` : row.stage.name}</td>
                      <td>{row.count}</td>
                      <td>{percent(row.percent)}</td>
                    </tr>
                  ))}
                  {selected.without_stage > 0 && (
                    <tr>
                      <td>{t("dashboard.sellers.withoutStage")}</td>
                      <td>{selected.without_stage}</td>
                      <td>{percent(withoutStagePercent)}</td>
                    </tr>
                  )}
                </tbody>
              </table>
            </figure>
          </div>
        </div>

        <div>
          <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap items-center gap-2">
              <h3 className="text-sm font-medium">{t(contactKind === "initiated" ? "dashboard.sellers.initiated" : "dashboard.sellers.responded")}</h3>
              <ToggleGroup
                type="single"
                variant="outline"
                size="sm"
                value={contactKind}
                onValueChange={(value) => value && setContactKind(value as ContactKind)}
                aria-label={t("dashboard.sellers.kindLabel")}
              >
                {CONTACT_KINDS.map(({ value, labelKey, hintKey }) => (
                  <Tooltip key={value}>
                    <TooltipTrigger asChild>
                      <ToggleGroupItem value={value} className="px-3">
                        {t(labelKey)}
                      </ToggleGroupItem>
                    </TooltipTrigger>
                    <TooltipContent side="top" className="max-w-xs text-pretty">{t(hintKey)}</TooltipContent>
                  </Tooltip>
                ))}
              </ToggleGroup>
            </div>
            <ToggleGroup
              type="single"
              variant="outline"
              size="sm"
              value={shownGranularity}
              onValueChange={(value) => value && setGranularity(value as SellerGranularity)}
              aria-label={t("dashboard.sellers.granularity")}
            >
              {GRANULARITIES.map(({ value, labelKey }) => (
                <ToggleGroupItem
                  key={value}
                  value={value}
                  className="px-3"
                  disabled={value === "dia" && dayUnavailable}
                  title={value === "dia" && dayUnavailable ? t("dashboard.sellers.dayUnavailable", { days: MAX_DAY_BUCKETS }) : undefined}
                >
                  {t(labelKey)}
                </ToggleGroupItem>
              ))}
            </ToggleGroup>
          </div>
          <DataTable
            className="-mx-3"
            variant="plain"
            density="compact"
            minTableWidth={`${14 + buckets.length * 5}rem`}
            columns={respondedColumns}
            data={byKind}
            getRowId={(row) => String(row.user_id)}
            getRowLabel={sellerName}
            emptyLabel={t(contactKind === "initiated" ? "dashboard.sellers.initiatedEmpty" : "dashboard.sellers.repliedEmpty")}
          />
          <p className="mt-2 max-w-[80ch] text-xs text-muted-foreground">
            {t(contactKind === "initiated" ? "dashboard.sellers.initiatedHint" : "dashboard.sellers.repliedHint")}{" "}
            {t("dashboard.sellers.respondedHint")}
          </p>
        </div>
      </div>
    )
  }

  return (
    <PanelSection
      id="panel-sellers"
      title={t("dashboard.sellers.title")}
      description={t("dashboard.sellers.description")}
      busy={loading}
    >
      {renderBody()}
    </PanelSection>
  )
}

interface FunnelBarProps {
  label: string
  count: number
  percent: number
  /** El color refuerza el resultado de la etapa; el nombre siempre está, así no depende sólo del color. */
  barClass: string
}

function FunnelBar({ label, count: value, percent: share, barClass }: FunnelBarProps) {
  return (
    <>
      <div className="flex items-center gap-2 text-sm">
        <span className="min-w-0 flex-1 truncate">{label}</span>
        <span className="font-medium tabular-nums">{count(value)}</span>
        <span className="w-12 text-right text-xs tabular-nums text-muted-foreground">{percent(share)}</span>
      </div>
      <div className="mt-1.5 h-1.5 rounded-full bg-muted" aria-hidden="true">
        <div className={`h-full rounded-full ${barClass}`} style={{ width: `${Math.min(100, share)}%` }} />
      </div>
    </>
  )
}
