"use client"

import type React from "react"
import { useState, useEffect, useMemo, useRef, useCallback } from "react"
import dynamic from "next/dynamic"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Badge } from "@/components/ui/badge"
import { ContactAvatar } from "@/components/contact-avatar"
import { Checkbox } from "@/components/ui/checkbox"
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu"
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from "@/components/ui/dialog"
import { Label } from "@/components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from "@/components/ui/alert-dialog"
import { MoreVertical, Phone, Mail, MessageSquare, Users, Loader2, X, Tags, FileText, Paperclip, RotateCcw, Trash2, Pencil, Columns3, StickyNote, UserRound, CalendarDays, KanbanSquare, SlidersHorizontal, UserCheck } from "lucide-react"
import { ContactTypeBadge } from "./contacts/ContactType"
import { contactFiltersFromParams, contactFiltersToParams, EMPTY_CONTACT_FILTERS, hasActiveContactFilters, isContactFilterParam, type ContactFilters } from "./contacts/contactFilters"
import { ContactAgentCell } from "./contacts/ContactAgentCell"
import { ContactsJumpTo, type JumpMode } from "./contacts/ContactsJumpTo"
import { AlsoInChannels, ContactOriginCell, OriginBadge, originLabel, type OriginChoice } from "./contacts/ContactOriginCell"
import { DEFAULT_COLUMN_ORDER, normalizeWidths, resolveColumnOrder, type BuiltinColumnId, type ColumnId } from "./contacts/contactsTableLayout"
import {
  getContactsTableSettings,
  resetMyContactsTableLayout,
  saveContactsListState,
  saveMyContactsTableLayout,
  saveWorkspaceContactsTableLayout,
  type ContactOriginChannel,
  type ContactOriginValue,
  type ContactsTableSettings,
} from "@/lib/api/contact-origins"
import { useContactOrigins } from "@/hooks/useContactOrigins"
import { ContactStagePicker } from "./contacts/ContactStagePicker"
import { matchesStageKeys, type OpportunitiesUpdate } from "./contacts/useContactOpportunityActions"
import { useStageNames } from "@/hooks/usePipelineCatalog"
import { cn } from "@/lib/utils"
import { ActiveFiltersBar } from "./contacts/ActiveFiltersBar"
import { BulkFieldsDialog } from "./contacts/bulk-fields-dialog"
import { usePermission } from "@/hooks/usePermission"
import { getWorkspaceId, workspaceHeaders } from "@/lib/api/auth-token"
import { bulkUpdateContactStage, bulkUpdateContactTags, getContact, updateContact, type ContactAvatarSource, type ContactOpportunity, type ContactType, type ContactTypeSetBy, type ContactUpdate } from "@/lib/api/contacts"
import { ContactProfileDrawer } from "./contacts/profile/ContactProfileDrawer"
import { AgendaMenu } from "./chat/AgendaMenu"
import { AddNoteForm } from "./chat/timeline/AddNoteForm"
import { ContactPipelineDialog } from "./contact-pipeline-dialog"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { CustomChoiceBadge, CustomFieldInput, formatCustomChoice } from "@/components/CustomFieldInput"
import { useContactFieldsStore } from "@/store/useContactFieldsStore"
import type { Tag } from "@/lib/api/tags"
import { useAutosave } from "@/lib/hooks/useAutosave"
import { EditableCell } from "@/components/editable-cell"
import { TagChips } from "@/components/tags/TagChips"
import { TagPicker } from "@/components/tags/TagPicker"
import { useToast } from "@/components/Toast"
import { DataTable, type DataTableColumn, type DataTableSort } from "@/components/ui/data-table"
import { DataTablePagination } from "@/components/ui/data-table-pagination"
import { useTranslation } from "@/hooks/useTranslation"
import { useRouter } from "next/navigation"
import { format } from "date-fns"
import { es } from "date-fns/locale"
import { formatCustomFieldValue } from "@/lib/custom-field-value"

const UniversalImportDialog = dynamic(
  () => import("./import/universal-import-dialog").then((module) => module.UniversalImportDialog),
  { ssr: false },
)
const BulkTagsDialog = dynamic(
  () => import("./contacts/bulk-tags-dialog").then((module) => module.BulkTagsDialog),
  { ssr: false },
)
const BulkTypeDialog = dynamic(
  () => import("./contacts/bulk-type-dialog").then((module) => module.BulkTypeDialog),
  { ssr: false },
)
const BulkStageDialog = dynamic(
  () => import("./opportunities/BulkStageDialog").then((module) => module.BulkStageDialog),
  { ssr: false },
)
const ExtractDocumentDialog = dynamic(
  () => import("./contacts/ExtractDocumentDialog").then((module) => module.ExtractDocumentDialog),
  { ssr: false },
)
const DocumentViewerSheet = dynamic(
  () => import("./contacts/DocumentViewerSheet").then((module) => module.DocumentViewerSheet),
  { ssr: false },
)

interface Contact {
  id: number
  name: string
  email: string | null
  phone: string | null
  source: string
  contact_type: ContactType
  contact_type_set_by: ContactTypeSetBy | null
  customer_since: string | null
  avatar_url?: string | null
  avatar_source?: ContactAvatarSource | null
  custom_data?: Record<string, unknown>
  created_at: string
  updated_at: string
  conversations?: Array<{
    id: number
    last_message_at: string
    last_message_content: string
    channel_id?: number | null
    /** Agente: responsable del chat más reciente. */
    assigned_to?: number | null
    assigned_user_name?: string | null
  }>
  origin?: ContactOriginValue | null
  /** Otros canales en los que tiene chat además del de origen. */
  other_channels?: ContactOriginChannel[]
  origin_channel_id?: number | null
  contact_origin_id?: number | null
  tags?: Tag[]
  opportunities?: ContactOpportunity[]
  blocked_at?: string | null
}

/** Origen en el formulario: "c:<id>" (canal), "o:<id>" (origen manual) o "" (sin cambios / Manual al crear). */
type ContactForm = { name: string; phone: string; email: string; origin: string; custom_data: Record<string, unknown> }

const DEFAULT_FORM: ContactForm = {
  name: "",
  phone: "",
  email: "",
  origin: "",
  custom_data: {},
}

function originFormValue(contact: { origin?: ContactOriginValue | null }): string {
  if (!contact.origin) return ""
  return contact.origin.kind === "channel" ? `c:${contact.origin.id}` : `o:${contact.origin.id}`
}

function originPayload(value: string): { origin_channel_id?: number | null; contact_origin_id?: number | null } {
  const [kind, raw] = value.split(":")
  const id = Number(raw)
  if (!Number.isInteger(id) || id <= 0) return {}
  return kind === "c" ? { origin_channel_id: id, contact_origin_id: null } : { origin_channel_id: null, contact_origin_id: id }
}

function capitalize(value: string): string {
  if (!value) return value
  return value.charAt(0).toUpperCase() + value.slice(1)
}

type SortField = "name" | "phone" | "email" | "source" | "updated_at" | `custom:${string}`
type SortDirection = "asc" | "desc"

interface Column {
  id: ColumnId
  labelKey: string
  width: string
  minWidth: string
}

const BUILTIN_COLUMNS: Record<BuiltinColumnId, Omit<Column, "id">> = {
  // Fija a la izquierda (sticky) y siempre primera: no se arrastra.
  name: { labelKey: "contactsPage.table.name", width: "240px", minWidth: "200px" },
  phone: { labelKey: "contactsPage.table.phone", width: "170px", minWidth: "150px" },
  email: { labelKey: "contactsPage.table.email", width: "220px", minWidth: "160px" },
  origin: { labelKey: "contactsPage.table.origin", width: "170px", minWidth: "130px" },
  contactType: { labelKey: "contactType.label", width: "150px", minWidth: "120px" },
  tags: { labelKey: "Etiquetas", width: "210px", minWidth: "160px" },
  stage: { labelKey: "contactsPage.stage.column", width: "200px", minWidth: "160px" },
  agent: { labelKey: "contactsPage.table.agent", width: "170px", minWidth: "140px" },
  lastContact: { labelKey: "contactsPage.table.lastContact", width: "140px", minWidth: "120px" },
  // Fija a la derecha (sticky) y siempre última: no se arrastra ni se redimensiona.
  // 4 íconos + "⋮" (5 × 28 px + espacios + padding). Siempre este ancho: ver buildColumns.
  actions: { labelKey: "contactsPage.table.actions", width: "184px", minWidth: "184px" },
}

const CUSTOM_COLUMN_WIDTH = "170px"

function defaultWidth(id: ColumnId): string {
  return id.startsWith("custom:") ? CUSTOM_COLUMN_WIDTH : BUILTIN_COLUMNS[id as BuiltinColumnId].width
}

function buildColumns(order: readonly ColumnId[], widths: Record<string, string>): Column[] {
  return order.map((id) => {
    const builtin = id.startsWith("custom:") ? null : BUILTIN_COLUMNS[id as BuiltinColumnId]
    return builtin
      ? // Acciones no se redimensiona: un ancho guardado viejo (150 px de antes del 17/12) la dejaba
        // más angosta que sus íconos, que se desbordaban sobre Etapa.
        { id, ...builtin, width: id === "actions" ? builtin.width : widths[id] ?? builtin.width }
      : { id, labelKey: id.slice("custom:".length), width: widths[id] ?? CUSTOM_COLUMN_WIDTH, minWidth: "130px" }
  })
}

const DEFAULT_COLUMNS: Column[] = buildColumns(DEFAULT_COLUMN_ORDER, {})

const COLUMN_MAX_WIDTH = "560px"

const COLUMN_ORDER_KEY = "contacts-column-order"
const COLUMN_WIDTHS_KEY = "contacts-column-widths"

function workspaceStorageKey(base: string, workspaceId: number | null): string {
  // Columnas custom y sus medidas pertenecen al workspace que definió ese
  // esquema. No se reutiliza la clave histórica global entre workspaces.
  return workspaceId ? `${base}:${workspaceId}` : base
}
const COLUMN_SORT_FIELDS: Partial<Record<ColumnId, SortField>> = {
  name: "name",
  phone: "phone",
  email: "email",
  origin: "source",
  lastContact: "updated_at",
}

/**
 * Campo de orden que corresponde a una columna, o `null` si no es ordenable.
 * Las columnas custom ordenan por `custom:<key>`, que el backend resuelve
 * contra la definición del campo para castear el JSON según su tipo.
 */
function sortFieldForColumn(columnId: ColumnId): SortField | null {
  if (columnId.startsWith("custom:")) return columnId as SortField
  return COLUMN_SORT_FIELDS[columnId] ?? null
}

/**
 * Vista que este navegador guardaba antes de V5.15 (localStorage). Sólo se lee
 * una vez para migrarla al servidor con la regla de columnas nuevas.
 */
function readLegacyLayout(workspaceId: number | null): { order: string[] | null; widths: Record<string, string> } {
  if (typeof window === "undefined") return { order: null, widths: {} }
  try {
    const order = window.localStorage.getItem(workspaceStorageKey(COLUMN_ORDER_KEY, workspaceId))
    const widths = window.localStorage.getItem(workspaceStorageKey(COLUMN_WIDTHS_KEY, workspaceId))
    return {
      order: order ? (JSON.parse(order) as string[]) : null,
      widths: widths ? (JSON.parse(widths) as Record<string, string>) : {},
    }
  } catch {
    return { order: null, widths: {} }
  }
}

function clearLegacyLayout(workspaceId: number | null): void {
  try {
    window.localStorage.removeItem(workspaceStorageKey(COLUMN_ORDER_KEY, workspaceId))
    window.localStorage.removeItem(workspaceStorageKey(COLUMN_WIDTHS_KEY, workspaceId))
  } catch {
    // Sin localStorage no hay nada que limpiar.
  }
}

function getLastContact(contact: Contact): string {
  if (contact.conversations && contact.conversations.length > 0) {
    return format(new Date(contact.conversations[0].last_message_at), "dd/MM/yyyy", { locale: es })
  }
  return format(new Date(contact.created_at), "dd/MM/yyyy", { locale: es })
}

function exportContactsCsv(contacts: Contact[]): void {
  const headers = ["Nombre", "Teléfono", "Email", "Origen", "Agente", "Último contacto"]
  const rows = contacts.map((contact) => [
    contact.name,
    contact.phone || "",
    contact.email || "",
    originLabel(contact.origin, contact.source),
    contact.conversations?.[0]?.assigned_user_name ?? "",
    getLastContact(contact),
  ])
  const csvContent = [headers, ...rows]
    .map((row) => row.map((value) => `"${value}"`).join(","))
    .join("\n")
  const blob = new Blob([csvContent], { type: "text/csv;charset=utf-8;" })
  const link = document.createElement("a")
  link.href = URL.createObjectURL(blob)
  link.download = `contactos_${new Date().toISOString().split("T")[0]}.csv`
  link.click()
  URL.revokeObjectURL(link.href)
}

interface ContactsListProps {
  filters: ContactFilters
  onFiltersChange: (filters: ContactFilters) => void
  /** Avisa que se crearon, editaron, borraron o importaron contactos (p. ej. para refrescar métricas). */
  onContactsChanged?: () => void
  /** Total de contactos con los filtros actuales (botón "Ver N contactos" del filtro en teléfono). */
  onTotalChange?: (total: number) => void
}

export function ContactsList({
  filters,
  onFiltersChange,
  onContactsChanged,
  onTotalChange,
}: ContactsListProps) {
  const { t, language } = useTranslation()
  const router = useRouter()
  const workspaceId = getWorkspaceId()
  const { addToast } = useToast()
  const [contacts, setContacts] = useState<Contact[]>([])
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(20)
  const [sortField, setSortField] = useState<SortField>("updated_at")
  const [sortDirection, setSortDirection] = useState<SortDirection>("desc")
  const [paginationMeta, setPaginationMeta] = useState({
    total: 0,
    current_page: 1,
    last_page: 1,
    from: 0,
    to: 0,
  })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const contactFields = useContactFieldsStore((s) => s.fields)
  const fetchContactFields = useContactFieldsStore((s) => s.fetch)
  const contactFieldsLoaded = useContactFieldsStore((s) => s.loaded)
  useEffect(() => {
    if (!contactFieldsLoaded) fetchContactFields()
  }, [contactFieldsLoaded, fetchContactFields])
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set())

  const [dialogOpen, setDialogOpen] = useState(false)
  const [saving, setSaving] = useState(false)
  const [formData, setFormData] = useState<ContactForm>({ ...DEFAULT_FORM })
  const { origins: originOptions, channels: originChannels } = useContactOrigins()
  const canUpdateContacts = usePermission("contacts.update")
  const canAssignAgent = usePermission("conversations.assign")
  const [formErrors, setFormErrors] = useState<Record<string, string>>({})
  const [editingContact, setEditingContact] = useState<Contact | null>(null)

  // Visor del documento adjunto de un campo tipo archivo. Se guarda el contacto
  // y la clave para que reemplazar o quitar escriba en la celda correcta.
  const [viewerTarget, setViewerTarget] = useState<{
    contactId: number
    key: string
    label: string
    assetId: number
  } | null>(null)
  const [viewerOpen, setViewerOpen] = useState(false)

  const [profileOpen, setProfileOpen] = useState(false)
  const [profileContactId, setProfileContactId] = useState<number | null>(null)
  // Acciones de la fila: nota rápida (popover) y agregar al embudo (diálogo).
  const [noteContactId, setNoteContactId] = useState<number | null>(null)
  const [pipelineContact, setPipelineContact] = useState<Contact | null>(null)

  // Extracción de datos desde un PDF. Vive acá y no en el panel de perfil
  // porque ese es de sólo lectura y no recarga el contacto al confirmar.
  const [extractionContact, setExtractionContact] = useState<Contact | null>(null)

  const [importOpen, setImportOpen] = useState(false)
  const [bulkTagsOpen, setBulkTagsOpen] = useState(false)
  const [bulkFieldsOpen, setBulkFieldsOpen] = useState(false)
  const [bulkStageOpen, setBulkStageOpen] = useState(false)
  const [bulkTypeOpen, setBulkTypeOpen] = useState(false)
  const canChangeStage = usePermission("opportunities.change_stage")
  const canCreateOpportunity = usePermission("opportunities.create")
  const canBulkStage = canChangeStage || canCreateOpportunity
  const [bulkDeleteOpen, setBulkDeleteOpen] = useState(false)
  const [bulkDeleting, setBulkDeleting] = useState(false)

  const requestControllerRef = useRef<AbortController | null>(null)
  /** Último refresco de tipo pedido por contacto: sólo ese puede aplicarse. */
  const typeRefreshRef = useRef(new Map<number, symbol>())
  const contactsRef = useRef(contacts)

  useEffect(() => {
    contactsRef.current = contacts
  }, [contacts])

  type EditableField = "name" | "phone" | "email"
  type EditableCellField = EditableField | `custom:${string}`
  const [editingCell, setEditingCell] = useState<{ contactId: number; field: EditableCellField } | null>(null)

  const customFieldColumns = useMemo<Column[]>(
    () =>
      contactFields.map((f) => ({
        id: `custom:${f.key}` as ColumnId,
        labelKey: f.label,
        width: CUSTOM_COLUMN_WIDTH,
        minWidth: "130px",
      })),
    [contactFields],
  )

  const [columns, setColumns] = useState<Column[]>(DEFAULT_COLUMNS)
  // Vista y estado del listado guardados en el servidor (por usuario y del workspace).
  const [tableSettings, setTableSettings] = useState<ContactsTableSettings | null>(null)
  const [settingsLoaded, setSettingsLoaded] = useState(false)
  const canCustomizeColumns = tableSettings?.can_customize ?? false
  // Sólo los cambios hechos a mano se guardan (no la carga inicial ni los campos nuevos).
  const layoutDirtyRef = useRef(false)
  // Sube cada vez que se aplica una vista guardada: la vista llega del servidor después de
  // que los campos ya estaban cargados y pisaba las columnas nuevas (y dejaba las archivadas).
  const [layoutVersion, setLayoutVersion] = useState(0)
  // La página restaurada sobrevive al "volver a la página 1" que dispara cambiar los criterios.
  const restoringRef = useRef(false)

  const applyLayout = useCallback((settings: ContactsTableSettings | null, legacy: { order: string[] | null; widths: Record<string, string> }) => {
    const { order, source } = resolveColumnOrder({
      user: settings?.user?.order,
      workspace: settings?.tenant_default?.order,
      legacy: legacy.order,
    })
    const widths = normalizeWidths(
      source === "user" ? settings?.user?.widths
        : source === "workspace" ? settings?.tenant_default?.widths
        : source === "legacy" ? legacy.widths
        : {},
    )
    setColumns(buildColumns(order, widths))
    setLayoutVersion((version) => version + 1)
    return { order, widths, source }
  }, [])

  useEffect(() => {
    let cancelled = false
    const legacy = readLegacyLayout(workspaceId)
    getContactsTableSettings()
      .then((settings) => {
        if (cancelled) return
        setTableSettings(settings)
        const { order, widths, source } = applyLayout(settings, legacy)
        // La vista vieja de este navegador pasa a ser la del usuario (una sola vez).
        if (source === "legacy" && settings.can_customize) {
          void saveMyContactsTableLayout({ order, widths })
            .then(() => {
              clearLegacyLayout(workspaceId)
              setTableSettings((current) => (current ? { ...current, user: { order, widths } } : current))
            })
            .catch(() => undefined)
        }

        const state = settings.list_state
        if (state) {
          const urlHasFilters = typeof window !== "undefined"
            && Array.from(new URLSearchParams(window.location.search).keys()).some(isContactFilterParam)
          restoringRef.current = true
          setPerPage(state.per_page)
          setSortField(state.sort_by as SortField)
          setSortDirection(state.sort_dir)
          if (!urlHasFilters) {
            setPage(state.page)
            if (state.filters) onFiltersChange(contactFiltersFromParams(new URLSearchParams(state.filters)))
          }
        }
      })
      .catch(() => {
        if (!cancelled) applyLayout(null, legacy)
      })
      .finally(() => {
        if (!cancelled) setSettingsLoaded(true)
      })
    return () => {
      cancelled = true
    }
    // Se lee una vez por workspace; los filtros restaurados no deben re-disparar la carga.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [workspaceId, applyLayout])

  useEffect(() => {
    if (!contactFieldsLoaded) return
    setColumns((prev) => {
      const validCustomIds = new Set(customFieldColumns.map((column) => column.id))
      const sanitized = prev.filter(
        (column) => !column.id.startsWith("custom:") || validCustomIds.has(column.id),
      )
      const knownIds = new Set(sanitized.map((c) => c.id))
      const additions = customFieldColumns.filter((c) => !knownIds.has(c.id))
      const withLabels = sanitized.map((c) => {
        const next = customFieldColumns.find((cf) => cf.id === c.id)
        return next ? { ...c, labelKey: next.labelKey } : c
      })
      if (additions.length === 0) return withLabels
      const actionsIndex = withLabels.findIndex((c) => c.id === "actions")
      if (actionsIndex === -1) return [...withLabels, ...additions]
      return [...withLabels.slice(0, actionsIndex), ...additions, ...withLabels.slice(actionsIndex)]
    })
  }, [contactFieldsLoaded, customFieldColumns, layoutVersion])

  // Guarda la vista propia (orden y anchos) un rato después del último cambio.
  useEffect(() => {
    if (!layoutDirtyRef.current || !canCustomizeColumns) return
    const layout = {
      order: columns.map((column) => column.id),
      widths: Object.fromEntries(columns.map((column) => [column.id, column.width])),
    }
    const timeout = setTimeout(() => {
      layoutDirtyRef.current = false
      saveMyContactsTableLayout(layout)
        .then(() => setTableSettings((current) => (current ? { ...current, user: layout } : current)))
        .catch(() => addToast({ type: "error", title: t("contactsPage.columns.saveError") }))
    }, 700)
    return () => clearTimeout(timeout)
  }, [columns, canCustomizeColumns, addToast, t])

  const changeColumns = (update: (current: Column[]) => Column[]): void => {
    if (!canCustomizeColumns) return
    layoutDirtyRef.current = true
    setColumns(update)
  }

  const currentLayout = () => ({
    order: columns.map((column) => column.id),
    widths: Object.fromEntries(columns.map((column) => [column.id, column.width])),
  })

  const saveAsWorkspaceDefault = async (): Promise<void> => {
    const layout = currentLayout()
    try {
      await saveWorkspaceContactsTableLayout(layout)
      setTableSettings((current) => (current ? { ...current, tenant_default: layout } : current))
      addToast({ type: "success", title: t("contactsPage.columns.workspaceSaved") })
    } catch {
      addToast({ type: "error", title: t("contactsPage.columns.saveError") })
    }
  }

  const backToWorkspaceDefault = async (): Promise<void> => {
    try {
      await resetMyContactsTableLayout()
      const next = tableSettings ? { ...tableSettings, user: null } : null
      setTableSettings(next)
      layoutDirtyRef.current = false
      applyLayout(next, { order: null, widths: {} })
    } catch {
      addToast({ type: "error", title: t("contactsPage.columns.saveError") })
    }
  }

  // Si el campo por el que se estaba ordenando se eliminó, el backend cae a su
  // orden por defecto pero el front seguiría marcando una columna que ya no
  // existe. Se vuelve al orden inicial para que lo mostrado y lo pedido coincidan.
  useEffect(() => {
    if (!contactFieldsLoaded || !sortField.startsWith("custom:")) return
    if (customFieldColumns.some((column) => column.id === sortField)) return
    setSortField("updated_at")
    setSortDirection("desc")
  }, [contactFieldsLoaded, customFieldColumns, sortField])

  const columnLabel = (column: Column) =>
    column.id === "tags"
      ? "Etiquetas"
      : column.id.startsWith("custom:")
        // El nombre vivo del campo (los fijos pueden estar renombrados); la clave sólo mientras cargan.
        ? capitalize(contactFields.find((field) => `custom:${field.key}` === column.id)?.label ?? column.labelKey)
        : t(column.labelKey)

  const resetColumnWidths = (): void => {
    changeColumns((current) => current.map((column) => ({ ...column, width: defaultWidth(column.id) })))
  }

  const sortedColumn = columns.find((column) => sortFieldForColumn(column.id) === sortField)
  const tableSort: DataTableSort | null = sortedColumn ? { columnId: sortedColumn.id, direction: sortDirection } : null

  const handleSortChange = ({ columnId, direction }: DataTableSort): void => {
    const nextSortField = sortFieldForColumn(columnId as ColumnId)
    if (!nextSortField) return
    setSortField(nextSortField)
    setSortDirection(direction)
  }

  const handleOriginChange = (contact: Contact, choice: OriginChoice): void => {
    const previous = { origin: contact.origin, origin_channel_id: contact.origin_channel_id, contact_origin_id: contact.contact_origin_id, source: contact.source }
    const channel = choice.origin_channel_id ? originChannels.find((item) => item.id === choice.origin_channel_id) : null
    const manual = choice.contact_origin_id ? originOptions.find((item) => item.id === choice.contact_origin_id) : null
    const origin: ContactOriginValue | null = channel
      ? { kind: "channel", id: channel.id, name: channel.name, channel_type: channel.channel_type }
      : manual ? { kind: manual.kind, id: manual.id, name: manual.name, channel_type: null } : null
    setContacts((prev) => prev.map((c) => (c.id === contact.id ? { ...c, ...choice, origin } : c)))
    saveAutosave({ id: contact.id, updates: choice, rollback: previous })
  }

  const handleAgentAssigned = (contactId: number, user: { id: number; name: string }): void => {
    setContacts((prev) => prev.map((contact) => {
      if (contact.id !== contactId || !contact.conversations?.[0]) return contact
      const [latest, ...rest] = contact.conversations
      return { ...contact, conversations: [{ ...latest, assigned_to: user.id, assigned_user_name: user.name }, ...rest] }
    }))
  }

  const { save: saveAutosave } = useAutosave<{ id: number; updates: ContactUpdate; rollback: Partial<Contact> }>({
    onSave: async ({ id, updates }) => {
      const updated = await updateContact(id, updates)
      // La edición no cambia las conversaciones: se conservan las que ya muestra la fila.
      setContacts((prev) => prev.map((c) => (c.id === id ? { ...c, ...updated, conversations: c.conversations } : c)))
    },
    onError: ({ id, rollback }) => {
      setContacts((prev) => prev.map((c) => (c.id === id ? { ...c, ...rollback } : c)))
    },
  })

  const handleCellSave = (contact: Contact, field: EditableField, rawValue: string): void => {
    const trimmed = rawValue.trim()
    let nextValue: string | null = trimmed

    if (field === "name") {
      if (!trimmed) {
        addToast({ type: "error", title: "El nombre no puede estar vacío" })
        return
      }
    } else if (field === "email") {
      if (trimmed && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmed)) {
        addToast({ type: "error", title: "Email inválido" })
        return
      }
      nextValue = trimmed || null
    } else if (field === "phone") {
      nextValue = trimmed || null
    }

    const previousValue = contact[field as keyof Contact]
    setContacts((prev) => prev.map((c) => (c.id === contact.id ? { ...c, [field]: nextValue } : c)))
    setEditingCell(null)
    saveAutosave({
      id: contact.id,
      updates: { [field]: nextValue } as ContactUpdate,
      rollback: { [field]: previousValue } as Partial<Contact>,
    })
  }

  const handleCustomCellSave = (contact: Contact, key: string, nextValue: unknown): void => {
    const previousCustomData = contact.custom_data ?? {}
    const current = previousCustomData[key]
    const normalized = nextValue === "" ? null : nextValue
    if (JSON.stringify(current ?? null) === JSON.stringify(normalized ?? null)) {
      return
    }

    const nextCustomData = { ...previousCustomData, [key]: normalized }
    setContacts((prev) =>
      prev.map((c) => (c.id === contact.id ? { ...c, custom_data: nextCustomData } : c)),
    )
    saveAutosave({
      id: contact.id,
      updates: { custom_data: { [key]: normalized } },
      rollback: { custom_data: previousCustomData },
    })
  }

  const listCriteria = useMemo(() => {
    const queryParams = contactFiltersToParams(filters)
    queryParams.append("per_page", String(perPage))
    queryParams.append("sort_by", sortField)
    queryParams.append("sort_dir", sortDirection)
    return queryParams.toString()
  }, [filters, perPage, sortField, sortDirection])

  const contactsQuery = useMemo(() => `${listCriteria}&page=${page}`, [listCriteria, page])

  const fetchContacts = useCallback(async (): Promise<void> => {
    requestControllerRef.current?.abort()
    const controller = new AbortController()
    requestControllerRef.current = controller
    setLoading(true)
    setError(null)
    try {
      const response = await fetch(`/api/contacts?${contactsQuery}`, {
        headers: workspaceHeaders(),
        signal: controller.signal,
      })
      if (!response.ok) throw new Error("No se pudieron cargar los contactos.")
      const result = await response.json()
      if (controller.signal.aborted) return
      setContacts(result.data || [])
      setPaginationMeta({
        total: result.meta?.total ?? 0,
        current_page: result.meta?.current_page ?? page,
        last_page: result.meta?.last_page ?? 1,
        from: result.meta?.from ?? 0,
        to: result.meta?.to ?? 0,
      })
      onTotalChange?.(result.meta?.total ?? 0)
    } catch (err) {
      if (controller.signal.aborted) return
      setError(err instanceof Error ? err.message : "No se pudieron cargar los contactos.")
    } finally {
      if (requestControllerRef.current === controller) {
        requestControllerRef.current = null
        setLoading(false)
      }
    }
  }, [contactsQuery, page, onTotalChange])

  const refreshAfterChange = (): void => {
    void fetchContacts()
    onContactsChanged?.()
  }

  const listCriteriaRef = useRef(listCriteria)
  useEffect(() => {
    if (listCriteriaRef.current === listCriteria) return
    listCriteriaRef.current = listCriteria
    // Al restaurar lo guardado, los criterios cambian junto con la página: no se vuelve a la 1.
    if (restoringRef.current) {
      restoringRef.current = false
      return
    }
    setPage(1)
  }, [listCriteria])

  useEffect(() => {
    if (!settingsLoaded) return
    const timeout = setTimeout(() => void fetchContacts(), 300)
    return () => {
      clearTimeout(timeout)
      requestControllerRef.current?.abort()
    }
  }, [fetchContacts, settingsLoaded])

  // Página, tamaño, orden y filtros se recuerdan por usuario (al volver o actualizar, queda ahí).
  // Se compara el texto de los filtros, no el objeto: si no, cada render reinicia la espera.
  const filtersKey = contactFiltersToParams(filters).toString()
  const pendingListStateRef = useRef<Parameters<typeof saveContactsListState>[0] | null>(null)
  const flushListState = useCallback(() => {
    const pending = pendingListStateRef.current
    if (!pending) return
    pendingListStateRef.current = null
    void saveContactsListState(pending).catch(() => undefined)
  }, [])
  useEffect(() => {
    if (!settingsLoaded) return
    pendingListStateRef.current = {
      per_page: perPage,
      page,
      sort_by: sortField,
      sort_dir: sortDirection,
      filters: filtersKey || null,
    }
    const timeout = setTimeout(() => {
      restoringRef.current = false
      flushListState()
    }, 800)
    return () => clearTimeout(timeout)
  }, [settingsLoaded, perPage, page, sortField, sortDirection, filtersKey, flushListState])
  // Si se sale de Contactos antes de que venza la espera, se guarda igual.
  useEffect(() => flushListState, [flushListState])

  // Si la página guardada ya no existe (se borraron contactos o cambió el filtro), se va a la última.
  useEffect(() => {
    if (!loading && paginationMeta.last_page > 0 && page > paginationMeta.last_page) setPage(paginationMeta.last_page)
  }, [loading, page, paginationMeta.last_page])

  // Listen to compact header events
  useEffect(() => {
    const handleNewContact = () => setDialogOpen(true)
    const handleExportCsv = () => exportContactsCsv(contactsRef.current)
    const handleImportCsv = () => setImportOpen(true)
    window.addEventListener("contacts-new-contact", handleNewContact)
    window.addEventListener("contacts-export-csv", handleExportCsv)
    window.addEventListener("contacts-import-csv", handleImportCsv)
    return () => {
      window.removeEventListener("contacts-new-contact", handleNewContact)
      window.removeEventListener("contacts-export-csv", handleExportCsv)
      window.removeEventListener("contacts-import-csv", handleImportCsv)
    }
  }, [])

  const handleSaveContact = async () => {
    const errors: Record<string, string> = {}
    if (!formData.name.trim()) errors.name = "El nombre es obligatorio"
    if (formData.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(formData.email)) {
      errors.email = "Email inválido"
    }
    if (Object.keys(errors).length > 0) {
      setFormErrors(errors)
      return
    }

    setSaving(true)
    setFormErrors({})

    const isEdit = !!editingContact
    const url = isEdit ? `/api/contacts/${editingContact.id}` : "/api/contacts"
    const method = isEdit ? "PUT" : "POST"

    try {
      const response = await fetch(url, {
        method,
        headers: {
          "Content-Type": "application/json",
          ...workspaceHeaders(),
        },
        body: JSON.stringify({
          name: formData.name.trim(),
          phone: formData.phone.trim() || null,
          email: formData.email.trim() || null,
          ...originPayload(formData.origin),
          custom_data: formData.custom_data ?? {},
        }),
      })

      if (!response.ok) {
        const result = await response.json().catch(() => ({}))
        if (result.errors) {
          setFormErrors(
            Object.fromEntries(
              Object.entries(result.errors).map(([k, v]) => [k, Array.isArray(v) ? v[0] : String(v)])
            )
          )
        } else {
          setFormErrors({ _general: result.message || (isEdit ? "No se pudo actualizar el contacto." : "No se pudo crear el contacto.") })
        }
        return
      }

      setDialogOpen(false)
      setEditingContact(null)
      setFormData({ ...DEFAULT_FORM })
      refreshAfterChange()
    } catch {
      setFormErrors({ _general: "Error de conexión. Revisá tu conexión e intentá de nuevo." })
    } finally {
      setSaving(false)
    }
  }

  const openEditDialog = (contact: Contact) => {
    setEditingContact(contact)
    setFormData({
      name: contact.name,
      phone: contact.phone || "",
      email: contact.email || "",
      origin: originFormValue(contact),
      custom_data: (contact.custom_data as Record<string, unknown>) ?? {},
    })
    setFormErrors({})
    setDialogOpen(true)
  }

  /** "Ver perfil": el mismo panel ancho que desde el chat. */
  const openProfileSheet = (contact: Contact) => {
    setProfileContactId(contact.id)
    setProfileOpen(true)
  }

  const openContactConversation = (contact: Contact) => {
    const conversationId = contact.conversations?.[0]?.id
    if (conversationId) router.push(`/chats?chat=${conversationId}`)
  }

  const handleBulkDelete = async () => {
    const ids = Array.from(selectedIds)
    if (ids.length === 0) return
    setBulkDeleting(true)
    try {
      const results = await Promise.allSettled(
        ids.map((id) =>
          fetch(`/api/contacts/${id}`, {
            method: "DELETE",
            headers: workspaceHeaders(),
          }).then((response) => {
            if (!response.ok) throw new Error(String(response.status))
            return response
          })
        )
      )
      const deleted = results.filter((result) => result.status === "fulfilled").length
      const failed = results.length - deleted

      if (failed === 0) {
        addToast({ type: "success", title: t("contactsPage.bulk.delete.success", { count: deleted }) })
      } else if (deleted === 0) {
        addToast({ type: "error", title: t("contactsPage.bulk.delete.error") })
      } else {
        addToast({ type: "info", title: t("contactsPage.bulk.delete.partial", { deleted, failed }) })
      }

      setBulkDeleteOpen(false)
      setSelectedIds(new Set())
      refreshAfterChange()
    } finally {
      setBulkDeleting(false)
    }
  }


  const updateContactTags = (contactId: number, tags: Tag[]): void => {
    setContacts((prev) => prev.map((contact) => (contact.id === contactId ? { ...contact, tags } : contact)))
  }

  const applyContactType = (contactId: number, { contact_type, contact_type_set_by, customer_since }: Pick<Contact, "contact_type" | "contact_type_set_by" | "customer_since">): void => {
    const fields = { contact_type, contact_type_set_by, customer_since }
    // Descarta los refrescos en vuelo: traen un tipo anterior a este.
    typeRefreshRef.current.delete(contactId)
    setContacts((prev) => prev.map((contact) => (contact.id === contactId ? { ...contact, ...fields } : contact)))
  }

  // Ganar, reabrir o borrar una oportunidad puede cambiar el tipo en el backend.
  const handleOpportunitySaved = async (contactId: number): Promise<void> => {
    onContactsChanged?.()
    const request = Symbol()
    typeRefreshRef.current.set(contactId, request)
    try {
      const updated = await getContact(contactId)
      if (typeRefreshRef.current.get(contactId) === request) applyContactType(contactId, updated)
    } catch (error) {
      if (typeRefreshRef.current.get(contactId) !== request) return
      typeRefreshRef.current.delete(contactId)
      addToast({ type: "error", title: t("contactType.refreshError"), description: error instanceof Error ? error.message : undefined })
    }
  }

  const updateContactOpportunities = (contactId: number, update: OpportunitiesUpdate): void => {
    const apply = <T extends Contact>(contact: T): T => ({ ...contact, opportunities: update(contact.opportunities ?? []) })
    setContacts((prev) => prev.map((contact) => (contact.id === contactId ? apply(contact) : contact)))
  }

  /** Bloqueo hecho desde el perfil: la fila muestra el badge sin recargar. */
  const updateContactBlocked = (contactId: number, blockedAt: string | null): void => {
    setContacts((prev) => prev.map((contact) => (contact.id === contactId ? { ...contact, blocked_at: blockedAt } : contact)))
  }

  // La fila que deja de coincidir con el filtro de etapa o de tipo queda atenuada hasta el próximo fetch.
  const leftFilters = (contact: Contact): boolean =>
    !matchesStageKeys(contact.opportunities, filters.stages)
    || (filters.contactTypes.length > 0 && !filters.contactTypes.includes(contact.contact_type))

  const filteredContacts = contacts
  const isInitialLoading = loading && contacts.length === 0 && !error
  // Distingue "no hay resultados para estos filtros" de "todavía no hay contactos".
  const hasActiveFilters = hasActiveContactFilters(filters)
  const onlySearchActive = hasActiveFilters && !hasActiveContactFilters({ ...filters, search: "" })
  const stageNames = useStageNames(filters.stages, t("contactsPage.stage.filterNone"))

  const renderCell = (contact: Contact, columnId: ColumnId): React.ReactNode => {
    switch (columnId) {
      case "name":
        return (
          <div className="flex items-center gap-3">
            <button
              type="button"
              onClick={() => openContactConversation(contact)}
              disabled={!contact.conversations?.[0]?.id}
              className="shrink-0 rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 disabled:cursor-default"
              title={contact.conversations?.[0]?.id ? "Abrir conversación" : "Sin conversación"}
            >
              <ContactAvatar
                contactId={contact.id}
                name={contact.name}
                imageUrl={contact.avatar_url}
                className="w-9 h-9"
                fallbackClassName="text-xs font-bold"
              />
            </button>
            <div className="min-w-0 flex-1">
              <EditableCell
                type="text"
                value={contact.name}
                isEditing={editingCell?.contactId === contact.id && editingCell?.field === "name"}
                onEditStart={() => setEditingCell({ contactId: contact.id, field: "name" })}
                onCancel={() => setEditingCell(null)}
                onSave={(val) => handleCellSave(contact, "name", val)}
                renderDisplay={(val) => (
                  <div className="flex min-w-0 items-center gap-1.5">
                    <p className="font-semibold text-sm truncate">{val}</p>
                    {contact.blocked_at && (
                      <Badge variant="destructive" className="shrink-0 px-1.5 py-0 text-[10px]">Bloqueado</Badge>
                    )}
                  </div>
                )}
                className="px-1"
              />
              {contact.conversations && contact.conversations.length > 0 ? (
                <button
                  type="button"
                  onClick={() => openContactConversation(contact)}
                  className="block max-w-[180px] truncate rounded px-1 text-left text-xs text-muted-foreground hover:bg-muted/60 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  title="Abrir conversación"
                >
                  {contact.conversations[0].last_message_content}
                </button>
              ) : null}
            </div>
          </div>
        )
      case "phone":
        return (
          <EditableCell
            type="text"
            value={contact.phone || ""}
            placeholder="+54 9 11 1234-5678"
            isEditing={editingCell?.contactId === contact.id && editingCell?.field === "phone"}
            onEditStart={() => setEditingCell({ contactId: contact.id, field: "phone" })}
            onCancel={() => setEditingCell(null)}
            onSave={(val) => handleCellSave(contact, "phone", val)}
            renderDisplay={(val) =>
              val ? (
                <div className="flex items-center gap-2 whitespace-nowrap">
                  <MessageSquare className="w-4 h-4 text-green-500 flex-shrink-0" />
                  <span className="text-sm tabular-nums">{val}</span>
                </div>
              ) : (
                <span className="text-muted-foreground text-sm">—</span>
              )
            }
          />
        )
      case "email":
        return (
          <EditableCell
            type="text"
            value={contact.email || ""}
            placeholder="email@dominio.com"
            isEditing={editingCell?.contactId === contact.id && editingCell?.field === "email"}
            onEditStart={() => setEditingCell({ contactId: contact.id, field: "email" })}
            onCancel={() => setEditingCell(null)}
            onSave={(val) => handleCellSave(contact, "email", val)}
            renderDisplay={(val) =>
              val ? <span className="text-sm text-muted-foreground">{val}</span> : <span className="text-muted-foreground">—</span>
            }
          />
        )
      case "origin":
        return (
          <ContactOriginCell
            origin={contact.origin}
            otherChannels={contact.other_channels}
            source={contact.source}
            canEdit={canUpdateContacts}
            onChange={(choice) => handleOriginChange(contact, choice)}
          />
        )
      case "contactType":
        return <ContactTypeBadge type={contact.contact_type} />
      case "agent": {
        const latest = contact.conversations?.[0]
        return (
          <ContactAgentCell
            contactName={contact.name}
            conversationId={latest?.id ?? null}
            channelId={latest?.channel_id ?? null}
            agentId={latest?.assigned_to ?? null}
            agentName={latest?.assigned_user_name ?? null}
            canAssign={canAssignAgent}
            onAssigned={(user) => handleAgentAssigned(contact.id, user)}
          />
        )
      }
      case "tags":
        return (
          <div className="flex items-center gap-2">
            <TagChips tags={contact.tags} maxVisible={2} />
            <TagPicker
              target="contact"
              targetId={contact.id}
              value={contact.tags || []}
              onChange={(tags) => updateContactTags(contact.id, tags)}
              buttonLabel=""
              compact
            />
          </div>
        )
      case "stage":
        return (
          <ContactStagePicker
            contact={contact}
            opportunities={contact.opportunities ?? []}
            onChange={(update) => updateContactOpportunities(contact.id, update)}
            onSaved={() => void handleOpportunitySaved(contact.id)}
          />
        )
      case "lastContact":
        return <span className="text-sm text-muted-foreground tabular-nums">{getLastContact(contact)}</span>
      case "actions": {
        const telHref = contact.phone ? `tel:${contact.phone.replace(/[^\d+]/g, "")}` : undefined
        const mailHref = contact.email ? `mailto:${contact.email}` : undefined
        const conversationId = contact.conversations?.[0]?.id
        // Íconos con tooltip, siempre en el mismo orden: nota | chat | perfil | agenda | ⋮.
        const iconButton = "h-7 w-7 p-0 text-muted-foreground hover:text-foreground"
        const withTip = (label: string, node: React.ReactNode) => (
          <Tooltip>
            <TooltipTrigger asChild>{node}</TooltipTrigger>
            <TooltipContent side="top">{label}</TooltipContent>
          </Tooltip>
        )
        return (
          <div className="flex items-center justify-end gap-0.5" role="group" aria-label={`Acciones para ${contact.name}`}>
            <Popover open={noteContactId === contact.id} onOpenChange={(open) => setNoteContactId(open ? contact.id : null)}>
              {withTip("Agregar nota", (
                <PopoverTrigger asChild>
                  <Button variant="ghost" size="sm" className={iconButton} aria-label={`Agregar nota a ${contact.name}`}>
                    <StickyNote className="w-3.5 h-3.5" aria-hidden="true" />
                  </Button>
                </PopoverTrigger>
              ))}
              <PopoverContent align="end" className="w-80">
                <p className="mb-2 text-sm font-medium">Nota para {contact.name}</p>
                <AddNoteForm
                  contactId={contact.id}
                  autoFocus
                  onCreated={() => {
                    setNoteContactId(null)
                    addToast({ type: "success", title: "Nota agregada", description: contact.name })
                  }}
                />
              </PopoverContent>
            </Popover>
            {withTip(conversationId ? "Ir al chat" : "Sin conversación", (
              <Button
                variant="ghost"
                size="sm"
                disabled={!conversationId}
                onClick={() => conversationId && router.push(`/chats?chat=${conversationId}`)}
                className={iconButton}
                aria-label={conversationId ? `Ir al chat con ${contact.name}` : "Sin conversación"}
              >
                <MessageSquare className="w-3.5 h-3.5" aria-hidden="true" />
              </Button>
            ))}
            {withTip("Ver perfil", (
              <Button variant="ghost" size="sm" className={iconButton} onClick={() => openProfileSheet(contact)} aria-label={`Ver perfil de ${contact.name}`}>
                <UserRound className="w-3.5 h-3.5" aria-hidden="true" />
              </Button>
            ))}
            <AgendaMenu
              relation={{ type: "contact", id: contact.id, label: contact.name }}
              trigger={
                <Button variant="ghost" size="sm" className={iconButton} title="Agenda: tarea, reunión o turno" aria-label={`Agenda para ${contact.name}`}>
                  <CalendarDays className="w-3.5 h-3.5" aria-hidden="true" />
                </Button>
              }
            />
            {/* A la vista lo más usado (nota, chat, perfil, agenda); mail, llamar, pipeline, editar y
                extraer datos quedan en "⋮". Bloquear y eliminar viven sólo en el perfil. */}
            <DropdownMenu modal={false}>
              <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="sm" className={iconButton} aria-label={`Más acciones para ${contact.name}`}>
                  <MoreVertical className="w-3.5 h-3.5" aria-hidden="true" />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                {mailHref ? (
                  <DropdownMenuItem asChild>
                    <a href={mailHref}><Mail className="size-4" aria-hidden="true" />Enviar mail</a>
                  </DropdownMenuItem>
                ) : (
                  <DropdownMenuItem disabled><Mail className="size-4" aria-hidden="true" />Sin email</DropdownMenuItem>
                )}
                {telHref ? (
                  <DropdownMenuItem asChild>
                    <a href={telHref}><Phone className="size-4" aria-hidden="true" />Llamar</a>
                  </DropdownMenuItem>
                ) : (
                  <DropdownMenuItem disabled><Phone className="size-4" aria-hidden="true" />Sin teléfono</DropdownMenuItem>
                )}
                {canBulkStage && (
                  <DropdownMenuItem onSelect={() => setPipelineContact(contact)}>
                    <KanbanSquare className="size-4" aria-hidden="true" />Agregar a pipeline
                  </DropdownMenuItem>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem onClick={() => openEditDialog(contact)}>
                  <Pencil className="size-4" aria-hidden="true" />Editar
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => setExtractionContact(contact)}>
                  <FileText className="size-4" aria-hidden="true" />Extraer datos de un PDF
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </div>
        )
      }
      default: {
        if (typeof columnId === "string" && columnId.startsWith("custom:")) {
          const key = columnId.slice("custom:".length)
          const field = contactFields.find((f) => f.key === key)
          const raw = (contact.custom_data ?? {})[key]

          if (!field) {
            return (
              <span className="truncate text-sm text-foreground">
                {formatCustomFieldValue(raw, undefined, { t, language })}
              </span>
            )
          }

          const isEditingThis = editingCell?.contactId === contact.id && editingCell.field === columnId

          if (isEditingThis) {
            if (field.type === "repeater") {
              return (
                <Popover open onOpenChange={(open) => { if (!open) setEditingCell(null) }}>
                  <PopoverTrigger asChild>
                    <button
                      type="button"
                      className="w-full truncate rounded px-1 py-0.5 text-left text-sm text-foreground transition-colors hover:bg-muted/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring/50"
                      aria-label={`Editar ${field.label}`}
                    >
                      {formatCustomFieldValue(raw, field.type, { t, language, currency: field.options?.currency })}
                    </button>
                  </PopoverTrigger>
                  <PopoverContent
                    align="start"
                    sideOffset={6}
                    collisionPadding={24}
                    sticky="always"
                    className="w-auto max-w-[calc(100vw-2rem)] overflow-hidden p-0"
                  >
                    <CustomFieldInput
                      field={field}
                      value={raw}
                      compact
                      onChange={(next) => handleCustomCellSave(contact, key, next)}
                    />
                  </PopoverContent>
                </Popover>
              )
            }

            // Tipos que despliegan portales (Select/Radix) o múltiples controles no
            // deben cerrarse en blur, porque interactuar con el portal dispara blur.
            const usesPortal = field.type === "select" || field.type === "multi_select" || field.options?.picker === "zone" || field.options?.picker === "city"
            return (
              <div
                onBlur={(e) => {
                  if (usesPortal) return
                  if (!e.currentTarget.contains(e.relatedTarget as Node)) {
                    setEditingCell(null)
                  }
                }}
                onKeyDown={(e) => {
                  // En multi_select, Enter alterna opciones dentro del picker; cerrar
                  // la edición lo maneja onPickerClose al cerrar el desplegable.
                  if (e.key === "Enter" && field.type === "multi_select") return
                  if (e.key === "Escape" || e.key === "Enter") setEditingCell(null)
                }}
              >
                <CustomFieldInput
                  field={{ ...field, label: "" }}
                  value={raw}
                  autoOpen
                  onPickerClose={() => setEditingCell(null)}
                  onChange={(next) => {
                    handleCustomCellSave(contact, key, next)
                    // Single-value pickers terminan la edición tras elegir.
                    if (field.type === "select" || field.type === "boolean") {
                      setEditingCell(null)
                    }
                  }}
                />
              </div>
            )
          }

          // Un campo tipo archivo se consulta mucho más de lo que se reemplaza,
          // así que el click abre el documento en vez del uploader. Cambiar el
          // archivo se hace desde el propio visor.
          if (field.type === "file") {
            const assetId = typeof raw === "number" ? raw : null

            if (assetId === null) {
              return (
                <button
                  type="button"
                  className="flex w-full items-center gap-1.5 rounded px-1 py-0.5 text-left text-sm text-muted-foreground transition-colors hover:bg-muted/60 hover:text-foreground focus-visible:ring-ring/50 focus-visible:ring-2 focus-visible:outline-none"
                  onClick={() => setEditingCell({ contactId: contact.id, field: columnId })}
                >
                  <Paperclip className="h-3.5 w-3.5 shrink-0" aria-hidden />
                  Subir archivo
                </button>
              )
            }

            return (
              <button
                type="button"
                className="flex w-full items-center gap-1.5 rounded px-1 py-0.5 text-left text-sm text-foreground transition-colors hover:bg-muted/60 focus-visible:ring-ring/50 focus-visible:ring-2 focus-visible:outline-none"
                aria-label={`Ver ${field.label} de ${contact.name}`}
                onClick={() => {
                  setViewerTarget({ contactId: contact.id, key, label: field.label, assetId })
                  setViewerOpen(true)
                }}
              >
                <FileText className="h-3.5 w-3.5 shrink-0 text-muted-foreground" aria-hidden />
                <span className="truncate">Ver documento</span>
              </button>
            )
          }

          return (
            <button
              type="button"
              className="w-full text-left rounded px-1 py-0.5 outline-none hover:bg-muted/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 transition-colors truncate text-sm text-foreground"
              aria-label={`Editar ${field.label} de ${contact.name}`}
              onClick={() => setEditingCell({ contactId: contact.id, field: columnId })}
            >
              {field.type === "select"
                ? raw === null || raw === undefined || raw === ""
                  ? "—"
                  : <CustomChoiceBadge choice={String(raw)} color={field.options?.choice_colors?.[String(raw)]} />
                : formatCustomFieldValue(raw, field.type, { t, language, currency: field.options?.currency })}
            </button>
          )
        }
        return null
      }
    }
  }

  const tableColumns = columns.map((column): DataTableColumn<Contact> => {
    const columnSortField = sortFieldForColumn(column.id)
    return {
      id: column.id,
      header: columnLabel(column),
      cell: (contact) => renderCell(contact, column.id),
      sortable: columnSortField !== null,
      // "Último contacto" ordena por updated_at: lo útil primero es lo más reciente.
      defaultSortDirection: columnSortField === "updated_at" ? "desc" : "asc",
      // Nombre fijo a la izquierda y Acciones a la derecha; el resto se mueve si el rol lo permite.
      draggable: canCustomizeColumns && column.id !== "actions" && column.id !== "name",
      resizable: canCustomizeColumns && column.id !== "actions",
      width: column.width,
      minWidth: column.minWidth,
      maxWidth: COLUMN_MAX_WIDTH,
      align: column.id === "actions" ? "right" : undefined,
      // Acciones pegadas a la derecha al desplazar la tabla en horizontal (con el fondo de la fila).
      ...(column.id === "actions"
        ? {
            className: "sticky right-0 z-[1] overflow-hidden bg-background shadow-[-6px_0_6px_-6px_rgba(0,0,0,0.18)] group-hover/row:bg-muted group-data-[state=selected]/row:bg-muted",
            headerClassName: "sticky right-0 z-[2] bg-background shadow-[-6px_0_6px_-6px_rgba(0,0,0,0.18)]",
          }
        : column.id === "name"
          ? {
              className: "sticky left-0 z-[1] bg-background shadow-[6px_0_6px_-6px_rgba(0,0,0,0.18)] group-hover/row:bg-muted group-data-[state=selected]/row:bg-muted",
              headerClassName: "sticky left-0 z-[2] bg-background shadow-[6px_0_6px_-6px_rgba(0,0,0,0.18)]",
            }
          : {}),
    }
  })

  const toggleSelect = (id: number) => {
    const next = new Set(selectedIds)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    setSelectedIds(next)
  }

  // "Restablecer anchos" sólo tiene sentido si alguien cambió alguno.
  const widthsCustomized = columns.some((column) => column.width !== defaultWidth(column.id))
  const hasOwnLayout = Boolean(tableSettings?.user)
  // "Saltar a" se adapta al orden: letras para textos, fecha para fechas, si no sólo página.
  const jumpMode: JumpMode = (() => {
    if (sortField === "updated_at") return "date"
    if (sortField === "name" || sortField === "phone" || sortField === "email" || sortField === "source") return "letter"
    const field = contactFields.find((item) => `custom:${item.key}` === sortField)
    if (field?.type === "date") return "date"
    if (field && ["text", "email", "phone", "select", "url"].includes(field.type)) return "letter"
    return "page"
  })()
  const canSetWorkspaceDefault = tableSettings?.can_set_default ?? false

  const emptyState = (
    <>
      <Users className="w-12 h-12 text-muted-foreground mx-auto mb-4" />
      {hasActiveFilters ? (
        <>
          <h3 className="text-lg font-medium text-foreground mb-2">{t("contactsPage.filters.active.noResults")}</h3>
          <p className="text-muted-foreground">
            {filters.stages.length > 0
              ? t("contactsPage.stage.emptyFiltered", { stages: filters.stages.map((key) => stageNames[key] ?? "…").join(", ") })
              : filters.search ? "Probá con otros términos de búsqueda o ajustá los filtros." : "Probá ajustando o quitando los filtros."}
          </p>
          <div className="mt-4 flex flex-wrap justify-center gap-2">
            {filters.stages.length > 0 && hasActiveContactFilters({ ...filters, stages: [] }) && (
              <Button variant="outline" onClick={() => onFiltersChange({ ...filters, stages: [] })}>
                {t("contactsPage.stage.clearFilter")}
              </Button>
            )}
            <Button variant="outline" onClick={() => onFiltersChange(EMPTY_CONTACT_FILTERS)}>
              {onlySearchActive ? "Limpiar búsqueda" : t("fieldFilters.active.clearAll")}
            </Button>
          </div>
        </>
      ) : (
        <>
          <h3 className="text-lg font-medium text-foreground mb-2">Todavía no tenés contactos</h3>
          <p className="text-muted-foreground">Empezá agregando tu primer contacto o importando un archivo.</p>
          <Button className="mt-4" onClick={() => setDialogOpen(true)}>
            Nuevo contacto
          </Button>
        </>
      )}
    </>
  )

  return (
    <div className="space-y-3">
      <ActiveFiltersBar
        filters={filters}
        onChange={onFiltersChange}
        fields={contactFields}
        total={paginationMeta.total}
        loading={loading}
      />

      {/* Sin tarjeta: es la cabecera de la tabla, no un bloque aparte. */}
      <DataTablePagination
        page={paginationMeta.current_page}
        pageCount={paginationMeta.last_page}
        onPageChange={setPage}
        total={paginationMeta.total}
        pageSize={perPage}
        pageSizeOptions={[10, 20, 50, 100]}
        onPageSizeChange={setPerPage}
        disabled={loading}
        actions={
          <>
          <ContactsJumpTo
            mode={jumpMode}
            sortLabel={sortedColumn ? columnLabel(sortedColumn) : null}
            criteria={listCriteria}
            page={paginationMeta.current_page}
            pageCount={paginationMeta.last_page}
            onPageChange={setPage}
            disabled={loading}
          />
          {/* Las columnas sólo existen en la tabla de md en adelante. */}
          <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="sm" className="hidden gap-2 text-muted-foreground md:inline-flex">
                <SlidersHorizontal className="h-4 w-4" aria-hidden="true" />
                {t("contactsPage.columns.menu")}
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-72">
              <DropdownMenuLabel className="text-xs font-normal text-muted-foreground">
                {!canCustomizeColumns
                  ? t("contactsPage.columns.noPermission")
                  : hasOwnLayout
                    ? t("contactsPage.columns.usingOwn")
                    : t("contactsPage.columns.usingWorkspace")}
              </DropdownMenuLabel>
              {canSetWorkspaceDefault && (
                <DropdownMenuItem onSelect={() => void saveAsWorkspaceDefault()}>
                  {t("contactsPage.columns.saveWorkspace")}
                </DropdownMenuItem>
              )}
              {hasOwnLayout && (
                <DropdownMenuItem onSelect={() => void backToWorkspaceDefault()}>
                  {t("contactsPage.columns.backToWorkspace")}
                </DropdownMenuItem>
              )}
              {canCustomizeColumns && widthsCustomized && (
                <>
                  <DropdownMenuSeparator />
                  <DropdownMenuItem onSelect={resetColumnWidths} className="gap-2">
                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                    {t("dataTable.resetWidths")}
                  </DropdownMenuItem>
                </>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
          </>
        }
      />

      {/* Selección: acciones livianas; "Eliminar" en texto rojo, separado, para que nada compita como acción principal. */}
      {selectedIds.size > 0 && (
        <div className="flex flex-wrap items-center gap-1 rounded-lg border border-border bg-card px-2 py-1.5">
          <Button
            variant="ghost"
            size="sm"
            className="size-8 p-0"
            onClick={() => setSelectedIds(new Set())}
            aria-label={t("contactsPage.bulk.clear")}
            title={t("contactsPage.bulk.clear")}
          >
            <X className="h-4 w-4" aria-hidden="true" />
          </Button>
          <span className="px-1 text-sm font-medium tabular-nums" aria-live="polite">
            {t(`contactsPage.bulk.selected_${selectedIds.size === 1 ? "one" : "other"}`, { count: selectedIds.size })}
          </span>
          <span aria-hidden="true" className="mx-1 h-5 w-px bg-border" />
          <Button variant="ghost" size="sm" className="gap-1.5" onClick={() => setBulkFieldsOpen(true)}>
            <Pencil className="h-4 w-4" aria-hidden="true" />
            {t("contactsPage.bulk.editFields")}
          </Button>
          <Button variant="ghost" size="sm" className="gap-1.5" onClick={() => setBulkTagsOpen(true)}>
            <Tags className="h-4 w-4" aria-hidden="true" />
            {t("contactsPage.bulk.editTags")}
          </Button>
          {canUpdateContacts && (
            <Button variant="ghost" size="sm" className="gap-1.5" onClick={() => setBulkTypeOpen(true)}>
              <UserCheck className="h-4 w-4" aria-hidden="true" />
              {t("contactsPage.bulk.editType")}
            </Button>
          )}
          {canBulkStage && (
            <Button variant="ghost" size="sm" className="gap-1.5" onClick={() => setBulkStageOpen(true)}>
              <Columns3 className="h-4 w-4" aria-hidden="true" />
              {t("contactsPage.bulk.editStage")}
            </Button>
          )}
          <Button
            variant="ghost"
            size="sm"
            className="ml-auto gap-1.5 text-destructive hover:bg-destructive/10 hover:text-destructive"
            disabled={bulkDeleting}
            onClick={() => setBulkDeleteOpen(true)}
          >
            <Trash2 className="h-4 w-4" aria-hidden="true" />
            {t("contactsPage.bulk.delete.action")}
          </Button>
        </div>
      )}

      {extractionContact && (
        <ExtractDocumentDialog
          open
          onOpenChange={(open) => {
            if (!open) setExtractionContact(null)
          }}
          contactId={extractionContact.id}
          currentCustomData={(extractionContact.custom_data as Record<string, unknown>) ?? {}}
          onConfirmed={(customData) => {
            // El backend devuelve el custom_data ya mergeado y validado: se usa
            // ese en vez de recomponerlo acá.
            setContacts((prev) =>
              prev.map((c) => (c.id === extractionContact.id ? { ...c, custom_data: customData } : c)),
            )
            setExtractionContact((prev) => (prev ? { ...prev, custom_data: customData } : prev))
          }}
        />
      )}

      {viewerTarget ? (
        <DocumentViewerSheet
          open={viewerOpen}
          onOpenChange={(open) => {
            setViewerOpen(open)
            // El target se limpia después de la animación de salida para que el
            // panel no se vacíe mientras se desliza.
            if (!open) setTimeout(() => setViewerTarget(null), 300)
          }}
          assetId={viewerTarget.assetId}
          contactId={viewerTarget.contactId}
          fieldLabel={viewerTarget.label}
          onValueChange={(assetId) => {
            const contact = contacts.find((c) => c.id === viewerTarget.contactId)
            if (!contact) return
            handleCustomCellSave(contact, viewerTarget.key, assetId)
            if (assetId === null) {
              setViewerOpen(false)
              return
            }
            // Tras reemplazar, el visor apunta al archivo nuevo y lo recarga.
            setViewerTarget({ ...viewerTarget, assetId })
          }}
        />
      ) : null}

      {bulkTagsOpen ? (
        <BulkTagsDialog
          open
          onOpenChange={setBulkTagsOpen}
          count={selectedIds.size}
          onApply={(change) => bulkUpdateContactTags({ ids: Array.from(selectedIds), ...change })}
          onSuccess={() => {
            setSelectedIds(new Set())
            refreshAfterChange()
          }}
        />
      ) : null}

      <BulkFieldsDialog
        key={bulkFieldsOpen ? "open" : "closed"}
        open={bulkFieldsOpen}
        onOpenChange={setBulkFieldsOpen}
        selectedIds={Array.from(selectedIds)}
        fields={contactFields}
        onSuccess={(failedIds) => {
          setSelectedIds(new Set(failedIds))
          refreshAfterChange()
        }}
      />

      {bulkTypeOpen ? (
        <BulkTypeDialog
          open
          onOpenChange={setBulkTypeOpen}
          selectedIds={Array.from(selectedIds)}
          onSuccess={(failedIds) => {
            setSelectedIds(new Set(failedIds))
            refreshAfterChange()
          }}
        />
      ) : null}

      {bulkStageOpen ? (
        <BulkStageDialog
          open
          onOpenChange={setBulkStageOpen}
          description={t("contactsPage.bulk.stage.subtitle", { count: selectedIds.size })}
          hint={t("contactsPage.bulk.stage.hint")}
          onApply={(stageId, value) => bulkUpdateContactStage({ ids: Array.from(selectedIds), pipeline_stage_id: stageId, value })}
          onSuccess={(failedIds) => {
            setSelectedIds(new Set(failedIds))
            refreshAfterChange()
          }}
        />
      ) : null}


      {isInitialLoading ? (
        <div className="flex items-center justify-center py-16">
          <Loader2 className="w-8 h-8 animate-spin text-muted-foreground" />
        </div>
      ) : error ? (
        <div className="text-center py-12">
          <p className="text-destructive mb-4">{error}</p>
          <Button onClick={() => void fetchContacts()} variant="outline">Reintentar</Button>
        </div>
      ) : (
        <>
          <div className="space-y-3 md:hidden">
            {filteredContacts.map((contact) => {
              const conversation = contact.conversations?.[0]
              const conversationId = conversation?.id
              const telHref = contact.phone ? `tel:${contact.phone.replace(/[^\d+]/g, "")}` : undefined
              const mailHref = contact.email ? `mailto:${contact.email}` : undefined

              return (
                <div
                  key={contact.id}
                  className={cn(
                    "rounded-lg border bg-card p-4 shadow-sm transition-opacity duration-200 motion-reduce:transition-none",
                    leftFilters(contact) && "opacity-50",
                  )}
                >
                  <div className="flex items-start gap-3">
                    <button
                      type="button"
                      onClick={() => openContactConversation(contact)}
                      disabled={!conversationId}
                      className="shrink-0 rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 disabled:cursor-default"
                      title={conversationId ? "Abrir conversación" : "Sin conversación"}
                    >
                      <ContactAvatar
                        contactId={contact.id}
                        name={contact.name}
                        imageUrl={contact.avatar_url}
                        className="h-11 w-11"
                        fallbackClassName="font-bold"
                      />
                    </button>
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-semibold text-foreground">{contact.name}</p>
                      <p className="mt-1 truncate text-xs text-muted-foreground">
                        {conversation?.last_message_content || "Sin conversación"}
                      </p>
                      <div className="mt-2 -ml-1">
                        <ContactStagePicker
                          contact={contact}
                          opportunities={contact.opportunities ?? []}
                          onChange={(update) => updateContactOpportunities(contact.id, update)}
                          onSaved={() => void handleOpportunitySaved(contact.id)}
                          variant="card"
                        />
                      </div>
                    </div>
                    <Checkbox
                      checked={selectedIds.has(contact.id)}
                      onCheckedChange={() => toggleSelect(contact.id)}
                      aria-label={`Seleccionar ${contact.name}`}
                    />
                  </div>

                  <div className="mt-4 grid grid-cols-2 gap-3 text-sm">
                    <div className="min-w-0">
                      <p className="text-xs text-muted-foreground">Teléfono</p>
                      <p className="truncate">{contact.phone || "—"}</p>
                    </div>
                    <div className="min-w-0">
                      <p className="text-xs text-muted-foreground">Email</p>
                      <p className="truncate">{contact.email || "—"}</p>
                    </div>
                  </div>

                  <div className="mt-4 flex items-center justify-between gap-3">
                    <div className="flex min-w-0 items-center gap-2">
                      <OriginBadge origin={contact.origin} source={contact.source} />
                      <ContactTypeBadge type={contact.contact_type} />
                      <AlsoInChannels channels={contact.other_channels} className="max-w-[40%]" />
                      <span className="truncate text-xs text-muted-foreground">{getLastContact(contact)}</span>
                    </div>
                    <Button
                      variant={conversationId ? "default" : "outline"}
                      size="sm"
                      disabled={!conversationId}
                      onClick={() => openContactConversation(contact)}
                      className="min-h-10 shrink-0 gap-2"
                    >
                      <MessageSquare className="h-4 w-4" />
                      {conversationId ? "Abrir chat" : "Sin chat"}
                    </Button>
                  </div>

                  <div className="mt-3 flex items-center justify-end gap-1 border-t pt-3">
                    <Button asChild={!!telHref} variant="ghost" size="sm" disabled={!telHref} className="h-10 w-10 p-0" aria-label={telHref ? `Llamar a ${contact.name}` : "Sin teléfono"}>
                      {telHref ? <a href={telHref}><Phone className="h-4 w-4" aria-hidden="true" /></a> : <Phone className="h-4 w-4" aria-hidden="true" />}
                    </Button>
                    <Button asChild={!!mailHref} variant="ghost" size="sm" disabled={!mailHref} className="h-10 w-10 p-0" aria-label={mailHref ? `Enviar email a ${contact.name}` : "Sin email"}>
                      {mailHref ? <a href={mailHref}><Mail className="h-4 w-4" aria-hidden="true" /></a> : <Mail className="h-4 w-4" aria-hidden="true" />}
                    </Button>
                    <Button variant="ghost" size="sm" className="h-10 px-3" onClick={() => openProfileSheet(contact)}>
                      Ver perfil
                    </Button>
                  </div>
                </div>
              )
            })}
          </div>

          <DataTable
            className="hidden md:block"
            columns={tableColumns}
            data={filteredContacts}
            getRowId={(contact) => contact.id}
            getRowLabel={(contact) => contact.name}
            loading={loading}
            loadingLabel="Cargando contactos"
            emptyLabel={emptyState}
            fixedLayout
            minTableWidth="1100px"
            sort={tableSort}
            onSortChange={handleSortChange}
            selectable
            selectedIds={selectedIds}
            onSelectedIdsChange={(ids) => setSelectedIds(new Set(Array.from(ids, Number)))}
            rowClassName={(contact) => cn(
              "group/row transition-opacity duration-200 motion-reduce:transition-none",
              leftFilters(contact) && "opacity-50",
            )}
            reorderable={canCustomizeColumns}
            onColumnOrderChange={(orderedIds) => changeColumns((current) => {
              const ordered = orderedIds
                .map((id) => current.find((column) => column.id === id))
                .filter((column): column is Column => Boolean(column))
              // "Nombre" queda primera (fija a la izquierda) y "Acciones" última (fija a la derecha).
              const middle = ordered.filter((column) => column.id !== "actions" && column.id !== "name")
              return [...ordered.filter((column) => column.id === "name"), ...middle, ...ordered.filter((column) => column.id === "actions")]
            })}
            onColumnResize={(columnId, width) => changeColumns((current) => current.map((column) => (
              column.id === columnId ? { ...column, width: `${width}px` } : column
            )))}
          />

          {/* En escritorio el vacío va dentro de la tabla; en teléfono no hay tabla que lo contenga. */}
          {!loading && filteredContacts.length === 0 && (
            <div className="text-center py-12 md:hidden">{emptyState}</div>
          )}

          {/* Al final de la página también: es donde uno termina de leer las filas. */}
          {filteredContacts.length > 0 && paginationMeta.last_page > 1 && (
            <DataTablePagination
              className="pt-1"
              page={paginationMeta.current_page}
              pageCount={paginationMeta.last_page}
              onPageChange={setPage}
              total={paginationMeta.total}
              pageSize={perPage}
              disabled={loading}
            />
          )}
        </>
      )}

      {/* Dialog Crear/Editar */}
      <Dialog open={dialogOpen} onOpenChange={(open) => {
        setDialogOpen(open)
        if (!open) {
          setEditingContact(null)
          setFormData({ ...DEFAULT_FORM })
          setFormErrors({})
        }
      }}>
        <DialogContent className="max-h-[85vh] flex flex-col">
          <DialogHeader>
            <DialogTitle>{editingContact ? "Editar contacto" : "Nuevo contacto"}</DialogTitle>
            <DialogDescription>
              {editingContact ? "Modificá los datos del contacto." : "Agregá un nuevo contacto a tu base de datos."}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-4 py-2 flex-1 overflow-y-auto min-h-0 pr-1">
            {formErrors._general && (
              <p className="text-sm text-destructive">{formErrors._general}</p>
            )}
            <div className="space-y-2">
              <Label htmlFor="name">Nombre *</Label>
              <Input
                id="name"
                placeholder="Nombre completo"
                value={formData.name}
                onChange={(e) => setFormData({ ...formData, name: e.target.value })}
              />
              {formErrors.name && <p className="text-xs text-destructive">{formErrors.name}</p>}
            </div>
            <div className="space-y-2">
              <Label htmlFor="phone">Teléfono</Label>
              <Input
                id="phone"
                placeholder="+54 9 11 1234-5678"
                value={formData.phone}
                onChange={(e) => setFormData({ ...formData, phone: e.target.value })}
              />
              {formErrors.phone && <p className="text-xs text-destructive">{formErrors.phone}</p>}
            </div>
            <div className="space-y-2">
              <Label htmlFor="email">Email</Label>
              <Input
                id="email"
                type="email"
                placeholder="contacto@email.com"
                value={formData.email}
                onChange={(e) => setFormData({ ...formData, email: e.target.value })}
              />
              {formErrors.email && <p className="text-xs text-destructive">{formErrors.email}</p>}
            </div>
            <div className="space-y-2">
              <Label htmlFor="origin">Origen</Label>
              <Select value={formData.origin || "__default__"} onValueChange={(value) => setFormData({ ...formData, origin: value === "__default__" ? "" : value })}>
                <SelectTrigger id="origin">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="__default__">{editingContact ? originLabel(editingContact.origin, editingContact.source) : "Manual"}</SelectItem>
                  {originChannels.map((channel) => (
                    <SelectItem key={`c${channel.id}`} value={`c:${channel.id}`}>{channel.name}</SelectItem>
                  ))}
                  {originOptions.map((origin) => (
                    <SelectItem key={`o${origin.id}`} value={`o:${origin.id}`}>{origin.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {contactFields.map((field) => {
              const errKey = `custom_data.${field.key}`
              return (
                <div key={field.id} className="space-y-1">
                  <CustomFieldInput
                    field={field}
                    value={formData.custom_data[field.key]}
                    onChange={(next) =>
                      setFormData((prev) => ({
                        ...prev,
                        custom_data: { ...prev.custom_data, [field.key]: next },
                      }))
                    }
                  />
                  {formErrors[errKey] ? (
                    <p className="text-xs text-destructive">{formErrors[errKey]}</p>
                  ) : null}
                </div>
              )
            })}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)} disabled={saving}>Cancelar</Button>
            <Button onClick={handleSaveContact} disabled={saving}>
              {saving && <Loader2 className="w-4 h-4 mr-2 animate-spin" />}
              {editingContact ? "Guardar cambios" : "Crear contacto"}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Perfil del contacto: el mismo panel ancho que desde Chats (bloquear/eliminar viven ahí). */}
      <ContactProfileDrawer
        contactId={profileContactId}
        open={profileOpen}
        onOpenChange={setProfileOpen}
        onBlockedChange={updateContactBlocked}
        onDeleted={() => {
          setProfileOpen(false)
          refreshAfterChange()
        }}
        onChanged={refreshAfterChange}
      />

      <ContactPipelineDialog
        contact={pipelineContact}
        open={pipelineContact !== null}
        onOpenChange={(open) => {
          if (!open) setPipelineContact(null)
        }}
        onSaved={() => {
          setPipelineContact(null)
          refreshAfterChange()
        }}
      />

      {/* Dialog Importar CSV */}
      {importOpen ? (
        <UniversalImportDialog
          open
          onOpenChange={setImportOpen}
          resource="contacts"
          title="Importar contactos"
          productFields={contactFields}
          nativeTargets={[{ value: "ignore", label: "Ignorar" }, { value: "name", label: "Nombre" }, { value: "phone", label: "Teléfono" }, { value: "email", label: "Email" }]}
          onImportComplete={refreshAfterChange}
        />
      ) : null}

      {/* AlertDialog Eliminar en lote */}
      <AlertDialog open={bulkDeleteOpen} onOpenChange={(open) => { if (!bulkDeleting) setBulkDeleteOpen(open) }}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("contactsPage.bulk.delete.confirmTitle")}</AlertDialogTitle>
            <AlertDialogDescription>
              {t("contactsPage.bulk.delete.confirmBody", { count: selectedIds.size })}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={bulkDeleting}>{t("contactsPage.bulk.dialog.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={(event) => {
                event.preventDefault()
                void handleBulkDelete()
              }}
              disabled={bulkDeleting}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {bulkDeleting ? <Loader2 className="w-4 h-4 animate-spin" /> : t("contactsPage.bulk.delete.action")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

    </div>
  )
}
