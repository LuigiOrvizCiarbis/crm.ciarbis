"use client"

import { PanelSection } from "@/components/dashboard/PanelSection"
import { ShareList, ShareListSkeleton, formatCount } from "@/components/dashboard/ShareList"
import { useTranslation } from "@/hooks/useTranslation"
import type { DashboardAds } from "@/lib/api/dashboard"

interface AdBreakdownProps {
  ads?: DashboardAds
  isLoading: boolean
  className?: string
}

/** Chats que entraron por cada anuncio de Meta (click-to-WhatsApp / Messenger / Instagram) en el período. */
export function AdBreakdown({ ads, isLoading, className }: AdBreakdownProps) {
  const { t } = useTranslation()
  const rows = (ads?.rows ?? []).map((row, index) => ({
    key: row.ad_id ?? `none-${index}`,
    label: row.headline ?? (row.ad_id ? t("dashboard.ads.adNumber", { id: row.ad_id }) : t("dashboard.ads.unknown")),
    hint: row.headline && row.ad_id ? t("dashboard.ads.adNumber", { id: row.ad_id }) : undefined,
    count: row.count,
    percent: row.percent,
    muted: row.ad_id === null,
  }))
  const total = ads?.total ?? 0

  const renderBody = () => {
    if (isLoading && !ads) return <ShareListSkeleton />
    if (rows.length === 0) return <p className="text-sm text-muted-foreground">{t("dashboard.ads.empty")}</p>
    return <ShareList rows={rows} caption={t("dashboard.ads.title")} />
  }

  return (
    <PanelSection
      id="panel-ads"
      title={t("dashboard.ads.title")}
      description={t("dashboard.ads.description")}
      aside={total > 0 ? <span className="font-semibold tabular-nums">{t(`dashboard.ads.total_${total === 1 ? "one" : "other"}`, { count: formatCount(total) })}</span> : undefined}
      busy={isLoading}
      className={className}
    >
      {renderBody()}
    </PanelSection>
  )
}
