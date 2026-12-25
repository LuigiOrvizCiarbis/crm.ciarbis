"use client"

import { useEffect, useState } from "react"
import { AlertCircle, Loader2 } from "lucide-react"

import { ResponsibleSelect, type ChannelDraft } from "@/components/config/ChannelPermissionsCard"
import { useToast } from "@/components/Toast"
import { Button } from "@/components/ui/button"
import { Checkbox } from "@/components/ui/checkbox"
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog"
import { Label } from "@/components/ui/label"
import { Skeleton } from "@/components/ui/skeleton"
import { useTranslation } from "@/hooks/useTranslation"
import {
  getChannelPermissions,
  updateChannelPermissions,
  type ChannelAccessUser,
} from "@/lib/api/channel-permissions"
import type { ConnectedChannel } from "@/lib/channel-error"

interface ChannelAccessDialogProps {
  /** Canal recién conectado; null cierra el diálogo. */
  channel: ConnectedChannel | null
  onClose: () => void
  /** Desde Ajustes › Canales: se edita un canal existente, no uno recién conectado. */
  edit?: boolean
}

/**
 * Al conectar un canal nuevo: quién lo ve y quién es su responsable. Si se
 * cierra sin guardar, queda el owner de la cuenta hasta que se cambie desde
 * Ajustes > Equipo.
 */
export function ChannelAccessDialog({ channel, onClose, edit = false }: ChannelAccessDialogProps) {
  const { t } = useTranslation()

  return (
    <Dialog open={channel !== null} onOpenChange={(open) => { if (!open) onClose() }}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{t(edit ? "chats.channelAccess.editTitle" : "chats.channelAccess.title", { name: channel?.name ?? "" })}</DialogTitle>
          <DialogDescription>{t(edit ? "chats.channelAccess.editDescription" : "chats.channelAccess.description")}</DialogDescription>
        </DialogHeader>
        {/* key: cada canal arranca con su propio estado. */}
        {channel && <ChannelAccessForm key={channel.id} channel={channel} onClose={onClose} edit={edit} />}
      </DialogContent>
    </Dialog>
  )
}

function ChannelAccessForm({ channel, onClose, edit }: { channel: ConnectedChannel; onClose: () => void; edit: boolean }) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [users, setUsers] = useState<ChannelAccessUser[] | null>(null)
  const [draft, setDraft] = useState<ChannelDraft | null>(null)
  const [loadFailed, setLoadFailed] = useState(false)
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    let cancelled = false
    getChannelPermissions()
      .then((data) => {
        if (cancelled) return
        const current = data.channels.find((item) => item.id === channel.id)
        if (!current) {
          setLoadFailed(true)
          return
        }
        setUsers(data.users)
        setDraft({ userIds: current.user_ids, responsibleId: current.responsible_user_id })
      })
      .catch(() => {
        if (!cancelled) setLoadFailed(true)
      })
    return () => {
      cancelled = true
    }
  }, [channel.id])

  const toggle = (userId: number, checked: boolean) => {
    setDraft((prev) => prev && {
      ...prev,
      userIds: checked ? [...prev.userIds, userId] : prev.userIds.filter((id) => id !== userId),
    })
  }

  const save = async () => {
    if (!draft || draft.responsibleId === null || saving) return
    setSaving(true)
    try {
      await updateChannelPermissions([{ id: channel.id, user_ids: draft.userIds, responsible_user_id: draft.responsibleId }])
      addToast({ type: "success", title: t(edit ? "chats.channelAccess.editSaved" : "chats.channelAccess.saved", { name: channel.name }) })
      onClose()
    } catch (error) {
      addToast({
        type: "error",
        title: t("settings.channelAccess.saveError"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setSaving(false)
    }
  }

  if (loadFailed) {
    return (
      <>
        <p className="flex items-center gap-1.5 text-sm text-destructive">
          <AlertCircle className="size-4" aria-hidden="true" />
          {t("settings.channelAccess.loadError")}
        </p>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t(edit ? "chats.cancel" : "chats.channelAccess.later")}</Button>
        </DialogFooter>
      </>
    )
  }

  if (!users || !draft) {
    return (
      <div className="space-y-3">
        {[0, 1, 2].map((row) => <Skeleton key={row} className="h-5 w-full" />)}
      </div>
    )
  }

  return (
    <>
      <div className="space-y-5">
        <fieldset className="space-y-1">
          <legend className="mb-2 text-sm font-medium">{t("chats.channelAccess.whoSees")}</legend>
          <div className="max-h-64 divide-y divide-border overflow-y-auto border-y border-border">
            {users.map((user) => {
              const locked = user.sees_all || draft.responsibleId === user.id
              return (
                <label
                  key={user.id}
                  className="flex items-center gap-3 py-2.5 text-sm has-[:disabled]:cursor-not-allowed"
                  title={user.sees_all ? t("settings.channelAccess.seesAllHint") : draft.responsibleId === user.id ? t("settings.channelAccess.responsibleLocked") : undefined}
                >
                  <Checkbox
                    checked={user.sees_all || draft.userIds.includes(user.id)}
                    disabled={saving || locked}
                    onCheckedChange={(value) => toggle(user.id, value === true)}
                  />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-medium">{user.name}</span>
                    <span className="block truncate text-xs text-muted-foreground">
                      {user.sees_all ? t("settings.channelAccess.seesAll") : user.email}
                    </span>
                  </span>
                </label>
              )
            })}
          </div>
        </fieldset>

        <div className="space-y-2">
          <Label htmlFor="channel-responsible">{t("settings.channelAccess.responsible")}</Label>
          <ResponsibleSelect
            id="channel-responsible"
            users={users}
            draft={draft}
            channelName={channel.name}
            disabled={saving}
            onChange={(userId) => setDraft((prev) => prev && {
              userIds: prev.userIds.includes(userId) ? prev.userIds : [...prev.userIds, userId],
              responsibleId: userId,
            })}
          />
          <p className="text-xs text-muted-foreground">{t("chats.channelAccess.responsibleHint")}</p>
        </div>
      </div>

      <DialogFooter>
        <Button variant="outline" onClick={onClose} disabled={saving}>{t(edit ? "chats.cancel" : "chats.channelAccess.later")}</Button>
        <Button onClick={() => void save()} disabled={saving || draft.responsibleId === null}>
          {saving && <Loader2 className="mr-1.5 size-4 animate-spin" aria-hidden="true" />}
          {t("chats.save")}
        </Button>
      </DialogFooter>
    </>
  )
}
