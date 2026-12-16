"use client"

import { useEffect, useState } from "react"
import { useTranslation } from "@/hooks/useTranslation"
import type { ContactField } from "@/lib/api/contact-fields"
import { getTags, type Tag } from "@/lib/api/tags"
import { useStageNames } from "@/hooks/usePipelineCatalog"
import { CONTACT_SOURCES } from "@/components/contacts-compact-header"
import { ActiveFilterChips, type StaticFilterChip } from "@/components/filters/ActiveFilterChips"
import { CONTACTS_CUSTOM_FILTER_TRIGGER_ID, EMPTY_CONTACT_FILTERS, type ContactFilters } from "./contactFilters"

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
  const stageNames = useStageNames(filters.stages, t("contactsPage.stage.filterNone"))
  const summarizeList = (names: string[]) =>
    names.length <= 2 ? names.join(", ") : t("fieldFilters.summary.more", { first: names[0], count: names.length - 1 })

  const staticChips: StaticFilterChip[] = []

  if (filters.source !== "all") {
    staticChips.push({
      id: "source",
      label: t("contactsPage.filters.source"),
      summary: CONTACT_SOURCES.find((source) => source.value === filters.source)?.label ?? filters.source,
      onRemove: () => onChange({ ...filters, source: "all" }),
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

  if (filters.tags.length > 0) {
    staticChips.push({
      id: "tags",
      label: t("contactsPage.filters.active.tags"),
      summary: summarizeList(filters.tags.map((slug) => tagNames[slug] ?? slug)),
      onRemove: () => onChange({ ...filters, tags: [] }),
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
