"use client"

import { useEffect, useState } from "react"
import { useTranslation } from "@/hooks/useTranslation"
import type { ContactField } from "@/lib/api/contact-fields"
import { getTags, type Tag } from "@/lib/api/tags"
import { useStageNames } from "@/hooks/usePipelineCatalog"
import { useContactOrigins } from "@/hooks/useContactOrigins"
import { hasOriginFilter } from "@/components/contacts/contactFilters"
import { usePeriodLabel } from "@/components/reports/PeriodPicker"
import { HISTORIC_PERIOD, isListPeriodActive } from "@/lib/report-periods"
import { ActiveFilterChips, type StaticFilterChip } from "@/components/filters/ActiveFilterChips"
import { CONTACTS_CUSTOM_FILTER_TRIGGER_ID, EMPTY_CONTACT_FILTERS, type ContactFilters } from "./contactFilters"
import { useContactTypeLabel } from "./ContactType"

/** Los chips de etiquetas muestran nombres, pero el filtro guarda slugs: se resuelven una vez. */
function useTagNames(slugs: string[]): Record<string, string> {
  const [tags, setTags] = useState<Tag[] | null>(null)
  const needsTags = slugs.length > 0 && tags === null

  useEffect(() => {
    if (!needsTags) return
    let cancelled = false
    getTags()
      .then((loaded) => {
        if (!cancelled) setTags(loaded)
      })
      // Sin nombres, el chip cae al slug: sigue siendo legible y quitable.
      .catch(() => {
        if (!cancelled) setTags([])
      })
    return () => {
      cancelled = true
    }
  }, [needsTags])

  return Object.fromEntries((tags ?? []).map((tag) => [tag.slug, tag.name]))
}

interface ActiveFiltersBarProps {
  filters: ContactFilters
  onChange: (filters: ContactFilters) => void
  fields: ContactField[]
  /** Total de resultados con estos filtros; se anuncia a lectores de pantalla. */
  total: number
  loading: boolean
}

/** Origen, etiquetas, etapas y audiencia se editan desde el header: acá solo se leen y se quitan. */
export function ActiveFiltersBar({ filters, onChange, fields, total, loading }: ActiveFiltersBarProps) {
  const { t } = useTranslation()
  const tagNames = useTagNames(filters.tags)
  const contactTypeLabel = useContactTypeLabel()
  const { origins: manualOrigins, channels: originChannels } = useContactOrigins()
  const stageNames = useStageNames(filters.stages, t("contactsPage.stage.filterNone"))
  const periodLabel = usePeriodLabel()
  const summarizeList = (names: string[]) =>
    names.length <= 2 ? names.join(", ") : t("fieldFilters.summary.more", { first: names[0], count: names.length - 1 })

  const staticChips: StaticFilterChip[] = []

  if (hasOriginFilter(filters)) {
    const typeLabels: Record<string, string> = { whatsapp: "WhatsApp", instagram: "Instagram", facebook: "Facebook", mail: "Email" }
    const names = [
      ...(filters.originScope?.types ?? []).map((type) => t("chats.channelScope.allOfType", { type: typeLabels[type] ?? type })),
      ...(filters.originScope?.channel_ids ?? []).map((id) => originChannels.find((channel) => channel.id === id)?.name ?? `#${id}`),
      ...filters.origins.map((id) => manualOrigins.find((origin) => origin.id === id)?.name ?? `#${id}`),
    ]
    staticChips.push({
      id: "source",
      label: t("contactsPage.filters.source"),
      summary: summarizeList(names),
      onRemove: () => onChange({ ...filters, originScope: null, origins: [] }),
    })
  }

  if (filters.audience === "clients") {
    staticChips.push({
      id: "audience",
      label: t("contactsPage.filters.audience.label"),
      summary: t("contactsPage.filters.audience.clients"),
      onRemove: () => onChange({ ...filters, audience: "all" }),
    })
  }

  if (isListPeriodActive(filters.period)) {
    staticChips.push({
      id: "period",
      label: t(`contactsPage.filters.date.${filters.dateBasis}`),
      summary: periodLabel(filters.period),
      onRemove: () => onChange({ ...filters, period: HISTORIC_PERIOD }),
    })
  }

  if (filters.tags.length > 0) {
    staticChips.push({
      id: "tags",
      label: t("contactsPage.filters.active.tags"),
      summary: summarizeList(filters.tags.map((slug) => tagNames[slug] ?? slug)),
      onRemove: () => onChange({ ...filters, tags: [] }),
    })
  }

  if (filters.contactTypes.length > 0) {
    staticChips.push({
      id: "contactTypes",
      label: t("contactType.label"),
      summary: summarizeList(filters.contactTypes.map(contactTypeLabel)),
      onRemove: () => onChange({ ...filters, contactTypes: [] }),
    })
  }

  if (filters.stages.length > 0) {
    staticChips.push({
      id: "stages",
      label: t("contactsPage.stage.filterLabel"),
      summary: summarizeList(filters.stages.map((key) => stageNames[key] ?? "…")),
      onRemove: () => onChange({ ...filters, stages: [] }),
    })
  }

  return (
    <ActiveFilterChips
      staticChips={staticChips}
      fields={fields}
      custom={filters.custom}
      onCustomChange={(custom) => onChange({ ...filters, custom })}
      onClearAll={() => onChange({ ...EMPTY_CONTACT_FILTERS, search: filters.search })}
      fallbackFocusId={CONTACTS_CUSTOM_FILTER_TRIGGER_ID}
      resultsAnnouncement={loading ? "" : t(`contactsPage.filters.active.results_${total === 1 ? "one" : "other"}`, { count: total })}
    />
  )
}
