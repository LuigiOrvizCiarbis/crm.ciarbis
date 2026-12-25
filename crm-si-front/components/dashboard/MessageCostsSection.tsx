"use client"

import { useEffect, useState } from "react"
import Link from "next/link"
import { Info } from "lucide-react"
import { PanelSection } from "@/components/dashboard/PanelSection"
import { ReportPeriodPicker } from "@/components/reports/ReportPeriodPicker"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Skeleton } from "@/components/ui/skeleton"
import { useIsOwner, usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { getMessageCosts, type MessageCostRow, type MessageCostsReport } from "@/lib/api/message-costs"
import { defaultReportPeriod, type ReportPeriodValue } from "@/lib/report-periods"
import { cn } from "@/lib/utils"

const count = (value: number) => value.toLocaleString("es-AR")
const usd = (value: number) =>
  `US$ ${value.toLocaleString("es-AR", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

interface MessageCostsSectionProps {
  className?: string
}

/**
 * Métricas › Mensajes y costos: mensajes individuales (por canal y agente) y de difusión masiva
 * (por canal) con su costo. Tiene su propio período: por defecto el mes, con ‹ › para navegar.
 */
export function MessageCostsSection({ className }: MessageCostsSectionProps) {
  const { t } = useTranslation()
  const isOwner = useIsOwner()
  const canEditRates = usePermission("analytics.view_team") || isOwner
  const [period, setPeriod] = useState<ReportPeriodValue>(defaultReportPeriod)
  const [data, setData] = useState<MessageCostsReport | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [reloadKey, setReloadKey] = useState(0)

  useEffect(() => {
    let cancelled = false
    setLoading(true)
    setError(null)
    getMessageCosts(period)
      .then((report) => { if (!cancelled) setData(report) })
      .catch((reason: unknown) => { if (!cancelled) setError(reason instanceof Error ? reason.message : String(reason)) })
      .finally(() => { if (!cancelled) setLoading(false) })
    return () => { cancelled = true }
  }, [period, reloadKey])

  const messagesLabel = (value: number) =>
    value === 1 ? t("dashboard.messageCosts.messagesShortOne") : t("dashboard.messageCosts.messagesShort", { count: count(value) })

  const rowLabel = (row: MessageCostRow) => {
    const kind = t(`dashboard.messageCosts.kind.${row.kind}`)
    if (row.kind === "broadcast" || !row.agent) return `${kind} · ${row.channel.name}`
    const agent = row.agent.source === "user" ? row.agent.name : t(`dashboard.messageCosts.agent.${row.agent.source}`)
    return `${kind} · ${row.channel.name} - ${agent}`
  }

  const renderCost = (cost: number, estimated: number, billed = true) => {
    if (!billed) return <span className="text-muted-foreground">{t("dashboard.messageCosts.notBilled")}</span>
    const allEstimated = estimated > 0 && Math.abs(estimated - cost) < 0.00005
    return (
      <span className="inline-flex flex-wrap items-center justify-end gap-x-1.5 gap-y-0.5">
        <span className="font-medium tabular-nums">{usd(cost)}</span>
        {allEstimated ? (
          <Badge variant="outline" className="border-amber-500/50 px-1.5 py-0 text-[11px] font-normal text-amber-700 dark:text-amber-400">
            {t("dashboard.messageCosts.estimated")}
          </Badge>
        ) : estimated > 0 ? (
          <span className="text-xs text-amber-700 dark:text-amber-400">
            {t("dashboard.messageCosts.partlyEstimated", { amount: usd(estimated) })}
          </span>
        ) : null}
      </span>
    )
  }

  const renderBody = () => {
    if (error) {
      return (
        <div role="alert" className="flex flex-wrap items-center gap-3 text-sm">
          <span className="text-destructive">{t("dashboard.messageCosts.loadError")}</span>
          <span className="text-muted-foreground">{error}</span>
          <Button variant="outline" size="sm" onClick={() => setReloadKey((key) => key + 1)}>{t("dashboard.errors.retry")}</Button>
        </div>
      )
    }
    if (!data) {
      return (
        <div className="space-y-2">
          {Array.from({ length: 4 }, (_, index) => <Skeleton key={index} className="h-9 w-full" />)}
        </div>
      )
    }
    if (data.rows.length === 0) {
      return <p className="text-sm text-muted-foreground">{t("dashboard.messageCosts.empty")}</p>
    }

    const { totals } = data
    return (
      <div className={cn("overflow-x-auto", loading && "opacity-60 transition-opacity")}>
        <table className="w-full min-w-[34rem] text-sm">
          <caption className="sr-only">{t("dashboard.messageCosts.title")}</caption>
          <thead>
            <tr className="border-b border-border text-left text-xs text-muted-foreground">
              <th scope="col" className="py-2 pr-4 font-medium">{t("dashboard.messageCosts.columns.detail")}</th>
              <th scope="col" className="py-2 pr-4 text-right font-medium">{t("dashboard.messageCosts.columns.messages")}</th>
              <th scope="col" className="py-2 text-right font-medium">{t("dashboard.messageCosts.columns.cost")}</th>
            </tr>
          </thead>
          <tbody>
            {data.rows.map((row) => (
              <tr key={`${row.kind}-${row.channel.id}-${row.agent?.id ?? row.agent?.source ?? ""}`} className="border-b border-border/60">
                <th scope="row" className="py-2 pr-4 text-left font-normal">{rowLabel(row)}</th>
                <td className="py-2 pr-4 text-right tabular-nums">
                  {messagesLabel(row.messages)}
                </td>
                <td className="py-2 text-right">{renderCost(row.cost_usd, row.estimated_cost_usd, row.channel.billed)}</td>
              </tr>
            ))}
          </tbody>
          <tfoot className="text-sm">
            <tr className="text-muted-foreground">
              <th scope="row" className="pt-3 pr-4 text-left font-normal">{t("dashboard.messageCosts.totals.individual")}</th>
              <td className="pt-3 pr-4 text-right tabular-nums">{messagesLabel(totals.individual_messages)}</td>
              <td className="pt-3 text-right tabular-nums">{usd(totals.individual_cost_usd)}</td>
            </tr>
            <tr className="text-muted-foreground">
              <th scope="row" className="py-1 pr-4 text-left font-normal">{t("dashboard.messageCosts.totals.broadcast")}</th>
              <td className="py-1 pr-4 text-right tabular-nums">{messagesLabel(totals.broadcast_messages)}</td>
              <td className="py-1 text-right tabular-nums">{usd(totals.broadcast_cost_usd)}</td>
            </tr>
            <tr className="border-t border-border font-semibold">
              <th scope="row" className="pt-2 pr-4 text-left">{t("dashboard.messageCosts.totals.total")}</th>
              <td className="pt-2 pr-4 text-right tabular-nums">{messagesLabel(totals.messages)}</td>
              <td className="pt-2 text-right">{renderCost(totals.cost_usd, totals.estimated_cost_usd)}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    )
  }

  return (
    <PanelSection
      id="panel-message-costs"
      title={t("dashboard.messageCosts.title")}
      description={data?.scope === "own" ? t("dashboard.messageCosts.descriptionOwn") : t("dashboard.messageCosts.description")}
      aside={<ReportPeriodPicker value={period} onChange={setPeriod} />}
      busy={loading}
      className={className}
    >
      {renderBody()}
      <div className="mt-5 flex gap-2 rounded-lg bg-muted/50 p-3 text-xs text-muted-foreground">
        <Info className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
        <div className="space-y-1">
          <p>{t("dashboard.messageCosts.legend.billing")}</p>
          <p>{t("dashboard.messageCosts.legend.estimated")}</p>
          {canEditRates && (
            <p>
              <Link href="/configuracion/tarifas-mensajes" className="font-medium text-foreground underline-offset-2 hover:underline">
                {t("dashboard.messageCosts.legend.editRates")}
              </Link>
            </p>
          )}
        </div>
      </div>
    </PanelSection>
  )
}
