"use client"

import { useCallback, useState, type ReactNode } from "react"
import { Loader2 } from "lucide-react"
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
import { useToast } from "@/components/Toast"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { blockContact, unblockContact, type Contact } from "@/lib/api/contacts"

export interface BlockableContact {
  id: number
  name?: string | null
  blocked_at?: string | null
}

interface UseBlockContactOptions {
  /** Recibe el contacto actualizado que devolvió el backend. */
  onChanged?: (contact: Contact) => void
}

/**
 * Bloquear pide confirmación; desbloquear va directo. Muestra los toasts de
 * éxito/error y los avisos (`warnings`) que manda el backend.
 * Renderizá `dialog` en el componente que usa el hook y mostrá los controles
 * sólo con `canBlock` (el backend exige contacts.update).
 */
export function useBlockContact({ onChanged }: UseBlockContactOptions = {}): {
  toggleBlock: (contact: BlockableContact) => void
  canBlock: boolean
  pending: boolean
  dialog: ReactNode
} {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const canBlock = usePermission("contacts.update")
  const [confirmTarget, setConfirmTarget] = useState<BlockableContact | null>(null)
  const [pending, setPending] = useState(false)

  const run = useCallback(
    async (contact: BlockableContact, block: boolean) => {
      setPending(true)
      try {
        const { contact: updated, warnings } = block ? await blockContact(contact.id) : await unblockContact(contact.id)
        onChanged?.(updated)
        // Si Meta no levantó el bloqueo de WhatsApp, el backend lo deja bloqueado: no es un éxito.
        if (block || !updated.blocked_at) {
          addToast({ type: "success", title: t(block ? "chats.blockContactSuccess" : "chats.unblockContactSuccess") })
          for (const warning of warnings) addToast({ type: "warning", title: warning })
        } else {
          addToast({ type: "error", title: t("chats.unblockContactError"), description: warnings.join(" ") })
        }
        setConfirmTarget(null)
      } catch (error) {
        addToast({
          type: "error",
          title: t(block ? "chats.blockContactError" : "chats.unblockContactError"),
          description: error instanceof Error ? error.message : undefined,
        })
      } finally {
        setPending(false)
      }
    },
    [addToast, onChanged, t],
  )

  const toggleBlock = useCallback(
    (contact: BlockableContact) => {
      if (pending) return
      if (contact.blocked_at) void run(contact, false)
      else setConfirmTarget(contact)
    },
    [pending, run],
  )

  const dialog = (
    <AlertDialog
      open={!!confirmTarget}
      onOpenChange={(open) => {
        if (!open && !pending) setConfirmTarget(null)
      }}
    >
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>
            {confirmTarget?.name
              ? t("chats.blockContactConfirmTitleNamed", { name: confirmTarget.name })
              : t("chats.blockContactConfirmTitle")}
          </AlertDialogTitle>
          <AlertDialogDescription>{t("chats.blockContactConfirmBody")}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel disabled={pending}>{t("common.cancel")}</AlertDialogCancel>
          <AlertDialogAction
            onClick={(event) => {
              event.preventDefault()
              if (confirmTarget) void run(confirmTarget, true)
            }}
            disabled={pending}
            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
          >
            {pending && <Loader2 className="w-4 h-4 mr-2 animate-spin" />}
            {t("chats.blockContact")}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )

  return { toggleBlock, canBlock, pending, dialog }
}
