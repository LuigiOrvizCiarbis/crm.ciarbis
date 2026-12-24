"use client"

import { useMemo, useState, type ReactNode } from "react"
import { CalendarClock, ClipboardList, Video } from "lucide-react"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { NewTaskModal } from "@/components/tasks/NewTaskModal"
import { useTranslation } from "@/hooks/useTranslation"
import { useAuthStore } from "@/store/useAuthStore"

/**
 * Qué se agenda desde el botón Agenda. Todas abren el alta de tarea de siempre,
 * vinculada al chat o al contacto. "Turno" es lo mismo que agenda la IA
 * (AppointmentBookingService): una tarea de tipo reunión con el título "Turno con …".
 */
export type AgendaKind = "task" | "meeting" | "appointment"

interface AgendaMenuProps {
  /** El botón que abre el menú (se usa con asChild). */
  trigger: ReactNode
  /** A qué queda vinculada la tarea. */
  relation: { type: "chat" | "contact"; id: number; label: string }
  align?: "start" | "end"
  onCreated?: () => void
}

/** Menú Agenda (Tarea, Reunión, Turno): el mismo en la cabecera del chat y en la fila de Contactos. */
export function AgendaMenu({ trigger, relation, align = "end", onCreated }: AgendaMenuProps) {
  const { t } = useTranslation()
  const currentUserId = useAuthStore((state) => state.user?.id)
  const [open, setOpen] = useState(false)
  // El modal se vuelve a montar en cada apertura: así no arrastra el tipo ni el título de la anterior.
  const [agenda, setAgenda] = useState<{ kind: AgendaKind; nonce: number }>({ kind: "task", nonce: 0 })

  // Memoizado: el modal vuelve a aplicar lo precargado cada vez que cambia este objeto,
  // y un mensaje nuevo en el chat le pisaría al operador lo que ya escribió.
  const prefill = useMemo(() => ({
    relationType: relation.type,
    relationId: String(relation.id),
    relationLabel: relation.label,
    lockRelation: true,
    type: agenda.kind === "task" ? ("seguimiento" as const) : ("reunion" as const),
    ...(agenda.kind === "appointment"
      ? { name: relation.label ? t("chats.agenda.appointmentTitle", { name: relation.label }) : t("chats.agenda.appointmentTitleFallback") }
      : {}),
    ...(currentUserId ? { assigneeId: String(currentUserId) } : {}),
  }), [agenda.kind, relation.type, relation.id, relation.label, currentUserId, t])

  const items: { kind: AgendaKind; icon: typeof ClipboardList; label: string }[] = [
    { kind: "task", icon: ClipboardList, label: t("chats.agenda.task") },
    { kind: "meeting", icon: Video, label: t("chats.agenda.meeting") },
    { kind: "appointment", icon: CalendarClock, label: t("chats.agenda.appointment") },
  ]

  return (
    <>
      <DropdownMenu modal={false}>
        <DropdownMenuTrigger asChild>{trigger}</DropdownMenuTrigger>
        <DropdownMenuContent align={align} className="w-48">
          <DropdownMenuLabel className="text-xs font-medium text-muted-foreground">{t("chats.agenda.title")}</DropdownMenuLabel>
          {items.map(({ kind, icon: Icon, label }) => (
            <DropdownMenuItem
              key={kind}
              className="min-h-9"
              onSelect={() => {
                setAgenda((prev) => ({ kind, nonce: prev.nonce + 1 }))
                setOpen(true)
              }}
            >
              <Icon className="mr-2 h-4 w-4 text-muted-foreground" aria-hidden="true" />
              {label}
            </DropdownMenuItem>
          ))}
        </DropdownMenuContent>
      </DropdownMenu>
      {/* Recién al primer uso: en Contactos hay un menú por fila. */}
      {agenda.nonce > 0 && (
        <NewTaskModal
          key={agenda.nonce}
          open={open}
          onOpenChange={setOpen}
          onCreateTask={() => onCreated?.()}
          prefilledData={prefill}
        />
      )}
    </>
  )
}
