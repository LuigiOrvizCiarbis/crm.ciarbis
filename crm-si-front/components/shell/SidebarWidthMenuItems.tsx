"use client"

import { Building2, PanelLeft, RotateCcw } from "lucide-react"
import {
  DropdownMenuItem,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
} from "@/components/ui/dropdown-menu"
import { useToast } from "@/components/Toast"
import { saveSidebarPreference, useAppSidebar } from "@/hooks/useAppSidebar"
import { useTranslation } from "@/hooks/useTranslation"
import { updateTenantSidebarWidth } from "@/lib/api/sidebar"
import { useAuthStore } from "@/store/useAuthStore"

/** Owner o quien administra el equipo (Admin): mismo criterio que el back. */
export function useCanSetTenantSidebarWidth(): boolean {
  const role = useAuthStore((state) => state.role)
  const permissions = useAuthStore((state) => state.permissions)
  return role?.is_owner === true || permissions.includes("users.update")
}

/**
 * Submenú "Ancho del menú" del menú de usuario (pie del menú lateral):
 * - "Volver al predeterminado": borra el ancho propio y usa el de la empresa.
 * - "Usar como predeterminado de la empresa" (Owner/Admin): el ancho actual pasa a ser el
 *   de todos los usuarios que no tengan uno propio.
 */
export function SidebarWidthMenuItems() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const { width, tenantWidth, hasOwnWidth, isDesktop } = useAppSidebar()
  const canSetTenant = useCanSetTenantSidebarWidth()

  // El ancho sólo aplica al menú de desktop.
  if (!isDesktop) return null

  const onError = (message: string) => addToast({ type: "error", title: t("shell.sidebarWidthError"), description: message })

  async function applyAsTenantDefault() {
    const result = await updateTenantSidebarWidth(width)
    if (result.error) {
      onError(result.error)
      return
    }
    const { user, updateUser } = useAuthStore.getState()
    if (user?.tenant) updateUser({ tenant: { ...user.tenant, sidebar_width: result.data ?? null } })
    // Quien lo fijó pasa a seguir el de la empresa (es el mismo ancho).
    if (hasOwnWidth) saveSidebarPreference({ width: null }, onError)
    addToast({ type: "success", title: t("shell.sidebarTenantSaved", { width }) })
  }

  return (
    <DropdownMenuSub>
      <DropdownMenuSubTrigger>
        <PanelLeft className="mr-2 h-4 w-4" aria-hidden="true" />
        {t("shell.sidebarWidth", { width })}
      </DropdownMenuSubTrigger>
      <DropdownMenuSubContent className="w-72">
        <p className="px-2 py-1.5 text-xs text-muted-foreground">{t("shell.sidebarWidthHelp")}</p>
        <DropdownMenuItem disabled={!hasOwnWidth} onClick={() => saveSidebarPreference({ width: null }, onError)}>
          <RotateCcw className="mr-2 h-4 w-4" aria-hidden="true" />
          {t("shell.sidebarResetOwn", { width: tenantWidth })}
        </DropdownMenuItem>
        {canSetTenant ? (
          <DropdownMenuItem disabled={width === tenantWidth} onClick={() => void applyAsTenantDefault()}>
            <Building2 className="mr-2 h-4 w-4" aria-hidden="true" />
            {t("shell.sidebarUseAsTenant")}
          </DropdownMenuItem>
        ) : null}
      </DropdownMenuSubContent>
    </DropdownMenuSub>
  )
}
