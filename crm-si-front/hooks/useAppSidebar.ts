"use client"

import { useCallback, useSyncExternalStore } from "react"
import { create } from "zustand"
import { updateSidebarPreference } from "@/lib/api/sidebar"
import { resolveSidebarWidth } from "@/lib/sidebar-width"
import { useAuthStore, type UserPreferences } from "@/store/useAuthStore"

/**
 * Estado del menú lateral, compartido entre el menú y el header (que tiene el botón
 * de contraer/expandir).
 *
 * - Desktop (lg+, ≥1024px): el menú es parte del layout. Contraído/expandido y el ancho
 *   son preferencias del usuario (users.preferences) y se guardan en el back.
 * - Tablet (768–1023px): el menú es un drawer con overlay que arranca cerrado.
 * - Celular (<768px): no hay menú lateral, está la barra inferior (sin cambios).
 */

const DESKTOP_QUERY = "(min-width: 1024px)"

function subscribeDesktop(onChange: () => void) {
  const mql = window.matchMedia(DESKTOP_QUERY)
  mql.addEventListener("change", onChange)
  return () => mql.removeEventListener("change", onChange)
}

export function useIsDesktopSidebar(): boolean {
  return useSyncExternalStore(
    subscribeDesktop,
    () => window.matchMedia(DESKTOP_QUERY).matches,
    () => true,
  )
}

interface SidebarDrawerState {
  drawerOpen: boolean
  setDrawerOpen: (open: boolean) => void
}

/** Drawer de tablet: estado local, no se guarda. */
export const useSidebarDrawerStore = create<SidebarDrawerState>((set) => ({
  drawerOpen: false,
  setDrawerOpen: (drawerOpen) => set({ drawerOpen }),
}))

type SidebarPatch = { width?: number | null; collapsed?: boolean; chat_list_width?: number | null; chat_list_extra_field?: string | null }

const SAVE_DELAY_MS = 600
let pendingPatch: SidebarPatch = {}
let saveTimer: ReturnType<typeof setTimeout> | null = null

/**
 * Aplica la preferencia ya (en el store de sesión, así se ve al instante) y la guarda en el
 * back con debounce: varios cambios seguidos (arrastre, flechas del teclado) van en un solo PUT.
 */
export function saveSidebarPreference(patch: SidebarPatch, onError?: (message: string) => void) {
  const { user, updateUser } = useAuthStore.getState()
  if (!user) return

  const preferences = { ...(user.preferences ?? {}) } as UserPreferences
  if ("width" in patch) {
    if (patch.width == null) delete preferences.sidebar_width
    else preferences.sidebar_width = patch.width
  }
  if ("collapsed" in patch) preferences.sidebar_collapsed = patch.collapsed
  if ("chat_list_width" in patch) {
    if (patch.chat_list_width == null) delete preferences.chat_list_width
    else preferences.chat_list_width = patch.chat_list_width
  }
  if ("chat_list_extra_field" in patch) {
    if (patch.chat_list_extra_field == null) delete preferences.chat_list_extra_field
    else preferences.chat_list_extra_field = patch.chat_list_extra_field
  }
  updateUser({ preferences })

  pendingPatch = { ...pendingPatch, ...patch }
  if (saveTimer) clearTimeout(saveTimer)
  saveTimer = setTimeout(async () => {
    const body = pendingPatch
    pendingPatch = {}
    saveTimer = null
    const result = await updateSidebarPreference(body)
    if (result.error) onError?.(result.error)
  }, SAVE_DELAY_MS)
}

/** Lo que necesitan el menú y el header para dibujarse y alternar. */
export function useAppSidebar() {
  const user = useAuthStore((state) => state.user)
  const isDesktop = useIsDesktopSidebar()
  const drawerOpen = useSidebarDrawerStore((state) => state.drawerOpen)
  const setDrawerOpen = useSidebarDrawerStore((state) => state.setDrawerOpen)

  const collapsedPreference = user?.preferences?.sidebar_collapsed === true
  const { width, tenantWidth, hasOwnWidth } = resolveSidebarWidth(user)

  // En desktop manda la preferencia; en tablet, el drawer abierto siempre va expandido.
  const collapsed = isDesktop ? collapsedPreference : false
  const open = isDesktop ? true : drawerOpen

  const toggle = useCallback(() => {
    if (isDesktop) saveSidebarPreference({ collapsed: !collapsedPreference })
    else setDrawerOpen(!drawerOpen)
  }, [collapsedPreference, drawerOpen, isDesktop, setDrawerOpen])

  return {
    isDesktop,
    collapsed,
    open,
    width,
    tenantWidth,
    hasOwnWidth,
    toggle,
    closeDrawer: () => setDrawerOpen(false),
  }
}
