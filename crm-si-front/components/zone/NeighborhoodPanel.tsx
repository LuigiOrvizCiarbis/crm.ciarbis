"use client"

import { useEffect, useMemo, useState } from "react"
import { CheckIcon, GripVertical, Loader2, Lock, Plus, Search, Star } from "lucide-react"
import {
  DndContext,
  KeyboardSensor,
  PointerSensor,
  closestCenter,
  useSensor,
  useSensors,
  type DragEndEvent,
} from "@dnd-kit/core"
import {
  SortableContext,
  arrayMove,
  sortableKeyboardCoordinates,
  useSortable,
  verticalListSortingStrategy,
} from "@dnd-kit/sortable"
import { CSS } from "@dnd-kit/utilities"

import { Input } from "@/components/ui/input"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"
import {
  addNeighborhood,
  getFavorites,
  getNeighborhoods,
  saveFavorites,
  type FavoriteNeighborhood,
  type FavoritesScope,
  type Neighborhood,
} from "@/lib/api/localities"

export type NeighborhoodSort = "favs" | "relevant" | "az" | "za"

interface NeighborhoodPanelProps {
  localityId: number
  /** Barrio elegido hoy (para marcarlo). */
  selected: string
  onPick: (name: string) => void
}

function normalize(s: string): string {
  return s.normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase().trim()
}

/**
 * Panel del selector de barrio: búsqueda con "+" (como Etiquetas), orden
 * Favs | Relevantes | A-Z | Z-A, estrella para marcar favoritos y arrastre
 * para ordenarlos en la vista Favs. Sin favoritos abre en Relevantes.
 */
export function NeighborhoodPanel({ localityId, selected, onPick }: NeighborhoodPanelProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [hoods, setHoods] = useState<{ localityId: number; list: Neighborhood[] } | null>(null)
  const [favState, setFavState] = useState<{ localityId: number; scope: FavoritesScope; list: FavoriteNeighborhood[] } | null>(null)
  const [sort, setSort] = useState<NeighborhoodSort | null>(null)
  const [query, setQuery] = useState("")
  const [adding, setAdding] = useState(false)

  useEffect(() => {
    let alive = true
    getNeighborhoods(localityId).then((list) => { if (alive) setHoods({ localityId, list }) }).catch(() => {})
    getFavorites(localityId)
      .then((res) => {
        if (!alive) return
        setFavState({ localityId, scope: res.scope, list: res.data })
        // Sin favoritos se abre en Relevantes.
        setSort((current) => current ?? (res.data.length > 0 ? "favs" : "relevant"))
      })
      .catch(() => { if (alive) setSort((current) => current ?? "relevant") })
    return () => { alive = false }
  }, [localityId])

  const neighborhoods = useMemo(() => (hoods?.localityId === localityId ? hoods.list : []), [hoods, localityId])
  const favorites = useMemo(() => (favState?.localityId === localityId ? favState.list : []), [favState, localityId])
  const scope = favState?.scope ?? "personal"
  const activeSort: NeighborhoodSort = sort ?? "relevant"

  const q = normalize(query)
  const visible = useMemo(() => {
    const match = (name: string) => !q || normalize(name).includes(q)
    if (activeSort === "favs") {
      const favNames = favorites.filter((f) => match(f.name)).map((f) => f.name)
      if (!q) return favNames
      const taken = new Set(favNames.map(normalize))
      return [...favNames, ...neighborhoods.map((n) => n.name).filter((n) => match(n) && !taken.has(normalize(n)))]
    }
    const names = neighborhoods.map((n) => n.name).filter(match)
    if (activeSort === "az") return [...names].sort((a, b) => a.localeCompare(b, "es"))
    if (activeSort === "za") return [...names].sort((a, b) => b.localeCompare(a, "es"))
    return names
  }, [activeSort, favorites, neighborhoods, q])

  const exists = q !== "" && (neighborhoods.some((n) => normalize(n.name) === q) || favorites.some((f) => normalize(f.name) === q))
  const canCreate = query.trim() !== "" && !exists

  const persist = async (next: FavoriteNeighborhood[]) => {
    const previous = favState
    setFavState({ localityId, scope, list: next })
    try {
      const res = await saveFavorites(localityId, next.map((f) => f.name))
      setFavState({ localityId, scope: res.scope, list: res.data })
    } catch {
      setFavState(previous)
      addToast({ type: "error", title: t("fields.zone.favError") })
    }
  }

  const toggleFav = (name: string) => {
    const key = normalize(name)
    const current = favorites.find((f) => normalize(f.name) === key)
    if (current) {
      if (current.locked) return
      void persist(favorites.filter((f) => normalize(f.name) !== key))
    } else {
      void persist([...favorites, { name, locked: false }])
    }
  }

  const create = async () => {
    const name = query.trim()
    if (!name) return
    setAdding(true)
    try {
      const created = await addNeighborhood(localityId, name)
      const list = await getNeighborhoods(localityId)
      setHoods({ localityId, list })
      setQuery("")
      onPick(created.name)
    } catch {
      addToast({ type: "error", title: t("fields.zone.addError") })
    } finally {
      setAdding(false)
    }
  }

  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
  )
  const canDrag = activeSort === "favs" && q === "" && favorites.length > 1
  const onDragEnd = (event: DragEndEvent) => {
    const { active, over } = event
    if (!over || active.id === over.id) return
    const from = favorites.findIndex((f) => f.name === active.id)
    const to = favorites.findIndex((f) => f.name === over.id)
    if (from < 0 || to < 0) return
    void persist(arrayMove(favorites, from, to))
  }

  const SORTS: Array<{ key: NeighborhoodSort; label: string }> = [
    { key: "favs", label: t("fields.zone.sortFavs") },
    { key: "relevant", label: t("fields.zone.sortRelevant") },
    { key: "az", label: "A-Z" },
    { key: "za", label: "Z-A" },
  ]

  const rows = visible.map((name) => {
    const fav = favorites.find((f) => normalize(f.name) === normalize(name))
    return (
      <NeighborhoodRow
        key={name}
        id={name}
        name={name}
        selected={name === selected}
        isFav={Boolean(fav)}
        locked={Boolean(fav?.locked)}
        draggable={canDrag}
        onPick={() => onPick(name)}
        onToggleFav={() => toggleFav(name)}
        favLabel={fav ? t("fields.zone.unfav", { name }) : t("fields.zone.fav", { name })}
        lockedLabel={t("fields.zone.lockedFav")}
        dragLabel={t("fields.zone.dragFav", { name })}
      />
    )
  })

  return (
    <div className="flex max-h-[min(28rem,70vh)] flex-col">
      <div className="space-y-2 border-b p-2">
        <div role="radiogroup" aria-label={t("fields.zone.sortLabel")} className="grid grid-cols-4 gap-1 rounded-md bg-muted p-0.5">
          {SORTS.map((s) => (
            <button
              key={s.key}
              type="button"
              role="radio"
              aria-checked={activeSort === s.key}
              onClick={() => setSort(s.key)}
              className={cn(
                "flex items-center justify-center gap-1 rounded px-1.5 py-1 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground",
                activeSort === s.key && "bg-background text-foreground shadow-sm",
              )}
            >
              {s.key === "favs" ? <Star className="size-3" aria-hidden /> : null}
              {s.label}
            </button>
          ))}
        </div>
        <div className="flex items-center gap-1.5">
          <div className="relative flex-1">
            <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
            <Input
              autoFocus
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              onKeyDown={(e) => {
                if (e.key !== "Enter") return
                // Que el Enter no cierre la edición de la celda que contiene el selector.
                e.preventDefault()
                e.stopPropagation()
                if (visible[0]) onPick(visible[0])
                else if (canCreate) void create()
              }}
              placeholder={t("fields.zone.searchOrAdd")}
              aria-label={t("fields.zone.searchOrAdd")}
              className="h-8 pl-8 text-sm"
            />
          </div>
          <button
            type="button"
            onClick={() => void create()}
            disabled={!canCreate || adding}
            aria-label={t("fields.zone.addTyped", { value: query.trim() })}
            title={t("fields.zone.addTyped", { value: query.trim() })}
            className="inline-flex size-8 shrink-0 items-center justify-center rounded-md border border-input text-muted-foreground transition-colors hover:bg-accent hover:text-foreground disabled:cursor-not-allowed disabled:opacity-40"
          >
            {adding ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Plus className="size-4" aria-hidden />}
          </button>
        </div>
        {activeSort === "favs" && scope === "default" ? (
          <p className="px-0.5 text-[11px] leading-tight text-muted-foreground">{t("fields.zone.scopeDefault")}</p>
        ) : null}
      </div>

      <div className="min-h-0 flex-1 overflow-y-auto p-1" role="listbox" aria-label={t("fields.zone.neighborhood")}>
        {canDrag ? (
          <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={onDragEnd}>
            <SortableContext items={visible} strategy={verticalListSortingStrategy}>
              {rows}
            </SortableContext>
          </DndContext>
        ) : rows}

        {visible.length === 0 && !canCreate ? (
          <p className="px-2 py-4 text-center text-xs text-muted-foreground">
            {activeSort === "favs" && q === "" ? t("fields.zone.noFavs") : t("fields.zone.noResults")}
          </p>
        ) : null}

        {canCreate ? (
          <button
            type="button"
            disabled={adding}
            onClick={() => void create()}
            className="mt-1 flex w-full items-center gap-2 rounded-md border border-dashed border-border px-2 py-1.5 text-left text-sm text-muted-foreground hover:bg-accent hover:text-foreground disabled:opacity-60"
          >
            {adding ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Plus className="size-4" aria-hidden />}
            {t("fields.zone.addTyped", { value: query.trim() })}
          </button>
        ) : null}
      </div>
    </div>
  )
}

interface NeighborhoodRowProps {
  id: string
  name: string
  selected: boolean
  isFav: boolean
  locked: boolean
  draggable: boolean
  onPick: () => void
  onToggleFav: () => void
  favLabel: string
  lockedLabel: string
  dragLabel: string
}

function NeighborhoodRow(props: NeighborhoodRowProps) {
  return props.draggable ? (
    <SortableNeighborhoodRow {...props} />
  ) : (
    <div className={rowClass(props.selected, false)}>
      <RowContent {...props} />
    </div>
  )
}

function rowClass(selected: boolean, dragging: boolean): string {
  return cn(
    "group flex items-center gap-1 rounded-md pr-1 text-sm hover:bg-accent",
    selected && "bg-accent/60",
    dragging && "relative z-10 bg-accent shadow-md",
  )
}

function SortableNeighborhoodRow(props: NeighborhoodRowProps) {
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({ id: props.id })
  return (
    <div
      ref={setNodeRef}
      style={{ transform: CSS.Transform.toString(transform), transition }}
      className={rowClass(props.selected, isDragging)}
    >
      <button
        type="button"
        className="flex size-7 shrink-0 cursor-grab touch-none items-center justify-center text-muted-foreground active:cursor-grabbing"
        aria-label={props.dragLabel}
        {...attributes}
        {...listeners}
      >
        <GripVertical className="size-4" aria-hidden />
      </button>
      <RowContent {...props} />
    </div>
  )
}

function RowContent(props: NeighborhoodRowProps) {
  return (
    <>
      <button
        type="button"
        role="option"
        aria-selected={props.selected}
        onClick={props.onPick}
        className={cn("flex min-w-0 flex-1 items-center gap-2 py-1.5 text-left", !props.draggable && "pl-2")}
      >
        <CheckIcon className={cn("size-4 shrink-0", props.selected ? "opacity-100" : "opacity-0")} aria-hidden />
        <span className="truncate">{props.name}</span>
      </button>
      <button
        type="button"
        onClick={props.onToggleFav}
        disabled={props.locked}
        aria-pressed={props.isFav}
        aria-label={props.locked ? props.lockedLabel : props.favLabel}
        title={props.locked ? props.lockedLabel : props.favLabel}
        className={cn(
          "flex size-7 shrink-0 items-center justify-center rounded text-muted-foreground transition-colors hover:text-amber-500",
          props.isFav && "text-amber-500",
          props.locked && "cursor-default hover:text-amber-500",
        )}
      >
        {props.locked ? (
          <span className="relative">
            <Star className="size-4 fill-current" aria-hidden />
            <Lock className="absolute -bottom-1 -right-1 size-2.5 text-muted-foreground" aria-hidden />
          </span>
        ) : (
          <Star className={cn("size-4", props.isFav && "fill-current")} aria-hidden />
        )}
      </button>
    </>
  )
}
