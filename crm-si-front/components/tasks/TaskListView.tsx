"use client"

import type React from "react"

import { useState, useEffect } from "react"
import { Badge } from "@/components/ui/badge"
import { Avatar, AvatarFallback } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from "@/components/ui/tooltip"
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
  DialogDescription,
} from "@/components/ui/dialog"
import { Label } from "@/components/ui/label"
import {
  CalendarIcon,
  Phone,
  Video,
  FileText,
  MapPin,
  HeadphonesIcon,
  Eye,
  Edit2,
  Trash2,
  Check,
  X,
  ExternalLink,
} from "lucide-react"
import type { Task } from "@/lib/types/task"
import type { TaskPayload } from "@/lib/api/tasks"
import { format } from "date-fns"
import { useToast } from "@/components/Toast"
import { DataTable, type DataTableColumn } from "@/components/ui/data-table"
import { useRouter } from "next/navigation"
import { useTaskStore } from "@/store/useTaskStore"
import { CalendarSyncBadge, showsCalendarSync } from "./CalendarSyncBadge"
import { AiBookingApprovalBadge } from "./AiBookingApprovalBadge"
import { TaskDetailSheet } from "./TaskDetailSheet"
import { useDeleteTaskWithUndo } from "./useDeleteTaskWithUndo"
import { priorityLabels, statusLabels, typeLabels } from "./task-labels"
import { useTranslation } from "@/hooks/useTranslation"

const taskTypeIcons = {
  reunion: Video,
  llamado: Phone,
  demo: Video,
  propuesta: FileText,
  visita: MapPin,
  seguimiento: CalendarIcon,
  soporte: HeadphonesIcon,
}

const statusColors = {
  nuevo: "bg-blue-500/10 text-blue-700 border-blue-500/30 dark:bg-blue-500/20 dark:text-blue-400",
  "en-curso": "bg-yellow-500/10 text-yellow-700 border-yellow-500/30 dark:bg-yellow-500/20 dark:text-yellow-400",
  "en-espera": "bg-orange-500/10 text-orange-700 border-orange-500/30 dark:bg-orange-500/20 dark:text-orange-400",
  reprogramado: "bg-purple-500/10 text-purple-700 border-purple-500/30 dark:bg-purple-500/20 dark:text-purple-400",
  bloqueado: "bg-red-500/10 text-red-700 border-red-500/30 dark:bg-red-500/20 dark:text-red-400",
  hecho: "bg-emerald-500/10 text-emerald-700 border-emerald-500/30 dark:bg-emerald-500/20 dark:text-emerald-400",
  cancelado: "bg-gray-500/10 text-gray-700 border-gray-500/30 dark:bg-gray-500/20 dark:text-gray-400",
}

const priorityColors = {
  baja: "bg-gray-500/10 text-gray-700 dark:bg-gray-500/20 dark:text-gray-300",
  media: "bg-blue-500/10 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300",
  alta: "bg-orange-500/10 text-orange-700 dark:bg-orange-500/20 dark:text-orange-300",
  critica: "bg-red-500/10 text-red-700 dark:bg-red-500/20 dark:text-red-300",
}

type TaskColumnKey =
  | "selection"
  | "name"
  | "status"
  | "deadline"
  | "priority"
  | "type"
  | "assignee"
  | "related"
  | "actions"

/** "selection" queda en el formato guardado; la columna de selección la dibuja DataTable. */
type DataColumnKey = Exclude<TaskColumnKey, "selection">

const TASK_COLUMN_WIDTHS_KEY = "tasks-table-column-widths"
const TASK_COLUMN_ORDER_KEY = "tasks-table-column-order"

const defaultColumnWidths: Record<TaskColumnKey, number> = {
  selection: 56,
  name: 320,
  status: 160,
  deadline: 150,
  priority: 120,
  type: 130,
  assignee: 180,
  related: 240,
  actions: 140,
}

const minColumnWidths: Record<TaskColumnKey, number> = {
  selection: 48,
  name: 220,
  status: 145,
  deadline: 130,
  priority: 105,
  type: 110,
  assignee: 140,
  related: 160,
  actions: 120,
}

interface TaskColumn {
  key: TaskColumnKey
  label: string
  draggable: boolean
}

const defaultTaskColumns: TaskColumn[] = [
  { key: "selection", label: "", draggable: false },
  { key: "name", label: "Nombre de tarea", draggable: true },
  { key: "related", label: "Relacionado con", draggable: true },
  { key: "assignee", label: "Responsable", draggable: true },
  { key: "deadline", label: "Fecha y hora", draggable: true },
  { key: "status", label: "Estado", draggable: true },
  { key: "priority", label: "Prioridad", draggable: true },
  { key: "type", label: "Tipo", draggable: true },
  { key: "actions", label: "Acciones", draggable: true },
]

const loadColumnOrder = (): TaskColumn[] => {
  if (typeof window === "undefined") return defaultTaskColumns

  try {
    const saved = window.localStorage.getItem(TASK_COLUMN_ORDER_KEY)
    if (!saved) return defaultTaskColumns

    const keys = JSON.parse(saved) as TaskColumnKey[]
    const ordered = keys
      .map((key) => defaultTaskColumns.find((column) => column.key === key))
      .filter((column): column is TaskColumn => Boolean(column))
    const missing = defaultTaskColumns.filter((column) => !ordered.some((item) => item.key === column.key))

    return [...ordered, ...missing]
  } catch {
    return defaultTaskColumns
  }
}

const getInitialColumnWidths = () => {
  if (typeof window === "undefined") return defaultColumnWidths

  try {
    const saved = window.localStorage.getItem(TASK_COLUMN_WIDTHS_KEY)
    if (!saved) return defaultColumnWidths

    return {
      ...defaultColumnWidths,
      ...JSON.parse(saved),
    }
  } catch {
    return defaultColumnWidths
  }
}

export function TaskListView({ tasks }: { tasks: Task[] }) {
  const updateTask = useTaskStore((state) => state.updateTask)
  const fetchTasks = useTaskStore((state) => state.fetchTasks)
  const { addToast } = useToast()
  const handleDelete = useDeleteTaskWithUndo()
  const [editingCell, setEditingCell] = useState<{ taskId: string; field: string } | null>(null)
  const [editValue, setEditValue] = useState("")
  const [localTasks, setLocalTasks] = useState(tasks)
  const [selectedTasks, setSelectedTasks] = useState<Set<string>>(new Set())
  const router = useRouter()
  const [showBulkEdit, setShowBulkEdit] = useState(false)
  const [bulkField, setBulkField] = useState<"status" | "priority">("status")
  const [bulkValue, setBulkValue] = useState("")
  const [columnWidths, setColumnWidths] = useState<Record<TaskColumnKey, number>>(getInitialColumnWidths)
  const [columns, setColumns] = useState<TaskColumn[]>(defaultTaskColumns)
  const [detailTask, setDetailTask] = useState<Task | null>(null)

  useEffect(() => {
    setColumns(loadColumnOrder())
  }, [])

  useEffect(() => {
    window.localStorage.setItem(TASK_COLUMN_ORDER_KEY, JSON.stringify(columns.map((column) => column.key)))
  }, [columns])

  const { t } = useTranslation()

  useEffect(() => {
    window.localStorage.setItem(TASK_COLUMN_WIDTHS_KEY, JSON.stringify(columnWidths))
  }, [columnWidths])

  useEffect(() => {
    setLocalTasks(tasks)
    setSelectedTasks(new Set())
  }, [tasks])

  // Link directo desde "Mi día" y la campana: /tareas?tarea={id} abre el detalle de esa tarea.
  // Se lee de window (no useSearchParams) para no pedirle un Suspense a la página.
  useEffect(() => {
    const params = new URLSearchParams(window.location.search)
    const linked = params.get("tarea")
    if (!linked) return
    const found = tasks.find((task) => String(task.id) === linked)
    if (!found) return
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setDetailTask(found)
    params.delete("tarea")
    const query = params.toString()
    window.history.replaceState(window.history.state, "", `${window.location.pathname}${query ? `?${query}` : ""}`)
  }, [tasks])

  // Autosave with debounce
  useEffect(() => {
    const timeoutId = setTimeout(() => {
      if (editingCell) {
        handleSave()
      }
    }, 600)

    return () => clearTimeout(timeoutId)
  }, [editValue])

  const handleEdit = (taskId: string, field: string, currentValue: string) => {
    setEditingCell({ taskId, field })
    setEditValue(currentValue)
  }

  const handleSave = () => {
    if (!editingCell) return

    const { taskId, field } = editingCell
    const previousTasks = localTasks

    // Optimistic update
    setLocalTasks((prev) =>
      prev.map((task) =>
        task.id === taskId
          ? {
              ...task,
              [field]: editValue,
              updatedAt: new Date().toISOString(),
            }
          : task,
      ),
    )

    setEditingCell(null)
    updateTask(taskId, { [field]: editValue }).then(
      () => addToast({ type: "success", title: "Tarea actualizada" }),
      (error) => {
        setLocalTasks(previousTasks)
        addToast({ type: "error", title: error instanceof Error ? error.message : "No se pudo actualizar la tarea" })
      },
    )
  }

  const handleCancel = () => {
    setEditingCell(null)
    setEditValue("")
  }

  const handleKeyDown = (e: React.KeyboardEvent) => {
    if (e.key === "Enter") {
      handleSave()
    } else if (e.key === "Escape") {
      handleCancel()
    }
  }

  const handleStatusChange = (taskId: string, newStatus: Task["status"]) => {
    const previousTasks = localTasks
    setLocalTasks((prev) =>
      prev.map((task) =>
        task.id === taskId
          ? {
              ...task,
              status: newStatus,
              completedAt: newStatus === "hecho" ? new Date().toISOString() : task.completedAt,
              updatedAt: new Date().toISOString(),
            }
          : task,
      ),
    )
    updateTask(taskId, {
      status: newStatus,
      completed_at: newStatus === "hecho" ? new Date().toISOString() : null,
    }).then(
      () => addToast({ type: "success", title: `Estado cambiado a "${statusLabels[newStatus]}"` }),
      (error) => {
        setLocalTasks(previousTasks)
        addToast({ type: "error", title: error instanceof Error ? error.message : "No se pudo actualizar el estado" })
      },
    )
  }

  const handleMarkDone = (taskId: string) => {
    handleStatusChange(taskId, "hecho")
  }

  const handleRelatedClick = (relation: Task["relatedTo"]) => {
    if (!relation) return

    if (relation.kind === "contact") {
      router.push(`/contactos?id=${relation.id}`)
    } else if (relation.kind === "pipeline") {
      router.push(`/oportunidades?id=${relation.id}`)
    } else if (relation.kind === "chat") {
      router.push(`/chats?chat=${relation.id}`)
    }
  }

  const isOverdue = (deadline?: string) => {
    if (!deadline) return false
    return new Date(deadline) < new Date()
  }

  const handleBulkEdit = async () => {
    if (selectedTasks.size === 0) return

    const field = bulkField
    const payload: TaskPayload =
      field === "status" ? { status: bulkValue as Task["status"] } : { priority: bulkValue as Task["priority"] }
    // Valores previos capturados antes de editar: "Deshacer" los vuelve a mandar al servidor.
    const previousTasks = localTasks.filter((task) => selectedTasks.has(task.id))
    const previousById = new Map(previousTasks.map((task) => [task.id, task]))
    const revertLocal = () => setLocalTasks((prev) => prev.map((task) => previousById.get(task.id) ?? task))
    const revertOnServer = (targets: Task[]) =>
      Promise.all(
        targets.map((task) =>
          updateTask(
            task.id,
            field === "status"
              ? { status: task.status, completed_at: task.completedAt ?? null }
              : { priority: task.priority },
          ),
        ),
      )

    setLocalTasks((prev) =>
      prev.map((task) =>
        previousById.has(task.id) ? { ...task, [field]: bulkValue, updatedAt: new Date().toISOString() } : task,
      ),
    )
    setShowBulkEdit(false)
    setSelectedTasks(new Set())

    const results = await Promise.allSettled(previousTasks.map((task) => updateTask(task.id, payload)))
    const failure = results.find((result): result is PromiseRejectedResult => result.status === "rejected")

    if (failure) {
      revertLocal()
      addToast({
        type: "error",
        title: failure.reason instanceof Error ? failure.reason.message : "No se pudieron actualizar las tareas",
      })
      // Las que sí se guardaron vuelven atrás para no dejar la edición a medias.
      const applied = previousTasks.filter((_, index) => results[index].status === "fulfilled")
      if (applied.length > 0) revertOnServer(applied).catch(() => void fetchTasks())
      return
    }

    addToast({
      type: "success",
      title: `${previousTasks.length} tarea(s) actualizadas`,
      action: {
        label: "Deshacer",
        onClick: () => {
          revertOnServer(previousTasks).then(
            () => {
              revertLocal()
              addToast({ type: "success", title: "Cambios revertidos" })
            },
            (error) => {
              addToast({ type: "error", title: error instanceof Error ? error.message : "No se pudieron revertir los cambios" })
              void fetchTasks()
            },
          )
        },
      },
    })
  }

  const handleBulkMarkDone = () => {
    if (selectedTasks.size === 0) return
    const previousTasks = localTasks

    setLocalTasks((prev) =>
      prev.map((task) => {
        if (selectedTasks.has(task.id)) {
          return {
            ...task,
            status: "hecho",
            completedAt: new Date().toISOString(),
            updatedAt: new Date().toISOString(),
          }
        }
        return task
      }),
    )

    const taskIds = Array.from(selectedTasks)
    Promise.allSettled(
      taskIds.map((taskId) =>
        updateTask(taskId, {
          status: "hecho",
          completed_at: new Date().toISOString(),
        }),
      ),
    ).then((results) => {
      const failed = results.filter((result) => result.status === "rejected").length
      if (failed > 0) {
        setLocalTasks(previousTasks)
        addToast({ type: "error", title: `${failed} de ${taskIds.length} tarea(s) no se pudieron completar` })
        return
      }
      addToast({ type: "success", title: `${taskIds.length} tarea(s) marcadas como completadas` })
    })
    setSelectedTasks(new Set())
  }

  // "selection" sigue en el orden guardado (formato histórico), pero la columna la dibuja DataTable.
  const visibleColumns = columns.filter(
    (column): column is TaskColumn & { key: DataColumnKey } => column.key !== "selection",
  )
  const tableWidth = visibleColumns.reduce((total, column) => total + columnWidths[column.key], 0)

  const tableColumns: DataTableColumn<Task>[] = visibleColumns.map((column) => ({
    id: column.key,
    header: column.label,
    draggable: column.draggable,
    width: `${columnWidths[column.key]}px`,
    minWidth: `${minColumnWidths[column.key]}px`,
    cell: (task: Task) => renderTaskCell(task, column.key),
  }))

  const handleColumnOrderChange = (orderedIds: string[]) => {
    setColumns((current) => [
      ...current.filter((column) => column.key === "selection"),
      ...orderedIds
        .map((id) => current.find((column) => column.key === id))
        .filter((column): column is TaskColumn => Boolean(column)),
    ])
  }

  const renderStatusSelect = (task: Task, sizeClassName: string) => (
    <Select value={task.status} onValueChange={(value) => handleStatusChange(task.id, value as Task["status"])}>
      <SelectTrigger className={`${sizeClassName} justify-between text-xs font-semibold ${statusColors[task.status]}`}>
        <SelectValue>{statusLabels[task.status]}</SelectValue>
      </SelectTrigger>
      <SelectContent>
        <SelectItem value="nuevo">Nuevo</SelectItem>
        <SelectItem value="en-curso">En curso</SelectItem>
        <SelectItem value="en-espera">En espera</SelectItem>
        <SelectItem value="reprogramado">Reprogramado</SelectItem>
        <SelectItem value="bloqueado">Bloqueado</SelectItem>
        <SelectItem value="hecho">Hecho</SelectItem>
        <SelectItem value="cancelado">Cancelado</SelectItem>
      </SelectContent>
    </Select>
  )

  const renderTaskCell = (task: Task, columnKey: DataColumnKey) => {
    const TypeIcon = taskTypeIcons[task.type]
    const isEditing = editingCell?.taskId === task.id

    switch (columnKey) {
      case "name":
        return isEditing && editingCell.field === "name" ? (
          <div className="flex items-center gap-1">
            <Input
              value={editValue}
              onChange={(event) => setEditValue(event.target.value)}
              onKeyDown={handleKeyDown}
              className="h-8 text-sm"
              aria-label="Nombre de la tarea"
              autoFocus
            />
            <Button size="icon" variant="ghost" className="h-7 w-7" onClick={handleSave} aria-label="Guardar nombre">
              <Check className="h-4 w-4 text-success" aria-hidden="true" />
            </Button>
            <Button size="icon" variant="ghost" className="h-7 w-7" onClick={handleCancel} aria-label="Cancelar edición">
              <X className="h-4 w-4 text-destructive" aria-hidden="true" />
            </Button>
          </div>
        ) : (
          <div className="space-y-1">
            <div className="group flex items-center gap-2">
              <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground">
                <TypeIcon className="h-4 w-4" />
              </span>
              <span className="font-medium text-foreground">{task.name}</span>
              <Button
                size="icon"
                variant="ghost"
                className="h-6 w-6 opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
                onClick={() => handleEdit(task.id, "name", task.name)}
                aria-label={`Editar nombre de ${task.name}`}
              >
                <Edit2 className="h-3 w-3" aria-hidden="true" />
              </Button>
            </div>
            {showsCalendarSync(task) && <CalendarSyncBadge taskId={task.id} sync={task.calendarSync} />}
            <AiBookingApprovalBadge task={task} />
          </div>
        )
      case "related":
        return task.relatedTo ? (
          <Tooltip>
            <TooltipTrigger asChild>
              <Button
                variant="ghost"
                size="sm"
                className="h-7 max-w-full gap-1 hover:bg-primary/10"
                onClick={() => handleRelatedClick(task.relatedTo)}
              >
                <span className="truncate">{task.relatedTo.label}</span>
                <ExternalLink className="h-3 w-3 shrink-0" />
              </Button>
            </TooltipTrigger>
            <TooltipContent>
              Ver {task.relatedTo.kind === "contact" ? "contacto" : task.relatedTo.kind === "pipeline" ? "oportunidad" : "chat"}
            </TooltipContent>
          </Tooltip>
        ) : (
          <span className="text-xs text-muted-foreground">Sin relación</span>
        )
      case "assignee":
        return (
          <div className="flex items-center gap-2">
            <Avatar className="h-6 w-6">
              <AvatarFallback className="bg-primary/20 text-xs text-primary">
                {task.assignee.split(" ").map((part) => part[0]).join("").slice(0, 2)}
              </AvatarFallback>
            </Avatar>
            <span className="truncate text-sm text-foreground">{task.assignee}</span>
          </div>
        )
      case "deadline":
        return task.deadline ? (
          <div className={isOverdue(task.deadline) && task.status !== "hecho" ? "text-sm font-semibold text-destructive" : "text-sm text-muted-foreground"}>
            <div className="font-medium tabular-nums">{format(new Date(task.deadline), "dd/MM/yyyy")}</div>
            <div className="text-xs tabular-nums">{format(new Date(task.deadline), "HH:mm")} hs</div>
          </div>
        ) : (
          <span className="text-xs text-muted-foreground">Sin fecha</span>
        )
      case "status":
        return renderStatusSelect(task, "h-8 min-w-[130px]")
      case "priority":
        return (
          <Badge variant="outline" className={`text-xs ${priorityColors[task.priority]}`}>
            {priorityLabels[task.priority]}
          </Badge>
        )
      case "type":
        return (
          <Badge variant="outline" className="bg-muted/50 text-xs">
            {typeLabels[task.type]}
          </Badge>
        )
      case "actions":
        return (
          <div className="flex items-center gap-1">
            <Tooltip>
              <TooltipTrigger asChild>
                <Button size="icon" variant="ghost" className="h-7 w-7" onClick={() => handleMarkDone(task.id)} disabled={task.status === "hecho"} aria-label={`Marcar ${task.name} como hecha`}>
                  <Check className="h-4 w-4 text-success" aria-hidden="true" />
                </Button>
              </TooltipTrigger>
              <TooltipContent>Marcar como hecha</TooltipContent>
            </Tooltip>
            <Tooltip>
              <TooltipTrigger asChild>
                <Button size="icon" variant="ghost" className="h-7 w-7" onClick={() => setDetailTask(task)} aria-label={`Ver detalles de ${task.name}`}>
                  <Eye className="h-4 w-4 text-info" aria-hidden="true" />
                </Button>
              </TooltipTrigger>
              <TooltipContent>Ver detalles</TooltipContent>
            </Tooltip>
            <Tooltip>
              <TooltipTrigger asChild>
                <Button size="icon" variant="ghost" className="h-7 w-7" onClick={() => handleDelete(task.id)} aria-label={`Eliminar ${task.name}`}>
                  <Trash2 className="h-4 w-4 text-destructive" aria-hidden="true" />
                </Button>
              </TooltipTrigger>
              <TooltipContent>Eliminar</TooltipContent>
            </Tooltip>
          </div>
        )
    }
  }

  return (
    <TooltipProvider>
      {/* Teléfonos: tarjetas con lo esencial; la tabla configurable queda para md en adelante. */}
      <ul className="space-y-3 md:hidden">
        {localTasks.map((task) => {
          const TypeIcon = taskTypeIcons[task.type]
          const overdue = isOverdue(task.deadline) && task.status !== "hecho"
          return (
            <li key={task.id} className="rounded-xl border border-border bg-card p-3">
              <div className="flex items-start gap-3">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground">
                  <TypeIcon className="h-4 w-4" aria-hidden="true" />
                </span>
                <div className="min-w-0 flex-1">
                  <button
                    type="button"
                    onClick={() => setDetailTask(task)}
                    className="rounded-sm text-left text-sm font-medium text-foreground outline-none [overflow-wrap:anywhere] focus-visible:ring-[3px] focus-visible:ring-ring/50"
                  >
                    {task.name}
                  </button>
                  <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span className={overdue ? "inline-flex items-center gap-1 font-semibold text-destructive" : "inline-flex items-center gap-1"}>
                      <CalendarIcon className="h-3.5 w-3.5" aria-hidden="true" />
                      {task.deadline ? (
                        <span className="tabular-nums">{format(new Date(task.deadline), "dd/MM/yyyy HH:mm")} hs</span>
                      ) : (
                        "Sin fecha"
                      )}
                      {overdue && <span className="sr-only">(vencida)</span>}
                    </span>
                    <span className="inline-flex min-w-0 items-center gap-1.5">
                      <Avatar className="h-5 w-5">
                        <AvatarFallback className="bg-primary/20 text-[10px] text-primary">
                          {task.assignee.split(" ").map((part) => part[0]).join("").slice(0, 2)}
                        </AvatarFallback>
                      </Avatar>
                      <span className="truncate">{task.assignee}</span>
                    </span>
                  </div>
                </div>
                <Badge variant="outline" className={`text-xs ${priorityColors[task.priority]}`}>
                  {priorityLabels[task.priority]}
                </Badge>
              </div>

              {(showsCalendarSync(task) || task.relatedTo) && (
                <div className="mt-2 flex flex-wrap items-center gap-2 pl-11">
                  {showsCalendarSync(task) && <CalendarSyncBadge taskId={task.id} sync={task.calendarSync} />}
                  {task.relatedTo && (
                    <Button
                      variant="ghost"
                      size="sm"
                      className="h-10 max-w-full gap-1 px-2 hover:bg-primary/10"
                      onClick={() => handleRelatedClick(task.relatedTo)}
                    >
                      <span className="truncate">{task.relatedTo.label}</span>
                      <ExternalLink className="h-3 w-3 shrink-0" aria-hidden="true" />
                    </Button>
                  )}
                </div>
              )}
              <div className="mt-2 pl-11 empty:hidden">
                <AiBookingApprovalBadge task={task} />
              </div>

              <div className="mt-3 flex items-center gap-1">
                <div className="min-w-0 flex-1">{renderStatusSelect(task, "h-10 w-full")}</div>
                <Button size="icon" variant="ghost" className="size-10" onClick={() => handleMarkDone(task.id)} disabled={task.status === "hecho"} aria-label={`Marcar ${task.name} como hecha`}>
                  <Check className="h-4 w-4 text-success" aria-hidden="true" />
                </Button>
                <Button size="icon" variant="ghost" className="size-10" onClick={() => setDetailTask(task)} aria-label={`Ver detalles de ${task.name}`}>
                  <Eye className="h-4 w-4 text-info" aria-hidden="true" />
                </Button>
                <Button size="icon" variant="ghost" className="size-10" onClick={() => handleDelete(task.id)} aria-label={`Eliminar ${task.name}`}>
                  <Trash2 className="h-4 w-4 text-destructive" aria-hidden="true" />
                </Button>
              </div>
            </li>
          )
        })}
      </ul>
      <DataTable<Task>
        className="hidden md:block"
        columns={tableColumns}
        data={localTasks}
        getRowId={(task) => task.id}
        getRowLabel={(task) => task.name}
        emptyLabel={t("tasks.list.empty")}
        fixedLayout
        minTableWidth={`${tableWidth}px`}
        selectable
        selectedIds={selectedTasks}
        onSelectedIdsChange={(ids) => setSelectedTasks(new Set(Array.from(ids, String)))}
        reorderable
        onColumnOrderChange={handleColumnOrderChange}
        onColumnResize={(columnId, width) =>
          setColumnWidths((current) => ({ ...current, [columnId as TaskColumnKey]: width }))
        }
        footer={
          selectedTasks.size > 0 ? (
            // Misma barra de selección que contactos y catálogo: limpiar, contador y acciones livianas.
            <div className="-mx-2 -my-1.5 flex flex-wrap items-center gap-1">
              <Button
                size="sm"
                variant="ghost"
                className="size-8 p-0"
                onClick={() => setSelectedTasks(new Set())}
                aria-label="Quitar selección"
                title="Quitar selección"
              >
                <X className="h-4 w-4" aria-hidden="true" />
              </Button>
              <span className="px-1 text-sm font-medium tabular-nums" aria-live="polite">
                {selectedTasks.size === 1 ? "1 tarea seleccionada" : `${selectedTasks.size} tareas seleccionadas`}
              </span>
              <span aria-hidden="true" className="mx-1 h-5 w-px bg-border" />
              <Button size="sm" variant="ghost" className="gap-1.5" onClick={() => setShowBulkEdit(true)}>
                <Edit2 className="h-4 w-4" aria-hidden="true" />
                Editar en lote
              </Button>
              <Button size="sm" variant="ghost" className="gap-1.5" onClick={handleBulkMarkDone}>
                <Check className="h-4 w-4" aria-hidden="true" />
                Marcar como hechas
              </Button>
            </div>
          ) : undefined
        }
      />

      {/* Bulk Edit Modal */}
      <Dialog open={showBulkEdit} onOpenChange={setShowBulkEdit}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Editar en lote</DialogTitle>
            <DialogDescription>Aplicar cambios a {selectedTasks.size} tarea(s) seleccionada(s)</DialogDescription>
          </DialogHeader>

          <div className="space-y-4 py-4">
            <div className="space-y-2">
              <Label>Campo a editar</Label>
              <Select value={bulkField} onValueChange={(val) => setBulkField(val as typeof bulkField)}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="status">Estado</SelectItem>
                  <SelectItem value="priority">Prioridad</SelectItem>
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-2">
              <Label>Nuevo valor</Label>
              {bulkField === "status" && (
                <Select value={bulkValue} onValueChange={setBulkValue}>
                  <SelectTrigger>
                    <SelectValue placeholder="Seleccionar estado" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="nuevo">Nuevo</SelectItem>
                    <SelectItem value="en-curso">En curso</SelectItem>
                    <SelectItem value="en-espera">En espera</SelectItem>
                    <SelectItem value="hecho">Hecho</SelectItem>
                  </SelectContent>
                </Select>
              )}

              {bulkField === "priority" && (
                <Select value={bulkValue} onValueChange={setBulkValue}>
                  <SelectTrigger>
                    <SelectValue placeholder="Seleccionar prioridad" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="baja">Baja</SelectItem>
                    <SelectItem value="media">Media</SelectItem>
                    <SelectItem value="alta">Alta</SelectItem>
                    <SelectItem value="critica">Crítica</SelectItem>
                  </SelectContent>
                </Select>
              )}

            </div>
          </div>

          <DialogFooter>
            <Button variant="outline" onClick={() => setShowBulkEdit(false)}>
              Cancelar
            </Button>
            <Button onClick={handleBulkEdit} disabled={!bulkValue}>
              Aplicar cambios
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <TaskDetailSheet
        task={detailTask}
        onOpenChange={(open) => !open && setDetailTask(null)}
        onSaved={(taskId, changes) =>
          setLocalTasks((prev) => prev.map((t) => (t.id === taskId ? { ...t, ...changes } : t)))
        }
      />
    </TooltipProvider>
  )
}
