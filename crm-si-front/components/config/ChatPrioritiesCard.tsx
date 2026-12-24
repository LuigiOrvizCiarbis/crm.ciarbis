"use client"

import { useState, type FormEvent } from "react"
import { Clock, Flag, Lock, Loader2, Plus, Trash2 } from "lucide-react"

import { SettingsBlock } from "@/components/config/SettingsBlock"
import { TagColorPalette } from "@/components/tags/TagColorPalette"
import { useToast } from "@/components/Toast"
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Skeleton } from "@/components/ui/skeleton"
import { Switch } from "@/components/ui/switch"
import type { ContactPriority } from "@/data/types"
import { setContactPrioritiesCache, useContactPriorities } from "@/hooks/useContactPriorities"
import { useTranslation } from "@/hooks/useTranslation"
import {
  createContactPriority,
  deleteContactPriority,
  updateChatDelayMinutes,
  updateContactPriority,
  type ContactPriorityInput,
} from "@/lib/api/contact-priorities"

const DEFAULT_NEW_COLOR = "#64748b"

/**
 * Configuración → Prioridades y demoras: prioridades del cliente (pestaña
 * Prioritarios) y minutos de espera de la pestaña Demorados.
 */
export function ChatPrioritiesCard() {
  return (
    <>
      <PrioritiesBlock />
      <DelayBlock />
    </>
  )
}

function PrioritiesBlock() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const { priorities, status, reload } = useContactPriorities()
  const [newName, setNewName] = useState("")
  const [creating, setCreating] = useState(false)
  const [colorOpenId, setColorOpenId] = useState<number | null>(null)
  const [toDelete, setToDelete] = useState<ContactPriority | null>(null)
  const [deleting, setDeleting] = useState(false)

  const replace = (updated: ContactPriority) =>
    setContactPrioritiesCache({ priorities: priorities.map((item) => (item.id === updated.id ? updated : item)) })

  const save = async (priority: ContactPriority, input: ContactPriorityInput) => {
    replace({ ...priority, ...input })
    try {
      replace(await updateContactPriority(priority.id, input))
    } catch (error) {
      replace(priority)
      addToast({
        type: "error",
        title: t("settings.chatPriorities.saveError"),
        description: error instanceof Error ? error.message : undefined,
      })
    }
  }

  const create = async (event: FormEvent) => {
    event.preventDefault()
    const name = newName.trim()
    if (!name) return
    setCreating(true)
    try {
      const created = await createContactPriority({ name, color: DEFAULT_NEW_COLOR })
      setContactPrioritiesCache({ priorities: [...priorities, created] })
      setNewName("")
      addToast({ type: "success", title: t("settings.chatPriorities.created", { name: created.name }) })
    } catch (error) {
      addToast({
        type: "error",
        title: t("settings.chatPriorities.saveError"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setCreating(false)
    }
  }

  const confirmDelete = async () => {
    if (!toDelete) return
    setDeleting(true)
    try {
      await deleteContactPriority(toDelete.id)
      setContactPrioritiesCache({ priorities: priorities.filter((item) => item.id !== toDelete.id) })
      addToast({ type: "success", title: t("settings.chatPriorities.deleted") })
      setToDelete(null)
    } catch (error) {
      addToast({
        type: "error",
        title: t("settings.chatPriorities.deleteError"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setDeleting(false)
    }
  }

  const renderBody = () => {
    if (status === "error" && priorities.length === 0) {
      return (
        <div role="alert" className="flex flex-wrap items-center gap-3 border-y border-border py-4 text-sm text-muted-foreground">
          <span>{t("settings.chatPriorities.loadError")}</span>
          <Button variant="outline" size="sm" onClick={() => void reload()}>
            {t("settings.chatPriorities.retry")}
          </Button>
        </div>
      )
    }

    if (priorities.length === 0) {
      return (
        <ul className="divide-y divide-border border-y border-border" aria-busy="true" aria-label={t("settings.chatPriorities.loading")}>
          {[0, 1, 2, 3].map((row) => (
            <li key={row} className="flex items-center gap-3 py-3">
              <Skeleton className="size-8 rounded-md" />
              <Skeleton className="h-4 w-40 flex-1" />
              <Skeleton className="h-5 w-9 rounded-full" />
            </li>
          ))}
        </ul>
      )
    }

    return (
      <>
        <div className="mb-2 flex items-center justify-end gap-3 px-1 text-xs text-muted-foreground">
          <span>{t("settings.chatPriorities.goesToPriority")}</span>
        </div>
        <ul className="divide-y divide-border border-y border-border">
          {priorities.map((priority) => (
            <PriorityRow
              key={priority.id}
              priority={priority}
              colorOpen={colorOpenId === priority.id}
              onColorOpenChange={(open) => setColorOpenId(open ? priority.id : null)}
              onSave={(input) => void save(priority, input)}
              onDelete={() => setToDelete(priority)}
            />
          ))}
        </ul>
        <form onSubmit={create} className="mt-4 flex flex-wrap items-center gap-2">
          <Input
            value={newName}
            onChange={(event) => setNewName(event.target.value)}
            maxLength={40}
            placeholder={t("settings.chatPriorities.newPlaceholder")}
            aria-label={t("settings.chatPriorities.newLabel")}
            className="max-w-xs"
          />
          <Button type="submit" size="sm" disabled={creating || newName.trim() === ""} className="gap-1.5">
            {creating ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <Plus className="size-4" aria-hidden="true" />}
            {t("settings.chatPriorities.create")}
          </Button>
        </form>
      </>
    )
  }

  return (
    <SettingsBlock
      title={t("settings.chatPriorities.title")}
      description={t("settings.chatPriorities.description")}
      icon={Flag}
      measure="prose"
    >
      {renderBody()}
      <AlertDialog open={toDelete !== null} onOpenChange={(open) => { if (!open && !deleting) setToDelete(null) }}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("settings.chatPriorities.deleteTitle", { name: toDelete?.name ?? "" })}</AlertDialogTitle>
            <AlertDialogDescription>{t("settings.chatPriorities.deleteDescription")}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleting}>{t("settings.chatPriorities.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={(event) => {
                event.preventDefault()
                void confirmDelete()
              }}
              disabled={deleting}
              className="bg-destructive text-white hover:bg-destructive/90"
            >
              {deleting ? t("settings.chatPriorities.deleting") : t("settings.chatPriorities.confirmDelete")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </SettingsBlock>
  )
}

interface PriorityRowProps {
  priority: ContactPriority
  colorOpen: boolean
  onColorOpenChange: (open: boolean) => void
  onSave: (input: ContactPriorityInput) => void
  onDelete: () => void
}

function PriorityRow({ priority, colorOpen, onColorOpenChange, onSave, onDelete }: PriorityRowProps) {
  const { t } = useTranslation()
  const [name, setName] = useState(priority.name)
  // Si el nombre cambia desde afuera (guardado o revertido), el campo lo sigue.
  const [syncedName, setSyncedName] = useState(priority.name)
  if (priority.name !== syncedName) {
    setSyncedName(priority.name)
    setName(priority.name)
  }

  const commitName = () => {
    const trimmed = name.trim()
    if (!trimmed || trimmed === priority.name) {
      setName(priority.name)
      return
    }
    onSave({ name: trimmed })
  }

  return (
    <li className="flex items-center gap-3 py-2.5">
      <Popover open={colorOpen} onOpenChange={onColorOpenChange}>
        <PopoverTrigger asChild>
          <button
            type="button"
            className="grid size-8 shrink-0 place-items-center rounded-md outline-none transition-colors hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 pointer-coarse:size-10"
            aria-label={t("settings.chatPriorities.changeColor", { name: priority.name })}
          >
            <span className="size-3.5 rounded-full" style={{ backgroundColor: priority.color }} aria-hidden="true" />
          </button>
        </PopoverTrigger>
        <PopoverContent align="start" className="w-auto max-w-[calc(100vw-2rem)] p-3">
          <TagColorPalette
            value={priority.color}
            label={t("settings.chatPriorities.colorLabel", { name: priority.name })}
            onChange={(hex) => {
              onColorOpenChange(false)
              onSave({ color: hex })
            }}
          />
        </PopoverContent>
      </Popover>

      <div className="min-w-0 flex-1">
        {priority.is_system ? (
          <p className="flex items-center gap-1.5 truncate text-sm font-medium text-foreground">
            {priority.name}
            <Lock className="size-3 shrink-0 text-muted-foreground" aria-label={t("settings.chatPriorities.systemHint")} />
          </p>
        ) : (
          <Input
            value={name}
            maxLength={40}
            onChange={(event) => setName(event.target.value)}
            onBlur={commitName}
            onKeyDown={(event) => {
              if (event.key === "Enter") event.currentTarget.blur()
              if (event.key === "Escape") {
                setName(priority.name)
                event.currentTarget.blur()
              }
            }}
            aria-label={t("settings.chatPriorities.renameLabel", { name: priority.name })}
            className="h-8 max-w-xs"
          />
        )}
      </div>

      <Switch
        checked={priority.goes_to_priority}
        disabled={priority.is_system}
        onCheckedChange={(checked) => onSave({ goes_to_priority: checked })}
        aria-label={t("settings.chatPriorities.goesToPriorityLabel", { name: priority.name })}
        title={priority.is_system ? t("settings.chatPriorities.systemHint") : undefined}
      />

      {priority.is_system ? (
        <span className="size-8 shrink-0 pointer-coarse:size-10" aria-hidden="true" />
      ) : (
        <Button
          variant="ghost"
          size="icon"
          className="size-8 shrink-0 text-muted-foreground hover:text-destructive pointer-coarse:size-10"
          onClick={onDelete}
          aria-label={t("settings.chatPriorities.delete", { name: priority.name })}
        >
          <Trash2 className="size-4" aria-hidden="true" />
        </Button>
      )}
    </li>
  )
}

function DelayBlock() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const { delayMinutes, status } = useContactPriorities()
  const [value, setValue] = useState(String(delayMinutes))
  const [saving, setSaving] = useState(false)
  // Llega el valor guardado (primera carga o después de guardar): el campo lo sigue.
  const [syncedMinutes, setSyncedMinutes] = useState(delayMinutes)
  if (delayMinutes !== syncedMinutes) {
    setSyncedMinutes(delayMinutes)
    setValue(String(delayMinutes))
  }

  const parsed = Number(value)
  const valid = Number.isInteger(parsed) && parsed >= 1 && parsed <= 1440

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || parsed === delayMinutes) return
    setSaving(true)
    try {
      const saved = await updateChatDelayMinutes(parsed)
      setContactPrioritiesCache({ delayMinutes: saved })
      addToast({ type: "success", title: t("settings.chatPriorities.delaySaved") })
    } catch (error) {
      addToast({
        type: "error",
        title: t("settings.chatPriorities.saveError"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setSaving(false)
    }
  }

  return (
    <SettingsBlock
      title={t("settings.chatPriorities.delayTitle")}
      description={t("settings.chatPriorities.delayDescription")}
      icon={Clock}
      measure="prose"
    >
      <form onSubmit={submit} className="flex flex-wrap items-end gap-3">
        <div className="space-y-1.5">
          <label htmlFor="chat-delay-minutes" className="text-sm font-medium text-foreground">
            {t("settings.chatPriorities.delayLabel")}
          </label>
          <Input
            id="chat-delay-minutes"
            type="number"
            inputMode="numeric"
            min={1}
            max={1440}
            step={1}
            value={value}
            disabled={status !== "ready"}
            onChange={(event) => setValue(event.target.value)}
            aria-invalid={!valid}
            className="w-28 tabular-nums"
          />
        </div>
        <Button type="submit" size="sm" disabled={saving || !valid || parsed === delayMinutes || status !== "ready"}>
          {saving ? t("settings.chatPriorities.saving") : t("settings.chatPriorities.save")}
        </Button>
      </form>
      {!valid && <p className="mt-2 text-xs text-destructive">{t("settings.chatPriorities.delayInvalid")}</p>}
    </SettingsBlock>
  )
}
