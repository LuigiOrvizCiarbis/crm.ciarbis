"use client"

import { useState } from "react"
import { Check, ChevronDown, Loader2, UserRound } from "lucide-react"
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from "@/components/ui/dropdown-menu"
import { useToast } from "@/components/Toast"
import { assignConversationUser } from "@/lib/api/conversations"
import { fetchUsers, type SystemUser } from "@/lib/api/users"

interface ContactAgentCellProps {
  contactName: string
  /** Chat más reciente del contacto: el agente es su responsable. */
  conversationId: number | null
  channelId: number | null
  agentId: number | null
  agentName: string | null
  /** conversations.assign: sin él se ve el agente pero no se cambia. */
  canAssign: boolean
  onAssigned: (user: { id: number; name: string }) => void
}

/**
 * Columna "Agente": quién trabaja el contacto (responsable de su chat más
 * reciente). El desplegable ofrece sólo a quienes ven ese canal, igual que en Chats.
 */
export function ContactAgentCell({ contactName, conversationId, channelId, agentId, agentName, canAssign, onAssigned }: ContactAgentCellProps) {
  const { addToast } = useToast()
  const [users, setUsers] = useState<SystemUser[] | null>(null)
  const [loading, setLoading] = useState(false)
  const [saving, setSaving] = useState(false)

  const label = agentName ?? (conversationId ? "Sin asignar" : "—")
  const display = (
    <span className="flex min-w-0 items-center gap-1.5 text-sm">
      <UserRound className="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
      <span className={agentName ? "truncate" : "truncate text-muted-foreground"}>{label}</span>
    </span>
  )

  if (!conversationId || !canAssign) {
    return <div className="px-1" title={conversationId ? undefined : "Sin chat: todavía no tiene agente"}>{display}</div>
  }

  const loadUsers = async () => {
    if (users || loading) return
    setLoading(true)
    try {
      setUsers(await fetchUsers({ channelId: channelId ?? undefined }))
    } catch {
      setUsers([])
      addToast({ type: "error", title: "No se pudieron cargar los agentes" })
    } finally {
      setLoading(false)
    }
  }

  const assign = async (user: SystemUser) => {
    if (user.id === agentId) return
    setSaving(true)
    try {
      await assignConversationUser(conversationId, user.id)
      onAssigned({ id: user.id, name: user.name })
      addToast({ type: "success", title: `${contactName} ahora lo trabaja ${user.name}` })
    } catch (error) {
      addToast({ type: "error", title: "No se pudo cambiar el agente", description: error instanceof Error ? error.message : undefined })
    } finally {
      setSaving(false)
    }
  }

  return (
    <DropdownMenu modal={false} onOpenChange={(open) => open && void loadUsers()}>
      <DropdownMenuTrigger asChild>
        <button
          type="button"
          disabled={saving}
          className="group flex w-full min-w-0 items-center gap-1 rounded px-1 py-0.5 text-left outline-none transition-colors hover:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring/50"
          aria-label={`Agente de ${contactName}: ${label}. Cambiar`}
        >
          {display}
          {saving ? (
            <Loader2 className="size-3 shrink-0 animate-spin text-muted-foreground" aria-hidden="true" />
          ) : (
            <ChevronDown className="ml-auto size-3 shrink-0 text-muted-foreground opacity-0 group-hover:opacity-100" aria-hidden="true" />
          )}
        </button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="max-h-80 w-56 overflow-y-auto">
        <DropdownMenuLabel className="text-xs text-muted-foreground">Quién trabaja el contacto</DropdownMenuLabel>
        {loading && (
          <div className="flex items-center gap-2 px-2 py-1.5 text-sm text-muted-foreground">
            <Loader2 className="size-4 animate-spin" aria-hidden="true" /> Cargando…
          </div>
        )}
        {users?.length === 0 && !loading && <div className="px-2 py-1.5 text-sm text-muted-foreground">No hay agentes con acceso a este canal</div>}
        {users?.map((user) => (
          <DropdownMenuItem key={user.id} onSelect={() => void assign(user)} className="gap-2">
            <span className="min-w-0 flex-1 truncate">{user.name}</span>
            {user.id === agentId && <Check className="size-4 shrink-0" aria-hidden="true" />}
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
