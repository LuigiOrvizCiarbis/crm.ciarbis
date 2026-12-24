"use client"

import { useCallback, useEffect, useMemo, useRef, useState } from "react"
import { useSearchParams } from "next/navigation"
import {
  CircleCheck,
  CircleOff,
  Loader2,
  MoreVertical,
  Package,
  Pencil,
  Plus,
  ListFilter,
  Search,
  SearchX,
  Store,
  Trash2,
  Upload,
  X,
} from "lucide-react"
import { useTranslation } from "@/hooks/useTranslation"
import { useIsMobile } from "@/hooks/use-mobile"
import { useToast } from "@/components/Toast"
import {
  createProduct,
  deleteProduct,
  getProduct,
  getProducts,
  updateProduct,
  type Product,
  type ProductInput,
} from "@/lib/api/products"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { HeaderButton, PageHeader } from "@/components/shell/PageHeader"
import { Label } from "@/components/ui/label"
import { Textarea } from "@/components/ui/textarea"
import { Switch } from "@/components/ui/switch"
import { Badge } from "@/components/ui/badge"
import { Checkbox } from "@/components/ui/checkbox"
import { Skeleton } from "@/components/ui/skeleton"
import { DataTable, type DataTableColumn, type DataTableSort } from "@/components/ui/data-table"
import { DataTablePagination } from "@/components/ui/data-table-pagination"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { ActiveFilterChips, type StaticFilterChip } from "@/components/filters/ActiveFilterChips"
import { CustomFieldFilterMenu } from "@/components/filters/CustomFieldFilterMenu"
import { MobileFilterSheet, type MobileFilterGroup } from "@/components/filters/MobileFilterSheet"
import { pruneCustomFilters, syncFilterParamsToUrl } from "@/components/filters/customFieldFilters"
import {
  CATALOG_CURRENCY_FIELD_KEY,
  CATALOG_CUSTOM_FILTER_TRIGGER_ID,
  EMPTY_CATALOG_FILTERS,
  catalogFiltersFromParams,
  catalogCurrencyField,
  catalogFiltersToParams,
  catalogPriceField,
  hasActiveCatalogFilters,
  isCatalogFilterParam,
  type CatalogFilters,
  type CatalogStatus,
} from "@/components/products/catalogFilters"
import { CustomChoiceBadge, CustomFieldInput } from "@/components/CustomFieldInput"
import { formatCustomFieldValue, isNumericFieldType } from "@/lib/custom-field-value"
import { cn } from "@/lib/utils"
import { useProductFieldsStore } from "@/store/useProductFieldsStore"
import type { ProductField } from "@/lib/api/product-fields"
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog"
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { UniversalImportDialog } from "@/components/import/universal-import-dialog"
import { CURRENCIES, DEFAULT_CURRENCY, formatCurrency, resolveCurrency } from "@/lib/currency"
import { ProductVariantsTable } from "@/components/products/ProductVariantsTable"
import { MercadoLibreProductDialog } from "@/components/products/MercadoLibreProductDialog"

interface FormState {
  name: string
  price: string
  description: string
  is_active: boolean
  custom_data: Record<string, unknown>
}

const EMPTY_FORM: FormState = {
  name: "",
  price: "",
  description: "",
  is_active: true,
  custom_data: {},
}

const PAGE_SIZE_OPTIONS = [10, 25, 50, 100]
const DEFAULT_PAGE_SIZE = 25

// Keys that map to real product columns rather than to custom_data. `name` is
// always fixed; price/description/is_active are seeded ProductField defaults but
// still live as native columns/controls.
const NATIVE_FIELD_KEYS = new Set(["name", "price", "description", "is_active"])

/**
 * Compara dos valores de un campo custom para ordenar la tabla.
 *
 * El criterio depende del tipo, igual que el orden server-side de contactos:
 * numéricos y moneda como número (si no, "9" > "10"), booleanos por
 * verdadero/falso, fechas por su ISO (que ordena igual que cronológicamente) y
 * el resto por texto con locale. Los valores vacíos van siempre al final, en
 * ambas direcciones: la ausencia de dato no es "el valor más chico".
 */
function compareCustomValues(
  a: unknown,
  b: unknown,
  type: ProductField["type"],
  dir: number,
): number {
  const isEmpty = (v: unknown) =>
    v === null || v === undefined || v === "" || (Array.isArray(v) && v.length === 0)

  const aEmpty = isEmpty(a)
  const bEmpty = isEmpty(b)
  if (aEmpty && bEmpty) return 0
  if (aEmpty) return 1
  if (bEmpty) return -1

  if (type === "number" || type === "currency") {
    const av = Number(a)
    const bv = Number(b)
    // Un valor no numérico cargado a mano no puede compararse; se trata como
    // vacío para que no altere el orden del resto.
    if (Number.isNaN(av) && Number.isNaN(bv)) return 0
    if (Number.isNaN(av)) return 1
    if (Number.isNaN(bv)) return -1
    return (av - bv) * dir
  }

  if (type === "boolean") {
    return (Number(Boolean(a)) - Number(Boolean(b))) * dir
  }

  if (type === "repeater" || type === "multi_select") {
    // Colecciones: ordenar por cantidad de elementos es lo único comparable,
    // y coincide con lo que muestra la celda.
    const av = Array.isArray(a) ? a.length : 0
    const bv = Array.isArray(b) ? b.length : 0
    return (av - bv) * dir
  }

  return String(a).localeCompare(String(b), undefined, { numeric: true }) * dir
}

// Lo manual y lo importado son datos propios: neutro. Lo sincronizado va en tono propio por
// integración porque cambia cómo se edita (sus campos viven afuera). Violeta no: es de la IA.
const SOURCE_CHIP_CLASS: Record<string, string> = {
  woocommerce: "border-info/30 bg-info/10 text-info",
  zonaprop: "border-primary/30 bg-primary/10 text-primary",
}
const NEUTRAL_CHIP_CLASS = "border-border bg-muted text-muted-foreground"
const SOURCE_LABEL_KEY: Record<string, string> = {
  manual: "catalog.source_manual",
  import: "catalog.source_import",
  woocommerce: "catalog.source_woocommerce",
  zonaprop: "catalog.source_zonaprop",
}

export function ProductsList() {
  const { t, language } = useTranslation()
  const { addToast } = useToast()
  const searchParams = useSearchParams()
  const isMobile = useIsMobile()

  const [products, setProducts] = useState<Product[]>([])
  const [sources, setSources] = useState<string[]>([])
  const [loading, setLoading] = useState(true)
  const [hasLoaded, setHasLoaded] = useState(false)
  const [loadError, setLoadError] = useState<string | null>(null)
  const requestRef = useRef(0)
  // `search` es lo que se tipea; `query`, lo que ya se pidió al backend (sin espacios, con debounce).
  // Los dos arrancan de la URL, igual que los filtros: un link compartido abre la misma vista.
  const [search, setSearch] = useState(() => searchParams.get("search") ?? "")
  const [query, setQuery] = useState(() => (searchParams.get("search") ?? "").trim())
  const [storedFilters, setFilters] = useState<CatalogFilters>(() => catalogFiltersFromParams(searchParams))
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(DEFAULT_PAGE_SIZE)

  const [dialogOpen, setDialogOpen] = useState(false)
  const [editing, setEditing] = useState<Product | null>(null)
  const [form, setForm] = useState<FormState>(EMPTY_FORM)
  const [saving, setSaving] = useState(false)
  // Datos que trae una integración (WooCommerce, ZonaProp): se muestran bloqueados.
  const managedFields = useMemo(() => new Set(editing?.managed_fields ?? []), [editing])

  const [deleteTarget, setDeleteTarget] = useState<Product | null>(null)
  const [importOpen, setImportOpen] = useState(false)
  const [mercadoLibreTarget, setMercadoLibreTarget] = useState<Product | null>(null)

  const [sort, setSort] = useState<DataTableSort | null>(null)
  const [selectedIds, setSelectedIds] = useState<Set<string | number>>(new Set())
  const [bulkDeleteOpen, setBulkDeleteOpen] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)

  const {
    fields: productFields,
    loaded: fieldsLoaded,
    fetch: fetchFields,
  } = useProductFieldsStore()

  useEffect(() => {
    if (!fieldsLoaded) {
      fetchFields().catch((error) =>
        addToast({
          type: "error",
          title: t("catalog.loadError"),
          description: (error as Error).message,
        }),
      )
    }
  }, [fieldsLoaded, fetchFields, addToast, t])

  // Fields the tenant added on top of the native columns; these are stored in
  // custom_data and rendered dynamically.
  const customFields = useMemo(
    () => productFields.filter((f) => !NATIVE_FIELD_KEYS.has(f.key)),
    [productFields],
  )

  const priceLabel = t("catalog.columnPrice")
  // El menú "Campos" sigue el orden de las columnas: precio primero, después los custom.
  const filterFields = useMemo(
    () => [catalogPriceField(priceLabel, productFields), ...customFields],
    [priceLabel, productFields, customFields],
  )

  // Una URL vieja o compartida puede nombrar campos u orígenes que ya no
  // existen: se ignoran al leer, así ni el fetch ni los chips ni la URL los arrastran.
  const filters = useMemo(() => {
    const custom = fieldsLoaded ? pruneCustomFilters(storedFilters.custom, filterFields) : storedFilters.custom
    const source = hasLoaded && storedFilters.source !== "all" && !sources.includes(storedFilters.source) ? "all" : storedFilters.source
    return custom === storedFilters.custom && source === storedFilters.source ? storedFilters : { ...storedFilters, custom, source }
  }, [storedFilters, fieldsLoaded, filterFields, hasLoaded, sources])

  const requestKey = useMemo(() => catalogFiltersToParams(filters, query).toString(), [filters, query])
  const filtersActive = hasActiveCatalogFilters(filters)

  useEffect(() => {
    syncFilterParamsToUrl(new URLSearchParams(requestKey), isCatalogFilterParam)
  }, [requestKey])

  const patchFilters = (patch: Partial<CatalogFilters>) => {
    setPage(1)
    setFilters((current) => ({ ...current, ...patch }))
  }

  // Un campo custom eliminado deja el sort apuntando a una columna que ya no
  // se renderiza; se descarta para no mostrar un orden que no está aplicado.
  useEffect(() => {
    if (!fieldsLoaded || !sort?.columnId.startsWith("custom:")) return
    if (customFields.some((f) => `custom:${f.key}` === sort.columnId)) return
    setSort(null)
  }, [fieldsLoaded, customFields, sort])

  const load = useCallback(async (params: string) => {
    const request = ++requestRef.current
    setLoading(true)
    try {
      const { products: data, sources: catalogSources } = await getProducts(new URLSearchParams(params))
      // Una búsqueda vieja que responde tarde no pisa el resultado de la más nueva.
      if (request !== requestRef.current) return
      setProducts(data)
      setSources(catalogSources)
      setLoadError(null)
      // La selección sólo conserva lo que sigue en la lista: un id que ya no se ve entraría en
      // "Eliminar" sin que nadie lo note.
      const visibleIds = new Set<string | number>(data.map((product) => product.id))
      setSelectedIds((current) => {
        const kept = Array.from(current).filter((id) => visibleIds.has(id))
        return kept.length === current.size ? current : new Set(kept)
      })
    } catch (error) {
      if (request !== requestRef.current) return
      setLoadError((error as Error).message)
    } finally {
      if (request === requestRef.current) {
        setLoading(false)
        setHasLoaded(true)
      }
    }
  }, [])

  useEffect(() => {
    void load(requestKey)
  }, [load, requestKey])

  // La primera carga sale sin esperar; lo que se tipea espera a que se deje de tipear.
  useEffect(() => {
    const next = search.trim()
    if (next === query) return
    const handle = setTimeout(() => {
      setPage(1)
      setQuery(next)
    }, 300)
    return () => clearTimeout(handle)
  }, [search, query])

  const reload = () => load(requestKey)

  const clearSearch = () => {
    setSearch("")
    setQuery("")
    setPage(1)
  }

  const clearFiltersAndSearch = () => {
    clearSearch()
    setFilters(EMPTY_CATALOG_FILTERS)
    requestAnimationFrame(() => document.getElementById(CATALOG_CUSTOM_FILTER_TRIGGER_ID)?.focus())
  }

  const sourceLabel = (source: string) => (SOURCE_LABEL_KEY[source] ? t(SOURCE_LABEL_KEY[source]) : source)
  const statusOptions: { value: CatalogStatus; label: string }[] = [
    { value: "active", label: t("catalog.filters.active") },
    { value: "inactive", label: t("catalog.filters.inactive") },
  ]
  // Con un solo origen el filtro no separa nada; se ofrece recién cuando hay dos.
  const showSourceFilter = sources.length > 1

  const mobileFilterGroups: MobileFilterGroup[] = [
    {
      name: "catalog-status",
      legend: t("catalog.filters.status"),
      value: filters.status,
      defaultValue: "all",
      options: [{ value: "all", label: t("catalog.filters.all") }, ...statusOptions],
      onChange: (status) => patchFilters({ status: status as CatalogStatus }),
    },
  ]
  if (showSourceFilter) {
    mobileFilterGroups.push({
      name: "catalog-source",
      legend: t("catalog.filters.source"),
      value: filters.source,
      defaultValue: "all",
      options: [
        { value: "all", label: t("catalog.filters.all") },
        ...sources.map((source) => ({ value: source, label: sourceLabel(source) })),
      ],
      onChange: (source) => patchFilters({ source }),
    })
  }

  const staticChips: StaticFilterChip[] = []
  if (filters.status !== "all") {
    staticChips.push({
      id: "status",
      label: t("catalog.filters.status"),
      summary: t(`catalog.filters.${filters.status}`),
      onRemove: () => patchFilters({ status: "all" }),
    })
  }
  if (filters.source !== "all") {
    staticChips.push({
      id: "source",
      label: t("catalog.filters.source"),
      summary: sourceLabel(filters.source),
      onRemove: () => patchFilters({ source: "all" }),
    })
  }

  const openCreate = () => {
    setEditing(null)
    setForm(EMPTY_FORM)
    setDialogOpen(true)
  }

  const openEdit = (product: Product) => {
    setEditing(product)
    setForm({
      name: product.name,
      price: product.price ?? "",
      description: product.description ?? "",
      is_active: product.is_active,
      custom_data: { ...(product.custom_data ?? {}) },
    })
    setDialogOpen(true)
    // El listado no trae las variantes: se piden al abrir el detalle.
    if (product.variants_count) {
      getProduct(product.id)
        .then((full) => setEditing((current) => (current?.id === full.id ? full : current)))
        .catch((error) =>
          addToast({ type: "error", title: t("catalog.loadError"), description: (error as Error).message }),
        )
    }
  }

  const handleSave = async () => {
    if (!form.name.trim()) {
      addToast({ type: "error", title: t("catalog.nameRequired") })
      return
    }

    const payload: ProductInput = {
      name: form.name.trim(),
      price: form.price.trim() === "" ? null : Number(form.price),
      description: form.description.trim() || null,
      is_active: form.is_active,
      custom_data: Object.fromEntries(
        Object.entries(form.custom_data).filter(([key]) => !managedFields.has(key)),
      ),
    }

    setSaving(true)
    try {
      if (editing) {
        // Los datos gestionados por la integración no se reenvían.
        const editable = Object.fromEntries(
          Object.entries(payload).filter(([key]) => !managedFields.has(key)),
        ) as Partial<ProductInput>
        await updateProduct(editing.id, editable)
        addToast({ type: "success", title: t("catalog.updated") })
      } else {
        await createProduct(payload)
        addToast({ type: "success", title: t("catalog.created") })
      }
      setDialogOpen(false)
      await reload()
    } catch (error) {
      addToast({
        type: "error",
        title: t("catalog.saveError"),
        description: (error as Error).message,
      })
    } finally {
      setSaving(false)
    }
  }

  const handleDelete = async () => {
    if (!deleteTarget) return
    try {
      await deleteProduct(deleteTarget.id)
      addToast({ type: "success", title: t("catalog.deleted") })
      await reload()
    } catch (error) {
      addToast({
        type: "error",
        title: t("catalog.deleteError"),
        description: (error as Error).message,
      })
    } finally {
      setDeleteTarget(null)
    }
  }

  // Con el campo Moneda (ZonaProp) cada producto trae la suya; sin él, todo el catálogo está en la del tenant.
  // resolveCurrency cae a la moneda por defecto si el valor no es ARS ni USD.
  const hasCurrencyField = catalogCurrencyField(productFields) !== undefined
  const priceCurrency = useCallback(
    (product: Product) =>
      hasCurrencyField ? resolveCurrency(product.custom_data?.[CATALOG_CURRENCY_FIELD_KEY]) : DEFAULT_CURRENCY,
    [hasCurrencyField],
  )

  const sortedProducts = useMemo(() => {
    if (!sort) return products
    const dir = sort.direction === "asc" ? 1 : -1
    const customField = sort.columnId.startsWith("custom:")
      ? customFields.find((f) => `custom:${f.key}` === sort.columnId)
      : undefined

    if (customField) {
      return [...products].sort(
        (a, b) =>
          compareCustomValues(
            a.custom_data?.[customField.key],
            b.custom_data?.[customField.key],
            customField.type,
            dir,
          ),
      )
    }

    return [...products].sort((a, b) => {
      switch (sort.columnId) {
        case "name":
          return a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: "base" }) * dir
        case "price": {
          // Con precio en los dos, primero se agrupa por moneda (siempre en el orden de CURRENCIES) y la
          // dirección ordena el monto dentro de cada una: US$ 3.200 y $ 700.000 no se comparan. Sin precio
          // va al final en ambas direcciones, como en las columnas de moneda.
          if (a.price !== null && b.price !== null) {
            const byCurrency = CURRENCIES.indexOf(priceCurrency(a)) - CURRENCIES.indexOf(priceCurrency(b))
            if (byCurrency !== 0) return byCurrency
          }
          return compareCustomValues(a.price, b.price, "currency", dir)
        }
        case "source":
          return a.source.localeCompare(b.source) * dir
        case "status":
          return (Number(a.is_active) - Number(b.is_active)) * dir
        default:
          return 0
      }
    })
  }, [products, sort, customFields, priceCurrency])

  const totalPages = Math.max(1, Math.ceil(sortedProducts.length / pageSize))
  const currentPage = Math.min(page, totalPages)
  const pageStart = (currentPage - 1) * pageSize
  const paginatedProducts = sortedProducts.slice(pageStart, pageStart + pageSize)
  // Sólo la primera carga muestra esqueletos; al buscar o recargar, las filas quedan hasta que llega la respuesta.
  const initialLoading = loading && !hasLoaded

  const formatPrice = (product: Product) => formatCurrency(product.price, priceCurrency(product))
  const plural = (key: string, count: number) => t(`${key}_${count === 1 ? "one" : "other"}`, { count })

  const selectedProducts = products.filter((p) => selectedIds.has(p.id))
  const clearSelection = () => setSelectedIds(new Set())

  const toggleSelected = (id: number) => {
    const next = new Set(selectedIds)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    setSelectedIds(next)
  }

  const handleBulkSetActive = async (active: boolean) => {
    if (selectedProducts.length === 0) return
    // El estado de los productos de WooCommerce lo define la tienda.
    const editable = selectedProducts.filter((p) => !p.managed_fields.includes("is_active"))
    const skipped = selectedProducts.length - editable.length
    if (editable.length === 0) {
      addToast({ type: "error", title: plural("catalog.bulkSkippedManaged", skipped) })
      return
    }
    setBulkBusy(true)
    try {
      await Promise.all(editable.map((p) => updateProduct(p.id, { is_active: active })))
      addToast({
        type: "success",
        title: active ? t("catalog.bulkActivated") : t("catalog.bulkDeactivated"),
        description: skipped > 0 ? plural("catalog.bulkSkippedManaged", skipped) : undefined,
      })
      clearSelection()
      await reload()
    } catch (error) {
      addToast({ type: "error", title: t("catalog.saveError"), description: (error as Error).message })
    } finally {
      setBulkBusy(false)
    }
  }

  const handleBulkDelete = async () => {
    if (selectedProducts.length === 0) return
    setBulkBusy(true)
    try {
      await Promise.all(selectedProducts.map((p) => deleteProduct(p.id)))
      addToast({ type: "success", title: t("catalog.bulkDeleted") })
      clearSelection()
      await reload()
    } catch (error) {
      addToast({ type: "error", title: t("catalog.deleteError"), description: (error as Error).message })
    } finally {
      setBulkBusy(false)
      setBulkDeleteOpen(false)
    }
  }

  const statusBadge = (product: Product) => (
    // Estado semántico: activo en el tono de éxito, inactivo neutro.
    <Badge variant="outline" className={product.is_active ? "border-success/30 bg-success/10 text-success" : NEUTRAL_CHIP_CLASS}>
      {product.is_active ? t("catalog.active") : t("catalog.inactive")}
    </Badge>
  )

  const sourceBadge = (product: Product) => (
    <Badge variant="outline" className={SOURCE_CHIP_CLASS[product.source] ?? NEUTRAL_CHIP_CLASS}>
      {sourceLabel(product.source)}
    </Badge>
  )

  const renderCustomCell = (product: Product, field: ProductField) => {
    const raw = product.custom_data?.[field.key]
    if (field.type === "select" && raw !== null && raw !== undefined && raw !== "") {
      return <CustomChoiceBadge choice={String(raw)} color={field.options?.choice_colors?.[String(raw)]} />
    }
    const text = formatCustomFieldValue(raw, field.type, { t, language, currency: field.options?.currency })
    if (text === "—") return <span className="text-muted-foreground">—</span>
    // Texto libre: dos líneas como mucho para que una nota larga no estire la fila; el resto se lee al abrirla.
    return isNumericFieldType(field.type) ? text : <span className="line-clamp-2 w-max max-w-xs">{text}</span>
  }

  const renderActions = (product: Product, triggerClassName: string) => (
    // La fila abre la edición con un clic; el menú no. React propaga a través del portal, así que
    // este corte también cubre los ítems del menú.
    <div onClick={(event) => event.stopPropagation()}>
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button
            variant="ghost"
            size="icon"
            className={cn("text-muted-foreground hover:text-foreground", triggerClassName)}
            aria-label={t("catalog.actionsFor", { name: product.name })}
          >
            <MoreVertical className="h-4 w-4" aria-hidden="true" />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onClick={() => openEdit(product)}>
            <Pencil className="mr-2 h-4 w-4" aria-hidden="true" />
            {t("catalog.edit")}
          </DropdownMenuItem>
          <DropdownMenuItem onClick={() => setMercadoLibreTarget(product)}>
            <Store className="mr-2 h-4 w-4" aria-hidden="true" />
            {t("products.mercadolibre.menuItem")}
          </DropdownMenuItem>
          <DropdownMenuItem className="text-destructive focus:text-destructive" onClick={() => setDeleteTarget(product)}>
            <Trash2 className="mr-2 h-4 w-4" aria-hidden="true" />
            {t("catalog.delete")}
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
  )

  const columns: DataTableColumn<Product>[] = [
    {
      id: "name",
      header: t("catalog.columnName"),
      sortable: true,
      cell: (product) => {
        const meta = [
          product.variants_count ? plural("catalog.variantsCount", product.variants_count) : null,
          product.description,
        ]
          .filter(Boolean)
          .join(" · ")
        return (
          // Ancho propio: sin él, las columnas custom aplastan el nombre a una palabra por línea.
          <div className="min-w-56 max-w-md">
            <div className="font-medium text-foreground [overflow-wrap:anywhere]">{product.name}</div>
            {meta && <div className="truncate text-xs text-muted-foreground">{meta}</div>}
          </div>
        )
      },
    },
    {
      id: "price",
      header: t("catalog.columnPrice"),
      sortable: true,
      align: "right",
      width: "144px",
      className: (product) => cn("whitespace-nowrap tabular-nums", product.price === null && "text-muted-foreground"),
      cell: formatPrice,
    },
    {
      id: "source",
      header: t("catalog.columnSource"),
      sortable: true,
      width: "136px",
      cell: sourceBadge,
    },
    {
      id: "status",
      header: t("catalog.columnStatus"),
      sortable: true,
      width: "112px",
      cell: statusBadge,
    },
    ...customFields.map<DataTableColumn<Product>>((field) => {
      const numeric = isNumericFieldType(field.type)
      return {
        id: `custom:${field.key}`,
        header: field.label,
        sortable: true,
        minWidth: "140px",
        align: numeric ? "right" : undefined,
        className: numeric ? "whitespace-nowrap tabular-nums" : undefined,
        cell: (product) => renderCustomCell(product, field),
      }
    }),
    {
      id: "actions",
      header: "",
      headerLabel: t("catalog.columnActions"),
      align: "right",
      width: "56px",
      cell: (product) => renderActions(product, "h-7 w-7"),
    },
  ]

  // Sin filas, las columnas custom no aportan nada y ensanchan la tabla hasta sacar el vacío de la vista.
  const tableColumns =
    paginatedProducts.length > 0 || initialLoading ? columns : columns.filter((column) => !column.id.startsWith("custom:"))

  const emptyState = filtersActive ? (
    <div className="mx-auto max-w-sm">
      <ListFilter className="mx-auto mb-3 size-8 text-muted-foreground" aria-hidden="true" />
      <p className="font-medium text-foreground">{t("catalog.filters.noResultsTitle")}</p>
      <p className="mt-1 text-sm text-muted-foreground">{t("catalog.filters.noResultsBody")}</p>
      <Button variant="outline" size="sm" className="mt-4" onClick={clearFiltersAndSearch}>
        {t("fieldFilters.active.clearAll")}
      </Button>
    </div>
  ) : query ? (
    <div className="mx-auto max-w-sm">
      <SearchX className="mx-auto mb-3 size-8 text-muted-foreground" aria-hidden="true" />
      <p className="font-medium text-foreground [overflow-wrap:anywhere]">{t("catalog.noResultsTitle", { query })}</p>
      <p className="mt-1 text-sm text-muted-foreground">{t("catalog.noResultsBody")}</p>
      <Button variant="outline" size="sm" className="mt-4" onClick={clearSearch}>
        {t("catalog.clearSearch")}
      </Button>
    </div>
  ) : (
    <div className="mx-auto max-w-sm">
      <Package className="mx-auto mb-3 size-8 text-muted-foreground" aria-hidden="true" />
      <p className="font-medium text-foreground">{t("catalog.emptyTitle")}</p>
      <p className="mt-1 text-sm text-muted-foreground">{t("catalog.emptyBody")}</p>
      <div className="mt-4 flex flex-wrap justify-center gap-2">
        <Button size="sm" onClick={openCreate}>
          <Plus className="h-4 w-4" aria-hidden="true" />
          {t("catalog.newProduct")}
        </Button>
        <Button variant="outline" size="sm" onClick={() => setImportOpen(true)}>
          <Upload className="h-4 w-4" aria-hidden="true" />
          {t("catalog.import")}
        </Button>
      </div>
    </div>
  )

  return (
    <div className="space-y-6">
      {/* Desde tablet, título, subtítulo y acciones van dentro del header global; en el teléfono, acá. */}
      <PageHeader
        title={t("catalog.title")}
        description={t("catalog.subtitle")}
        actions={
          <>
            <HeaderButton icon={Upload} label={t("catalog.import")} onClick={() => setImportOpen(true)} />
            <HeaderButton icon={Plus} label={t("catalog.newProduct")} variant="default" onClick={openCreate} />
          </>
        }
        mobile={
          <div className="flex flex-col gap-4">
            <div>
              <h1 className="text-2xl font-semibold">{t("catalog.title")}</h1>
              <p className="text-sm text-muted-foreground">{t("catalog.subtitle")}</p>
            </div>
            <div className="flex items-center gap-2">
              <Button variant="outline" onClick={() => setImportOpen(true)}>
                <Upload className="mr-2 h-4 w-4" />
                {t("catalog.import")}
              </Button>
              <Button onClick={openCreate}>
                <Plus className="mr-2 h-4 w-4" />
                {t("catalog.newProduct")}
              </Button>
            </div>
          </div>
        }
      />

      <div className="space-y-3">
        <div className="flex items-center gap-2">
          <div className="relative min-w-0 flex-1 md:max-w-sm">
            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t("catalog.searchPlaceholder")}
              aria-label={t("catalog.searchLabel")}
              className="pl-9 pr-9 max-md:h-11 max-md:text-base"
            />
            {loading && hasLoaded && (
              <Loader2
                className="absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground motion-safe:animate-spin"
                aria-label={t("catalog.loading")}
              />
            )}
          </div>

          {/* Bajo md, estado y origen van en una hoja y "Campos" es un ícono: el buscador conserva el ancho. */}
          <MobileFilterSheet
            hideFromClassName="md:hidden"
            groups={mobileFilterGroups}
            title={t("catalog.filters.title")}
            description={t("catalog.filters.description")}
            buttonLabel={t("catalog.filters.button")}
            buttonActiveLabel={(count) => t("catalog.filters.buttonActive", { count })}
            clearLabel={t("catalog.filters.clear")}
            doneLabel={t("catalog.filters.done")}
          />

          <Select value={filters.status} onValueChange={(status) => patchFilters({ status: status as CatalogStatus })}>
            <SelectTrigger className="hidden h-9 w-auto min-w-[150px] gap-2 md:flex" aria-label={t("catalog.filters.status")}>
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{t("catalog.filters.allStatuses")}</SelectItem>
              {statusOptions.map((option) => (
                <SelectItem key={option.value} value={option.value}>
                  {option.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>

          {showSourceFilter && (
            <Select value={filters.source} onValueChange={(source) => patchFilters({ source })}>
              <SelectTrigger className="hidden h-9 w-auto min-w-[150px] gap-2 md:flex" aria-label={t("catalog.filters.source")}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{t("catalog.filters.allSources")}</SelectItem>
                {sources.map((source) => (
                  <SelectItem key={source} value={source}>
                    {sourceLabel(source)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}

          <CustomFieldFilterMenu
            triggerId={CATALOG_CUSTOM_FILTER_TRIGGER_ID}
            fields={filterFields}
            value={filters.custom}
            onChange={(custom) => patchFilters({ custom })}
            compact={isMobile}
            triggerClassName="h-9"
          />
        </div>

        <ActiveFilterChips
          staticChips={staticChips}
          fields={filterFields}
          custom={filters.custom}
          onCustomChange={(custom) => patchFilters({ custom })}
          onClearAll={() => {
            setPage(1)
            setFilters(EMPTY_CATALOG_FILTERS)
          }}
          fallbackFocusId={CATALOG_CUSTOM_FILTER_TRIGGER_ID}
          resultsAnnouncement={loading ? "" : plural("catalog.filters.results", products.length)}
        />

        {loadError ? (
          <div role="alert" className="rounded-lg border px-6 py-12 text-center">
            <p className="font-medium text-foreground">{t("catalog.loadError")}</p>
            <p className="mt-1 text-sm text-muted-foreground">{loadError}</p>
            <Button variant="outline" size="sm" className="mt-4" disabled={loading} onClick={() => void reload()}>
              {t("catalog.retry")}
            </Button>
          </div>
        ) : (
          <>
            {/* Lista larga: el paginado va arriba (con filas por página) y se repite abajo, como en contactos. */}
            {hasLoaded && sortedProducts.length > 0 && (
              <DataTablePagination
                page={currentPage}
                pageCount={totalPages}
                onPageChange={setPage}
                total={sortedProducts.length}
                pageSize={pageSize}
                pageSizeOptions={PAGE_SIZE_OPTIONS}
                onPageSizeChange={(size) => {
                  setPageSize(size)
                  setPage(1)
                }}
                disabled={loading}
              />
            )}

            {selectedIds.size > 0 && (
              <div className="flex flex-wrap items-center gap-1 rounded-lg border border-border bg-card px-2 py-1.5">
                <Button
                  variant="ghost"
                  size="sm"
                  className="size-8 p-0"
                  disabled={bulkBusy}
                  onClick={clearSelection}
                  aria-label={t("catalog.clearSelection")}
                  title={t("catalog.clearSelection")}
                >
                  <X className="h-4 w-4" aria-hidden="true" />
                </Button>
                <span className="px-1 text-sm font-medium tabular-nums" aria-live="polite">
                  {plural("catalog.bulkSelected", selectedIds.size)}
                </span>
                <span aria-hidden="true" className="mx-1 h-5 w-px bg-border" />
                <Button variant="ghost" size="sm" className="gap-1.5" disabled={bulkBusy} onClick={() => handleBulkSetActive(true)}>
                  <CircleCheck className="h-4 w-4" aria-hidden="true" />
                  {t("catalog.activate")}
                </Button>
                <Button variant="ghost" size="sm" className="gap-1.5" disabled={bulkBusy} onClick={() => handleBulkSetActive(false)}>
                  <CircleOff className="h-4 w-4" aria-hidden="true" />
                  {t("catalog.deactivate")}
                </Button>
                <Button
                  variant="ghost"
                  size="sm"
                  className="ml-auto gap-1.5 text-destructive hover:bg-destructive/10 hover:text-destructive"
                  disabled={bulkBusy}
                  onClick={() => setBulkDeleteOpen(true)}
                >
                  <Trash2 className="h-4 w-4" aria-hidden="true" />
                  {t("catalog.delete")}
                </Button>
              </div>
            )}

            {/* Teléfonos: la misma lista en filas con lo esencial; la tabla con columnas custom queda para md en adelante. */}
            <div className="md:hidden" aria-busy={loading || undefined}>
              {initialLoading ? (
                <ul className="divide-y rounded-lg border" aria-hidden="true">
                  {Array.from({ length: 5 }, (_, index) => (
                    <li key={index} className="space-y-2 px-4 py-3">
                      <Skeleton className={cn("h-4 motion-reduce:animate-none", index % 2 ? "w-1/2" : "w-3/4")} />
                      <Skeleton className="h-4 w-1/3 motion-reduce:animate-none" />
                    </li>
                  ))}
                </ul>
              ) : paginatedProducts.length === 0 ? (
                <div className="rounded-lg border px-4 py-12 text-center">{emptyState}</div>
              ) : (
                <ul className="divide-y overflow-hidden rounded-lg border">
                  {paginatedProducts.map((product) => (
                    <li
                      key={product.id}
                      className={cn("flex items-start gap-1 p-1", selectedIds.has(product.id) && "bg-primary/5")}
                    >
                      <label className="flex size-10 shrink-0 cursor-pointer items-center justify-center">
                        <Checkbox
                          checked={selectedIds.has(product.id)}
                          onCheckedChange={() => toggleSelected(product.id)}
                          aria-label={t("dataTable.selectRowNamed", { row: product.name })}
                        />
                      </label>
                      <button
                        type="button"
                        onClick={() => openEdit(product)}
                        className="min-w-0 flex-1 rounded-md py-2 text-left outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                      >
                        <span className="block text-sm font-medium text-foreground [overflow-wrap:anywhere]">{product.name}</span>
                        <span className="mt-1.5 flex flex-wrap items-center gap-2">
                          <span
                            className={cn(
                              "text-sm tabular-nums",
                              product.price === null ? "text-muted-foreground" : "text-foreground",
                            )}
                          >
                            {formatPrice(product)}
                          </span>
                          {statusBadge(product)}
                          {sourceBadge(product)}
                        </span>
                      </button>
                      {renderActions(product, "size-10")}
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <DataTable
              className="hidden md:block"
              columns={tableColumns}
              data={paginatedProducts}
              getRowId={(product) => product.id}
              getRowLabel={(product) => product.name}
              loading={initialLoading}
              loadingLabel={t("catalog.loading")}
              emptyLabel={emptyState}
              onRowClick={openEdit}
              activeRowId={dialogOpen ? editing?.id : null}
              sort={sort}
              onSortChange={(next) => {
                setPage(1)
                setSort(next)
              }}
              selectable
              selectedIds={selectedIds}
              onSelectedIdsChange={setSelectedIds}
            />

            {/* Al final también: es donde uno termina de leer las filas. */}
            {totalPages > 1 && (
              <DataTablePagination
                className="pt-1"
                page={currentPage}
                pageCount={totalPages}
                onPageChange={setPage}
                total={sortedProducts.length}
                pageSize={pageSize}
                disabled={loading}
              />
            )}
          </>
        )}
      </div>

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editing ? t("catalog.editProduct") : t("catalog.newProduct")}</DialogTitle>
            <DialogDescription>{t("catalog.dialogSubtitle")}</DialogDescription>
          </DialogHeader>

          <div className="space-y-4 py-2">
            {editing && editing.managed_fields.length > 0 && (
              <p className="rounded-md border bg-muted/50 px-3 py-2 text-sm text-muted-foreground">
                {t(editing.source === "zonaprop" ? "catalog.managedByZonaProp" : "catalog.managedByWoo")}
              </p>
            )}

            <div className="space-y-2">
              <Label htmlFor="product-name">{t("catalog.columnName")}</Label>
              <Input
                id="product-name"
                value={form.name}
                onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))}
                disabled={managedFields.has("name")}
                placeholder={t("catalog.namePlaceholder")}
              />
            </div>

            <div className="space-y-2">
              <Label htmlFor="product-price">{t("catalog.columnPrice")}</Label>
              <Input
                id="product-price"
                type="number"
                min="0"
                step="0.01"
                value={form.price}
                onChange={(e) => setForm((f) => ({ ...f, price: e.target.value }))}
                disabled={managedFields.has("price")}
                placeholder="0.00"
              />
            </div>

            <div className="space-y-2">
              <Label htmlFor="product-description">{t("catalog.columnDescription")}</Label>
              <Textarea
                id="product-description"
                value={form.description}
                onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                disabled={managedFields.has("description")}
                placeholder={t("catalog.descriptionPlaceholder")}
                rows={4}
              />
            </div>

            <div className="flex items-center justify-between rounded-lg border p-3">
              <div>
                <Label htmlFor="product-active">{t("catalog.activeLabel")}</Label>
                <p className="text-sm text-muted-foreground">{t("catalog.activeHint")}</p>
              </div>
              <Switch
                id="product-active"
                checked={form.is_active}
                onCheckedChange={(checked) => setForm((f) => ({ ...f, is_active: checked }))}
                disabled={managedFields.has("is_active")}
              />
            </div>

            {customFields.map((field) => (
              <CustomFieldInput
                key={field.key}
                field={field}
                value={form.custom_data[field.key]}
                onChange={(next) =>
                  setForm((f) => ({
                    ...f,
                    custom_data: { ...f.custom_data, [field.key]: next },
                  }))
                }
                disabled={managedFields.has(field.key)}
              />
            ))}

            {!!editing?.variants?.length && <ProductVariantsTable variants={editing.variants} />}
          </div>

          <DialogFooter>
            <Button variant="outline" onClick={() => setDialogOpen(false)} disabled={saving}>
              {t("catalog.cancel")}
            </Button>
            <Button onClick={handleSave} disabled={saving}>
              {saving ? t("catalog.saving") : t("catalog.save")}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <AlertDialog open={deleteTarget !== null} onOpenChange={(open) => !open && setDeleteTarget(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("catalog.deleteConfirmTitle")}</AlertDialogTitle>
            <AlertDialogDescription>
              {t("catalog.deleteConfirmBody", { name: deleteTarget?.name ?? "" })}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{t("catalog.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={handleDelete}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {t("catalog.delete")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      <AlertDialog open={bulkDeleteOpen} onOpenChange={(open) => !bulkBusy && setBulkDeleteOpen(open)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("catalog.deleteConfirmTitle")}</AlertDialogTitle>
            <AlertDialogDescription>
              {plural("catalog.bulkDeleteConfirmBody", selectedIds.size)}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={bulkBusy}>{t("catalog.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={(e) => {
                e.preventDefault()
                void handleBulkDelete()
              }}
              disabled={bulkBusy}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {t("catalog.delete")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      <UniversalImportDialog
        open={importOpen}
        onOpenChange={setImportOpen}
        productFields={productFields}
        onImportComplete={() => void reload()}
      />

      {mercadoLibreTarget && (
        <MercadoLibreProductDialog
          productId={mercadoLibreTarget.id}
          open
          onOpenChange={(open) => !open && setMercadoLibreTarget(null)}
        />
      )}
    </div>
  )
}
