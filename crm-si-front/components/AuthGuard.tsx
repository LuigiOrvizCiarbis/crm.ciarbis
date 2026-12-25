"use client"

import { useEffect, useState } from "react"
import { useRouter, usePathname } from "next/navigation"
import { useAuthStore } from "@/store/useAuthStore"
import { Loader2 } from "lucide-react"
import { authOnlyRoutes, isRouteMatch, publicRoutes, trialExpiredAllowedRoutes, unverifiedAllowedRoutes } from "@/lib/routes"
import { isTrialExpired } from "@/lib/trial"
import { useConfigStore } from "@/store/useConfigStore"
import { firstAccessibleSection } from "@/lib/section-access"
import { clearWorkspaceId, setWorkspaceId, workspaceHeaders } from "@/lib/api/auth-token"
import { discardActiveAccount } from "@/lib/account-session"

interface AuthGuardProps {
  children: React.ReactNode
}

export function AuthGuard({ children }: AuthGuardProps) {
  const router = useRouter()
  const pathname = usePathname()
  const { isAuthenticated, emailVerified, _hasHydrated, setEmailVerified, updateUser, setRoleAndPermissions, setWorkspaces } = useAuthStore()
  const [isChecking, setIsChecking] = useState(true)
  const [hasCompletedInitialCheck, setHasCompletedInitialCheck] = useState(false)
  const [refreshNonce, setRefreshNonce] = useState(0)

  const isPublicRoute = isRouteMatch(pathname, publicRoutes)
  const isAuthOnlyRoute = isRouteMatch(pathname, authOnlyRoutes)
  const isUnverifiedAllowed = isRouteMatch(pathname, unverifiedAllowedRoutes)
  const isTrialExpiredAllowed = isRouteMatch(pathname, trialExpiredAllowedRoutes)

  // También cuando cambian sus canales o su rol: los permisos se aplican sin volver a entrar.
  useEffect(() => {
    const refresh = () => setRefreshNonce((value) => value + 1)
    window.addEventListener("focus", refresh)
    window.addEventListener("channel-access-changed", refresh)
    return () => {
      window.removeEventListener("focus", refresh)
      window.removeEventListener("channel-access-changed", refresh)
    }
  }, [])

  // Otra pestaña cambió de cuenta o la cerró: recargar evita que esta pestaña
  // reescriba en localStorage la sesión vieja que tiene en memoria.
  useEffect(() => {
    const syncAcrossTabs = (event: StorageEvent) => {
      if (event.key !== "auth-storage") return
      let storedUserId: number | null
      try {
        storedUserId = event.newValue ? JSON.parse(event.newValue)?.state?.user?.id ?? null : null
      } catch {
        return
      }
      if (storedUserId !== (useAuthStore.getState().user?.id ?? null)) {
        window.location.reload()
      } else {
        void useAuthStore.persist.rehydrate()
      }
    }
    window.addEventListener("storage", syncAcrossTabs)
    return () => window.removeEventListener("storage", syncAcrossTabs)
  }, [])

  useEffect(() => {
    // Esperar a que Zustand se hidrate desde localStorage
    if (!_hasHydrated) {
      return
    }

    const checkAuth = async () => {
      if (!hasCompletedInitialCheck) {
        setIsChecking(true)
      }
      
      // Si está autenticado y trata de acceder a login/register, redirigir,
      // salvo que esté agregando otra cuenta (/login?add=1).
      const isAddingAccount = pathname === "/login" && new URLSearchParams(window.location.search).get("add") === "1"
      if (isAuthenticated && isAuthOnlyRoute && !isAddingAccount) {
        if (emailVerified) {
          const { permissions, role } = useAuthStore.getState()
          router.replace(firstAccessibleSection(permissions, role)?.href ?? "/sin-acceso")
        } else {
          router.replace("/verify-email")
        }
        return
      }
      
      // Si no está autenticado y la ruta no es pública, redirigir a login
      if (!isAuthenticated && !isPublicRoute) {
        router.replace("/login")
        return
      }
      
      // Con sesión, verificar estado del usuario (el token viaja en la cookie httpOnly)
      if (isAuthenticated && !isPublicRoute) {
        try {
          let res = await fetch("/api/auth/me", {
            headers: workspaceHeaders(),
          })

          // Un workspace puede quedar obsoleto si el usuario cambió de cuenta,
          // fue removido del equipo (403), fue desactivado (423) o abrió un
          // enlace viejo. Eliminamos sólo el contexto y reintentamos sin header
          // para volver al tenant legado válido del usuario; no corresponde
          // invalidar su token.
          if (res.status === 403 || res.status === 423) {
            clearWorkspaceId()
            res = await fetch("/api/auth/me")
          }

          // Sólo estas respuestas dicen que la sesión no puede seguir: token
          // inválido (401) o sin workspace utilizable tras el reintento
          // (400/403/423). Un 5xx/502 (backend reiniciando durante un deploy)
          // o un 429 son transitorios: cerrar la sesión ahí deslogueaba todas
          // las cuentas en cada deploy.
          if (res.status === 400 || res.status === 401 || res.status === 403 || res.status === 423) {
            await discardActiveAccount()
            return
          }

          if (!res.ok) {
            setIsChecking(false)
            setHasCompletedInitialCheck(true)
            return
          }

          const data = await res.json()
          if (data.user?.tenant_id) setWorkspaceId(data.user.tenant_id)
          if (Array.isArray(data.workspaces)) setWorkspaces(data.workspaces)

          // Refrescar role y permissions desde el backend en cada chequeo
          if (data.role !== undefined || data.permissions !== undefined) {
            setRoleAndPermissions(data.role ?? null, data.permissions ?? [])
          }

          // Actualizar estado de verificación de email
          const isVerified = !!data.user?.email_verified_at
          if (isVerified !== emailVerified) {
            setEmailVerified(isVerified)
          }
          updateUser(data.user)

          // El idioma sólo se aplica desde el backend en el chequeo inicial
          // de la sesión. updateUser() de arriba mergea el `user` completo
          // (incluida `preferences`) en cada navegación — si aplicáramos el
          // idioma acá siempre, un cambio hecho en /perfil quedaría revertido
          // por el /me viejo en la primera navegación posterior al guardado.
          if (!hasCompletedInitialCheck) {
            const locale = data.user?.preferences?.locale
            if (locale === "es" || locale === "en") {
              const currentLanguage = useConfigStore.getState().language
              if (currentLanguage !== locale) {
                useConfigStore.getState().setLanguage(locale)
              }
            }
          }

          // Si el email no está verificado y no está en ruta permitida, redirigir
          if (!isVerified && !isUnverifiedAllowed) {
            router.replace("/verify-email")
            return
          }

          const trialExpired = isTrialExpired(data.user?.tenant)

          // Trial vencido y no está en ruta permitida, redirigir a pantalla de bloqueo
          if (isVerified && trialExpired && !isTrialExpiredAllowed) {
            router.replace("/trial-expired")
            return
          }

          // Trial ya no está vencido (upgrade) y sigue en la pantalla de bloqueo
          if (isVerified && !trialExpired && pathname === "/trial-expired") {
            router.replace(firstAccessibleSection(data.permissions ?? [], data.role ?? null)?.href ?? "/sin-acceso")
            return
          }
        } catch {
          // Error de red, permitir continuar
        }
      }
      
      setIsChecking(false)
      setHasCompletedInitialCheck(true)
    }
    
    checkAuth()
  }, [
    pathname,
    isAuthenticated,
    emailVerified,
    router,
    _hasHydrated,
    setEmailVerified,
    updateUser,
    setRoleAndPermissions,
    setWorkspaces,
    hasCompletedInitialCheck,
    isPublicRoute,
    isAuthOnlyRoute,
    isUnverifiedAllowed,
    isTrialExpiredAllowed,
    refreshNonce,
  ])

  // Las rutas públicas se renderizan siempre: no dependen del estado de auth y
  // deben quedar en el HTML inicial para los crawlers.
  if (isPublicRoute) {
    return <>{children}</>
  }

  // Mostrar loader mientras se hidrata o verifica autenticación
  if (!_hasHydrated || (isChecking && !hasCompletedInitialCheck) || !isAuthenticated) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-background">
        <div className="flex flex-col items-center gap-4">
          <Loader2 className="w-8 h-8 animate-spin text-primary" />
          <p className="text-sm text-muted-foreground">Cargando...</p>
        </div>
      </div>
    )
  }

  return <>{children}</>
}
