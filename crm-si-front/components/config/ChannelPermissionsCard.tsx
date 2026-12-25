"use client"

import { useCallback, useEffect, useMemo, useState } from "react"
import { AlertCircle, Loader2, RefreshCw, Waypoints } from "lucide-react"

import { PlatformIcon } from "@/components/chat/PlatformIcon"
import { SettingsBlock } from "@/components/config/SettingsBlock"
import { useToast } from "@/components/Toast"
import { Button } from "@/components/ui/button"
import { Checkbox } from "@/components/ui/checkbox"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Skeleton } from "@/components/ui/skeleton"
import { channelTypeToFilterType } from "@/data/enums"
import { useTranslation } from "@/hooks/useTranslation"
import {
  channelViewerIds,
  getChannelPermissions,
  updateChannelPermissions,
  type ChannelAccessChannel,
  type ChannelAccessUser,
  type ChannelPermissions,
} from "@/lib/api/channel-permissions"
import { cn } from "@/lib/utils"

/** Estado editable de un canal: quién lo tiene tildado y su responsable. */
interface ChannelDraft {
  userIds: number[]
  responsibleId: number | null
}

type Drafts = Record<number, ChannelDraft>

function draftsFrom(channels: ChannelAccessChannel[]): Drafts {
  return Object.fromEntries(channels.map((channel) => [
    channel.id,
    { userIds: [...channel.user_ids].sort((a, b) => a - b), responsibleId: channel.responsible_user_id },
  ]))
}

function sameDraft(a: ChannelDraft, b: ChannelDraft): boolean {
  return a.responsibleId === b.responsibleId
    && a.userIds.length === b.userIds.length
    && a.userIds.every((id, index) => id === b.userIds[index])
}

/**
 * Ajustes > Equipo > Permisos por canal: grilla de miembros por canales
 * conectados. Se tilda quién ve cada canal y se elige su responsable, que
 * recibe cada chat nuevo. Owner y Admin ven todos por su rol.
 */
export function ChannelPermissionsCard() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [data, setData] = useState<ChannelPermissions | null>(null)
  const [drafts, setDrafts] = useState<Drafts>({})
  const [loading, setLoading] = useState(true)
  const [loadFailed, setLoadFailed] = useState(false)
  const [saving, setSaving] = useState(false)

  const apply = useCallback((next: ChannelPermissions) => {
    setData(next)
    setDrafts(draftsFrom(next.channels))
  }, [])

  const load = useCallback(async () => {
    setLoading(true)
    setLoadFailed(false)
    try {
      apply(await getChannelPermissions())
    } catch {
      setLoadFailed(true)
    } finally {
      setLoading(false)
    }
  }, [apply])

  useEffect(() => {
    void load()
  }, [load])

  const saved = useMemo(() => draftsFrom(data?.channels ?? []), [data])
  const dirtyIds = useMemo(
    () => Object.keys(drafts).map(Number).filter((id) => saved[id] && !sameDraft(drafts[id], saved[id])),
    [drafts, saved],
  )
  const missingResponsible = useMemo(
    () => (data?.channels ?? []).some((channel) => {
      const draft = drafts[channel.id]
      return !draft || draft.responsibleId === null || !channelViewerIds({ user_ids: draft.userIds }, data?.users ?? []).has(draft.responsibleId)
    }),
    [data, drafts],
  )

  const toggle = (channelId: number, userId: number, checked: boolean) => {
    setDrafts((prev) => {
      const draft = prev[channelId]
      const userIds = checked
        ? [...draft.userIds, userId].sort((a, b) => a - b)
        : draft.userIds.filter((id) => id !== userId)
      return { ...prev, [channelId]: { ...draft, userIds } }
    })
  }

  const setResponsible = (channelId: number, userId: number) => {
    setDrafts((prev) => {
      const draft = prev[channelId]
      // Elegirlo lo tilda: el responsable siempre ve el canal.
      const userIds = draft.userIds.includes(userId) ? draft.userIds : [...draft.userIds, userId].sort((a, b) => a - b)
      return { ...prev, [channelId]: { userIds, responsibleId: userId } }
    })
  }

  const save = async () => {
    if (saving || dirtyIds.length === 0 || missingResponsible) return
    setSaving(true)
    try {
      apply(await updateChannelPermissions(dirtyIds.map((id) => ({
        id,
        user_ids: drafts[id].userIds,
        responsible_user_id: drafts[id].responsibleId as number,
      }))))
      addToast({ type: "success", title: t("settings.channelAccess.saved") })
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

  return (
    <SettingsBlock
      title={t("settings.channelAccess.title")}
      description={t("settings.channelAccess.description")}
      icon={Waypoints}
      action={
        <Button
          variant="ghost"
          size="sm"
          className="-mr-2"
          aria-label={t("settings.channelAccess.reload")}
          onClick={() => void load()}
          disabled={loading || saving}
        >
          <RefreshCw className={cn("size-4", loading && "animate-spin")} />
        </Button>
      }
    >
      {loading && !data ? (
        <GridSkeleton />
      ) : loadFailed && !data ? (
        <div className="flex flex-wrap items-center gap-3 border-y border-border py-4 text-sm">
          <span className="flex items-center gap-1.5 text-destructive">
            <AlertCircle className="size-4" aria-hidden="true" />
            {t("settings.channelAccess.loadError")}
          </span>
          <Button size="sm" variant="outline" onClick={() => void load()}>{t("chats.retry")}</Button>
        </div>
      ) : data && data.channels.length === 0 ? (
        <p className="border-y border-border py-4 text-sm text-muted-foreground">{t("settings.channelAccess.noChannels")}</p>
      ) : data ? (
        <>
          <ChannelGrid data={data} drafts={drafts} disabled={saving} onToggle={toggle} onResponsible={setResponsible} />
          <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
            <p className="max-w-2xl text-xs text-muted-foreground">{t("settings.channelAccess.handOverHint")}</p>
            <div className="flex items-center gap-2">
              {dirtyIds.length > 0 && (
                <Button variant="ghost" onClick={() => setDrafts(saved)} disabled={saving}>
                  {t("settings.channelAccess.discard")}
                </Button>
              )}
              <Button onClick={() => void save()} disabled={saving || dirtyIds.length === 0 || missingResponsible}>
                {saving && <Loader2 className="mr-1.5 size-4 animate-spin" aria-hidden="true" />}
                {t("settings.channelAccess.save")}
              </Button>
            </div>
          </div>
        </>
      ) : null}
    </SettingsBlock>
  )
}

function ChannelGrid({
  data,
  drafts,
  disabled,
  onToggle,
  onResponsible,
}: {
  data: ChannelPermissions
  drafts: Drafts
  disabled: boolean
  onToggle: (channelId: number, userId: number, checked: boolean) => void
  onResponsible: (channelId: number, userId: number) => void
}) {
  const { t } = useTranslation()

  return (
    <div className="overflow-x-auto border-y border-border">
      <table className="w-full border-collapse text-sm">
        <caption className="sr-only">{t("settings.channelAccess.title")}</caption>
        <thead>
          <tr className="border-b border-border">
            <th scope="col" className="sticky left-0 z-10 min-w-48 bg-background px-3 py-2 text-left font-medium text-muted-foreground">
              {t("settings.channelAccess.member")}
            </th>
            {data.channels.map((channel) => (
              <th key={channel.id} scope="col" className="min-w-40 px-3 py-2 text-left align-bottom font-medium">
                <span className="flex items-center gap-1.5">
                  <PlatformIcon type={channelTypeToFilterType(channel.type)} className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                  <span className="max-w-40 truncate" title={channel.name}>{channel.name}</span>
                </span>
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {data.users.map((user) => (
            <tr key={user.id} className="border-b border-border hover:bg-muted/50">
              <th scope="row" className="sticky left-0 z-10 bg-background px-3 py-2.5 text-left font-normal">
                <p className="truncate font-medium">{user.name}</p>
                <p className="truncate text-xs text-muted-foreground">
                  {user.sees_all ? t("settings.channelAccess.seesAll") : user.email}
                </p>
              </th>
              {data.channels.map((channel) => (
                <td key={channel.id} className="px-3 py-2.5">
                  <AccessCheckbox
                    user={user}
                    channel={channel}
                    draft={drafts[channel.id]}
                    disabled={disabled}
                    onToggle={onToggle}
                  />
                </td>
              ))}
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row" className="sticky left-0 z-10 bg-background px-3 py-3 text-left font-medium">
              {t("settings.channelAccess.responsible")}
              <p className="text-xs font-normal text-muted-foreground">{t("settings.channelAccess.responsibleHint")}</p>
            </th>
            {data.channels.map((channel) => (
              <td key={channel.id} className="px-3 py-3 align-top">
                <ResponsibleSelect
                  users={data.users}
                  draft={drafts[channel.id]}
                  channelName={channel.name}
                  disabled={disabled}
                  onChange={(userId) => onResponsible(channel.id, userId)}
                />
              </td>
            ))}
          </tr>
        </tfoot>
      </table>
    </div>
  )
}

function AccessCheckbox({
  user,
  channel,
  draft,
  disabled,
  onToggle,
}: {
  user: ChannelAccessUser
  channel: ChannelAccessChannel
  draft: ChannelDraft | undefined
  disabled: boolean
  onToggle: (channelId: number, userId: number, checked: boolean) => void
}) {
  const { t } = useTranslation()
  const isResponsible = draft?.responsibleId === user.id
  // Quien ve todo por rol no se tilda; al responsable hay que reemplazarlo antes de quitarle el canal.
  const locked = user.sees_all || isResponsible
  const checked = user.sees_all || (draft?.userIds.includes(user.id) ?? false)
  const reason = user.sees_all
    ? t("settings.channelAccess.seesAllHint")
    : isResponsible
      ? t("settings.channelAccess.responsibleLocked")
      : undefined

  return (
    <span className="flex size-9 items-center" title={reason}>
      <Checkbox
        checked={checked}
        disabled={disabled || locked}
        onCheckedChange={(value) => onToggle(channel.id, user.id, value === true)}
        aria-label={t("settings.channelAccess.toggle", { user: user.name, channel: channel.name })}
      />
    </span>
  )
}

/** Responsable de un canal, elegido entre quienes lo ven. */
export function ResponsibleSelect({
  users,
  draft,
  channelName,
  disabled,
  onChange,
  id,
}: {
  users: ChannelAccessUser[]
  draft: ChannelDraft | undefined
  channelName: string
  disabled?: boolean
  onChange: (userId: number) => void
  id?: string
}) {
  const { t } = useTranslation()
  const viewers = useMemo(() => {
    const ids = channelViewerIds({ user_ids: draft?.userIds ?? [] }, users)
    return users.filter((user) => ids.has(user.id))
  }, [users, draft?.userIds])
  const current = draft?.responsibleId != null && viewers.some((user) => user.id === draft.responsibleId)
    ? String(draft.responsibleId)
    : ""

  return (
    <Select value={current} onValueChange={(value) => onChange(Number(value))} disabled={disabled}>
      <SelectTrigger
        id={id}
        className="w-full min-w-36"
        aria-label={t("settings.channelAccess.responsibleOf", { channel: channelName })}
        aria-invalid={current === ""}
      >
        <SelectValue placeholder={t("settings.channelAccess.pickResponsible")} />
      </SelectTrigger>
      <SelectContent>
        {viewers.map((user) => (
          <SelectItem key={user.id} value={String(user.id)}>{user.name}</SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}

function GridSkeleton() {
  return (
    <div className="space-y-3 border-y border-border py-4">
      {[0, 1, 2].map((row) => (
        <div key={row} className="flex items-center gap-6">
          <Skeleton className="h-4 w-40" />
          <Skeleton className="size-4" />
          <Skeleton className="size-4" />
          <Skeleton className="size-4" />
        </div>
      ))}
    </div>
  )
}

export type { ChannelDraft }
