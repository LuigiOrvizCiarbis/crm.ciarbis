"use client"

import { useId, useState } from "react"
import { Ban, Loader2, MoreHorizontal, ShieldCheck, Trash2 } from "lucide-react"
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
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Input } from "@/components/ui/input"
import { useToast } from "@/components/Toast"
import { useBlockContact } from "@/components/contacts/BlockContactDialog"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { deleteContact, type Contact } from "@/lib/api/contacts"

const normalizeName = (value: string) => value.normalize("NFD").replace(/[̀-ͯ]/g, "").trim().toLowerCase()

interface ContactDangerMenuProps {
  contact: Pick<Contact, "id" | "name" | "blocked_at">
  onBlockedChange?: (contact: Contact) => void
  onDeleted?: (contactId: number) => void
}

type Pending = null | { action: "block" | "delete"; step: 1 | 2 }

/**
 * Bloquear y eliminar viven sólo en el perfil, detrás de "⋯" y con doble confirmación:
 * - Bloquear: escribir el nombre del contacto → confirmación del bloqueo (useBlockContact).
 * - Eliminar: aviso de lo que se borra → escribir el nombre para eliminar definitivamente.
 * Desbloquear no es destructivo: va directo.
 */
export function ContactDangerMenu({ contact, onBlockedChange, onDeleted }: ContactDangerMenuProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const inputId = useId()
  const canDelete = usePermission("contacts.delete")
  const [pending, setPending] = useState<Pending>(null)
  const [typed, setTyped] = useState("")
  const [deleting, setDeleting] = useState(false)
  const { toggleBlock, canBlock, pending: blockPending, dialog: blockDialog } = useBlockContact({ onChanged: onBlockedChange })

  if (!canBlock && !canDelete) return null

  const nameMatches = normalizeName(typed) !== "" && normalizeName(typed) === normalizeName(contact.name)
  const close = () => {
    if (deleting) return
    setPending(null)
    setTyped("")
  }

  const runDelete = async () => {
    setDeleting(true)
    try {
      await deleteContact(contact.id)
      addToast({ type: "success", title: t("contactProfile.danger.deleted", { name: contact.name }) })
      setPending(null)
      setTyped("")
      onDeleted?.(contact.id)
    } catch (error) {
      addToast({ type: "error", title: t("contactProfile.danger.deleteError"), description: error instanceof Error ? error.message : undefined })
    } finally {
      setDeleting(false)
    }
  }

  const typeStep = (pending?.action === "block" && pending.step === 1) || (pending?.action === "delete" && pending.step === 2)

  return (
    <>
      <DropdownMenu modal={false}>
        <DropdownMenuTrigger asChild>
          <Button variant="ghost" size="sm" className="size-8 p-0" title={t("contactProfile.danger.menu")} aria-label={t("contactProfile.danger.menu")}>
            <MoreHorizontal className="size-4" aria-hidden="true" />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" className="w-56">
          <DropdownMenuLabel className="text-xs font-medium text-muted-foreground">{t("contactProfile.danger.title")}</DropdownMenuLabel>
          {canBlock && (
            contact.blocked_at ? (
              <DropdownMenuItem disabled={blockPending} onSelect={() => toggleBlock(contact)}>
                <ShieldCheck className="mr-2 size-4" aria-hidden="true" />
                {t("contactPanel.unblock")}
              </DropdownMenuItem>
            ) : (
              <DropdownMenuItem
                disabled={blockPending}
                className="text-destructive focus:text-destructive"
                onSelect={() => setPending({ action: "block", step: 1 })}
              >
                <Ban className="mr-2 size-4" aria-hidden="true" />
                {t("contactProfile.danger.block")}
              </DropdownMenuItem>
            )
          )}
          {canBlock && canDelete && <DropdownMenuSeparator />}
          {canDelete && (
            <DropdownMenuItem className="text-destructive focus:text-destructive" onSelect={() => setPending({ action: "delete", step: 1 })}>
              <Trash2 className="mr-2 size-4" aria-hidden="true" />
              {t("contactProfile.danger.delete")}
            </DropdownMenuItem>
          )}
        </DropdownMenuContent>
      </DropdownMenu>

      {/* Eliminar, paso 1: qué se pierde. */}
      <AlertDialog open={pending?.action === "delete" && pending.step === 1} onOpenChange={(open) => !open && close()}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("contactProfile.danger.deleteTitle", { name: contact.name })}</AlertDialogTitle>
            <AlertDialogDescription>{t("contactProfile.danger.deleteBody")}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{t("common.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              onClick={(event) => {
                event.preventDefault()
                setPending({ action: "delete", step: 2 })
              }}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {t("contactProfile.danger.continue")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      {/* Escribir el nombre: paso 1 de bloquear, paso 2 de eliminar. */}
      <AlertDialog open={typeStep} onOpenChange={(open) => !open && close()}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>
              {pending?.action === "delete" ? t("contactProfile.danger.deleteConfirmTitle") : t("contactProfile.danger.blockConfirmTitle")}
            </AlertDialogTitle>
            <AlertDialogDescription>{t("contactProfile.danger.typeName", { name: contact.name })}</AlertDialogDescription>
          </AlertDialogHeader>
          <div className="space-y-1.5">
            <label htmlFor={inputId} className="text-sm font-medium">{t("contactProfile.danger.typeNameLabel")}</label>
            <Input
              id={inputId}
              value={typed}
              onChange={(event) => setTyped(event.target.value)}
              placeholder={contact.name}
              autoComplete="off"
              disabled={deleting}
            />
          </div>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleting}>{t("common.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              disabled={!nameMatches || deleting}
              onClick={(event) => {
                event.preventDefault()
                if (!nameMatches) return
                if (pending?.action === "delete") {
                  void runDelete()
                } else {
                  setPending(null)
                  setTyped("")
                  // Segunda confirmación: el diálogo de bloqueo de siempre.
                  toggleBlock(contact)
                }
              }}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {deleting && <Loader2 className="mr-2 size-4 animate-spin" aria-hidden="true" />}
              {pending?.action === "delete" ? t("contactProfile.danger.deleteFinal") : t("contactProfile.danger.continue")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      {blockDialog}
    </>
  )
}
