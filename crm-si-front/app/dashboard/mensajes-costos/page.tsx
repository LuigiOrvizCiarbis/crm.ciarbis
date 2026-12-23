"use client"

import { useEffect } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { ArrowLeft } from "lucide-react"
import { useAuthStore } from "@/store/useAuthStore"
import { SidebarLayout } from "@/components/SidebarLayout"
import { BrandPilot } from "@/components/brand/BrandPilot"
import { MessageCostsSection } from "@/components/dashboard/MessageCostsSection"
import { useTranslation } from "@/hooks/useTranslation"

/** Mensajes y costos a pantalla completa: el acceso desde Difusiones. También está como módulo de Métricas. */
export default function MessageCostsPage() {
  const router = useRouter()
  const { isAuthenticated } = useAuthStore()
  const { t } = useTranslation()

  useEffect(() => {
    if (!isAuthenticated) router.replace("/login")
  }, [isAuthenticated, router])

  if (!isAuthenticated) return null

  return (
    <SidebarLayout>
      <BrandPilot />
      <div className="mx-auto w-full max-w-[1100px] space-y-4 px-4 py-6 md:px-6 lg:px-8 lg:py-8">
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
          <Link href="/dashboard" className="inline-flex items-center gap-1 text-muted-foreground hover:text-foreground">
            <ArrowLeft className="size-4" aria-hidden="true" />
            {t("dashboard.messageCosts.backToMetrics")}
          </Link>
          <Link href="/difusiones" className="text-muted-foreground hover:text-foreground">
            {t("dashboard.messageCosts.goToBroadcasts")}
          </Link>
        </div>
        <MessageCostsSection />
      </div>
    </SidebarLayout>
  )
}
