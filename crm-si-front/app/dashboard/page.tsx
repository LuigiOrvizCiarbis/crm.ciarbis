"use client"

import { useEffect, useMemo, useState, type ReactNode } from "react"
import { useRouter } from "next/navigation"
import { format, startOfMonth } from "date-fns"
import { useAuthStore } from "@/store/useAuthStore"
import { SidebarLayout } from "@/components/SidebarLayout"
import { BrandPilot } from "@/components/brand/BrandPilot"
import { ALL, DEFAULT_PIPELINE, DashboardCompactHeader, type DashboardRange } from "@/components/dashboard-compact-header"
import { MetricsCards } from "@/components/metrics-cards"
import { StalledStages } from "@/components/dashboard/StalledStages"
import { FunnelSection } from "@/components/dashboard/FunnelSection"
import { TagBreakdown } from "@/components/dashboard/TagBreakdown"
import { AdBreakdown } from "@/components/dashboard/AdBreakdown"
import { CustomFieldBreakdown } from "@/components/dashboard/CustomFieldBreakdown"
import { NewOpportunitiesTrend } from "@/components/dashboard/NewOpportunitiesTrend"
import { ChannelBreakdown } from "@/components/dashboard/ChannelBreakdown"
import { BranchComparisonSection, useBranchComparisonVisible } from "@/components/dashboard/BranchComparisonSection"
import { SortableDashboard } from "@/components/dashboard/SortableDashboard"
import { DashboardSectionTabs, useDashboardSection } from "@/components/dashboard/DashboardSectionTabs"
import { TeamEfficiency } from "@/components/dashboard/TeamEfficiency"
import { AiImpact } from "@/components/dashboard/AiImpact"
import { RevenueSection } from "@/components/dashboard/RevenueSection"
import { SellerPerformance } from "@/components/dashboard/SellerPerformance"
import { MessageCostsSection } from "@/components/dashboard/MessageCostsSection"
import { Button } from "@/components/ui/button"
import { useDashboardMetrics } from "@/hooks/useDashboardMetrics"
import { useDashboardOrder } from "@/hooks/useDashboardOrder"
import { useTranslation } from "@/hooks/useTranslation"
import { useIsOwner, usePermission } from "@/hooks/usePermission"
import type { DashboardFilters, DashboardPeriodo } from "@/lib/api/dashboard"
import { DASHBOARD_SECTIONS, type DashboardModuleId } from "@/lib/dashboard-layout"

export default function Dashboard() {
  const router = useRouter()
  const { isAuthenticated } = useAuthStore()
  const { t } = useTranslation()
  const canViewTeamAnalytics = usePermission("analytics.view_team")
  const isOwner = useIsOwner()
  const canManageStages = usePermission("pipeline_stages.manage")

  const [periodo, setPeriodo] = useState<DashboardPeriodo>("este-mes")
  const [canal, setCanal] = useState(ALL)
  const [owner, setOwner] = useState(ALL)
  const [pipeline, setPipeline] = useState(DEFAULT_PIPELINE)
  const [sucursal, setSucursal] = useState(ALL)
  const [etiqueta, setEtiqueta] = useState(ALL)
  const [difusion, setDifusion] = useState(ALL)
  const [range, setRange] = useState<DashboardRange>(() => ({
    desde: format(startOfMonth(new Date()), "yyyy-MM-dd"),
    hasta: format(new Date(), "yyyy-MM-dd"),
  }))

  useEffect(() => {
    if (!isAuthenticated) {
      router.replace("/login")
    }
  }, [isAuthenticated, router])

  // Sin sucursal: la comparativa no se vuelve a pedir al cambiarla, porque siempre muestra todas.
  const comparisonFilters = useMemo<DashboardFilters>(
    () => ({
      periodo,
      canal: canal === ALL ? null : canal,
      owner: owner === ALL ? null : owner,
      // "todos" y "default" los entiende el backend tal cual.
      pipeline,
      etiqueta: etiqueta === ALL ? null : etiqueta,
      difusion: difusion === ALL ? null : difusion,
      desde: periodo === "personalizado" ? range.desde : null,
      hasta: periodo === "personalizado" ? range.hasta : null,
    }),
    [periodo, canal, owner, pipeline, etiqueta, difusion, range]
  )
  const filters = useMemo<DashboardFilters>(
    () => ({ ...comparisonFilters, sucursal: sucursal === ALL ? null : sucursal }),
    [comparisonFilters, sucursal]
  )

  const { data, isLoading, error, refresh } = useDashboardMetrics(filters)
  const { order, customized, move, reset } = useDashboardOrder()
  const [section, setSection] = useDashboardSection()
  const branchesVisible = useBranchComparisonVisible()
  // El backend sólo manda el bloque de IA a quien ve todo el equipo.
  const aiVisible = !error && Boolean(data?.ai || (isLoading && (isOwner || canViewTeamAnalytics)))

  const modules: Partial<Record<DashboardModuleId, ReactNode>> = {
    ...(!error && {
      kpis: (
        <MetricsCards
          kpis={data?.kpis}
          previous={data?.previous}
          trends={data?.trends as Record<string, number> | undefined}
          isLoading={isLoading}
        />
      ),
      funnel: <FunnelSection funnel={data?.funnel} isLoading={isLoading} />,
      stalled: <StalledStages stages={data?.stages} staleAfterDays={data?.stale_after_days} isLoading={isLoading} />,
      trend: <NewOpportunitiesTrend series={data?.daily_series} isLoading={isLoading} />,
      channels: <ChannelBreakdown channels={data?.omnichannel} isLoading={isLoading} />,
      tags: <TagBreakdown tags={data?.tags} isLoading={isLoading} />,
      ads: <AdBreakdown ads={data?.ads} isLoading={isLoading} />,
      // Sin campos de opción no hay nada que mostrar: la sección no ocupa lugar.
      ...((isLoading && !data) || (data?.custom_fields?.length ?? 0) > 0
        ? { "custom-fields": <CustomFieldBreakdown fields={data?.custom_fields} isLoading={isLoading} /> }
        : {}),
      revenue: (
        <RevenueSection
          revenue={data?.revenue}
          isLoading={isLoading}
          goalApplies={periodo === "este-mes" || periodo === "este-trimestre" || periodo === "este-ano"}
          narrowed={canal !== ALL || owner !== ALL || sucursal !== ALL || etiqueta !== ALL || difusion !== ALL}
          collectionsIgnoreFilters={canal !== ALL || owner !== ALL || pipeline !== DEFAULT_PIPELINE}
          canSetGoal={isOwner || canViewTeamAnalytics}
          canSetProbabilities={isOwner || canManageStages}
        />
      ),
      efficiency: <TeamEfficiency efficiency={data?.efficiency} isLoading={isLoading} canEditGoals={isOwner || canViewTeamAnalytics} />,
    }),
    // Pide sus datos y maneja sus errores por su cuenta.
    sellers: <SellerPerformance filters={filters} />,
    // Tiene su propio período (por mes): no sigue el encabezado.
    "message-costs": <MessageCostsSection />,
    ...(aiVisible && {
      ai: <AiImpact ai={data?.ai} isLoading={isLoading} ignoresFilters={owner !== ALL || pipeline !== DEFAULT_PIPELINE} />,
    }),
    ...(branchesVisible && {
      branches: <BranchComparisonSection filters={comparisonFilters} selectedBranchId={sucursal === ALL ? null : Number(sucursal)} />,
    }),
  }
  // Pestañas sólo para subsecciones con algo visible; una elegida que hoy no tiene nada vuelve a "Todo".
  const availableSections = DASHBOARD_SECTIONS.filter((group) => group.modules.some((id) => modules[id] != null)).map((group) => group.id)
  const shownSection = section !== "all" && availableSections.includes(section) ? section : "all"

  if (!isAuthenticated) {
    return null
  }

  return (
    <SidebarLayout>
      <BrandPilot />
      <DashboardCompactHeader
        periodo={periodo}
        onPeriodoChange={setPeriodo}
        canal={canal}
        onCanalChange={setCanal}
        owner={owner}
        onOwnerChange={setOwner}
        pipeline={pipeline}
        onPipelineChange={setPipeline}
        sucursal={sucursal}
        onSucursalChange={setSucursal}
        etiqueta={etiqueta}
        onEtiquetaChange={setEtiqueta}
        difusion={difusion}
        onDifusionChange={setDifusion}
        range={range}
        onRangeChange={setRange}
        customized={customized}
        onResetOrder={reset}
      />

      {/* Una sola vista que responde "cómo viene el negocio y dónde actuar". Los módulos
          dependen de la misma consulta de métricas; sucursales carga aparte. */}
      <div className="mx-auto w-full max-w-[1400px] space-y-6 px-4 py-6 md:px-6 lg:px-8 lg:py-8">
        {error && (
          <div role="alert" className="flex flex-wrap items-center gap-3 rounded-xl border border-destructive/30 bg-destructive/10 px-5 py-4 text-sm">
            <span className="font-medium text-destructive">{t("dashboard.errors.loadFailed")}</span>
            <span className="text-foreground">{error}</span>
            <Button variant="outline" size="sm" className="ml-auto" onClick={refresh}>
              {t("dashboard.errors.retry")}
            </Button>
          </div>
        )}
        {availableSections.length > 1 && (
          <DashboardSectionTabs value={shownSection} onChange={setSection} available={availableSections} />
        )}
        <SortableDashboard order={order} onMove={move} section={shownSection} modules={modules} />
      </div>
    </SidebarLayout>
  )
}
