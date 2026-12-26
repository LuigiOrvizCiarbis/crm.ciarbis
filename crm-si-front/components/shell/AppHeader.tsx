"use client"

import { useEffect } from "react"
import { PanelLeftClose, PanelLeftOpen } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { NotificationsBell } from "@/components/notifications-bell"
import { FullscreenButton } from "@/components/shell/FullscreenButton"
import { MyDayButton } from "@/components/shell/MyDayButton"
import { PageHeaderSlot } from "@/components/shell/PageHeader"
import { RefreshButton, cleanRefreshParam } from "@/components/shell/RefreshButton"
import { useAppSidebar } from "@/hooks/useAppSidebar"
import { useTranslation } from "@/hooks/useTranslation"

/**
 * Barra superior única para todas las secciones (marco de la app, como BIMS Projects y ERP).
 * Izquierda: contraer/expandir el menú y "Actualizar" (solo ícono). Al medio, el encabezado de la
 * página (título, búsqueda y acción principal, que cada página pone con <PageHeader/>). Derecha:
 * "Instalar app", notificaciones y pantalla completa. En celular no se muestra: ahí manda la barra
 * inferior y cada página dibuja su propio título.
 */
export function AppHeader() {
  const { t } = useTranslation()
  const { collapsed, open, isDesktop, toggle } = useAppSidebar()

  useEffect(() => {
    cleanRefreshParam()
  }, [])

  // Desktop: contraído ↔ expandido. Tablet: abre/cierra el drawer.
  const showsExpand = isDesktop ? collapsed : !open
  const toggleLabel = showsExpand ? t("nav.expandSidebar") : t("nav.collapseSidebar")

  return (
    <header className="hidden h-14 min-w-0 shrink-0 items-center gap-1 border-b border-border bg-background/95 px-3 backdrop-blur md:flex">
      <Tooltip>
        <TooltipTrigger asChild>
          <Button
            type="button"
            variant="ghost"
            size="icon"
            className="size-8"
            onClick={toggle}
            aria-label={toggleLabel}
            aria-expanded={!showsExpand}
            data-guia="menu-lateral"
          >
            {showsExpand ? <PanelLeftOpen aria-hidden="true" /> : <PanelLeftClose aria-hidden="true" />}
          </Button>
        </TooltipTrigger>
        <TooltipContent side="bottom">{toggleLabel}</TooltipContent>
      </Tooltip>
      <RefreshButton />

      <PageHeaderSlot />

      <div className="flex shrink-0 items-center gap-1">
        {/* "Instalar app" oculto por ahora (pedido de Luigi 26/12); el componente queda en components/shell/InstallAppButton.tsx. */}
        <MyDayButton />
        <NotificationsBell side="bottom" align="end" className="hover:bg-accent" />
        <FullscreenButton />
      </div>
    </header>
  )
}
