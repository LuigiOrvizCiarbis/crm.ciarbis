import { useAuthStore } from "@/store/useAuthStore"
import { DEFAULT_TIMEZONE } from "@/lib/report-periods"

/** Zona horaria del tenant para los Períodos; la de la app mientras no se conozca. */
export function useTenantTimezone(): string {
  return useAuthStore((state) => state.user?.tenant?.timezone) || DEFAULT_TIMEZONE
}
