"use client"

import { useState } from "react"
import { PanelSection } from "@/components/dashboard/PanelSection"
import { ShareList, ShareListSkeleton } from "@/components/dashboard/ShareList"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { useTranslation } from "@/hooks/useTranslation"
import type { DashboardTags } from "@/lib/api/dashboard"

interface TagBreakdownProps {
  tags?: DashboardTags
  isLoading: boolean
  className?: string
}

type Subject = "conversations" | "opportunities"

/** Chats u oportunidades del período por etiqueta. No depende del filtro de etiqueta: dejaría una sola fila. */
export function TagBreakdown({ tags, isLoading, className }: TagBreakdownProps) {
  const { t } = useTranslation()
  const [subject, setSubject] = useState<Subject>("conversations")
  const data = tags?.[subject]
  const rows = (data?.rows ?? []).map((row) => ({
    key: row.tag_id,
    label: row.name,
    marker: <span className="size-2.5 shrink-0 rounded-full bg-muted-foreground" style={row.color ? { backgroundColor: row.color } : undefined} aria-hidden="true" />,
    count: row.count,
    percent: row.percent,
  }))

  const renderBody = () => {
    if (isLoading && !tags) return <ShareListSkeleton />
    if (rows.length === 0) return <p className="text-sm text-muted-foreground">{t(`dashboard.tags.empty.${subject}`)}</p>
    return (
      <>
        <ShareList rows={rows} caption={t(`dashboard.tags.subject.${subject}`)} />
        <p className="mt-4 text-xs text-muted-foreground">{t(`dashboard.tags.percentHint.${subject}`, { total: (data?.total ?? 0).toLocaleString("es-AR") })}</p>
      </>
    )
  }

  return (
    <PanelSection
      id="panel-tags"
      title={t("dashboard.tags.title")}
      description={t("dashboard.tags.description")}
      aside={
        <ToggleGroup
          type="single"
          variant="outline"
          size="sm"
          value={subject}
          onValueChange={(value) => value && setSubject(value as Subject)}
          aria-label={t("dashboard.tags.subjectLabel")}
        >
          <ToggleGroupItem value="conversations" className="px-3">{t("dashboard.tags.subject.conversations")}</ToggleGroupItem>
          <ToggleGroupItem value="opportunities" className="px-3">{t("dashboard.tags.subject.opportunities")}</ToggleGroupItem>
        </ToggleGroup>
      }
      busy={isLoading}
      className={className}
    >
      {renderBody()}
    </PanelSection>
  )
}
