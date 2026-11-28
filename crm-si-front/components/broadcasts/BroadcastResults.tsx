"use client"

import { useCallback, useEffect, useState } from "react"
import dynamic from "next/dynamic"
import Link from "next/link"
import { ArrowLeft, Loader2, MessageCircle, RefreshCw, Search, XCircle } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Select, SelectContent, SelectItem, SelectSeparator, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet"
import { Skeleton } from "@/components/ui/skeleton"
import { StatStrip, type Stat } from "@/components/ui/stat-strip"
import { DataTable, type DataTableColumn, type DataTableSort } from "@/components/ui/data-table"
import { DataTablePagination } from "@/components/ui/data-table-pagination"
import { getBroadcastRecipient, getBroadcastRecipientContactIds, getBroadcastRecipients, getBroadcastResults } from "@/lib/api/broadcasts"
import type { BroadcastRecipientResult, BroadcastResults } from "@/lib/api/broadcasts"
import { bulkUpdateContactStage, bulkUpdateContactTags } from "@/lib/api/contacts"
import { applyInBatches, type BulkProgress } from "@/lib/bulk-batches"
import { RecipientSelectionBar } from "@/components/broadcasts/RecipientSelectionBar"
import { useToast } from "@/components/Toast"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { getPusher } from "@/lib/pusher"
import { cn } from "@/lib/utils"

const BulkTagsDialog = dynamic(() => import("@/components/contacts/bulk-tags-dialog").then((module) => module.BulkTagsDialog))
const BulkStageDialog = dynamic(() => import("@/components/opportunities/BulkStageDialog").then((module) => module.BulkStageDialog))

const statusClass: Record<string, string> = {
  pending: "border-border bg-muted text-muted-foreground",
  accepted_unconfirmed: "border-warning/30 bg-warning/10 text-warning",
  delivered: "border-info/30 bg-info/10 text-info",
  read: "border-success/30 bg-success/10 text-success",
  failed: "border-destructive/30 bg-destructive/10 text-destructive",
}

const STAT_LABELS = ["Aceptados por Meta", "Entregados", "Leídos", "Interactuaron", "Sin confirmación", "Fallidos"] as const

const dateTime = new Intl.DateTimeFormat("es-AR", { dateStyle: "medium", timeStyle: "short" })

function RecipientStatusBadge({ row }: { row: BroadcastRecipientResult }) {
  return <Badge variant="outline" className={statusClass[row.status]}>{row.status_label}</Badge>
}

// Los ids coinciden con `sort_by` del endpoint: el orden se resuelve en el servidor porque la tabla está paginada.
const recipientColumns: DataTableColumn<BroadcastRecipientResult>[] = [
  { id: "contact", header: "Contacto", rowHeader: true, sortable: true, cell: (row) => <><p className="font-medium">{row.contact.name}</p><p className="text-xs tabular-nums text-muted-foreground">{row.contact.phone}</p></> },
  { id: "status", header: "Estado", sortable: true, cell: (row) => <RecipientStatusBadge row={row} /> },
  // En respuestas rápidas `value` es el payload del botón (p. ej. reply_tag:1); el texto visible está en `content`.
  // Ordena por la interacción más reciente; quien no interactuó queda al final.
  { id: "interaction", header: "Interacción", sortable: true, defaultSortDirection: "desc", cell: (row) => row.interaction ? <span className="text-sm">{(row.interaction.type === "quick_reply" ? row.interaction.content || row.interaction.value : row.interaction.value || row.interaction.content) || "Respondió"}</span> : <span className="text-sm text-muted-foreground">—</span> },
  { id: "milestone", header: "Último hito", sortable: true, defaultSortDirection: "desc", className: "text-sm text-muted-foreground", cell: (row) => row.read_at ? "Leído" : row.delivered_at ? "Entregado" : row.sent_at ? "Aceptado" : "Pendiente" },
  // Agrupa los fallidos por código de Meta, con los mismos motivos juntos.
  { id: "failure", header: "Motivo", sortable: true, className: "max-w-xs truncate text-sm text-muted-foreground", cell: (row) => row.failure?.message || "—" },
]

function BackLink() {
  return (
    <Link href="/difusiones" className="inline-flex items-center gap-2 rounded-sm text-sm text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50">
      <ArrowLeft className="h-4 w-4" aria-hidden="true" />
      Volver a Difusiones
    </Link>
  )
}

export function BroadcastResults({ id }: { id: number }) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [results, setResults] = useState<BroadcastResults | null>(null)
  const [rows, setRows] = useState<BroadcastRecipientResult[]>([])
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [search, setSearch] = useState("")
  const [status, setStatus] = useState("")
  const [interaction, setInteraction] = useState("")
  const [sort, setSort] = useState<DataTableSort | null>(null)
  const [loading, setLoading] = useState(true)
  const [refreshing, setRefreshing] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [selected, setSelected] = useState<{ row: BroadcastRecipientResult; history: Array<{ type: string; value: string | null; content: string | null; occurred_at: string }> } | null>(null)
  // Selección por contacto: cada contacto figura una sola vez por difusión.
  const [checkedIds, setCheckedIds] = useState<Set<number>>(new Set())
  const [allMatching, setAllMatching] = useState(false)
  const [bulkAction, setBulkAction] = useState<"tags" | "stage" | null>(null)
  const canTag = usePermission("contacts.update")
  const canChangeStage = usePermission("opportunities.change_stage")
  const canCreateOpportunity = usePermission("opportunities.create")
  const canStage = canChangeStage || canCreateOpportunity

  const load = useCallback(async (targetPage = page) => {
    try {
      const [summary, recipients] = await Promise.all([
        getBroadcastResults(id),
        getBroadcastRecipients(id, { page: targetPage, search, status, interaction, sort_by: sort?.columnId, sort_dir: sort?.direction }),
      ])
      setResults(summary)
      setRows(recipients.data)
      setLastPage(recipients.meta.last_page)
      setTotal(recipients.meta.total)
      setError(null)
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : "Revisá tu conexión e intentá de nuevo.")
    } finally {
      setLoading(false)
    }
  }, [id, page, search, status, interaction, sort])

  // Cambiar filtro u orden vuelve a la primera página.
  // Data fetching is the synchronization performed by this effect.
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => { void load(1).then(() => setPage(1)) }, [id, search, status, interaction, sort]) // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    const pusher = getPusher()
    const channel = pusher.subscribe(`private-broadcasts.${id}`)
    const refresh = () => void load(page)
    channel.bind("broadcast.results.updated", refresh)
    return () => { channel.unbind("broadcast.results.updated", refresh); pusher.unsubscribe(`private-broadcasts.${id}`) }
  }, [id, load, page])

  const refresh = async () => { setRefreshing(true); await load(page); setRefreshing(false) }
  const goToPage = (target: number) => { setPage(target); void load(target) }
  const clearSelection = () => { setCheckedIds(new Set()); setAllMatching(false) }
  // Otro filtro es otro conjunto: la selección anterior ya no corresponde a lo que se ve.
  const changeFilter = (apply: () => void) => { apply(); clearSelection() }
  const filtered = Boolean(search || status || interaction)
  const selectedCount = allMatching ? total : checkedIds.size
  const pageFullyChecked = rows.length > 0 && rows.every((row) => checkedIds.has(row.contact.id))
  const applyToSelection = async (
    apply: (ids: number[]) => Promise<{ updated: number; failed: number; failures?: Array<{ id: number; reason: string }> }>,
    onProgress: BulkProgress,
  ) => {
    const ids = allMatching ? await getBroadcastRecipientContactIds(id, { search, status, interaction }) : Array.from(checkedIds)
    return applyInBatches(ids, apply, onProgress)
  }
  const keepFailed = (failedIds: number[]) => {
    setAllMatching(false)
    setCheckedIds(new Set(failedIds))
  }

  const openRecipient = async (row: BroadcastRecipientResult) => {
    try {
      const detail = await getBroadcastRecipient(id, row.id)
      setSelected({ row, history: detail.history })
    } catch (detailError) {
      addToast({ type: "error", title: detailError instanceof Error ? detailError.message : "No se pudo abrir el detalle del destinatario" })
    }
  }

  if (loading && !results) {
    return (
      <main className="mx-auto w-full max-w-7xl px-4 py-6 md:px-8" aria-busy="true">
        <BackLink />
        <div className="mt-6 space-y-2">
          <Skeleton className="h-4 w-36" />
          <Skeleton className="h-8 w-72 max-w-full" />
          <Skeleton className="h-4 w-56" />
        </div>
        <StatStrip loading className="mt-8" stats={STAT_LABELS.map((label) => ({ label, value: null, detail: null }))} />
        <DataTable className="mt-8" loading columns={recipientColumns} data={[]} getRowId={(row) => row.id} />
      </main>
    )
  }
  if (error && !results) {
    return (
      <main className="mx-auto w-full max-w-7xl px-4 py-6 md:px-8">
        <BackLink />
        <div role="alert" className="mx-auto flex max-w-2xl flex-col items-center gap-3 py-16 text-center">
          <p className="font-medium text-destructive">No se pudieron cargar los resultados.</p>
          <p className="text-sm text-muted-foreground">{error}</p>
          <Button variant="outline" size="sm" disabled={refreshing} onClick={() => void refresh()}>
            {refreshing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCw className="mr-2 h-4 w-4" />}
            Reintentar
          </Button>
        </div>
      </main>
    )
  }
  if (!results?.results_available) {
    return (
      <main className="mx-auto w-full max-w-7xl px-4 py-6 md:px-8">
        <BackLink />
        <h1 className="mt-6 text-xl font-bold tracking-tight md:text-2xl">Resultados no disponibles</h1>
        <p className="mt-1 max-w-prose text-sm text-muted-foreground">Esta campaña es anterior a la activación del seguimiento detallado.</p>
      </main>
    )
  }

  const summary = results.summary!
  const ofTotal = (value: number, denominator: number) => ({ value: value.toLocaleString("es-AR"), detail: `de ${denominator.toLocaleString("es-AR")}` })
  const stats: Stat[] = [
    { label: STAT_LABELS[0], ...ofTotal(summary.accepted_count, summary.audience_count) },
    { label: STAT_LABELS[1], ...ofTotal(summary.delivered_count, summary.accepted_count) },
    { label: STAT_LABELS[2], ...ofTotal(summary.read_count, summary.delivered_count) },
    { label: STAT_LABELS[3], ...ofTotal(summary.interacted_count, summary.audience_count) },
    { label: STAT_LABELS[4], ...ofTotal(summary.unconfirmed_count, summary.accepted_count) },
    // Único ícono con significado: los fallidos piden revisión.
    { label: STAT_LABELS[5], ...ofTotal(summary.failed_count, summary.audience_count), ...(summary.failed_count > 0 ? { icon: XCircle, tone: "destructive" as const } : {}) },
  ]

  return <>
    {/* w-full: con mx-auto, el ancho mínimo de la tabla estiraba la página en mobile en vez de scrollear dentro de su marco. */}
    <main className={cn("mx-auto w-full max-w-7xl px-4 py-6 md:px-8", selectedCount > 0 && "max-md:pb-40")}>
      <BackLink />
      <div className="mt-6 flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <p className="text-sm text-muted-foreground">Resultados de difusión</p>
          <h1 className="text-xl font-bold tracking-tight [overflow-wrap:anywhere] md:text-2xl">{results.campaign?.name}</h1>
          <p className="mt-1 text-sm text-muted-foreground">{results.campaign?.template.name} · {results.campaign?.channel.name}</p>
        </div>
        <Button variant="outline" size="sm" disabled={refreshing} onClick={() => void refresh()}>
          <RefreshCw className={cn("mr-2 h-4 w-4", refreshing && "animate-spin")} />
          Actualizar
        </Button>
      </div>
      {error && (
        <div role="alert" className="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive">
          <span>No se pudieron actualizar los resultados. {error}</span>
          <Button variant="outline" size="sm" disabled={refreshing} onClick={() => void refresh()}>Reintentar</Button>
        </div>
      )}
      <StatStrip stats={stats} className="mt-8" />
      <DataTable
        className="mt-8"
        columns={recipientColumns}
        data={rows}
        getRowId={(row) => row.contact.id}
        getRowLabel={(row) => row.contact.name}
        selectable={canTag || canStage}
        // "Todos los que coinciden" incluye las páginas que no se ven: la visible aparece marcada entera.
        selectedIds={allMatching ? new Set(rows.map((row) => row.contact.id)) : checkedIds}
        onSelectedIdsChange={(ids) => {
          setAllMatching(false)
          setCheckedIds(new Set(Array.from(ids, Number)))
        }}
        sort={sort}
        onSortChange={setSort}
        onRowClick={(row) => void openRecipient(row)}
        activeRowId={selected?.row.contact.id}
        emptyLabel={filtered ? "No hay destinatarios con estos filtros." : "Esta difusión todavía no tiene destinatarios."}
        toolbar={
          <>
            <div className="flex flex-wrap gap-3">
              <div className="relative min-w-64 flex-1 max-sm:basis-full">
                <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                <Input className="pl-9" placeholder="Buscar contacto o teléfono" aria-label="Buscar contacto o teléfono" value={search} onChange={(event) => changeFilter(() => setSearch(event.target.value))} />
              </div>
              <Select value={status || "all"} onValueChange={(value) => changeFilter(() => setStatus(value === "all" ? "" : value))}>
                <SelectTrigger className="max-sm:flex-1 sm:w-52" aria-label="Filtrar por estado"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">Todos los estados</SelectItem>
                  <SelectItem value="pending">Pendientes</SelectItem>
                  <SelectItem value="accepted_unconfirmed">Sin confirmación</SelectItem>
                  <SelectItem value="delivered">Entregados</SelectItem>
                  <SelectItem value="read">Leídos</SelectItem>
                  <SelectItem value="failed">Fallidos</SelectItem>
                </SelectContent>
              </Select>
              <Select value={interaction || "all"} onValueChange={(value) => changeFilter(() => setInteraction(value === "all" ? "" : value))}>
                <SelectTrigger className="max-sm:flex-1 sm:w-52" aria-label="Filtrar por interacción"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">Con o sin interacción</SelectItem>
                  <SelectItem value="any">Interactuaron</SelectItem>
                  <SelectItem value="none">Sin interacción</SelectItem>
                  {(results.reply_buttons?.length ?? 0) > 0 && <SelectSeparator />}
                  {results.reply_buttons?.map((text) => (
                    <SelectItem key={text} value={`button:${text}`}>Tocó «{text}»</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {selectedCount > 0 && (
              <RecipientSelectionBar
                count={selectedCount}
                allMatching={allMatching}
                selectAllCount={!allMatching && pageFullyChecked && total > checkedIds.size ? total : null}
                filtered={filtered}
                onSelectAll={() => setAllMatching(true)}
                onClear={clearSelection}
                onTag={canTag ? () => setBulkAction("tags") : undefined}
                onStage={canStage ? () => setBulkAction("stage") : undefined}
              />
            )}
          </>
        }
        footer={<DataTablePagination page={page} pageCount={lastPage} onPageChange={goToPage} />}
      />
    </main>
    <Sheet open={selected !== null} onOpenChange={(open) => !open && setSelected(null)}>
      <SheetContent>
        <SheetHeader>
          <SheetTitle>{selected?.row.contact.name}</SheetTitle>
          <SheetDescription className="tabular-nums">{selected?.row.contact.phone}</SheetDescription>
        </SheetHeader>
        {selected && (
          <div className="space-y-6 overflow-y-auto px-4 pb-6">
            <div className="space-y-1.5">
              <p className="text-sm font-medium">Estado actual</p>
              <RecipientStatusBadge row={selected.row} />
            </div>
            {selected.row.failure && (
              <div className="rounded-lg border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive">
                <p className="font-medium">Por qué no se entregó</p>
                <p className="mt-1">{selected.row.failure.message}</p>
              </div>
            )}
            <div>
              <p className="text-sm font-medium">Historial</p>
              {selected.history.length > 0 ? (
                <ol className="mt-2 divide-y divide-border border-y border-border">
                  {selected.history.map((item, index) => (
                    <li key={`${item.occurred_at}-${index}`} className="py-2.5 text-sm">
                      <div className="flex items-baseline justify-between gap-3">
                        <p className="font-medium">
                          {item.type === "quick_reply" ? "Respuesta rápida"
                            : item.type === "reaction_removed" ? "Reacción eliminada"
                              : item.type === "reaction" ? `Reacción ${item.value}`
                                : "Respuesta"}
                        </p>
                        <time dateTime={item.occurred_at} className="shrink-0 text-xs tabular-nums text-muted-foreground">{dateTime.format(new Date(item.occurred_at))}</time>
                      </div>
                      {item.content && <p className="mt-0.5 text-muted-foreground [overflow-wrap:anywhere]">{item.content}</p>}
                    </li>
                  ))}
                </ol>
              ) : (
                <p className="mt-1 text-sm text-muted-foreground">Todavía no respondió ni reaccionó.</p>
              )}
            </div>
            {selected.row.conversation_id !== null ? (
              <Button asChild variant="outline">
                <Link href={`/chats?chat=${selected.row.conversation_id}`}><MessageCircle className="mr-2 h-4 w-4" />Abrir chat</Link>
              </Button>
            ) : (
              <p className="text-xs text-muted-foreground">Todavía no se creó la conversación con este contacto.</p>
            )}
          </div>
        )}
      </SheetContent>
    </Sheet>
    {bulkAction === "tags" && (
      <BulkTagsDialog
        open
        onOpenChange={(open) => !open && setBulkAction(null)}
        count={selectedCount}
        onApply={(change, onProgress) => applyToSelection((ids) => bulkUpdateContactTags({ ids, ...change }), onProgress)}
        onSuccess={clearSelection}
      />
    )}
    {bulkAction === "stage" && (
      <BulkStageDialog
        open
        onOpenChange={(open) => !open && setBulkAction(null)}
        description={selectedCount === 1 ? "1 contacto seleccionado" : `${selectedCount.toLocaleString("es-AR")} contactos seleccionados`}
        hint={t("contactsPage.bulk.stage.hint")}
        onApply={(stageId, value, onProgress) => applyToSelection((ids) => bulkUpdateContactStage({ ids, pipeline_stage_id: stageId, value }), onProgress)}
        onSuccess={(failedIds) => (failedIds.length > 0 ? keepFailed(failedIds) : clearSelection())}
      />
    )}
  </>
}
