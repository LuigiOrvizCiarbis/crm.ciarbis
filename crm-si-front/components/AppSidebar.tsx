"use client"

import type React from "react"
import { CrmSidebar } from "@/components/crm-sidebar"
import { SidebarResizeHandle } from "@/components/shell/SidebarResizeHandle"
import { useAppSidebar } from "@/hooks/useAppSidebar"
import { useIsMobile } from "@/hooks/use-mobile"
import { cn } from "@/lib/utils"
import { SIDEBAR_WIDTH_COLLAPSED, SIDEBAR_WIDTH_VAR } from "@/lib/sidebar-width"

const SIDEBAR_ID = "crm-sidebar"

/**
 * Menú lateral (marco de la app, como BIMS Projects):
 * - Desktop (lg+): parte del layout. Expandido con ancho ajustable (manija en el borde
 *   derecho) o contraído en un riel de ícono + nombre. Ambos se guardan por usuario.
 * - Tablet (768–1023px): drawer flotante con overlay que arranca CERRADO (si arrancara
 *   abierto, el overlay cubría la pantalla de negro al cargar: la "pantalla negra" reportada).
 * - Celular: no hay menú lateral (barra inferior).
 * El botón para contraer/expandir está en el header (AppHeader).
 */
export function AppSidebar() {
  const isMobile = useIsMobile()
  const { isDesktop, collapsed, open, width, closeDrawer } = useAppSidebar()

  if (isMobile) {
    return null
  }

  const style = {
    [SIDEBAR_WIDTH_VAR]: `${width}px`,
    width: collapsed ? `${SIDEBAR_WIDTH_COLLAPSED}px` : `var(${SIDEBAR_WIDTH_VAR})`,
  } as React.CSSProperties

  return (
    <>
      {!isDesktop && open ? <div className="fixed inset-0 z-40 bg-overlay lg:hidden" onClick={closeDrawer} /> : null}

      <div
        id={SIDEBAR_ID}
        data-collapsed={collapsed || undefined}
        style={style}
        className={cn(
          "fixed inset-y-0 left-0 z-50 h-dvh max-h-dvh shrink-0 transform transition-[width,transform] duration-200 ease-in-out lg:relative",
          // Mientras se arrastra el borde, sin animación: el ancho sigue al puntero.
          "data-[resizing=true]:transition-none",
          open ? "translate-x-0" : "-translate-x-full lg:translate-x-0",
        )}
      >
        <CrmSidebar isCollapsed={collapsed} />
        {isDesktop && !collapsed ? <SidebarResizeHandle width={width} targetId={SIDEBAR_ID} /> : null}
      </div>
    </>
  )
}
