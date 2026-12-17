"use client"

import { CONTACT_SOURCES } from "@/components/contacts-compact-header"
import { MobileFilterSheet, type MobileFilterGroup } from "@/components/filters/MobileFilterSheet"
import type { ContactsAudience } from "@/components/contacts/contactFilters"
import { useTranslation } from "@/hooks/useTranslation"

interface ContactsMobileFiltersProps {
  sourceFilter: string
  onSourceFilter: (source: string) => void
  audience: ContactsAudience
  onAudienceChange: (audience: ContactsAudience) => void
  /** Igual que en el header: el filtro de audiencia sólo existe si el tenant usa cobranzas. */
  billingAvailable: boolean
}

/** Teléfonos (<640px): el header oculta origen y audiencia, así que se exponen en una hoja inferior. */
export function ContactsMobileFilters({
  sourceFilter,
  onSourceFilter,
  audience,
  onAudienceChange,
  billingAvailable,
}: ContactsMobileFiltersProps) {
  const { t } = useTranslation()

  const groups: MobileFilterGroup[] = [
    {
      name: "contacts-source",
      legend: t("contactsPage.filters.source"),
      value: sourceFilter,
      defaultValue: "all",
      options: [{ value: "all", label: t("contactsPage.filters.all") }, ...CONTACT_SOURCES],
      onChange: onSourceFilter,
    },
  ]
  if (billingAvailable) {
    groups.push({
      name: "contacts-audience",
      legend: t("contactsPage.filters.audience.label"),
      value: audience,
      defaultValue: "all",
      options: [
        { value: "all", label: t("contactsPage.filters.audience.all") },
        { value: "clients", label: t("contactsPage.filters.audience.clients") },
      ],
      onChange: (value) => onAudienceChange(value as ContactsAudience),
    })
  }

  return (
    <MobileFilterSheet
      groups={groups}
      title={t("contactsPage.filters.title")}
      description={t("contactsPage.filters.description")}
      buttonLabel={t("contactsPage.filters.button")}
      buttonActiveLabel={(count) => t("contactsPage.filters.buttonActive", { count })}
      clearLabel={t("contactsPage.filters.clear")}
      doneLabel={t("contactsPage.filters.done")}
    />
  )
}
