import type { TaskStatus, TaskType } from "@/lib/types/task"
import type { Period } from "@/lib/report-periods"

export type TaskViewMode = "lista" | "kanban" | "gantt" | "calendario"

/** Vista de Tareas guardada para el workspace activo (snake_case, como el backend). */
export interface StoredTaskView {
  view: TaskViewMode
  filters: {
    status: TaskStatus[]
    types: TaskType[]
    assignee_ids: number[]
    /** Puede traer valores viejos (overdue, today, this-week, next-7-days): se mapean al restaurar. */
    deadline: TaskFilters["deadline"] | string
    deadline_from?: string | null
    deadline_to?: string | null
  }
}

export interface TaskFilters {
  status: TaskStatus[]
  assigneeIds: number[]
  types: TaskType[]
  /** Selector estándar de Períodos (con fechas futuras) o "no-date" (Sin fecha); null = sin filtro. */
  deadline: Period | "no-date" | null
  /** AAAA-MM-DD, con deadline "personalizado". */
  deadlineFrom: string
  deadlineTo: string
}
