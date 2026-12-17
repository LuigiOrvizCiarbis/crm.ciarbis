"use client"

import { Bot } from "lucide-react"
import { Button } from "@/components/ui/button"
import { useTranslation } from "@/hooks/useTranslation"
import { hasPermission } from "@/lib/permissions"
import { cn } from "@/lib/utils"
import { useAssistantStore } from "@/store/useAssistantStore"
import { useAuthStore } from "@/store/useAuthStore"

export function useCanUseAssistant(): boolean {
  const permissions = useAuthStore((state) => state.permissions)
  const role = useAuthStore((state) => state.role)
  return Boolean(role?.is_owner) || hasPermission("assistant.use", permissions)
}

/** Acceso al asistente desde el sidebar, junto a las notificaciones: no tapa contenido. */
export function AssistantTrigger({ className }: { className?: string }) {
  const { t } = useTranslation()
  const canUse = useCanUseAssistant()
  const open = useAssistantStore((state) => state.open)
  const openFrom = useAssistantStore((state) => state.openFrom)

  if (!canUse) return null

  return (
    <Button
      type="button"
      variant="ghost"
      size="sm"
      aria-label={t("assistant.open")}
      title={t("assistant.open")}
      aria-haspopup="dialog"
      aria-expanded={open}
      onClick={(event) => openFrom(event.currentTarget)}
      className={cn("p-2 hover:bg-sidebar-accent", open && "bg-sidebar-accent text-sidebar-accent-foreground", className)}
    >
      <Bot className="h-4 w-4" aria-hidden="true" />
    </Button>
  )
}
