import { useAuthStore, type UserRole } from "@/store/useAuthStore"
import { firstAccessibleSection } from "@/lib/section-access"

export const ADD_ACCOUNT_PATH = "/login?add=1"

/** Primera pantalla a la que entra una cuenta: misma regla que después del login. */
export function accountHomePath(account: {
  emailVerified: boolean
  permissions: string[]
  role: UserRole | null
}): string {
  if (!account.emailVerified) return "/verify-email"
  return firstAccessibleSection(account.permissions, account.role)?.href ?? "/sin-acceso"
}

export function accountInitials(user: { name?: string | null; email?: string | null }): string {
  if (user.name) {
    return user.name.split(" ").map((word) => word[0]).join("").toUpperCase().slice(0, 2)
  }
  return user.email?.slice(0, 2).toUpperCase() || "U"
}

/**
 * Activa una cuenta guardada: el servidor cambia el token activo de la cookie
 * httpOnly y recién entonces se actualiza el estado local. La recarga completa
 * es necesaria para que Pusher, SSE y los stores en memoria arranquen con la
 * cuenta nueva. Si el navegador ya no tiene su token, la cuenta se olvida.
 */
export async function switchToAccount(userId: number): Promise<boolean> {
  const response = await fetch("/api/auth/switch", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ userId }),
  }).catch(() => null)

  if (!response?.ok) {
    if (response?.status === 404) useAuthStore.getState().forgetSavedAccount(userId)
    return false
  }

  const account = useAuthStore.getState().activateAccount(userId)
  if (account) window.location.assign(accountHomePath(account))
  return !!account
}

/**
 * Cierre de sesión pedido por el usuario: cierra sólo la cuenta activa. Las
 * demás siguen guardadas y se eligen desde /login; no se entra en otra sola.
 */
export async function signOut(): Promise<void> {
  await closeActiveAccount()
  window.location.replace("/login")
}

/**
 * El token de la cuenta activa dejó de servir: se cierra esa cuenta y se
 * entra en la guardada usada más recientemente que siga en la cookie. Un fallo
 * transitorio del switch no olvida la cuenta (sólo el 404 de switchToAccount);
 * sin cuentas utilizables vuelve a /login.
 */
export async function discardActiveAccount(): Promise<void> {
  await closeActiveAccount()

  const candidates = [...useAuthStore.getState().savedAccounts].sort((a, b) => b.lastUsedAt - a.lastUsedAt)
  for (const account of candidates) {
    if (await switchToAccount(account.user.id)) return
  }
  window.location.replace("/login")
}

/** El servidor revoca el token activo y conserva el de las cuentas guardadas. */
async function closeActiveAccount(): Promise<void> {
  const { savedAccounts, logout } = useAuthStore.getState()
  await fetch("/api/auth/logout", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ remainingUserIds: savedAccounts.map((account) => account.user.id) }),
  }).catch(() => {
    // Ignorar errores: la sesión local se cierra de todos modos.
  })
  logout()
}
