"use client"

import { useState, useEffect, useCallback, useRef } from "react"
import { SidebarLayout } from "@/components/SidebarLayout"
import { TasksCompactHeader } from "@/components/tasks-compact-header"
import { Badge } from "@/components/ui/badge"
import { TaskListView } from "@/components/tasks/TaskListView"
import { TaskKanbanView } from "@/components/tasks/TaskKanbanView"
import { TaskGanttView } from "@/components/tasks/TaskGanttView"
import { TaskCalendarView } from "@/components/tasks/TaskCalendarView"
import { NewTaskModal } from "@/components/tasks/NewTaskModal"
import { CalendarAvailabilityBlockDialog } from "@/components/calendar/CalendarAvailabilityBlockDialog"
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from "@/components/ui/sheet"
import { Checkbox } from "@/components/ui/checkbox"
import { Label } from "@/components/ui/label"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { ListTodo, Search, SearchX, X } from "lucide-react"
import { EmptyState } from "@/components/EmptyState"
import { Skeleton } from "@/components/ui/skeleton"
import { statusLabels, typeLabels } from "@/components/tasks/task-labels"
import { useTaskStore } from "@/store/useTaskStore"
import { fetchUsers, type SystemUser } from "@/lib/api/users"
import type { TaskStatus, TaskType } from "@/lib/types/task"
import { useIsMobile } from "@/hooks/use-mobile"
import type { StoredTaskView, TaskFilters, TaskViewMode } from "@/lib/types/task-filters"
import { useAuthStore } from "@/store/useAuthStore"
import { updateTaskViewPreferences } from "@/lib/api/profile"
import { PeriodPicker } from "@/components/reports/PeriodPicker"
import { useTenantTimezone } from "@/hooks/useTenantTimezone"
import { dateInZone, normalizePeriod, periodDays } from "@/lib/report-periods"

const STATUS_FILTER_OPTIONS: { value: TaskStatus; label: string }[] = [
  { value: "nuevo", label: "Nuevo" },
  { value: "en-curso", label: "En curso" },
  { value: "en-espera", label: "En espera" },
  { value: "reprogramado", label: "Reprogramado" },
  { value: "bloqueado", label: "Bloqueado" },
  { value: "hecho", label: "Hecho" },
  { value: "cancelado", label: "Cancelado" },
]
const TYPE_FILTER_OPTIONS: { value: TaskType; label: string }[] = [
  { value: "llamado", label: "Llamado" },
  { value: "reunion", label: "Reunión" },
  { value: "seguimiento", label: "Seguimiento" },
  { value: "soporte", label: "Soporte" },
  { value: "demo", label: "Demo" },
  { value: "propuesta", label: "Propuesta" },
  { value: "visita", label: "Visita" },
]
const EMPTY_FILTERS: TaskFilters = { status: [], assigneeIds: [], types: [], deadline: null, deadlineFrom: "", deadlineTo: "" }
const NO_CUSTOM_RANGE = { desde: "", hasta: "" }

/** Hechas y canceladas: los períodos y los chips las dejan afuera salvo que el filtro de estado las pida. */
function isClosedTask(task: { status: TaskStatus }): boolean {
  return task.status === "hecho" || task.status === "cancelado"
}

/** ¿El vencimiento cae en el rango de días (yyyy-MM-dd, zona del tenant)? Sin vencimiento nunca cae. */
function deadlineInDays(
  task: { deadline?: Date | string | null },
  range: { from: string | null; to: string | null },
  timezone: string,
): boolean {
  if (!task.deadline) return false
  const day = dateInZone(task.deadline, timezone)
  return (!range.from || day >= range.from) && (!range.to || day <= range.to)
}

/** Vencimiento guardado → filtro vigente: valores viejos al período más parecido; "historico" es sin filtro. */
function restoreDeadline(value: unknown): TaskFilters["deadline"] {
  if (value === "no-date") return "no-date"
  const periodo = normalizePeriod(value)
  return periodo === "historico" ? null : periodo
}
const VIEW_MODES: TaskViewMode[] = ["lista", "kanban", "gantt", "calendario"]

function toStoredTaskView(view: TaskViewMode, filters: TaskFilters): StoredTaskView {
  return {
    view,
    filters: {
      status: filters.status,
      types: filters.types,
      assignee_ids: filters.assigneeIds,
      deadline: filters.deadline,
      deadline_from: filters.deadline === "personalizado" ? filters.deadlineFrom || null : null,
      deadline_to: filters.deadline === "personalizado" ? filters.deadlineTo || null : null,
    },
  }
}

export default function TareasPage() {
  const tasks = useTaskStore((state) => state.tasks)
  const isLoading = useTaskStore((state) => state.isLoading)
  const error = useTaskStore((state) => state.error)
  const fetchTasks = useTaskStore((state) => state.fetchTasks)
  const flushPendingDeletes = useTaskStore((state) => state.flushPendingDeletes)
  const [activeView, setActiveView] = useState<TaskViewMode>("lista")
  const [searchQuery, setSearchQuery] = useState("")
  const [filteredTasks, setFilteredTasks] = useState(tasks)
  const [showNewTask, setShowNewTask] = useState(false)
  const [calendarBlockDialog, setCalendarBlockDialog] = useState<{ open: boolean; initialDate?: string }>({ open: false })
  const [calendarRefreshKey, setCalendarRefreshKey] = useState(0)
  const [showFilters, setShowFilters] = useState(false)
  const [users, setUsers] = useState<SystemUser[]>([])
  const [usersError, setUsersError] = useState(false)
  const [usersLoading, setUsersLoading] = useState(true)
  const [filters, setFilters] = useState<TaskFilters>(EMPTY_FILTERS)
  const isMobile = useIsMobile()
  const timezone = useTenantTimezone()

  // La vista y los filtros se guardan por usuario y workspace
  // (el back manda sólo la del workspace activo en preferences.tasks_view), así sobreviven a recargar o cambiar de sección.
  const user = useAuthStore((state) => state.user)
  const updateUser = useAuthStore((state) => state.updateUser)
  const tenantKey = user?.tenant_id != null ? String(user.tenant_id) : null
  const hydratedTenantRef = useRef<string | null>(null)
  const lastSavedRef = useRef<string | null>(null)

  useEffect(() => {
    if (!tenantKey || hydratedTenantRef.current === tenantKey) return
    hydratedTenantRef.current = tenantKey

    const stored = user?.preferences?.tasks_view
    if (!stored) {
      lastSavedRef.current = JSON.stringify(toStoredTaskView("lista", EMPTY_FILTERS))
      return
    }

    const view = VIEW_MODES.includes(stored.view) ? stored.view : "lista"
    const restored: TaskFilters = {
      status: stored.filters?.status ?? [],
      types: stored.filters?.types ?? [],
      assigneeIds: stored.filters?.assignee_ids ?? [],
      deadline: restoreDeadline(stored.filters?.deadline),
      deadlineFrom: stored.filters?.deadline_from ?? "",
      deadlineTo: stored.filters?.deadline_to ?? "",
    }
    lastSavedRef.current = JSON.stringify(toStoredTaskView(view, restored))
    setActiveView(view)
    setFilters(restored)
  }, [tenantKey, user?.preferences])

  useEffect(() => {
    if (!tenantKey || hydratedTenantRef.current !== tenantKey) return

    const payload = toStoredTaskView(activeView, filters)
    const serialized = JSON.stringify(payload)
    if (serialized === lastSavedRef.current) return

    const timeout = window.setTimeout(() => {
      lastSavedRef.current = serialized
      updateTaskViewPreferences(payload).then(({ data }) => {
        if (data) updateUser({ preferences: data })
        else lastSavedRef.current = null
      })
    }, 600)

    return () => window.clearTimeout(timeout)
  }, [activeView, filters, tenantKey, updateUser])

  useEffect(() => {
    fetchTasks()
  }, [fetchTasks])

  // Los borrados en ventana de "Deshacer" se confirman al salir de la página: la intención no se pierde.
  useEffect(() => {
    window.addEventListener("pagehide", flushPendingDeletes)
    return () => {
      window.removeEventListener("pagehide", flushPendingDeletes)
      flushPendingDeletes()
    }
  }, [flushPendingDeletes])

  const loadUsers = useCallback(() => {
    setUsersLoading(true)
    setUsersError(false)
    fetchUsers()
      .then(setUsers)
      .catch(() => setUsersError(true))
      .finally(() => setUsersLoading(false))
  }, [])

  useEffect(() => {
    loadUsers()
  }, [loadUsers])

  const hasCalendarSyncInFlight = tasks.some((task) => {
    if (!task.calendarSync) {
      // Un recordatorio sin fila es lo normal cuando el responsable no conectó
      // Google: solo las reuniones recién guardadas esperan que aparezca.
      if (task.type !== "reunion") return false
      const updatedAt = task.updatedAt ? new Date(task.updatedAt).getTime() : 0
      return updatedAt > 0 && Date.now() - updatedAt < 120_000
    }

    return task.calendarSync.status === "pending" &&
      ["retrying", "conference_pending"].includes(task.calendarSync.lastError ?? "")
  })

  useEffect(() => {
    if (!hasCalendarSyncInFlight) return

    let inFlight = false
    const interval = window.setInterval(() => {
      if (inFlight) return
      inFlight = true
      void fetchTasks().finally(() => {
        inFlight = false
      })
    }, 10_000)

    return () => window.clearInterval(interval)
  }, [fetchTasks, hasCalendarSyncInFlight])

  useEffect(() => {
    let filtered = tasks

    // Apply search query
    if (searchQuery) {
      filtered = filtered.filter((task) => task.name.toLowerCase().includes(searchQuery.toLowerCase()))
    }

    // Apply status filter
    if (filters.status.length > 0) {
      filtered = filtered.filter((task) => filters.status.includes(task.status))
    }

    // Apply assignee filter
    if (filters.assigneeIds.length > 0) {
      filtered = filtered.filter((task) => task.assignedToId != null && filters.assigneeIds.includes(task.assignedToId))
    }

    // Apply type filter
    if (filters.types.length > 0) {
      filtered = filtered.filter((task) => filters.types.includes(task.type))
    }

    // Apply deadline filter
    // Selector estándar de Períodos sobre el vencimiento, por día en la zona del tenant.
    // Como antes, cualquier período deja afuera lo hecho o cancelado salvo que el
    // filtro de estado lo pida. "Vencidas" compara con la hora exacta y nunca
    // incluye cerradas: una tarea hecha no está vencida.
    const deadlineFilter = filters.deadline
    if (deadlineFilter === "no-date") {
      filtered = filtered.filter((task) => !task.deadline)
    } else if (deadlineFilter === "vencidas") {
      const now = new Date()
      filtered = filtered.filter((task) => task.deadline && new Date(task.deadline) < now && !isClosedTask(task))
    } else if (deadlineFilter && deadlineFilter !== "historico") {
      const range = periodDays(deadlineFilter, { desde: filters.deadlineFrom, hasta: filters.deadlineTo }, timezone)
      filtered = filtered.filter(
        (task) =>
          deadlineInDays(task, range, timezone) && (!isClosedTask(task) || filters.status.includes(task.status)),
      )
    }

    setFilteredTasks(filtered)
  }, [searchQuery, filters, tasks, timezone])

  // Keyboard shortcuts
  useEffect(() => {
    const handleKeyPress = (e: KeyboardEvent) => {
      // N for new task
      if (e.key === "n" && !e.ctrlKey && !e.metaKey) {
        const target = e.target as HTMLElement
        if (target.tagName !== "INPUT" && target.tagName !== "TEXTAREA") {
          e.preventDefault()
          setShowNewTask(true)
        }
      }
      // / for search focus
      if (e.key === "/") {
        e.preventDefault()
        document.querySelector<HTMLInputElement>('[placeholder="Buscar tareas..."]')?.focus()
      }
      // L for Lista
      if (e.key === "l" && !e.ctrlKey && !e.metaKey) {
        const target = e.target as HTMLElement
        if (target.tagName !== "INPUT" && target.tagName !== "TEXTAREA") {
          setActiveView("lista")
        }
      }
      // K for Kanban
      if (e.key === "k" && !e.ctrlKey && !e.metaKey) {
        const target = e.target as HTMLElement
        if (target.tagName !== "INPUT" && target.tagName !== "TEXTAREA") {
          setActiveView("kanban")
        }
      }
      // G for Gantt
      if (e.key === "g" && !e.ctrlKey && !e.metaKey) {
        const target = e.target as HTMLElement
        if (target.tagName !== "INPUT" && target.tagName !== "TEXTAREA") {
          setActiveView("gantt")
        }
      }
      // C for Calendario
      if (e.key === "c" && !e.ctrlKey && !e.metaKey) {
        const target = e.target as HTMLElement
        if (target.tagName !== "INPUT" && target.tagName !== "TEXTAREA") {
          setActiveView("calendario")
        }
      }
    }

    window.addEventListener("keydown", handleKeyPress)
    return () => window.removeEventListener("keydown", handleKeyPress)
  }, [])

  const overdueTasks = tasks.filter((task) => {
    if (!task.deadline) return false
    const deadline = new Date(task.deadline)
    return deadline < new Date() && !isClosedTask(task)
  })

  // Los chips cuentan lo mismo que el selector de Períodos con el mismo nombre
  // (sin filtro de estado): días en la zona del tenant, semana de lunes a domingo.
  const todayRange = periodDays("hoy", NO_CUSTOM_RANGE, timezone)
  const todayTasks = tasks.filter((task) => deadlineInDays(task, todayRange, timezone) && !isClosedTask(task))

  const weekRange = periodDays("esta-semana", NO_CUSTOM_RANGE, timezone)
  const weekTasks = tasks.filter((task) => deadlineInDays(task, weekRange, timezone) && !isClosedTask(task))

  const completedLast7Days = tasks.filter((task) => {
    if (!task.completedAt) return false
    const now = new Date()
    const last7Days = new Date(now.getTime() - 7 * 24 * 60 * 60 * 1000)
    return task.status === "hecho" && new Date(task.completedAt) >= last7Days
  })

  const onTimePercentage = (() => {
    const totalTasks = tasks.length
    const onTimeTasks = tasks.filter((task) => {
      if (!task.deadline) return task.status === "hecho"
      const deadline = new Date(task.deadline)
      return deadline >= new Date() || task.status === "hecho"
    }).length
    return totalTasks > 0 ? ((onTimeTasks / totalTasks) * 100).toFixed(0) : "0"
  })()

  const handleFilterToggle = () => {
    setShowFilters(!showFilters)
  }

  const hasActiveFilters =
    Boolean(searchQuery) ||
    filters.status.length > 0 ||
    filters.assigneeIds.length > 0 ||
    filters.types.length > 0 ||
    filters.deadline !== null

  const clearFilters = () => {
    setSearchQuery("")
    setFilters(EMPTY_FILTERS)
  }

  // El sondeo de sincronización vuelve a llamar fetchTasks: el esqueleto sólo va en la primera carga.
  const showInitialLoading = isLoading && tasks.length === 0
  const showViews = !showInitialLoading && !(error && tasks.length === 0)
  // El calendario sigue útil vacío (eventos de Google, bloquear agenda); las otras vistas no.
  const showEmpty = showViews && activeView !== "calendario" && filteredTasks.length === 0

  return (
    <SidebarLayout>
      <TasksCompactHeader
        activeView={activeView}
        onViewChange={(view) => {
          if (VIEW_MODES.includes(view as TaskViewMode)) setActiveView(view as TaskViewMode)
        }}
        searchValue={searchQuery}
        onSearch={setSearchQuery}
        onNewTask={() => setShowNewTask(true)}
        onFilterClick={handleFilterToggle}
      />

      <div className="border-b border-border/50 bg-card">
        {/* El buscador del header se oculta bajo md: en teléfonos va a ancho completo acá. */}
        <div className="px-4 pt-3 md:hidden">
          <div className="relative">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
            <Input
              value={searchQuery}
              onChange={(event) => setSearchQuery(event.target.value)}
              placeholder="Buscar tareas..."
              aria-label="Buscar tareas"
              autoComplete="off"
              enterKeyHint="search"
              className="h-11 pl-9 pr-11 text-base"
            />
            {searchQuery && (
              <Button
                type="button"
                variant="ghost"
                size="icon"
                className="absolute right-0.5 top-1/2 size-10 -translate-y-1/2 text-muted-foreground"
                onClick={() => setSearchQuery("")}
                aria-label="Limpiar búsqueda"
              >
                <X className="h-4 w-4" aria-hidden="true" />
              </Button>
            )}
          </div>
        </div>

        {/* En teléfonos los resúmenes son una fila deslizable con snap; el fundido derecho indica que hay más. */}
        <div className="flex snap-x snap-mandatory scroll-px-4 gap-2 overflow-x-auto py-3 pl-4 pr-6 [mask-image:linear-gradient(to_right,#000_calc(100%-1.5rem),transparent)] [scrollbar-width:none] md:snap-none md:overflow-visible md:pl-6 md:pr-6 md:[mask-image:none]">
          <Badge variant="outline" className="shrink-0 snap-start text-xs gap-1 bg-destructive/10 text-destructive border-destructive/30 max-md:py-1">
            <span className="font-bold">{overdueTasks.length}</span> Vencidas
          </Badge>
          <Badge variant="outline" className="shrink-0 snap-start text-xs gap-1 bg-warning/10 text-warning border-warning/30 max-md:py-1">
            <span className="font-bold">{todayTasks.length}</span> Para hoy
          </Badge>
          <Badge variant="outline" className="shrink-0 snap-start text-xs gap-1 bg-info/10 text-info border-info/30 max-md:py-1">
            <span className="font-bold">{weekTasks.length}</span> Esta semana
          </Badge>
          <Badge variant="outline" className="shrink-0 snap-start text-xs gap-1 bg-success/10 text-success border-success/30 max-md:py-1">
            <span className="font-bold">{completedLast7Days.length}</span> Hechas (últimos 7 días)
          </Badge>
          <Badge variant="outline" className="shrink-0 snap-start text-xs gap-1 bg-muted text-foreground border-border max-md:py-1">
            <span className="font-bold">{onTimePercentage}%</span> A tiempo
          </Badge>
        </div>
      </div>

      <div className="flex-1 overflow-y-auto p-4 md:p-6">
        {error && (
          <div role="alert" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-destructive/30 bg-destructive/5 p-3">
            <div className="min-w-0 text-sm">
              <p className="font-medium text-destructive">No se pudieron cargar las tareas.</p>
              <p className="text-muted-foreground">{error}</p>
            </div>
            <Button variant="outline" size="sm" onClick={() => void fetchTasks()} disabled={isLoading}>
              {isLoading ? "Reintentando…" : "Reintentar"}
            </Button>
          </div>
        )}
        {showInitialLoading && (
          <div role="status" aria-label="Cargando tareas" className="space-y-2">
            {Array.from({ length: 6 }).map((_, index) => (
              <Skeleton key={index} className="h-14 w-full rounded-lg" />
            ))}
          </div>
        )}
        {showEmpty &&
          (tasks.length > 0 && hasActiveFilters ? (
            <EmptyState
              icon={SearchX}
              title="Ninguna tarea coincide"
              description="Probá con otra búsqueda o limpiá los filtros para ver todas las tareas."
              action={{ label: "Limpiar filtros", onClick: clearFilters }}
            />
          ) : (
            <EmptyState
              icon={ListTodo}
              title="Todavía no hay tareas"
              description="Creá la primera para organizar llamados, reuniones y seguimientos."
              action={{ label: "Nueva tarea", onClick: () => setShowNewTask(true) }}
            />
          ))}
        {showViews && !showEmpty && activeView === "lista" && <TaskListView tasks={filteredTasks} />}
        {showViews && !showEmpty && activeView === "kanban" && <TaskKanbanView tasks={filteredTasks} />}
        {showViews && !showEmpty && activeView === "gantt" && <TaskGanttView tasks={filteredTasks} />}
        {showViews && activeView === "calendario" && (
          <TaskCalendarView
            tasks={filteredTasks}
            onBlockAgenda={(date) => setCalendarBlockDialog({ open: true, initialDate: date })}
            googleRefreshKey={calendarRefreshKey}
          />
        )}
      </div>

      {/* El store inserta la tarea creada, así que la vista se actualiza sola. */}
      <NewTaskModal open={showNewTask} onOpenChange={setShowNewTask} onCreateTask={() => undefined} />
      <CalendarAvailabilityBlockDialog
        open={calendarBlockDialog.open}
        onOpenChange={(open) => {
          setCalendarBlockDialog((current) => ({ ...current, open }))
          if (!open) setCalendarRefreshKey((k) => k + 1)
        }}
        initialDate={calendarBlockDialog.initialDate}
      />

      {/* Simple Sheet for Filters */}
      <Sheet open={showFilters} onOpenChange={setShowFilters}>
        {/* En teléfonos, hoja inferior: el panel lateral de 400px no entra en 390px. */}
        <SheetContent side={isMobile ? "bottom" : "right"} className={isMobile ? "gap-0" : "w-[400px] sm:w-[540px] gap-0"}>
          <SheetHeader className="border-b border-border">
            <SheetTitle>Filtros</SheetTitle>
            <SheetDescription>Filtrá tus tareas por estado, responsable, tipo y fecha.</SheetDescription>
          </SheetHeader>

          <div className="flex-1 min-h-0 overflow-y-auto px-4 py-6 space-y-6 max-md:py-2">
            {/* Estado */}
            <div className="space-y-3">
              <Label className="text-sm font-medium">Estado</Label>
              <div className="space-y-2">
                {STATUS_FILTER_OPTIONS.map(({ value: status, label }) => (
                  <div key={status} className="flex items-center space-x-2 max-md:min-h-10">
                    <Checkbox
                      id={`status-${status}`}
                      checked={filters.status.includes(status)}
                      onCheckedChange={(checked) => {
                        if (checked) {
                          setFilters({ ...filters, status: [...filters.status, status] })
                        } else {
                          setFilters({ ...filters, status: filters.status.filter((s) => s !== status) })
                        }
                      }}
                    />
                    <label htmlFor={`status-${status}`} className="text-sm cursor-pointer max-md:flex-1 max-md:py-2.5">
                      {label}
                    </label>
                  </div>
                ))}
              </div>
            </div>

            {/* Responsable */}
            <div className="space-y-3">
              <Label className="text-sm font-medium">Responsable</Label>
              <div className="space-y-2">
                {users.map((user) => (
                  <div key={user.id} className="flex items-center space-x-2 max-md:min-h-10">
                    <Checkbox
                      id={`assignee-${user.id}`}
                      checked={filters.assigneeIds.includes(user.id)}
                      onCheckedChange={(checked) => {
                        if (checked) {
                          setFilters({ ...filters, assigneeIds: [...filters.assigneeIds, user.id] })
                        } else {
                          setFilters({ ...filters, assigneeIds: filters.assigneeIds.filter((id) => id !== user.id) })
                        }
                      }}
                    />
                    <label htmlFor={`assignee-${user.id}`} className="text-sm cursor-pointer max-md:flex-1 max-md:py-2.5">
                      {user.name}
                    </label>
                  </div>
                ))}
                {usersError && (
                  <div role="alert" className="flex flex-wrap items-center gap-2">
                    <p className="text-sm text-destructive">No se pudieron cargar los responsables.</p>
                    <Button variant="outline" size="sm" onClick={loadUsers} disabled={usersLoading}>
                      {usersLoading ? "Reintentando…" : "Reintentar"}
                    </Button>
                  </div>
                )}
                {!usersError && !usersLoading && users.length === 0 && (
                  <p className="text-sm text-muted-foreground">No hay responsables disponibles</p>
                )}
              </div>
            </div>

            {/* Tipo */}
            <div className="space-y-3">
              <Label className="text-sm font-medium">Tipo</Label>
              <div className="space-y-2">
                {TYPE_FILTER_OPTIONS.map(({ value: type, label }) => (
                  <div key={type} className="flex items-center space-x-2 max-md:min-h-10">
                    <Checkbox
                      id={`type-${type}`}
                      checked={filters.types.includes(type)}
                      onCheckedChange={(checked) => {
                        if (checked) {
                          setFilters({ ...filters, types: [...filters.types, type] })
                        } else {
                          setFilters({ ...filters, types: filters.types.filter((t) => t !== type) })
                        }
                      }}
                    />
                    <label htmlFor={`type-${type}`} className="text-sm cursor-pointer max-md:flex-1 max-md:py-2.5">
                      {label}
                    </label>
                  </div>
                ))}
              </div>
            </div>

            {/* Fecha */}
            <div className="space-y-3">
              <Label htmlFor="tasks-deadline-period" className="text-sm font-medium">Vencimiento</Label>
              {/* Selector estándar de Períodos con fechas futuras; "Histórico" es sin filtro. */}
              <PeriodPicker
                id="tasks-deadline-period"
                future
                value={
                  filters.deadline && filters.deadline !== "no-date"
                    ? { periodo: filters.deadline, desde: filters.deadlineFrom, hasta: filters.deadlineTo }
                    : null
                }
                onChange={(next) =>
                  setFilters({
                    ...filters,
                    deadline: next.periodo === "historico" ? null : next.periodo,
                    deadlineFrom: next.periodo === "personalizado" ? next.desde : "",
                    deadlineTo: next.periodo === "personalizado" ? next.hasta : "",
                  })
                }
                extras={[
                  {
                    value: "no-date",
                    label: "Sin fecha",
                    selected: filters.deadline === "no-date",
                    onSelect: () => setFilters({ ...filters, deadline: "no-date", deadlineFrom: "", deadlineTo: "" }),
                  },
                ]}
                requireBothDates={false}
                className="h-10 w-full justify-start md:h-9"
              />
              {filters.deadline && (
                <Button
                  variant="ghost"
                  size="sm"
                  className="h-8 px-2 text-xs text-muted-foreground"
                  onClick={() => setFilters({ ...filters, deadline: null, deadlineFrom: "", deadlineTo: "" })}
                >
                  Quitar filtro de vencimiento
                </Button>
              )}
            </div>
          </div>

          <SheetFooter className="flex-row justify-end gap-2 border-t border-border bg-background">
            <Button
              variant="outline"
              onClick={() => {
                setFilters(EMPTY_FILTERS)
              }}
            >
              Limpiar
            </Button>
            <Button onClick={() => setShowFilters(false)}>Aplicar</Button>
          </SheetFooter>
        </SheetContent>
      </Sheet>
    </SidebarLayout>
  )
}
