"use client"

import { useEffect, useState } from "react"
import { Download, Plus, Search, Upload, Wallet } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select"
import { TagFilterMenu } from "@/components/tags/TagFilterMenu"
import { StageFilterMenu } from "@/components/chat/StageFilterMenu"
import { CustomFieldFilterMenu } from "@/components/contacts/CustomFieldFilterMenu"
import { ContactTypeFilterMenu } from "@/components/contacts/ContactType"
import type { ContactType } from "@/lib/api/contacts"
import type { ContactsAudience, CustomFieldFilters } from "@/components/contacts/contactFilters"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { useIsMobile } from "@/hooks/use-mobile"
import { useTranslation } from "@/hooks/useTranslation"
import { useContactFieldsStore } from "@/store/useContactFieldsStore"

/** Orígenes filtrables; los usa el select del header y la hoja de filtros de teléfono. */
export const CONTACT_SOURCES = [
  { value: "whatsapp", label: "WhatsApp" },
  { value: "instagram", label: "Instagram" },
  { value: "facebook", label: "Facebook" },
  { value: "manual", label: "Manual" },
] as const

interface ContactsCompactHeaderProps {
  searchQuery?: string
  onSearch?: (query: string) => void
  sourceFilter?: string
  onSourceFilter?: (source: string) => void
  tagFilterSlugs?: string[]
  onTagFilter?: (slugs: string[]) => void
  contactTypeFilter?: ContactType[]
  onContactTypeFilter?: (types: ContactType[]) => void
  stageFilterKeys?: string[]
  onStageFilter?: (keys: string[]) => void
  stageCounts?: Map<string, number>
  stageCountsLoading?: boolean
  onStageMenuOpenChange?: (open: boolean) => void
  customFilters?: CustomFieldFilters
  onCustomFilters?: (value: CustomFieldFilters) => void
  audience?: ContactsAudience
  onAudienceChange?: (audience: ContactsAudience) => void
  /** El control de audiencia solo tiene sentido si el tenant usa cobranzas. */
  billingAvailable?: boolean
  onExportCSV?: () => void
  onImportCSV?: () => void
  onNewContact?: () => void
}

export function ContactsCompactHeader({
  searchQuery: searchQueryProp,
  onSearch,
  sourceFilter = "all",
  onSourceFilter,
  tagFilterSlugs = [],
  onTagFilter,
  contactTypeFilter = [],
  onContactTypeFilter,
  stageFilterKeys = [],
  onStageFilter,
  stageCounts,
  stageCountsLoading = false,
  onStageMenuOpenChange,
  customFilters = {},
  onCustomFilters,
  audience = "all",
  onAudienceChange,
  billingAvailable = false,
  onExportCSV,
  onImportCSV,
  onNewContact,
}: ContactsCompactHeaderProps) {
  const contactFields = useContactFieldsStore((s) => s.fields)
  const contactFieldsLoaded = useContactFieldsStore((s) => s.loaded)
  const fetchContactFields = useContactFieldsStore((s) => s.fetch)
  useEffect(() => {
    if (!contactFieldsLoaded) fetchContactFields()
  }, [contactFieldsLoaded, fetchContactFields])
  const { t } = useTranslation()
  const isMobile = useIsMobile()
  const [searchQueryInternal, setSearchQueryInternal] = useState("")
  const isSearchControlled = searchQueryProp !== undefined
  const searchQuery = isSearchControlled ? searchQueryProp : searchQueryInternal

  const handleSearchChange = (value: string): void => {
    if (!isSearchControlled) setSearchQueryInternal(value)
    onSearch?.(value)
  }

  return (
    <div className="sticky top-0 z-40 border-b border-border bg-background">
      {/* Desde md, dos filas: título, búsqueda y acciones arriba; filtros abajo, que pasan a otra línea si no entran.
          En una sola fila los filtros empujaban "Nuevo contacto" fuera de la pantalla. Teléfono: una fila. */}
      <div className="flex h-[75px] items-center justify-between gap-4 px-4 md:h-auto md:flex-wrap md:gap-y-3 md:px-6 md:py-3 lg:px-8">
        <div className="flex-shrink-0">
          <h1 className="text-xl md:text-2xl font-bold tracking-tight">
            {t("contactsPage.title")}
          </h1>
        </div>

        <div className="hidden max-w-md flex-1 md:block">
          <div className="relative">
            <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
            <Input
              placeholder={t("contactsPage.searchPlaceholder")}
              aria-label={t("contactsPage.searchLabel")}
              value={searchQuery}
              onChange={(e) => handleSearchChange(e.target.value)}
              className="pl-9 h-9 md:max-xl:h-10"
            />
          </div>
        </div>

        <div className="flex items-center gap-2 max-md:ml-auto max-md:shrink-0 md:order-last md:basis-full md:flex-wrap">
          {billingAvailable && (
            <ToggleGroup
              type="single"
              value={audience}
              // ToggleGroup permite deseleccionar y devuelve "": se ignora
              // para que la vista nunca quede sin audiencia elegida.
              onValueChange={(value) => {
                if (value) onAudienceChange?.(value as ContactsAudience)
              }}
              className="hidden gap-1.5 md:flex"
              aria-label={t("contactsPage.filters.audience.label")}
            >
              <ToggleGroupItem value="all" size="sm" className="px-3">
                {t("contactsPage.filters.audience.all")}
              </ToggleGroupItem>
              <ToggleGroupItem value="clients" size="sm" className="gap-1.5 px-3">
                <Wallet className="h-4 w-4" />
                {t("contactsPage.filters.audience.clients")}
              </ToggleGroupItem>
            </ToggleGroup>
          )}

          <Select value={sourceFilter} onValueChange={(value) => onSourceFilter?.(value)}>
            <SelectTrigger className="h-9 w-auto min-w-[140px] gap-2 hidden md:flex md:max-xl:h-10" aria-label={t("contactsPage.filters.source")}>
              <SelectValue placeholder={t("contactsPage.filters.source")} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{t("contactsPage.filters.allSources")}</SelectItem>
              {CONTACT_SOURCES.map((source) => (
                <SelectItem key={source.value} value={source.value}>{source.label}</SelectItem>
              ))}
            </SelectContent>
          </Select>

          <TagFilterMenu
            selectedSlugs={tagFilterSlugs}
            onChange={(slugs) => onTagFilter?.(slugs)}
          />

          {/* En teléfono, fuente, audiencia y tipo van en la hoja de filtros de la fila del buscador (ContactsMobileFilters). */}
          {!isMobile && (
            <ContactTypeFilterMenu
              selected={contactTypeFilter}
              onChange={(types) => onContactTypeFilter?.(types)}
            />
          )}

          {/* En teléfono va en la fila del buscador (ver /contactos), como "Campos". */}
          {!isMobile && (
            <StageFilterMenu
              selected={stageFilterKeys}
              onChange={(keys) => onStageFilter?.(keys)}
              counts={stageCounts}
              countsLoading={stageCountsLoading}
              onOpenChange={onStageMenuOpenChange}
              noneLabel={t("contactsPage.stage.filterNone")}
              showSelection={false}
              triggerClassName="h-9 md:max-xl:h-10"
            />
          )}

          {/* En teléfono "Campos" va junto al buscador (ver /contactos): acá desbordaba la fila del título. */}
          {!isMobile && (
            <CustomFieldFilterMenu
              fields={contactFields}
              value={customFilters}
              onChange={(value) => onCustomFilters?.(value)}
            />
          )}
        </div>

        {/* Bajo xl los botones de CSV quedan en ícono para que entre la búsqueda. Van en ghost: son de vez en cuando
            y no compiten con "Nuevo contacto". */}
        <div className="flex shrink-0 items-center gap-2 max-md:-ml-2 md:ml-auto">
          <Button
            variant="ghost"
            size="sm"
            onClick={onImportCSV}
            className="hidden md:flex gap-2 h-9 md:max-xl:h-10"
            aria-label={t("contactsPage.actions.importCsv")}
            title={t("contactsPage.actions.importCsv")}
          >
            <Upload className="w-4 h-4" />
            <span className="hidden xl:inline">{t("contactsPage.actions.importCsv")}</span>
          </Button>

          <Button
            variant="ghost"
            size="sm"
            onClick={onExportCSV}
            className="hidden md:flex gap-2 h-9 md:max-xl:h-10"
            aria-label={t("contactsPage.actions.exportCsv")}
            title={t("contactsPage.actions.exportCsv")}
          >
            <Download className="w-4 h-4" />
            <span className="hidden xl:inline">{t("contactsPage.actions.exportCsv")}</span>
          </Button>

          <Button size="sm" onClick={onNewContact} className="h-9 max-sm:size-10 md:max-xl:h-10" aria-label={t("contactsPage.actions.newContact")}>
            <Plus className="w-4 h-4 sm:mr-1" />
            <span className="hidden sm:inline">{t("contactsPage.actions.newContact")}</span>
          </Button>
        </div>
      </div>
    </div>
  )
}
