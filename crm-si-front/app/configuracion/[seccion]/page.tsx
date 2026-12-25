"use client"

import { useEffect } from "react"
import { useParams, useRouter } from "next/navigation"

import { SettingsPageView } from "@/components/config/SettingsShell"
import { SETTINGS_ROOT } from "@/components/config/settings-pages"
import { HIDDEN_SETTINGS_SLUGS } from "@/lib/features"

export default function ConfiguracionSeccionPage() {
  const { seccion } = useParams<{ seccion: string }>()
  const router = useRouter()
  const hidden = HIDDEN_SETTINGS_SLUGS.includes(seccion)

  // Una sección apagada (Cobranza, por ahora) no muestra "no encontrada": vuelve a Ajustes.
  useEffect(() => {
    if (hidden) router.replace(SETTINGS_ROOT)
  }, [hidden, router])

  if (hidden) return null
  return <SettingsPageView slug={seccion} />
}
