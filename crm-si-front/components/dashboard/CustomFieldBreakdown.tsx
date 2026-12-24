"use client"

import { useState } from "react"
import { PanelSection } from "@/components/dashboard/PanelSection"
import { ShareList, ShareListSkeleton, formatCount, type ShareRow } from "@/components/dashboard/ShareList"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { useTranslation } from "@/hooks/useTranslation"
import type { DashboardCustomField } from "@/lib/api/dashboard"

interface CustomFieldBreakdownProps {
  fields?: DashboardCustomField[]
  isLoading: boolean
  className?: string
}

/**
 * Campos personalizados de opción (lista o lista múltiple): contactos del período por valor. Con
 * varios campos se elige cuál ver; la elección vive mientras se está en la página.
 */
export function CustomFieldBreakdown({ fields, isLoading, className }: CustomFieldBreakdownProps) {
  const { t } = useTranslation()
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const list = fields ?? []
  const field = list.find((item) => item.id === selectedId) ?? list[0]

  const rows: ShareRow[] = field
    ? [
        ...field.rows.map((row) => ({ key: row.value, label: row.value, count: row.count, percent: row.percent })),
        ...(field.empty.count > 0
          ? [{ key: "__empty", label: t("dashboard.customFields.empty"), count: field.empty.count, percent: field.empty.percent, muted: true }]
          : []),
      ]
    : []

  const renderBody = () => {
    if (isLoading && !fields) return <ShareListSkeleton />
    if (!field || field.total === 0) return <p className="text-sm text-muted-foreground">{t("dashboard.customFields.noContacts")}</p>
    return (
      <>
        <ShareList rows={rows} caption={field.label} />
        <p className="mt-4 text-xs text-muted-foreground">
          {t(field.type === "multi_select" ? "dashboard.customFields.percentHintMulti" : "dashboard.customFields.percentHint", { total: formatCount(field.total) })}
        </p>
      </>
    )
  }

  return (
    <PanelSection
      id="panel-custom-fields"
      title={t("dashboard.customFields.title")}
      description={t("dashboard.customFields.description")}
      aside={
        list.length > 1 && field ? (
          <Select value={String(field.id)} onValueChange={(value) => setSelectedId(Number(value))}>
            <SelectTrigger className="h-8 min-w-44" aria-label={t("dashboard.customFields.pick")}>
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {list.map((item) => (
                <SelectItem key={item.id} value={String(item.id)}>{item.label}</SelectItem>
              ))}
            </SelectContent>
          </Select>
        ) : field ? (
          <span className="font-medium">{field.label}</span>
        ) : undefined
      }
      busy={isLoading}
      className={className}
    >
      {renderBody()}
    </PanelSection>
  )
}
