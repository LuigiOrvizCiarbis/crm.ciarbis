"use client"

import { useState } from "react"
import { Clock, Loader2, Pencil, Trash2 } from "lucide-react"
import type { ScheduledMessage } from "@/data/types"
import { useToast } from "@/components/Toast"
import { Button } from "@/components/ui/button"
import { Textarea } from "@/components/ui/textarea"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { cancelScheduledMessage, updateScheduledMessage } from "@/lib/api/scheduled-messages"

interface PendingReplyMessagesProps {
  items: ScheduledMessage[]
  currentUserId?: number | null
  onChanged: (item: ScheduledMessage) => void
  onRemoved: (id: number) => void
}

/**
 * Mensajes escritos fuera de las 24 h que esperan la respuesta del cliente. Se
 * ven al pie del chat como burbujas propias, marcadas "pendiente, sale cuando
 * responda", y se pueden editar o cancelar hasta que salen.
 */
export function PendingReplyMessages({ items, currentUserId, onChanged, onRemoved }: PendingReplyMessagesProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const canManageOthers = usePermission("messages.update_any")
  const [editingId, setEditingId] = useState<number | null>(null)
  const [draft, setDraft] = useState("")
  const [busyId, setBusyId] = useState<number | null>(null)

  if (items.length === 0) return null

  const canManage = (item: ScheduledMessage) => canManageOthers || item.user_id === currentUserId

  const save = async (item: ScheduledMessage) => {
    setBusyId(item.id)
    try {
      onChanged(await updateScheduledMessage(item.id, { content: draft }))
      setEditingId(null)
      addToast({ type: "success", title: t("chats.pendingReply.updatedToast") })
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : String(error) })
    } finally {
      setBusyId(null)
    }
  }

  const cancel = async (item: ScheduledMessage) => {
    setBusyId(item.id)
    try {
      await cancelScheduledMessage(item.id)
      onRemoved(item.id)
      addToast({ type: "success", title: t("chats.pendingReply.cancelledToast") })
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : String(error) })
    } finally {
      setBusyId(null)
    }
  }

  return (
    <div className="max-h-56 space-y-2 overflow-y-auto px-3 pb-1 pt-2 sm:px-4" aria-label={t("chats.pendingReply.listLabel")} data-testid="pending-reply-messages">
      {items.map((item) => {
        const editing = editingId === item.id
        return (
          <div key={item.id} className="flex justify-end">
            <div className="max-w-[85%] rounded-2xl rounded-br-sm border border-dashed border-primary/40 bg-primary/5 px-3 py-2 text-sm shadow-sm sm:max-w-[70%]">
              {editing ? (
                <div className="space-y-2">
                  <Textarea
                    value={draft}
                    onChange={(event) => setDraft(event.target.value)}
                    rows={2}
                    className="min-h-16 w-72 max-w-full resize-none bg-background"
                    autoFocus
                    aria-label={t("chats.pendingReply.editLabel")}
                  />
                  <div className="flex justify-end gap-1.5">
                    <Button size="sm" variant="ghost" className="h-7" onClick={() => setEditingId(null)}>{t("chats.cancel")}</Button>
                    <Button size="sm" className="h-7" onClick={() => void save(item)} disabled={busyId === item.id || (item.message_type === "text" && !draft.trim())}>
                      {busyId === item.id && <Loader2 className="h-3.5 w-3.5 animate-spin" />}
                      {t("chats.save")}
                    </Button>
                  </div>
                </div>
              ) : (
                <>
                  {item.message_type !== "text" && (
                    <span className="mb-1 block text-xs text-muted-foreground">
                      {t(`chats.forward.kind.${item.message_type}`)}
                    </span>
                  )}
                  {item.content && <p className="whitespace-pre-wrap break-words">{item.content}</p>}
                </>
              )}
              <div className="mt-1 flex items-center justify-end gap-2 text-[11px] text-muted-foreground">
                <span className="inline-flex items-center gap-1 font-medium text-primary">
                  <Clock className="h-3 w-3" aria-hidden="true" />
                  {t("chats.pendingReply.badge")}
                </span>
                {!editing && canManage(item) && (
                  <>
                    {item.message_type !== "audio" && (
                      <button
                        type="button"
                        className="inline-flex items-center gap-0.5 hover:text-foreground"
                        onClick={() => { setDraft(item.content ?? ""); setEditingId(item.id) }}
                        disabled={busyId === item.id}
                      >
                        <Pencil className="h-3 w-3" aria-hidden="true" />
                        {t("chats.pendingReply.edit")}
                      </button>
                    )}
                    <button
                      type="button"
                      className="inline-flex items-center gap-0.5 hover:text-destructive"
                      onClick={() => void cancel(item)}
                      disabled={busyId === item.id}
                    >
                      <Trash2 className="h-3 w-3" aria-hidden="true" />
                      {t("chats.pendingReply.cancel")}
                    </button>
                  </>
                )}
              </div>
            </div>
          </div>
        )
      })}
    </div>
  )
}
