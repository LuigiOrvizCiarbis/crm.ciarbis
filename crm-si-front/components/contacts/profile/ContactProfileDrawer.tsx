"use client"

import { useLayoutEffect, useState } from "react"
import { useRouter } from "next/navigation"
import { Sheet, SheetContent, SheetTitle } from "@/components/ui/sheet"
import { useTranslation } from "@/hooks/useTranslation"
import { ContactProfile, type ContactProfileProps } from "./ContactProfile"

const MIN_WIDTH = 720

interface ContactProfileDrawerProps extends Omit<ContactProfileProps, "variant" | "onClose" | "onOpenFullPage" | "contactId"> {
  contactId: number | null
  open: boolean
  onOpenChange: (open: boolean) => void
  /**
   * Panel sobre el que se abre (el del chat): el perfil ocupa ~70 % de su ancho,
   * con un mínimo de 720 px. Sin ancla, el 70 % de la ventana.
   */
  getAnchor?: () => HTMLElement | null
}

/**
 * Perfil del contacto en un panel ancho a la derecha, a toda altura. Se cierra
 * con Esc o la X; "Abrir en página completa" lleva a /contactos/[id].
 */
export function ContactProfileDrawer({ contactId, open, onOpenChange, getAnchor, onDeleted, ...profileProps }: ContactProfileDrawerProps) {
  const { t } = useTranslation()
  const router = useRouter()
  const [width, setWidth] = useState<number | null>(null)

  useLayoutEffect(() => {
    if (!open) return
    const measure = () => {
      const base = getAnchor?.()?.getBoundingClientRect().width ?? window.innerWidth
      setWidth(Math.min(window.innerWidth, Math.max(MIN_WIDTH, Math.round(base * 0.7))))
    }
    measure()
    window.addEventListener("resize", measure)
    return () => window.removeEventListener("resize", measure)
  }, [open, getAnchor])

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent
        side="right"
        aria-describedby={undefined}
        className="w-full gap-0 p-0 sm:max-w-none"
        style={width ? { width } : undefined}
        data-testid="contact-profile-drawer"
      >
        <SheetTitle className="sr-only">{t("contactProfile.title")}</SheetTitle>
        {open && contactId !== null && (
          <ContactProfile
            key={contactId}
            contactId={contactId}
            variant="drawer"
            onOpenFullPage={() => {
              onOpenChange(false)
              router.push(`/contactos/${contactId}`)
            }}
            onDeleted={(id) => {
              onOpenChange(false)
              onDeleted?.(id)
            }}
            {...profileProps}
          />
        )}
      </SheetContent>
    </Sheet>
  )
}
