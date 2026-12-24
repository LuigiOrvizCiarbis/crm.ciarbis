"use client"

import Link from "next/link"
import { useParams, useRouter } from "next/navigation"
import { ArrowLeft } from "lucide-react"
import { Button } from "@/components/ui/button"
import { ContactProfile } from "@/components/contacts/profile/ContactProfile"
import { useTranslation } from "@/hooks/useTranslation"

/** Perfil del contacto a página completa: el mismo componente que el panel ancho. */
export default function ContactProfilePage() {
  const { t } = useTranslation()
  const router = useRouter()
  const params = useParams<{ id: string }>()
  const contactId = Number(params?.id)

  return (
    <div className="flex h-full min-h-0 flex-1 flex-col gap-3 px-4 py-4 md:px-6 lg:px-8">
      <div>
        <Button asChild variant="ghost" size="sm" className="h-8 gap-1.5 px-2">
          <Link href="/contactos">
            <ArrowLeft className="size-4" aria-hidden="true" />
            {t("contactProfile.backToContacts")}
          </Link>
        </Button>
      </div>
      {Number.isFinite(contactId) && contactId > 0 ? (
        // Alto fijo en escritorio: cada columna scrollea por su cuenta, como en el panel.
        <div className="flex min-h-0 flex-1 md:h-[calc(100dvh-8rem)] md:flex-none">
          <ContactProfile
            key={contactId}
            contactId={contactId}
            variant="page"
            onDeleted={() => router.push("/contactos")}
          />
        </div>
      ) : (
        <p className="py-16 text-center text-sm text-muted-foreground">{t("contactPanel.loadError")}</p>
      )}
    </div>
  )
}
