"use client"

import { useEffect, useState } from "react"
import { differenceInCalendarDays, parseISO } from "date-fns"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { useIsOwner, usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"
import { getChannels } from "@/lib/api/channels"
import { getDashboardBroadcasts, type DashboardBroadcastOption, type DashboardPeriodo } from "@/lib/api/dashboard"
import { getPipelines, type Pipeline } from "@/lib/api/pipeline"
import { getTags, type Tag } from "@/lib/api/tags"
import { fetchUsers, type SystemUser } from "@/lib/api/users"
import type { Channel } from "@/data/types"
import { useBranchesStore } from "@/store/useBranchesStore"
import { PageHeader } from "@/components/shell/PageHeader"

/** Valor de los selects que significa "sin filtro"; el backend lo ignora igual que un vacío. */
export const ALL = "todos"
/** El embudo principal, sin conocer su id todavía: el backend lo resuelve. */
export const DEFAULT_PIPELINE = "default"

/** Rango del período "personalizado", en yyyy-MM-dd. */
export interface DashboardRange {
  desde: string
  hasta: string
}

/** El backend rechaza rangos invertidos o de más de 366 días; acá se evita pedirlos. */
function isValidRange({ desde, hasta }: DashboardRange): boolean {
  return desde !== "" && hasta !== "" && desde <= hasta && differenceInCalendarDays(parseISO(hasta), parseISO(desde)) <= 365
}

interface DashboardCompactHeaderProps {
  periodo: DashboardPeriodo
  onPeriodoChange: (value: DashboardPeriodo) => void
  canal: string
  onCanalChange: (value: string) => void
  owner: string
  onOwnerChange: (value: string) => void
  pipeline: string
  onPipelineChange: (value: string) => void
  sucursal: string
  onSucursalChange: (value: string) => void
  etiqueta: string
  onEtiquetaChange: (value: string) => void
  difusion: string
  onDifusionChange: (value: string) => void
  range: DashboardRange
  onRangeChange: (range: DashboardRange) => void
  /** El usuario tiene un orden propio de secciones: ofrece volver al de fábrica. */
  customized: boolean
  onResetOrder: () => void
}

const triggerClass = "h-9 w-full text-sm sm:w-auto sm:min-w-[9.5rem]"

export function DashboardCompactHeader({ periodo, onPeriodoChange, canal, onCanalChange, owner, onOwnerChange, pipeline, onPipelineChange, sucursal, onSucursalChange, etiqueta, onEtiquetaChange, difusion, onDifusionChange, range, onRangeChange, customized, onResetOrder }: DashboardCompactHeaderProps) {
  const { t } = useTranslation()
  const canViewTeam = usePermission("analytics.view_team")
  const isOwner = useIsOwner()
  const canViewAllBranchesPermission = usePermission("branches.view_all")
  // Quien está atado a una sucursal ya ve sólo la suya: el filtro es para quien ve todas.
  const canViewAllBranches = isOwner || canViewAllBranchesPermission
  const { branches, loaded: branchesLoaded, fetch: fetchBranches } = useBranchesStore()
  const [channels, setChannels] = useState<Channel[]>([])
  const [team, setTeam] = useState<SystemUser[]>([])
  const [pipelines, setPipelines] = useState<Pipeline[]>([])
  const [tags, setTags] = useState<Tag[]>([])
  const [broadcasts, setBroadcasts] = useState<DashboardBroadcastOption[]>([])
  // Borrador de las fechas: un rango inválido se muestra pero no se aplica al Panel.
  const [draft, setDraft] = useState<DashboardRange>(range)
  const [syncedRange, setSyncedRange] = useState<DashboardRange>(range)
  if (syncedRange !== range) {
    setSyncedRange(range)
    setDraft(range)
  }
  const draftValid = isValidRange(draft)
  const changeDraft = (next: DashboardRange) => {
    setDraft(next)
    if (isValidRange(next)) onRangeChange(next)
  }

  // Los filtros son opcionales: si la lista no carga, el control no aparece y el Panel sigue con
  // "todos". El backend sólo acepta IDs numéricos, así que no hay opciones fijas posibles.
  useEffect(() => {
    let cancelled = false
    getChannels().then((items) => { if (!cancelled) setChannels(items) }).catch(() => {})
    return () => { cancelled = true }
  }, [])

  useEffect(() => {
    let cancelled = false
    getPipelines().then((items) => { if (!cancelled) setPipelines(items) }).catch(() => {})
    return () => { cancelled = true }
  }, [])

  useEffect(() => {
    let cancelled = false
    getTags().then((items) => { if (!cancelled) setTags(items) }).catch(() => {})
    return () => { cancelled = true }
  }, [])

  // Sólo las campañas que ya empezaron a enviarse. Sin permiso para ver plantillas el pedido
  // falla y el filtro no aparece.
  useEffect(() => {
    let cancelled = false
    getDashboardBroadcasts()
      .then((items) => { if (!cancelled) setBroadcasts(items) })
      .catch(() => {})
    return () => { cancelled = true }
  }, [])

  useEffect(() => {
    if (!canViewTeam) return
    let cancelled = false
    fetchUsers().then((items) => { if (!cancelled) setTeam(items) }).catch(() => {})
    return () => { cancelled = true }
  }, [canViewTeam])

  useEffect(() => {
    if (canViewAllBranches && !branchesLoaded) fetchBranches()
  }, [canViewAllBranches, branchesLoaded, fetchBranches])

  const showBranch = canViewAllBranches && branches.length > 1
  const showPipeline = pipelines.length > 1
  const showChannel = channels.length > 1
  const showOwner = canViewTeam && team.length > 1
  const showTag = tags.length > 0
  const showBroadcast = broadcasts.length > 0
  const showDates = periodo === "personalizado"
  // En el teléfono van de a dos por fila; en un grupo impar, el primero ocupa la fila entera.
  // La fila de fechas ocupa siempre la fila entera: parte los filtros en dos grupos.
  const visible = { branch: showBranch, pipeline: showPipeline, periodo: true, channel: showChannel, owner: showOwner, tag: showTag, broadcast: showBroadcast }
  type FilterKey = keyof typeof visible
  const before = (["branch", "pipeline", "periodo"] as const).filter((key) => visible[key])
  const after = (["channel", "owner", "tag", "broadcast"] as const).filter((key) => visible[key])
  const groups: FilterKey[][] = showDates ? [before, after] : [[...before, ...after]]
  // Solo, sin nada más en la grilla, el período queda a media fila (como siempre).
  const gridItems = before.length + after.length + Number(showDates)
  const fullRow = new Set(gridItems > 1 ? groups.filter((group) => group.length % 2 === 1).map((group) => group[0]) : [])
  const spanIfFirst = (key: FilterKey) => fullRow.has(key) && "col-span-2"
  // "default" no es una opción del menú: se muestra como el embudo principal.
  const pipelineValue = pipeline === DEFAULT_PIPELINE ? String(pipelines.find((item) => item.is_default)?.id ?? "") : pipeline

  // Los mismos filtros en la barra del teléfono y en el header (sólo se monta una de las dos).
  const renderSelects = (cls: string, grid: boolean) => (
    <>
          {showBranch && (
            <Select value={sucursal} onValueChange={onSucursalChange}>
              <SelectTrigger className={cn(cls, grid && spanIfFirst("branch"))} aria-label={t("dashboard.filters.branch")}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{t("dashboard.filters.allBranches")}</SelectItem>
                {branches.map((item) => (
                  <SelectItem key={item.id} value={String(item.id)}>{item.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}

          {showPipeline && (
            <Select value={pipelineValue} onValueChange={onPipelineChange}>
              <SelectTrigger className={cn(cls, grid && spanIfFirst("pipeline"))} aria-label={t("dashboard.filters.pipeline")}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{t("dashboard.filters.allPipelines")}</SelectItem>
                {pipelines.map((item) => (
                  <SelectItem key={item.id} value={String(item.id)}>{item.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}

          <Select value={periodo} onValueChange={(value) => onPeriodoChange(value as DashboardPeriodo)}>
            <SelectTrigger
              className={cn(cls, grid && spanIfFirst("periodo"))}
              aria-label={t("dashboard.filters.period")}
            >
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="hoy">{t("dashboard.filters.today")}</SelectItem>
              <SelectItem value="esta-semana">{t("dashboard.filters.thisWeek")}</SelectItem>
              <SelectItem value="esta-quincena">{t("dashboard.filters.thisFortnight")}</SelectItem>
              <SelectItem value="este-mes">{t("dashboard.filters.thisMonth")}</SelectItem>
              <SelectItem value="este-trimestre">{t("dashboard.filters.thisQuarter")}</SelectItem>
              <SelectItem value="este-ano">{t("dashboard.filters.thisYear")}</SelectItem>
              <SelectItem value="personalizado">{t("dashboard.filters.custom")}</SelectItem>
            </SelectContent>
          </Select>

          {showDates && (
            <div className="col-span-2 flex flex-col gap-1 sm:col-span-1">
              <div className="flex items-center gap-2">
                <Input
                  type="date"
                  className="h-9 w-full sm:w-auto"
                  aria-label={t("dashboard.filters.from")}
                  aria-invalid={!draftValid || undefined}
                  value={draft.desde}
                  max={draft.hasta || undefined}
                  onChange={(event) => changeDraft({ ...draft, desde: event.target.value })}
                />
                <Input
                  type="date"
                  className="h-9 w-full sm:w-auto"
                  aria-label={t("dashboard.filters.to")}
                  aria-invalid={!draftValid || undefined}
                  value={draft.hasta}
                  min={draft.desde || undefined}
                  onChange={(event) => changeDraft({ ...draft, hasta: event.target.value })}
                />
              </div>
              {!draftValid && <p role="alert" className="text-xs text-destructive">{t("dashboard.filters.invalidRange")}</p>}
            </div>
          )}

          {showChannel && (
            <Select value={canal} onValueChange={onCanalChange}>
              <SelectTrigger className={cn(cls, grid && spanIfFirst("channel"))} aria-label={t("dashboard.filters.channel")}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{t("dashboard.filters.allChannels")}</SelectItem>
                {channels.map((channel) => (
                  <SelectItem key={channel.id} value={String(channel.id)}>{channel.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}

          {showOwner && (
            <Select value={owner} onValueChange={onOwnerChange}>
              <SelectTrigger className={cn(cls, grid && spanIfFirst("owner"))} aria-label={t("dashboard.filters.salesperson")}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{t("dashboard.filters.allTeam")}</SelectItem>
                {team.map((user) => (
                  <SelectItem key={user.id} value={String(user.id)}>{user.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}

          {showTag && (
            <Select value={etiqueta} onValueChange={onEtiquetaChange}>
              <SelectTrigger className={cn(cls, grid && spanIfFirst("tag"))} aria-label={t("dashboard.filters.tag")}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{t("dashboard.filters.allTags")}</SelectItem>
                {tags.map((tag) => (
                  <SelectItem key={tag.id} value={String(tag.id)}>{tag.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}

          {showBroadcast && (
            <Select value={difusion} onValueChange={onDifusionChange}>
              <SelectTrigger className={cn(cls, grid && spanIfFirst("broadcast"))} aria-label={t("dashboard.filters.broadcast")}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{t("dashboard.filters.allBroadcasts")}</SelectItem>
                {broadcasts.map((campaign) => (
                  <SelectItem key={campaign.id} value={String(campaign.id)}>{campaign.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
    </>
  )

  // Teléfono: la barra de siempre (no hay header global).
  const mobileBar = (
    <header className="border-b border-border bg-background">
      <div className="mx-auto flex w-full max-w-[1400px] flex-col gap-4 px-4 py-5 md:px-6 lg:flex-row lg:items-end lg:justify-between lg:px-8">
        <div className="flex items-center gap-3">
          <h1 className="text-2xl font-semibold tracking-tight">{t("dashboard.title")}</h1>
          {customized && (
            <Button variant="ghost" size="sm" onClick={onResetOrder}>
              {t("dashboard.layout.reset")}
            </Button>
          )}
        </div>

        {/* De lo más amplio a lo más fino: sucursal, embudo, período, canal, vendedor, etiqueta, difusión. */}
        <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center">
          {renderSelects(triggerClass, true)}
        </div>
      </div>
    </header>
  )

  // Tablet y desktop: título, filtros (compactos, se achican con "…") y "Restablecer orden" dentro del
  // header global.
  return (
    <PageHeader
      title={t("dashboard.title")}
      controls={renderSelects("h-8 w-auto min-w-0 max-w-[11rem] shrink text-sm [&>span]:truncate", false)}
      actions={customized ? (
        <Button variant="ghost" size="sm" className="h-8" onClick={onResetOrder}>
          {t("dashboard.layout.reset")}
        </Button>
      ) : undefined}
      mobile={mobileBar}
    />
  )
}
