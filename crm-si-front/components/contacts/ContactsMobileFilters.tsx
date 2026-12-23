"use client"

import { MobileFilterSheet, type MobileFilterGroup } from "@/components/filters/MobileFilterSheet"
import type { ContactsAudience } from "@/components/contacts/contactFilters"
import { useTranslation } from "@/hooks/useTranslation"

interface ContactsMobileFiltersProps {
  audience: ContactsAudience
  onAudienceChange: (audience: ContactsAudience) => void
  /** Igual que en el header: el filtro de audiencia sólo existe si el tenant usa cobranzas. */
  billingAvailable: boolean
}

/** Teléfonos (<640px): el header oculta la audiencia, así que se expone en una hoja inferior. El origen tiene su propio selector. */
export function ContactsMobileFilters({
  audience,
  onAudienceChange,
  billingAvailable,
}: ContactsMobileFiltersProps) {
  const { t } = useTranslation()

  const groups: MobileFilterGroup[] = []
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

  if (groups.length === 0) return null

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
