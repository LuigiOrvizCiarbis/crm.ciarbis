"use client"

import Link from "next/link"
import { ArrowUpRight } from "lucide-react"
import { PanelSection } from "@/components/dashboard/PanelSection"
import { ShareList, ShareListSkeleton, formatCount, type ShareRow } from "@/components/dashboard/ShareList"
import { useTranslation } from "@/hooks/useTranslation"
import type { DashboardFunnelGroup } from "@/lib/api/dashboard"

interface FunnelSectionProps {
  funnel?: DashboardFunnelGroup[]
  isLoading: boolean
  className?: string
}

const linkClass =
  "grid size-7 shrink-0 place-items-center rounded-md text-muted-foreground outline-none transition-colors hover:bg-accent hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"

/**
 * Embudo del período: cuántas oportunidades (y chats con etapa sin oportunidad) hay en cada etapa,
 * con su %, más las que no tienen etapa. Responde a todos los filtros, fecha incluida.
 */
export function FunnelSection({ funnel, isLoading, className }: FunnelSectionProps) {
  const { t } = useTranslation()
  const groups = funnel ?? []
  const total = groups.reduce((sum, group) => sum + group.total, 0)
  const grouped = groups.length > 1
  // Misma escala para todos los embudos.
  const max = Math.max(1, ...groups.flatMap((group) => [group.without_stage.count, ...group.stages.map((stage) => stage.count)]))

  const rowsOf = (group: DashboardFunnelGroup): ShareRow[] => {
    const rows: ShareRow[] = group.stages.map((stage) => ({
      key: stage.id,
      label: stage.name,
      count: stage.count,
      percent: stage.percent,
      action: (
        <Link
          href={`/oportunidades?etapa=${stage.id}${group.pipeline_id ? `&embudo=${group.pipeline_id}` : ""}`}
          aria-label={t("dashboard.funnel.viewStage", { stage: stage.name })}
          title={t("dashboard.funnel.viewStage", { stage: stage.name })}
          className={linkClass}
        >
          <ArrowUpRight className="size-3.5" aria-hidden="true" />
        </Link>
      ),
    }))
    if (group.without_stage.count > 0) {
      rows.push({
        key: "without-stage",
        label: t("dashboard.funnel.withoutStage"),
        hint: t("dashboard.funnel.withoutStageHint"),
        count: group.without_stage.count,
        percent: group.without_stage.percent,
        muted: true,
        action: <span className="size-7 shrink-0" aria-hidden="true" />,
      })
    }
    return rows
  }

  const renderBody = () => {
    if (isLoading && !funnel) return <ShareListSkeleton rows={5} />
    if (total === 0) return <p className="text-sm text-muted-foreground">{t("dashboard.funnel.empty")}</p>

    if (!grouped) return <ShareList rows={rowsOf(groups[0])} max={max} caption={t("dashboard.funnel.title")} />

    return (
      <div className="space-y-6">
        {groups.map((group) => (
          <section key={group.pipeline_id ?? "none"} aria-labelledby={`panel-funnel-${group.pipeline_id ?? "none"}`}>
            <h3 id={`panel-funnel-${group.pipeline_id ?? "none"}`} className="mb-3 flex items-baseline justify-between border-b border-border pb-2 text-sm font-semibold">
              <span>{group.pipeline_name ?? t("dashboard.funnel.withoutPipeline")}</span>
              <span className="text-xs font-normal tabular-nums text-muted-foreground">{formatCount(group.total)}</span>
            </h3>
            <ShareList rows={rowsOf(group)} max={max} caption={group.pipeline_name ?? t("dashboard.funnel.withoutPipeline")} />
          </section>
        ))}
      </div>
    )
  }

  return (
    <PanelSection
      id="panel-funnel"
      title={t("dashboard.funnel.title")}
      description={t("dashboard.funnel.description")}
      aside={total > 0 ? <span className="font-semibold tabular-nums">{t(`dashboard.funnel.total_${total === 1 ? "one" : "other"}`, { count: formatCount(total) })}</span> : undefined}
      prominent
      busy={isLoading}
      className={className}
    >
      {renderBody()}
    </PanelSection>
  )
}
