"use client"

import { Ban } from "lucide-react"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"

/**
 * Aviso sobre el composer cuando el contacto está bloqueado: no se le puede escribir.
 * El padding por defecto es el del composer de chat; el de mail ya trae el suyo.
 */
export function ContactBlockedBanner({ className = "px-4 pt-3" }: { className?: string }) {
  const { t } = useTranslation()
  return (
    <div className={cn("flex items-center gap-2 text-sm", className)} role="status">
      <Ban className="h-4 w-4 shrink-0 text-destructive" aria-hidden="true" />
      <span className="flex-1">{t("chats.contactBlockedBanner")}</span>
    </div>
  )
}
