"use client"

import { useState, type FormEvent } from "react"
import { Check, Loader2, Lock, Pencil, Plus, Tag, Trash2, Waypoints, X } from "lucide-react"

import { SettingsBlock } from "@/components/config/SettingsBlock"
import { PlatformIcon } from "@/components/chat/PlatformIcon"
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
import { Skeleton } from "@/components/ui/skeleton"
import { useContactOrigins } from "@/hooks/useContactOrigins"
import { useTranslation } from "@/hooks/useTranslation"
import { createContactOrigin, deleteContactOrigin, renameContactOrigin, type ContactOriginItem } from "@/lib/api/contact-origins"
import { channelKey } from "@/lib/utils/channelHelpers"

/**
 * Ajustes › Orígenes de contacto. Los canales salen solos y no se tocan;
 * "Manual" sólo se renombra; el resto (Referido, Calle, Evento y los que se
 * sumen) se renombra y se borra. El filtro de Contactos usa esta misma lista.
 */
export function ContactOriginsCard() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const { origins, channels, canManage, status, reload } = useContactOrigins()
  const [newName, setNewName] = useState("")
  const [creating, setCreating] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [editName, setEditName] = useState("")
  const [savingId, setSavingId] = useState<number | null>(null)
  const [toDelete, setToDelete] = useState<ContactOriginItem | null>(null)
  const [deleting, setDeleting] = useState(false)

  const fail = (title: string, error: unknown) =>
    addToast({ type: "error", title, description: error instanceof Error ? error.message : undefined })

  const create = async (event: FormEvent) => {
    event.preventDefault()
    const name = newName.trim()
    if (!name) return
    setCreating(true)
    try {
      await createContactOrigin(name)
      setNewName("")
      await reload()
    } catch (error) {
      fail("No se pudo agregar el origen", error)
    } finally {
      setCreating(false)
    }
  }

  const saveRename = async (origin: ContactOriginItem) => {
    const name = editName.trim()
    if (!name || name === origin.name) {
      setEditingId(null)
      return
    }
    setSavingId(origin.id)
    try {
      await renameContactOrigin(origin.id, name)
      setEditingId(null)
      await reload()
    } catch (error) {
      fail("No se pudo renombrar", error)
    } finally {
      setSavingId(null)
    }
  }

  const confirmDelete = async () => {
    if (!toDelete) return
    setDeleting(true)
    try {
      await deleteContactOrigin(toDelete.id)
      setToDelete(null)
      await reload()
    } catch (error) {
      fail("No se pudo borrar el origen", error)
    } finally {
      setDeleting(false)
    }
  }

  const row = "flex min-h-11 items-center gap-3 border-b border-border px-1 py-2 last:border-b-0"

  return (
    <SettingsBlock
      title={t("settings.pages.contactOrigins.title")}
      description={t("settings.pages.contactOrigins.description")}
      icon={Waypoints}
      measure="prose"
    >
      {status !== "ready" && origins.length === 0 ? (
        <div className="space-y-2" role="status" aria-label="Cargando orígenes">
          <Skeleton className="h-10 w-full" />
          <Skeleton className="h-10 w-full" />
          <Skeleton className="h-10 w-full" />
        </div>
      ) : (
        <div className="space-y-6">
          <section aria-labelledby="origins-channels">
            <h3 id="origins-channels" className="mb-1 text-sm font-medium">Canales</h3>
            <p className="mb-2 text-sm text-muted-foreground">
              Se suman solos al conectar un canal. Cada contacto queda con el canal por el que escribió primero.
            </p>
            {channels.length === 0 ? (
              <p className="text-sm text-muted-foreground">Todavía no hay canales conectados.</p>
            ) : (
              <ul className="rounded-lg border border-border px-2">
                {channels.map((channel) => (
                  <li key={channel.id} className={row}>
                    <PlatformIcon type={channelKey(channel.channel_type)} className="size-4 shrink-0" aria-hidden="true" />
                    <span className="min-w-0 flex-1 truncate text-sm">{channel.name}</span>
                    <Lock className="size-3.5 shrink-0 text-muted-foreground" aria-label="No se edita desde acá" />
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section aria-labelledby="origins-other">
            <h3 id="origins-other" className="mb-1 text-sm font-medium">Otros orígenes</h3>
            <p className="mb-2 text-sm text-muted-foreground">
              Para los contactos que no llegaron por un canal. Manual se puede renombrar pero no borrar.
            </p>
            <ul className="rounded-lg border border-border px-2">
              {origins.map((origin) => {
                const editing = editingId === origin.id
                return (
                  <li key={origin.id} className={row}>
                    <Tag className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                    {editing ? (
                      <form
                        className="flex min-w-0 flex-1 items-center gap-1"
                        onSubmit={(event) => {
                          event.preventDefault()
                          void saveRename(origin)
                        }}
                      >
                        <Input
                          value={editName}
                          onChange={(event) => setEditName(event.target.value)}
                          maxLength={80}
                          autoFocus
                          aria-label={`Nuevo nombre para ${origin.name}`}
                          className="h-8"
                          onKeyDown={(event) => event.key === "Escape" && setEditingId(null)}
                        />
                        <Button type="submit" variant="ghost" size="sm" className="size-8 p-0" disabled={savingId === origin.id} aria-label="Guardar">
                          {savingId === origin.id ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <Check className="size-4" aria-hidden="true" />}
                        </Button>
                        <Button type="button" variant="ghost" size="sm" className="size-8 p-0" onClick={() => setEditingId(null)} aria-label="Cancelar">
                          <X className="size-4" aria-hidden="true" />
                        </Button>
                      </form>
                    ) : (
                      <>
                        <span className="min-w-0 flex-1 truncate text-sm">
                          {origin.name}
                          {origin.kind !== "custom" && <span className="ml-2 text-xs text-muted-foreground">fijo</span>}
                        </span>
                        {canManage && (
                          <Button
                            variant="ghost"
                            size="sm"
                            className="size-8 p-0 text-muted-foreground"
                            onClick={() => {
                              setEditingId(origin.id)
                              setEditName(origin.name)
                            }}
                            aria-label={`Renombrar ${origin.name}`}
                          >
                            <Pencil className="size-4" aria-hidden="true" />
                          </Button>
                        )}
                        {canManage && origin.kind === "custom" && (
                          <Button
                            variant="ghost"
                            size="sm"
                            className="size-8 p-0 text-muted-foreground hover:text-destructive"
                            onClick={() => setToDelete(origin)}
                            aria-label={`Borrar ${origin.name}`}
                          >
                            <Trash2 className="size-4" aria-hidden="true" />
                          </Button>
                        )}
                      </>
                    )}
                  </li>
                )
              })}
            </ul>

            {canManage && (
              <form onSubmit={create} className="mt-3 flex items-center gap-2">
                <Input
                  value={newName}
                  onChange={(event) => setNewName(event.target.value)}
                  placeholder="Nuevo origen (p. ej. Feria, Volante)"
                  aria-label="Nombre del nuevo origen"
                  maxLength={80}
                  className="h-9"
                />
                <Button type="submit" size="sm" className="h-9 shrink-0 gap-1.5" disabled={creating || !newName.trim()}>
                  {creating ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <Plus className="size-4" aria-hidden="true" />}
                  Agregar
                </Button>
              </form>
            )}
            {!canManage && (
              <p className="mt-2 text-sm text-muted-foreground">Para editar orígenes hace falta el permiso de gestionar campos de contacto.</p>
            )}
          </section>
        </div>
      )}

      <AlertDialog open={toDelete !== null} onOpenChange={(open) => !open && !deleting && setToDelete(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>¿Borrar el origen «{toDelete?.name}»?</AlertDialogTitle>
            <AlertDialogDescription>
              Los contactos que tenían este origen pasan a Manual. No se borra ningún contacto.
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleting}>Cancelar</AlertDialogCancel>
            <AlertDialogAction
              onClick={(event) => {
                event.preventDefault()
                void confirmDelete()
              }}
              disabled={deleting}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {deleting ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : "Borrar"}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </SettingsBlock>
  )
}
