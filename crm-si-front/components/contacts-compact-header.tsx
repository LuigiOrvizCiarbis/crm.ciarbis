"use client"

import { useEffect, useState } from "react"
import { Download, MoreHorizontal, Plus, Search, Upload, Wallet } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { TagFilterMenu } from "@/components/tags/TagFilterMenu"
import { StageFilterMenu } from "@/components/chat/StageFilterMenu"
import { CustomFieldFilterMenu } from "@/components/filters/CustomFieldFilterMenu"
import type { CustomFieldFilters } from "@/components/filters/customFieldFilters"
import { CONTACTS_CUSTOM_FILTER_TRIGGER_ID, type ContactDateBasis, type ContactsAudience } from "@/components/contacts/contactFilters"
import { ContactDateFilter } from "@/components/contacts/ContactDateFilter"
import { HISTORIC_PERIOD, type ListPeriod } from "@/lib/report-periods"
import { ContactTypeFilterMenu } from "@/components/contacts/ContactType"
import type { ContactType } from "@/lib/api/contacts"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { ContactOriginFilter } from "@/components/contacts/ContactOriginFilter"
import type { ChannelScope } from "@/lib/chats/channel-scope"
import { useIsMobile } from "@/hooks/use-mobile"
import { useTranslation } from "@/hooks/useTranslation"
import { useContactFieldsStore } from "@/store/useContactFieldsStore"
import { HeaderButton, HeaderSearch, PageHeader } from "@/components/shell/PageHeader"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"


interface ContactsCompactHeaderProps {
  searchQuery?: string
  onSearch?: (query: string) => void
  /** Origen: canales (mismo selector que Chats y Embudo) y orígenes manuales. */
  originScope?: ChannelScope
  origins?: number[]
  onOriginChange?: (next: { originScope: ChannelScope; origins: number[] }) => void
  tagFilterSlugs?: string[]
  onTagFilter?: (slugs: string[]) => void
  contactTypeFilter?: ContactType[]
  onContactTypeFilter?: (types: ContactType[]) => void
  stageFilterKeys?: string[]
  onStageFilter?: (keys: string[]) => void
  stageCounts?: Map<string, number>
  /** Query string sin el filtro de Origen, para los conteos del filtro de Origen. */
  originCountsQuery?: string
  stageCountsLoading?: boolean
  onStageMenuOpenChange?: (open: boolean) => void
  customFilters?: CustomFieldFilters
  onCustomFilters?: (value: CustomFieldFilters) => void
  audience?: ContactsAudience
  onAudienceChange?: (audience: ContactsAudience) => void
  /** El control de audiencia solo tiene sentido si el tenant usa cobranzas. */
  billingAvailable?: boolean
  /** Filtro de fecha (Períodos) sobre el alta o el último mensaje. */
  period?: ListPeriod
  dateBasis?: ContactDateBasis
  onDateFilterChange?: (next: { period: ListPeriod; dateBasis: ContactDateBasis }) => void
  onExportCSV?: () => void
  onImportCSV?: () => void
  onNewContact?: () => void
}

export function ContactsCompactHeader({
  searchQuery: searchQueryProp,
  onSearch,
  originScope = null,
  origins = [],
  onOriginChange,
  tagFilterSlugs = [],
  onTagFilter,
  contactTypeFilter = [],
  onContactTypeFilter,
  stageFilterKeys = [],
  onStageFilter,
  stageCounts,
  originCountsQuery,
  stageCountsLoading = false,
  onStageMenuOpenChange,
  customFilters = {},
  onCustomFilters,
  audience = "all",
  onAudienceChange,
  billingAvailable = false,
  period = HISTORIC_PERIOD,
  dateBasis = "alta",
  onDateFilterChange,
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

  // En el header de escritorio va sólo el ícono (resaltado si filtra): el chip de filtros activos dice cuál.
  const dateFilter = (className?: string, iconOnly = false) => (
    <ContactDateFilter
      iconOnly={iconOnly}
      period={period}
      dateBasis={dateBasis}
      onChange={(next) => onDateFilterChange?.(next)}
      className={className}
    />
  )

  const handleSearchChange = (value: string): void => {
    if (!isSearchControlled) setSearchQueryInternal(value)
    onSearch?.(value)
  }

  // Teléfono: la barra de siempre (no hay header global).
  const mobileBar = (
    <div className="sticky top-0 z-40 border-b border-border bg-background">
      {/* Tablet y laptop (md a xl): dos filas, título + acciones arriba y búsqueda + filtros abajo. Con el sidebar abierto,
          en una sola fila el buscador quedaba de 50px. Teléfono y desktop ancho: una fila. */}
      <div className="h-[75px] px-4 md:px-6 lg:px-8 flex items-center justify-between gap-4 md:max-xl:h-auto md:max-xl:flex-wrap md:max-xl:gap-y-3 md:max-xl:py-3">
        <div className="flex-shrink-0">
          <h1 className="text-xl md:text-2xl font-bold tracking-tight">
            {t("contactsPage.title")}
          </h1>
        </div>

        <div className="flex-1 max-w-md hidden md:block md:max-xl:order-3 md:max-xl:max-w-none">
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

        {/* Corte de línea sólo bajo xl. */}
        <div className="hidden basis-full md:max-xl:order-2 md:max-xl:block" aria-hidden="true" />

        {/* Bajo xl los dos grupos se reordenan como hijos directos (contents); desde xl forman la fila original. */}
        <div className="contents xl:flex xl:items-center xl:gap-2 xl:flex-shrink-0">
        <div className="flex items-center gap-2 flex-shrink-0 max-md:ml-auto md:max-xl:order-4 xl:contents">
          {billingAvailable && (
            <ToggleGroup
              type="single"
              value={audience}
              // ToggleGroup permite deseleccionar y devuelve "": se ignora
              // para que la vista nunca quede sin audiencia elegida.
              onValueChange={(value) => {
                if (value) onAudienceChange?.(value as ContactsAudience)
              }}
              className="hidden gap-1.5 sm:flex"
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

          <ContactOriginFilter
            scope={originScope}
            origins={origins}
            onChange={(next) => onOriginChange?.(next)}
            countsQuery={originCountsQuery}
            className="hidden sm:block"
          />

          <TagFilterMenu
            selectedSlugs={tagFilterSlugs}
            onChange={(slugs) => onTagFilter?.(slugs)}
          />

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

          {/* En teléfono, sólo el ícono junto a Etiquetas: la fila del buscador ya va justa. */}
          {isMobile ? dateFilter("size-10 shrink-0 px-0", true) : dateFilter("h-9 md:max-xl:h-10")}

          {/* En teléfono "Campos" va junto al buscador (ver /contactos): acá desbordaba la fila del título. */}
          {!isMobile && (
            <CustomFieldFilterMenu
              triggerId={CONTACTS_CUSTOM_FILTER_TRIGGER_ID}
              fields={contactFields}
              value={customFilters}
              onChange={(value) => onCustomFilters?.(value)}
            />
          )}
        </div>

        {/* En una fila (xl+), los botones de CSV quedan en ícono hasta 1400px (2xl con el filtro de audiencia de cobranzas)
            para que entren la búsqueda y "Nuevo contacto". CSV va en ghost: es de vez en cuando y no compite con "Nuevo contacto". */}
        <div className="flex items-center gap-2 flex-shrink-0 max-md:-ml-2 md:max-xl:order-1 md:max-xl:ml-auto xl:contents">
          <Button
            variant="ghost"
            size="sm"
            onClick={onImportCSV}
            className="hidden md:flex gap-2 h-9 md:max-xl:h-10"
            aria-label={t("contactsPage.actions.importCsv")}
            title={t("contactsPage.actions.importCsv")}
          >
            <Upload className="w-4 h-4" />
            <span className={billingAvailable ? "xl:max-2xl:hidden" : "xl:max-[1400px]:hidden"}>{t("contactsPage.actions.importCsv")}</span>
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
            <span className={billingAvailable ? "xl:max-2xl:hidden" : "xl:max-[1400px]:hidden"}>{t("contactsPage.actions.exportCsv")}</span>
          </Button>

          <Button size="sm" onClick={onNewContact} className="h-9 max-sm:size-10 md:max-xl:h-10" aria-label={t("contactsPage.actions.newContact")}>
            <Plus className="w-4 h-4 sm:mr-1" />
            <span className="hidden sm:inline">{t("contactsPage.actions.newContact")}</span>
          </Button>
        </div>
        </div>
      </div>
    </div>
  )

  // Tablet y desktop: todo dentro del header global, compacto para que entre desde 1366px:
  // Contactos | buscador (se achica primero) | fuentes | Etiquetas | Etapas | Campos (ícono) | ⋯ | Nuevo contacto.
  // En "⋯" quedan CSV y, con cobranzas, la audiencia.
  return (
    <PageHeader
      title={t("contactsPage.title")}
      search={
        <HeaderSearch
          value={searchQuery}
          onChange={handleSearchChange}
          placeholder={t("contactsPage.searchPlaceholder")}
          ariaLabel={t("contactsPage.searchLabel")}
          className="max-w-xs"
        />
      }
      controls={
        <>
          <ContactOriginFilter
            scope={originScope}
            origins={origins}
            onChange={(next) => onOriginChange?.(next)}
            countsQuery={originCountsQuery}
            className="max-w-[11rem] shrink-0 [&_button]:h-8"
          />
          <TagFilterMenu selectedSlugs={tagFilterSlugs} onChange={(slugs) => onTagFilter?.(slugs)} />
          {/* En teléfono, el tipo va en la hoja de filtros de la fila del buscador (ContactsMobileFilters). */}
          <ContactTypeFilterMenu
            selected={contactTypeFilter}
            onChange={(types) => onContactTypeFilter?.(types)}
            triggerClassName="h-8"
          />
          <StageFilterMenu
            selected={stageFilterKeys}
            onChange={(keys) => onStageFilter?.(keys)}
            counts={stageCounts}
            countsLoading={stageCountsLoading}
            onOpenChange={onStageMenuOpenChange}
            noneLabel={t("contactsPage.stage.filterNone")}
            showSelection={false}
            triggerClassName="h-8"
          />
          {dateFilter("size-8 shrink-0 px-0", true)}
          <CustomFieldFilterMenu
            triggerId={CONTACTS_CUSTOM_FILTER_TRIGGER_ID}
            fields={contactFields}
            value={customFilters}
            onChange={(value) => onCustomFilters?.(value)}
            compact
            triggerClassName="size-8"
          />
          <DropdownMenu>
            <Tooltip>
              <TooltipTrigger asChild>
                <DropdownMenuTrigger asChild>
                  <Button variant="ghost" size="icon" className="size-8 shrink-0" aria-label={t("contactsPage.actions.more")}>
                    <MoreHorizontal className="size-4" aria-hidden="true" />
                  </Button>
                </DropdownMenuTrigger>
              </TooltipTrigger>
              <TooltipContent side="bottom">{t("contactsPage.actions.more")}</TooltipContent>
            </Tooltip>
            <DropdownMenuContent align="end" className="w-56">
              <DropdownMenuItem onClick={onImportCSV}>
                <Upload className="size-4" aria-hidden="true" />
                {t("contactsPage.actions.importCsv")}
              </DropdownMenuItem>
              <DropdownMenuItem onClick={onExportCSV}>
                <Download className="size-4" aria-hidden="true" />
                {t("contactsPage.actions.exportCsv")}
              </DropdownMenuItem>
              {billingAvailable && (
                <>
                  <DropdownMenuSeparator />
                  <DropdownMenuLabel>{t("contactsPage.filters.audience.label")}</DropdownMenuLabel>
                  <DropdownMenuRadioGroup value={audience} onValueChange={(value) => onAudienceChange?.(value as ContactsAudience)}>
                    <DropdownMenuRadioItem value="all">{t("contactsPage.filters.audience.all")}</DropdownMenuRadioItem>
                    <DropdownMenuRadioItem value="clients">
                      <Wallet className="size-4" aria-hidden="true" />
                      {t("contactsPage.filters.audience.clients")}
                    </DropdownMenuRadioItem>
                  </DropdownMenuRadioGroup>
                </>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        </>
      }
      actions={
        <HeaderButton icon={Plus} label={t("contactsPage.actions.newContact")} labelFrom="xl" variant="default" onClick={onNewContact} />
      }
      mobile={mobileBar}
    />
  )
}
