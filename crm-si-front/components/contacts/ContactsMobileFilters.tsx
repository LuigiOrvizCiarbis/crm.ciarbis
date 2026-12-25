"use client"

import { MobileFilterSheet, type MobileFilterGroup } from "@/components/filters/MobileFilterSheet"
import type { ContactsAudience } from "@/components/contacts/contactFilters"
import { useContactTypeLabel } from "@/components/contacts/ContactType"
import { useTranslation } from "@/hooks/useTranslation"
import { CONTACT_TYPES, isContactType, type ContactType } from "@/lib/api/contacts"

interface ContactsMobileFiltersProps {
  audience: ContactsAudience
  onAudienceChange: (audience: ContactsAudience) => void
  /** Igual que en el header: el filtro de audiencia sólo existe si el tenant usa cobranzas. */
  billingAvailable: boolean
  contactTypes: ContactType[]
  onContactTypesChange: (types: ContactType[]) => void
}

/**
 * Teléfonos (<640px): el header oculta la audiencia y el tipo, así que se exponen en una hoja inferior. El origen tiene
 * su propio selector. La hoja es de opción única: el tipo se elige de a uno (varios a la vez, desde el header).
 */
export function ContactsMobileFilters({
  audience,
  onAudienceChange,
  billingAvailable,
  contactTypes,
  onContactTypesChange,
}: ContactsMobileFiltersProps) {
  const { t } = useTranslation()
  const typeLabel = useContactTypeLabel()

  const groups: MobileFilterGroup[] = [
    {
      name: "contacts-type",
      legend: t("contactType.label"),
      // Con varios tipos elegidos (desde el header) no queda ninguna opción marcada, pero cuenta como activo.
      value: contactTypes.length === 0 ? "all" : contactTypes.length === 1 ? contactTypes[0] : "multiple",
      defaultValue: "all",
      options: [
        { value: "all", label: t("contactsPage.filters.all") },
        ...CONTACT_TYPES.map((type) => ({ value: type, label: typeLabel(type) })),
      ],
      onChange: (value) => onContactTypesChange(isContactType(value) ? [value] : []),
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
