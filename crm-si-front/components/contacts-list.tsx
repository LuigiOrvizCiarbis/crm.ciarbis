"use client"

import type React from "react"
import { useState, useEffect, useMemo, useRef, useCallback } from "react"
import dynamic from "next/dynamic"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Badge } from "@/components/ui/badge"
import { ContactAvatar } from "@/components/contact-avatar"
import { Checkbox } from "@/components/ui/checkbox"
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/components/ui/dropdown-menu"
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from "@/components/ui/dialog"
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/components/ui/sheet"
import { Label } from "@/components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Separator } from "@/components/ui/separator"
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from "@/components/ui/alert-dialog"
import { MoreVertical, Phone, Mail, MessageSquare, Users, Loader2, Calendar, Hash, X, Tags, FileText, Paperclip, RotateCcw, Trash2, Pencil, Columns3, UserCheck } from "lucide-react"
import { ContactTypeBadge, ContactTypeEditor } from "./contacts/ContactType"
import { contactFiltersToParams, EMPTY_CONTACT_FILTERS, hasActiveContactFilters, type ContactFilters } from "./contacts/contactFilters"
import { ContactStagePicker } from "./contacts/ContactStagePicker"
import { ContactOpportunitiesSection } from "./contacts/ContactOpportunitiesSection"
import { matchesStageKeys, type OpportunitiesUpdate } from "./contacts/useContactOpportunityActions"
import { useStageNames } from "@/hooks/usePipelineCatalog"
import { cn } from "@/lib/utils"
import { ActiveFiltersBar } from "./contacts/ActiveFiltersBar"
import { BulkFieldsDialog } from "./contacts/bulk-fields-dialog"
import { usePermission } from "@/hooks/usePermission"
import { getWorkspaceId, workspaceHeaders } from "@/lib/api/auth-token"
import { bulkUpdateContactStage, bulkUpdateContactTags, getContact, updateContact, type ContactAvatar as ContactAvatarPayload, type ContactAvatarSource, type ContactOpportunity, type ContactType, type ContactTypeSetBy, type ContactUpdate } from "@/lib/api/contacts"
import { useBlockContact } from "./contacts/BlockContactDialog"
import { ContactAvatarActions } from "@/components/contact-avatar-actions"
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
import { channelChipClass } from "@/lib/utils/channelHelpers"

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
const NewTaskModal = dynamic(
  () => import("./tasks/NewTaskModal").then((module) => module.NewTaskModal),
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
  }>
  tags?: Tag[]
  opportunities?: ContactOpportunity[]
  blocked_at?: string | null
}

const DEFAULT_FORM: { name: string; phone: string; email: string; source: string; custom_data: Record<string, unknown> } = {
  name: "",
  phone: "",
  email: "",
  source: "manual",
  custom_data: {},
}

function capitalize(value: string): string {
  if (!value) return value
  return value.charAt(0).toUpperCase() + value.slice(1)
}

const sourceLabels: Record<string, string> = {
  whatsapp: "WhatsApp",
  instagram: "Instagram",
  facebook: "Facebook",
  manual: "Manual",
}

type ColumnId = "contact" | "phone" | "email" | "source" | "contactType" | "tags" | "stage" | "lastContact" | "actions" | `custom:${string}`
type SortField = "name" | "phone" | "email" | "source" | "updated_at" | `custom:${string}`
type SortDirection = "asc" | "desc"

interface Column {
  id: ColumnId
  labelKey: string
  width: string
  minWidth: string
}

const DEFAULT_COLUMNS: Column[] = [
  { id: "contact", labelKey: "contactsPage.table.contact", width: "260px", minWidth: "220px" },
  { id: "phone", labelKey: "contactsPage.table.phone", width: "180px", minWidth: "160px" },
  { id: "email", labelKey: "contactsPage.table.email", width: "220px", minWidth: "180px" },
  { id: "source", labelKey: "contactsPage.table.source", width: "140px", minWidth: "120px" },
  { id: "contactType", labelKey: "contactType.label", width: "150px", minWidth: "120px" },
  { id: "tags", labelKey: "Etiquetas", width: "210px", minWidth: "180px" },
  { id: "stage", labelKey: "contactsPage.stage.column", width: "200px", minWidth: "160px" },
  { id: "lastContact", labelKey: "contactsPage.table.lastContact", width: "150px", minWidth: "130px" },
  { id: "actions", labelKey: "contactsPage.table.actions", width: "150px", minWidth: "130px" },
]

const COLUMN_MAX_WIDTH = "560px"

const COLUMN_ORDER_KEY = "contacts-column-order"
const COLUMN_WIDTHS_KEY = "contacts-column-widths"

function workspaceStorageKey(base: string, workspaceId: number | null): string {
  // Columnas custom y sus medidas pertenecen al workspace que definió ese
  // esquema. No se reutiliza la clave histórica global entre workspaces.
  return workspaceId ? `${base}:${workspaceId}` : base
}
const COLUMN_SORT_FIELDS: Partial<Record<ColumnId, SortField>> = {
  contact: "name",
  phone: "phone",
  email: "email",
  source: "source",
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

/** Las columnas que el orden guardado no conoce entran antes de "Acciones". */
function insertBeforeActions(columns: Column[], additions: Column[]): Column[] {
  const actionsIndex = columns.findIndex((c) => c.id === "actions")
  if (actionsIndex === -1) return [...columns, ...additions]
  return [...columns.slice(0, actionsIndex), ...additions, ...columns.slice(actionsIndex)]
}

function loadColumnOrder(workspaceId: number | null): Column[] {
  if (typeof window === "undefined") return DEFAULT_COLUMNS
  try {
    const saved = window.localStorage.getItem(workspaceStorageKey(COLUMN_ORDER_KEY, workspaceId))
    if (!saved) return DEFAULT_COLUMNS
    const ids = JSON.parse(saved) as string[]
    // Los órdenes guardados antes de que la selección la dibujara DataTable traen "select": se descarta.
    const ordered: Column[] = ids
      .map((id): Column | undefined => {
        const known = DEFAULT_COLUMNS.find((c) => c.id === id)
        if (known) return known
        if (typeof id === "string" && id.startsWith("custom:")) {
          return { id: id as ColumnId, labelKey: id.slice("custom:".length), width: "180px", minWidth: "140px" }
        }
        return undefined
      })
      .filter((c): c is Column => Boolean(c))
    const missing = DEFAULT_COLUMNS.filter((c) => !ordered.find((o) => o.id === c.id))
    return insertBeforeActions(ordered, missing)
  } catch {
    return DEFAULT_COLUMNS
  }
}

function loadColumnWidths(workspaceId: number | null): Record<string, string> {
  if (typeof window === "undefined") return {}
  try {
    const saved = window.localStorage.getItem(workspaceStorageKey(COLUMN_WIDTHS_KEY, workspaceId))
    return saved ? (JSON.parse(saved) as Record<string, string>) : {}
  } catch {
    return {}
  }
}

function getLastContact(contact: Contact): string {
  if (contact.conversations && contact.conversations.length > 0) {
    return format(new Date(contact.conversations[0].last_message_at), "dd/MM/yyyy", { locale: es })
  }
  return format(new Date(contact.created_at), "dd/MM/yyyy", { locale: es })
}

function exportContactsCsv(contacts: Contact[]): void {
  const headers = ["Nombre", "Teléfono", "Email", "Fuente", "Último contacto"]
  const rows = contacts.map((contact) => [
    contact.name,
    contact.phone || "",
    contact.email || "",
    sourceLabels[contact.source] || contact.source,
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
  const [formData, setFormData] = useState<{ name: string; phone: string; email: string; source: string; custom_data: Record<string, unknown> }>({ ...DEFAULT_FORM })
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
  const [profileContact, setProfileContact] = useState<Contact | null>(null)

  // Extracción de datos desde un PDF. Vive acá y no en el panel de perfil
  // porque ese es de sólo lectura y no recarga el contacto al confirmar.
  const [extractionContact, setExtractionContact] = useState<Contact | null>(null)

  const [deleteContact, setDeleteContact] = useState<Contact | null>(null)
  const [deleting, setDeleting] = useState(false)
  const [taskContact, setTaskContact] = useState<Contact | null>(null)
  const [importOpen, setImportOpen] = useState(false)
  const [bulkTagsOpen, setBulkTagsOpen] = useState(false)
  const [bulkFieldsOpen, setBulkFieldsOpen] = useState(false)
  const [bulkStageOpen, setBulkStageOpen] = useState(false)
  const [bulkTypeOpen, setBulkTypeOpen] = useState(false)
  const canUpdateContacts = usePermission("contacts.update")
  const canChangeStage = usePermission("opportunities.change_stage")
  const canCreateOpportunity = usePermission("opportunities.create")
  const canBulkStage = canChangeStage || canCreateOpportunity
  const [bulkDeleteOpen, setBulkDeleteOpen] = useState(false)
  const [bulkDeleting, setBulkDeleting] = useState(false)

  const profileResetRef = useRef<ReturnType<typeof setTimeout> | null>(null)
  const requestControllerRef = useRef<AbortController | null>(null)
  /** Último refresco de tipo pedido por contacto: sólo ese puede aplicarse. */
  const typeRefreshRef = useRef(new Map<number, symbol>())
  const contactsRef = useRef(contacts)

  useEffect(() => {
    contactsRef.current = contacts
  }, [contacts])

  type EditableField = "name" | "phone" | "email" | "source"
  type EditableCellField = EditableField | `custom:${string}`
  const [editingCell, setEditingCell] = useState<{ contactId: number; field: EditableCellField } | null>(null)

  const customFieldColumns = useMemo<Column[]>(
    () =>
      contactFields.map((f) => ({
        id: `custom:${f.key}` as ColumnId,
        labelKey: f.label,
        width: loadColumnWidths(workspaceId)[`custom:${f.key}`] ?? "180px",
        minWidth: "140px",
      })),
    [contactFields, workspaceId],
  )

  const [columns, setColumns] = useState<Column[]>(DEFAULT_COLUMNS)
  const [columnsHydrated, setColumnsHydrated] = useState(false)

  useEffect(() => {
    const savedWidths = loadColumnWidths(workspaceId)
    setColumns(loadColumnOrder(workspaceId).map((column) => ({
      ...column,
      width: savedWidths[column.id] ?? column.width,
    })))
    setColumnsHydrated(true)
  }, [workspaceId])

  useEffect(() => {
    if (!contactFieldsLoaded) return
    setColumns((prev) => {
      const validCustomIds = new Set(customFieldColumns.map((column) => column.id))
      const sanitized = prev.filter(
        (column) => !column.id.startsWith("custom:") || validCustomIds.has(column.id),
      )
      const knownIds = new Set(sanitized.map((c) => c.id))
      const additions = customFieldColumns.filter((c) => !knownIds.has(c.id))
      if (additions.length === 0) {
        // Keep labels in sync (custom field renames).
        return sanitized.map((c) => {
          const next = customFieldColumns.find((cf) => cf.id === c.id)
          return next ? { ...c, labelKey: next.labelKey } : c
        })
      }
      return insertBeforeActions(sanitized, additions)
    })
  }, [contactFieldsLoaded, customFieldColumns])

  // Si el campo por el que se estaba ordenando se eliminó, el backend cae a su
  // orden por defecto pero el front seguiría marcando una columna que ya no
  // existe. Se vuelve al orden inicial para que lo mostrado y lo pedido coincidan.
  useEffect(() => {
    if (!contactFieldsLoaded || !sortField.startsWith("custom:")) return
    if (customFieldColumns.some((column) => column.id === sortField)) return
    setSortField("updated_at")
    setSortDirection("desc")
  }, [contactFieldsLoaded, customFieldColumns, sortField])

  useEffect(() => {
    if (typeof window === "undefined" || !columnsHydrated) return
    window.localStorage.setItem(
      workspaceStorageKey(COLUMN_ORDER_KEY, workspaceId),
      JSON.stringify(columns.map((c) => c.id)),
    )
    window.localStorage.setItem(
      workspaceStorageKey(COLUMN_WIDTHS_KEY, workspaceId),
      JSON.stringify(Object.fromEntries(columns.map((column) => [column.id, column.width]))),
    )
  }, [columns, columnsHydrated, workspaceId])

  const columnLabel = (column: Column) =>
    column.id === "tags"
      ? "Etiquetas"
      : column.id.startsWith("custom:")
        ? capitalize(column.labelKey)
        : t(column.labelKey)

  const resetColumnWidths = (): void => {
    setColumns((current) => current.map((column) => {
      const defaultColumn = DEFAULT_COLUMNS.find((item) => item.id === column.id)
      return defaultColumn ? { ...column, width: defaultColumn.width } : { ...column, width: "180px" }
    }))
  }

  const sortedColumn = columns.find((column) => sortFieldForColumn(column.id) === sortField)
  const tableSort: DataTableSort | null = sortedColumn ? { columnId: sortedColumn.id, direction: sortDirection } : null

  const handleSortChange = ({ columnId, direction }: DataTableSort): void => {
    const nextSortField = sortFieldForColumn(columnId as ColumnId)
    if (!nextSortField) return
    setSortField(nextSortField)
    setSortDirection(direction)
  }

  const { save: saveAutosave } = useAutosave<{ id: number; updates: ContactUpdate; rollback: Partial<Contact> }>({
    onSave: async ({ id, updates }) => {
      const updated = await updateContact(id, updates)
      setContacts((prev) => prev.map((c) => (c.id === id ? { ...c, ...updated } : c)))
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

  useEffect(() => {
    setPage(1)
  }, [listCriteria])

  useEffect(() => {
    const timeout = setTimeout(() => void fetchContacts(), 300)
    return () => {
      clearTimeout(timeout)
      requestControllerRef.current?.abort()
    }
  }, [fetchContacts])

  useEffect(() => {
    return () => {
      if (profileResetRef.current) clearTimeout(profileResetRef.current)
    }
  }, [])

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
          source: formData.source,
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
      source: contact.source || "manual",
      custom_data: (contact.custom_data as Record<string, unknown>) ?? {},
    })
    setFormErrors({})
    setDialogOpen(true)
  }

  const openProfileSheet = (contact: Contact) => {
    if (profileResetRef.current) clearTimeout(profileResetRef.current)
    setProfileContact(contact)
    requestAnimationFrame(() => setProfileOpen(true))
  }

  const handleProfileOpenChange = (open: boolean) => {
    setProfileOpen(open)
    if (!open) {
      if (profileResetRef.current) clearTimeout(profileResetRef.current)
      profileResetRef.current = setTimeout(() => setProfileContact(null), 300)
    }
  }

  const openContactConversation = (contact: Contact) => {
    const conversationId = contact.conversations?.[0]?.id
    if (conversationId) router.push(`/chats?chat=${conversationId}`)
  }

  const handleDeleteContact = async () => {
    if (!deleteContact) return
    setDeleting(true)
    try {
      const response = await fetch(`/api/contacts/${deleteContact.id}`, {
        method: "DELETE",
        headers: workspaceHeaders(),
      })
      if (!response.ok) throw new Error(String(response.status))
      setDeleteContact(null)
      refreshAfterChange()
    } catch {
      addToast({ type: "error", title: "No se pudo eliminar el contacto", description: "Intentá de nuevo en unos segundos." })
    } finally {
      setDeleting(false)
    }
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
    setProfileContact((prev) => (prev?.id === contactId ? { ...prev, tags } : prev))
  }

  const applyContactType = (contactId: number, { contact_type, contact_type_set_by, customer_since }: Pick<Contact, "contact_type" | "contact_type_set_by" | "customer_since">): void => {
    const fields = { contact_type, contact_type_set_by, customer_since }
    // Descarta los refrescos en vuelo: traen un tipo anterior a este.
    typeRefreshRef.current.delete(contactId)
    setContacts((prev) => prev.map((contact) => (contact.id === contactId ? { ...contact, ...fields } : contact)))
    setProfileContact((prev) => (prev?.id === contactId ? { ...prev, ...fields } : prev))
  }

  const updateContactType = (contactId: number, fields: Pick<Contact, "contact_type" | "contact_type_set_by" | "customer_since">): void => {
    applyContactType(contactId, fields)
    onContactsChanged?.()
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
    setProfileContact((prev) => (prev?.id === contactId ? apply(prev) : prev))
  }

  const updateContactAvatar = (contactId: number, avatar: ContactAvatarPayload): void => {
    setContacts((prev) => prev.map((contact) => (contact.id === contactId ? { ...contact, ...avatar } : contact)))
    setProfileContact((prev) => (prev?.id === contactId ? { ...prev, ...avatar } : prev))
  }

  const { toggleBlock, canBlock, pending: blockPending, dialog: blockDialog } = useBlockContact({
    onChanged: (updated) => {
      const blockedAt = updated.blocked_at ?? null
      setContacts((prev) => prev.map((contact) => (contact.id === updated.id ? { ...contact, blocked_at: blockedAt } : contact)))
      setProfileContact((prev) => (prev?.id === updated.id ? { ...prev, blocked_at: blockedAt } : prev))
    },
  })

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
      case "contact":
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
      case "source":
        return (
          <EditableCell
            type="select"
            value={contact.source}
            options={[
              { value: "manual", label: "Manual" },
              { value: "whatsapp", label: "WhatsApp" },
              { value: "instagram", label: "Instagram" },
              { value: "facebook", label: "Facebook" },
            ]}
            isEditing={editingCell?.contactId === contact.id && editingCell?.field === "source"}
            onEditStart={() => setEditingCell({ contactId: contact.id, field: "source" })}
            onCancel={() => setEditingCell(null)}
            onSave={(val) => handleCellSave(contact, "source", val)}
            renderDisplay={(val) => (
              <Badge
                className={channelChipClass(val)}
                variant="outline"
              >
                {sourceLabels[val] || val}
              </Badge>
            )}
          />
        )
      case "contactType":
        return <ContactTypeBadge type={contact.contact_type} />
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
        return (
          <div className="flex items-center justify-end gap-1">
            <Button
              asChild={!!telHref}
              variant="ghost"
              size="sm"
              disabled={!telHref}
              className="h-7 w-7 p-0 text-muted-foreground hover:text-foreground"
              title={contact.phone || "Sin teléfono"}
              aria-label={telHref ? `Llamar a ${contact.name}` : "Sin teléfono"}
            >
              {telHref ? <a href={telHref}><Phone className="w-3.5 h-3.5" aria-hidden="true" /></a> : <Phone className="w-3.5 h-3.5" aria-hidden="true" />}
            </Button>
            <Button
              asChild={!!mailHref}
              variant="ghost"
              size="sm"
              disabled={!mailHref}
              className="h-7 w-7 p-0 text-muted-foreground hover:text-foreground"
              title={contact.email || "Sin email"}
              aria-label={mailHref ? `Escribir a ${contact.name}` : "Sin email"}
            >
              {mailHref ? <a href={mailHref} aria-label={`Escribir a ${contact.name}`}><Mail className="w-3.5 h-3.5" aria-hidden="true" /></a> : <Mail className="w-3.5 h-3.5" aria-hidden="true" />}
            </Button>
            <Button
              variant="ghost"
              size="sm"
              disabled={!conversationId}
              onClick={() => conversationId && router.push(`/chats?chat=${conversationId}`)}
              className="h-7 w-7 p-0 text-muted-foreground hover:text-foreground"
              title={conversationId ? "Abrir conversación" : "Sin conversación"}
              aria-label={conversationId ? `Abrir conversación con ${contact.name}` : "Sin conversación"}
            >
              <MessageSquare className="w-3.5 h-3.5" aria-hidden="true" />
            </Button>
            <DropdownMenu modal={false}>
              <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="sm" className="h-7 w-7 p-0 text-muted-foreground hover:text-foreground" aria-label={`Acciones para ${contact.name}`}>
                  <MoreVertical className="w-3.5 h-3.5" aria-hidden="true" />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={() => openProfileSheet(contact)}>Ver perfil</DropdownMenuItem>
                <DropdownMenuItem onClick={() => openEditDialog(contact)}>Editar</DropdownMenuItem>
                <DropdownMenuItem onSelect={() => setExtractionContact(contact)}>
                  Extraer datos de un PDF
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => setTaskContact(contact)}>Crear tarea</DropdownMenuItem>
                {canBlock && (
                  <DropdownMenuItem
                    className={contact.blocked_at ? undefined : "text-destructive focus:text-destructive"}
                    disabled={blockPending}
                    onSelect={() => toggleBlock(contact)}
                  >
                    {contact.blocked_at ? "Desbloquear" : "Bloquear"}
                  </DropdownMenuItem>
                )}
                <DropdownMenuItem
                  className="text-destructive focus:text-destructive"
                  onClick={() => setDeleteContact(contact)}
                >
                  Eliminar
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
            const usesPortal = field.type === "select" || field.type === "multi_select"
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
      draggable: true,
      width: column.width,
      minWidth: column.minWidth,
      maxWidth: COLUMN_MAX_WIDTH,
      align: column.id === "actions" ? "right" : undefined,
    }
  })

  const toggleSelect = (id: number) => {
    const next = new Set(selectedIds)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    setSelectedIds(next)
  }

  // "Restablecer anchos" sólo tiene sentido si alguien cambió alguno.
  const widthsCustomized = columns.some((column) => (
    column.width !== (DEFAULT_COLUMNS.find((item) => item.id === column.id)?.width ?? "180px")
  ))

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
              {onlySearchActive ? "Limpiar búsqueda" : t("contactsPage.filters.active.clearAll")}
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
          // Los anchos de columna sólo existen en la tabla de md en adelante.
          widthsCustomized ? (
            <Button
              variant="ghost"
              size="sm"
              className="hidden gap-2 text-muted-foreground md:inline-flex"
              onClick={resetColumnWidths}
              title={t("dataTable.resetWidthsHint")}
            >
              <RotateCcw className="h-4 w-4" aria-hidden="true" />
              {t("dataTable.resetWidths")}
            </Button>
          ) : null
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
                      <Badge className={channelChipClass(contact.source)} variant="outline">
                        {sourceLabels[contact.source] || contact.source}
                      </Badge>
                      <ContactTypeBadge type={contact.contact_type} />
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
            reorderable
            onColumnOrderChange={(orderedIds) => setColumns((current) => orderedIds
              .map((id) => current.find((column) => column.id === id))
              .filter((column): column is Column => Boolean(column)))}
            onColumnResize={(columnId, width) => setColumns((current) => current.map((column) => (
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
              <Label htmlFor="source">Fuente</Label>
              <Select value={formData.source} onValueChange={(value) => setFormData({ ...formData, source: value })}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="manual">Manual</SelectItem>
                  <SelectItem value="whatsapp">WhatsApp</SelectItem>
                  <SelectItem value="instagram">Instagram</SelectItem>
                  <SelectItem value="facebook">Facebook</SelectItem>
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

      {/* Sheet Ver Perfil */}
      <Sheet open={profileOpen} onOpenChange={handleProfileOpenChange}>
        <SheetContent>
          <SheetHeader>
            <SheetTitle>Perfil del contacto</SheetTitle>
          </SheetHeader>
          {profileContact && (
            <div className="mt-6 space-y-6">
              <div className="flex items-center gap-4">
                <ContactAvatar
                  contactId={profileContact.id}
                  name={profileContact.name}
                  imageUrl={profileContact.avatar_url}
                  className="w-16 h-16"
                  fallbackClassName="text-xl font-bold"
                />
                <div>
                  <h3 className="text-lg font-semibold">{profileContact.name}</h3>
                  {profileContact.blocked_at && (
                    <Badge variant="destructive" className="mr-1.5">Bloqueado</Badge>
                  )}
                  <Badge className={channelChipClass(profileContact.source)} variant="outline">
                    {sourceLabels[profileContact.source] || profileContact.source}
                  </Badge>
                </div>
              </div>
              <ContactAvatarActions
                contactId={profileContact.id}
                avatarUrl={profileContact.avatar_url}
                avatarSource={profileContact.avatar_source}
                onChange={(avatar) => updateContactAvatar(profileContact.id, avatar)}
              />
              <Separator />
              <div className="space-y-4">
                <div className="flex items-center gap-3">
                  <Phone className="w-4 h-4 text-muted-foreground" />
                  <div>
                    <p className="text-xs text-muted-foreground">Teléfono</p>
                    <p className="text-sm">{profileContact.phone || "No registrado"}</p>
                  </div>
                </div>
                <div className="flex items-center gap-3">
                  <Mail className="w-4 h-4 text-muted-foreground" />
                  <div>
                    <p className="text-xs text-muted-foreground">Email</p>
                    <p className="text-sm">{profileContact.email || "No registrado"}</p>
                  </div>
                </div>
                <div className="flex items-center gap-3">
                  <Hash className="w-4 h-4 text-muted-foreground" />
                  <div>
                    <p className="text-xs text-muted-foreground">ID</p>
                    <p className="text-sm">{profileContact.id}</p>
                  </div>
                </div>
                <ContactTypeEditor
                  key={`type-${profileContact.id}`}
                  contactId={profileContact.id}
                  value={profileContact}
                  onSaved={(fields) => updateContactType(profileContact.id, fields)}
                />
                <div className="space-y-2 rounded-lg border bg-muted/20 p-3">
                  <p className="text-xs text-muted-foreground">Etiquetas</p>
                  <TagPicker
                    target="contact"
                    targetId={profileContact.id}
                    value={profileContact.tags || []}
                    onChange={(tags) => updateContactTags(profileContact.id, tags)}
                    buttonLabel="Gestionar etiquetas"
                  />
                </div>
                <ContactOpportunitiesSection
                  key={profileContact.id}
                  contact={profileContact}
                  opportunities={profileContact.opportunities ?? []}
                  onChange={(update) => updateContactOpportunities(profileContact.id, update)}
                  onSaved={() => void handleOpportunitySaved(profileContact.id)}
                />
                <div className="flex items-center gap-3">
                  <Calendar className="w-4 h-4 text-muted-foreground" />
                  <div>
                    <p className="text-xs text-muted-foreground">Creado</p>
                    <p className="text-sm">{format(new Date(profileContact.created_at), "dd/MM/yyyy HH:mm", { locale: es })}</p>
                  </div>
                </div>
                <div className="flex items-center gap-3">
                  <Calendar className="w-4 h-4 text-muted-foreground" />
                  <div>
                    <p className="text-xs text-muted-foreground">Última actualización</p>
                    <p className="text-sm">{format(new Date(profileContact.updated_at), "dd/MM/yyyy HH:mm", { locale: es })}</p>
                  </div>
                </div>
              </div>
              {profileContact.conversations && profileContact.conversations.length > 0 && (
                <>
                  <Separator />
                  <div>
                    <h4 className="text-sm font-medium mb-3">Última conversación</h4>
                    <div className="rounded-lg border p-3">
                      <p className="text-xs text-muted-foreground mb-1">
                        {format(new Date(profileContact.conversations[0].last_message_at), "dd/MM/yyyy HH:mm", { locale: es })}
                      </p>
                      <p className="text-sm">{profileContact.conversations[0].last_message_content}</p>
                    </div>
                  </div>
                </>
              )}
              <Separator />
              <div className="flex gap-2">
                <Button variant="outline" size="sm" className="flex-1" onClick={() => {
                  setProfileOpen(false)
                  setTimeout(() => openEditDialog(profileContact), 300)
                }}>Editar</Button>
                {canBlock && (
                  <Button
                    variant="outline"
                    size="sm"
                    className={cn("flex-1", !profileContact.blocked_at && "text-destructive hover:text-destructive")}
                    disabled={blockPending}
                    onClick={() => toggleBlock(profileContact)}
                  >
                    {blockPending && <Loader2 className="w-4 h-4 mr-2 animate-spin" />}
                    {profileContact.blocked_at ? "Desbloquear" : "Bloquear"}
                  </Button>
                )}
                <Button variant="destructive" size="sm" className="flex-1" onClick={() => {
                  setProfileOpen(false)
                  setTimeout(() => setDeleteContact(profileContact), 300)
                }}>Eliminar</Button>
              </div>
            </div>
          )}
        </SheetContent>
      </Sheet>

      {taskContact ? (
        <NewTaskModal
          key={taskContact.id}
          open
          onOpenChange={(open) => {
            if (!open) setTaskContact(null)
          }}
          // El modal ya crea la tarea contra la API y muestra el toast "Tarea creada".
          onCreateTask={() => setTaskContact(null)}
          prefilledData={{
            name: `Seguimiento: ${taskContact.name}`,
            relationType: "contact",
            relationId: String(taskContact.id),
            relationLabel: taskContact.name,
            lockRelation: true,
          }}
        />
      ) : null}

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

      {blockDialog}

      {/* AlertDialog Eliminar */}
      <AlertDialog open={!!deleteContact} onOpenChange={(open) => { if (!open && !deleting) setDeleteContact(null) }}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Eliminar contacto</AlertDialogTitle>
            <AlertDialogDescription>
              ¿Estás seguro de que querés eliminar a{" "}
              <span className="font-medium text-foreground">{deleteContact?.name}</span>? Esta acción no se puede deshacer.
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleting}>Cancelar</AlertDialogCancel>
            <AlertDialogAction
              onClick={(event) => {
                // Mantiene el diálogo abierto hasta que termine el borrado.
                event.preventDefault()
                void handleDeleteContact()
              }}
              disabled={deleting}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {deleting && <Loader2 className="w-4 h-4 mr-2 animate-spin" />}
              Eliminar
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  )
}
