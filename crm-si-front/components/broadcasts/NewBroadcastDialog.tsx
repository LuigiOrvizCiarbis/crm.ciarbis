"use client"

import { useEffect, useMemo, useState } from "react"
import {
  AlertTriangle,
  ArrowLeft,
  ArrowRight,
  CalendarDays,
  Check,
  Clock3,
  FileUp,
  Info,
  Loader2,
  MessageCircle,
  Plus,
  Send,
  Trash2,
} from "lucide-react"

import { TemplateHeaderPreview } from "@/components/broadcasts/TemplateHeaderPreview"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Checkbox } from "@/components/ui/checkbox"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { StatStrip } from "@/components/ui/stat-strip"
import { Channel, WhatsAppTemplate } from "@/data/types"
import { PipelineStage } from "@/lib/api/pipeline"
import { CONTACT_TYPES, type ContactType } from "@/lib/api/contacts"
import { useContactTypeLabel } from "@/components/contacts/ContactType"
import { useTranslation } from "@/hooks/useTranslation"
import { Tag } from "@/lib/api/tags"
import { ContactField } from "@/lib/api/contact-fields"
import { BroadcastConfirmationRequiredError, BroadcastEstimate, BroadcastFilter, BroadcastPayload, createBroadcast, estimateBroadcast } from "@/lib/api/broadcasts"
import { uploadTemplateMedia } from "@/lib/api/templates"
import { formatCurrency } from "@/lib/currency"
import {
  buildSendComponents,
  buildTemplatePreview,
  defaultParamSource,
  extractBodyParams,
  getHeaderMediaFormat,
  getQuickReplyButtons,
  hasUnsupportedParams,
  normalizeMediaUrl,
  resolveParamValue,
  ParamSource,
  templateCategoryLabel,
} from "@/lib/whatsapp-templates"
import { useToast } from "@/components/Toast"
import { VariableButtons, insertAtCursor } from "@/components/chat/VariableButtons"
import { cn } from "@/lib/utils"

type FieldOption = Pick<ContactField, "key" | "label" | "type">

interface NewBroadcastDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  channel: Channel
  templates: WhatsAppTemplate[]
  initialTemplateId: number | null
  stages: PipelineStage[]
  tags: Tag[]
  fields: FieldOption[]
  onCreated: () => Promise<void>
}

const steps = ["Plantilla", "Audiencia", "Lanzamiento"]
const intervals: Array<{ value: BroadcastPayload["interval_seconds"]; label: string }> = [
  { value: 0, label: "Todos juntos" },
  { value: 15, label: "Cada 15 segundos" },
  { value: 30, label: "Cada 30 segundos" },
  { value: 60, label: "Cada 1 minuto" },
  { value: 120, label: "Cada 2 minutos" },
]

export function NewBroadcastDialog({ open, onOpenChange, channel, templates, initialTemplateId, stages, tags, fields, onCreated }: NewBroadcastDialogProps) {
  const { addToast } = useToast()
  const approvedTemplates = useMemo(() => templates.filter((template) => template.status === "APPROVED" && !hasUnsupportedParams(template.components)), [templates])
  const [step, setStep] = useState(0)
  const [templateId, setTemplateId] = useState<number | null>(null)
  const [name, setName] = useState("")
  const [paramSources, setParamSources] = useState<ParamSource[]>([])
  const [paramValues, setParamValues] = useState<string[]>([])
  const [mediaFile, setMediaFile] = useState<File | null>(null)
  const [mediaUrl, setMediaUrl] = useState("")
  const [stageId, setStageId] = useState<string>("all")
  const [tagIds, setTagIds] = useState<number[]>([])
  const [excludedTagIds, setExcludedTagIds] = useState<number[]>([])
  const [contactTypes, setContactTypes] = useState<ContactType[]>([])
  const { t } = useTranslation()
  const contactTypeLabel = useContactTypeLabel()
  const [customFilters, setCustomFilters] = useState<BroadcastFilter[]>([])
  /** Índice del botón de respuesta rápida → id de la etiqueta que asigna. */
  const [replyTags, setReplyTags] = useState<Record<number, number>>({})
  const [launch, setLaunch] = useState<"now" | "scheduled">("now")
  const [scheduledAt, setScheduledAt] = useState("")
  const [intervalSeconds, setIntervalSeconds] = useState<BroadcastPayload["interval_seconds"]>(0)
  const [estimate, setEstimate] = useState<BroadcastEstimate | null>(null)
  const [estimating, setEstimating] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  const [includeWithoutConsent, setIncludeWithoutConsent] = useState(false)
  const [acknowledgeAudienceSize, setAcknowledgeAudienceSize] = useState(false)
  const [acknowledgeMessagingLimit, setAcknowledgeMessagingLimit] = useState(false)
  const [audienceSizeConfirmationRequired, setAudienceSizeConfirmationRequired] = useState(false)

  const selectedTemplate = approvedTemplates.find((template) => template.id === templateId) ?? null
  const allTagIds = useMemo(() => tags.map((tag) => tag.id), [tags])
  const allIncludedTagsSelected = tags.length > 0 && tagIds.length === tags.length
  const allExcludedTagsSelected = tags.length > 0 && excludedTagIds.length === tags.length
  const bodyParams = useMemo(() => selectedTemplate ? extractBodyParams(selectedTemplate.components) : { names: [], named: false }, [selectedTemplate])
  const mediaFormat = selectedTemplate ? getHeaderMediaFormat(selectedTemplate.components) : null
  const quickReplyButtons = useMemo(() => selectedTemplate ? getQuickReplyButtons(selectedTemplate.components) : [], [selectedTemplate])
  const normalizedMediaUrl = normalizeMediaUrl(mediaUrl)
  const mediaUrlInvalid = !mediaFile && mediaUrl.trim() !== "" && normalizedMediaUrl === null
  const hasDefaultHeader = Boolean(selectedTemplate?.default_header_asset_id)

  useEffect(() => {
    if (!open) return
    const selectedId = approvedTemplates.some((template) => template.id === initialTemplateId)
      ? initialTemplateId
      : approvedTemplates[0]?.id ?? null
    setStep(0)
    setTemplateId(selectedId)
    setName("")
    setStageId("all")
    setTagIds([])
    setExcludedTagIds([])
    setContactTypes([])
    setCustomFilters([])
    setReplyTags({})
    setLaunch("now")
    setScheduledAt("")
    setIntervalSeconds(0)
    setEstimate(null)
    setMediaFile(null)
    setMediaUrl("")
    setIncludeWithoutConsent(false)
    setAcknowledgeAudienceSize(false)
    setAcknowledgeMessagingLimit(false)
  }, [approvedTemplates, initialTemplateId, open])

  useEffect(() => {
    const names = selectedTemplate ? extractBodyParams(selectedTemplate.components).names : []
    setParamSources(names.map(defaultParamSource))
    setParamValues(names.map(() => ""))
    setMediaFile(null)
    setMediaUrl("")
    setReplyTags({})
  }, [selectedTemplate])

  const filters = useMemo(() => ({
    ...(stageId !== "all" ? { pipeline_stage_id: Number(stageId) } : {}),
    ...(tagIds.length ? { tag_ids: tagIds } : {}),
    ...(excludedTagIds.length ? { excluded_tag_ids: excludedTagIds } : {}),
    ...(contactTypes.length ? { contact_types: contactTypes } : {}),
    ...(customFilters.length ? { custom_filters: customFilters } : {}),
  }), [contactTypes, customFilters, excludedTagIds, stageId, tagIds])

  const basePayload = (): BroadcastPayload => ({
    name: name.trim() || "Nueva difusión",
    channel_id: channel.id,
    template_id: templateId as number,
    components: [],
    filters,
    reply_tags: Object.entries(replyTags).map(([buttonIndex, tagId]) => ({ button_index: Number(buttonIndex), tag_id: tagId })),
    launch,
    ...(launch === "scheduled" && scheduledAt ? { scheduled_at: new Date(scheduledAt).toISOString() } : {}),
    interval_seconds: intervalSeconds,
    // La decisión se toma en el resumen, con la cantidad a la vista: incluirlos
    // ya es reconocer el riesgo, así que no se pregunta dos veces.
    include_without_consent: includeWithoutConsent,
    acknowledge_consent_risk: includeWithoutConsent,
    acknowledge_audience_size: acknowledgeAudienceSize,
    acknowledge_messaging_limit: acknowledgeMessagingLimit,
  })

  const requestEstimate = (include: boolean) => estimateBroadcast({
    ...basePayload(),
    include_without_consent: include,
    acknowledge_consent_risk: include,
    launch: "now",
    scheduled_at: undefined,
  })

  const templateReady = selectedTemplate
    && paramValues.every((value, index) => paramSources[index] !== "custom" || value.trim().length > 0)
    && (!mediaFormat || mediaFile !== null || normalizedMediaUrl !== null || hasDefaultHeader)
    && !mediaUrlInvalid
  const audienceReady = name.trim().length > 0 && customFilters.every((filter) =>
    typeof filter.value === "string" ? filter.value.trim().length > 0 : Boolean(filter.value.from || filter.value.to)
  )
  const launchReady = launch === "now" || Boolean(scheduledAt && new Date(scheduledAt) > new Date())

  const goForward = async () => {
    if (step === 0 && templateReady) {
      setStep(1)
      return
    }
    if (step === 1 && audienceReady) {
      setEstimating(true)
      try {
        const result = await requestEstimate(includeWithoutConsent)
        setEstimate(result)
        setStep(2)
      } catch (error) {
        addToast({ type: "error", title: error instanceof Error ? error.message : "No se pudo calcular la audiencia" })
      } finally {
        setEstimating(false)
      }
    }
  }

  const handleSubmit = async () => {
    if (!selectedTemplate || !estimate?.audience_count || !launchReady) return
    setSubmitting(true)
    try {
      let headerMedia: { id?: string; link?: string; filename?: string } | undefined
      if (mediaFormat && mediaFile) {
        const uploaded = await uploadTemplateMedia(channel.id, mediaFile)
        headerMedia = { id: uploaded.media_id, filename: mediaFile.name }
      } else if (mediaFormat && normalizedMediaUrl) {
        headerMedia = { link: normalizedMediaUrl }
      }

      const values = paramValues.map((value, index) => resolveParamValue(paramSources[index], value))
      const payload = basePayload()
      payload.components = buildSendComponents(selectedTemplate.components, values, headerMedia)
      await createBroadcast(payload)
      addToast({
        type: "success",
        title: launch === "now" ? "Difusión encolada" : "Difusión programada",
        description: `${estimate.audience_count.toLocaleString("es-AR")} contactos · ${formatCurrency(estimate.estimated_cost_usd, "USD")}`,
      })
      await onCreated()
    } catch (error) {
      // El back pide dos confirmaciones distintas (messaging limit, volumen)
      // y las devuelve en cascada: cada una que el usuario ya marcó viaja en
      // el payload del reintento, así que un solo click más adelante no
      // reabre las anteriores.
      if (error instanceof BroadcastConfirmationRequiredError) {
        if (error.messagingLimit) {
          addToast({ type: "error", title: "Supera el límite de mensajería de Meta", description: error.message })
        } else {
          setAudienceSizeConfirmationRequired(true)
          addToast({ type: "error", title: "Confirmá el tamaño de la audiencia", description: error.message })
        }
        return
      }
      addToast({ type: "error", title: error instanceof Error ? error.message : "No se pudo crear la difusión" })
    } finally {
      setSubmitting(false)
    }
  }

  const updateFilter = (index: number, patch: Partial<BroadcastFilter>) => {
    setCustomFilters((current) => current.map((filter, filterIndex) => filterIndex === index ? { ...filter, ...patch } : filter))
    setEstimate(null)
  }

  // Solo un campo custom de tipo Date o Number acepta operadores de rango —
  // mismo whitelist que BroadcastAudienceService::applyContactFilter en el
  // backend. Los campos estándar (name/phone/email/source) nunca los aceptan.
  const rangeableFieldType = (fieldKey: string): "date" | "number" | null => {
    const field = fields.find((f) => f.key === fieldKey)
    return field?.type === "date" || field?.type === "number" ? field.type : null
  }

  // Cambia audiencia, costo y messaging limit: se re-estima sin salir del
  // resumen y se piden de nuevo las confirmaciones que dependen del volumen.
  const toggleIncludeWithoutConsent = async (include: boolean) => {
    setIncludeWithoutConsent(include)
    setAcknowledgeAudienceSize(false)
    setAcknowledgeMessagingLimit(false)
    setEstimating(true)
    try {
      setEstimate(await requestEstimate(include))
    } catch (error) {
      setIncludeWithoutConsent(!include)
      addToast({ type: "error", title: error instanceof Error ? error.message : "No se pudo recalcular la audiencia" })
    } finally {
      setEstimating(false)
    }
  }

  const toggleIncludedTag = (tagId: number) => {
    setTagIds((current) => current.includes(tagId) ? current.filter((id) => id !== tagId) : [...current, tagId])
    setExcludedTagIds((current) => current.filter((id) => id !== tagId))
    setEstimate(null)
  }

  const toggleExcludedTag = (tagId: number) => {
    setExcludedTagIds((current) => current.includes(tagId) ? current.filter((id) => id !== tagId) : [...current, tagId])
    setTagIds((current) => current.filter((id) => id !== tagId))
    setEstimate(null)
  }

  const toggleAllIncludedTags = () => {
    setTagIds(allIncludedTagsSelected ? [] : allTagIds)
    if (!allIncludedTagsSelected) setExcludedTagIds([])
    setEstimate(null)
  }

  const toggleAllExcludedTags = () => {
    setExcludedTagIds(allExcludedTagsSelected ? [] : allTagIds)
    if (!allExcludedTagsSelected) setTagIds([])
    setEstimate(null)
  }

  const durationSeconds = (estimate?.audience_count ?? 0) * intervalSeconds
  const durationLabel = intervalSeconds === 0
    ? "Envío inmediato"
    : durationSeconds >= 3600
      ? `Aprox. ${(durationSeconds / 3600).toFixed(1)} horas`
      : `Aprox. ${Math.max(1, Math.ceil(durationSeconds / 60))} minutos`

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next && submitting) return; onOpenChange(next) }}>
      <DialogContent className="flex max-h-[92vh] max-w-4xl flex-col overflow-hidden p-0 sm:max-w-4xl">
        <div className="border-b bg-card px-6 py-5">
          <DialogHeader>
            <DialogTitle>Nueva difusión</DialogTitle>
            <DialogDescription>Emisor: {channel.name} · configurá el envío en tres pasos</DialogDescription>
          </DialogHeader>
          <div className="mt-5 grid grid-cols-3 gap-2">
            {steps.map((label, index) => (
              <div key={label} className="flex items-center gap-2">
                <span className={cn("grid h-7 w-7 place-items-center rounded-full border text-xs font-semibold", index < step && "border-primary/30 bg-primary/10 text-primary", index === step && "border-primary bg-primary text-primary-foreground", index > step && "border-border text-muted-foreground")}>{index < step ? <Check className="h-3.5 w-3.5" /> : index + 1}</span>
                <span className={cn("hidden text-xs font-medium sm:block", index === step ? "text-foreground" : "text-muted-foreground")}>{label}</span>
              </div>
            ))}
          </div>
        </div>

        <div className="min-h-0 flex-1 overflow-y-auto px-6 py-6">
          {step === 0 && (
            <div className="grid gap-6 lg:grid-cols-[0.95fr_1.05fr]">
              <div className="space-y-3">
                <div><h3 className="font-semibold">Elegí una plantilla aprobada</h3><p className="text-sm text-muted-foreground">Solo se muestran las que Meta habilitó para enviar.</p></div>
                <div className="space-y-2">
                  {approvedTemplates.map((template) => (
                    <button key={template.id} type="button" aria-pressed={template.id === templateId} onClick={() => setTemplateId(template.id)} className={cn("w-full rounded-xl border p-4 text-left outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50", template.id === templateId ? "border-primary bg-accent" : "hover:bg-muted/50")}>
                      <div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="font-medium [overflow-wrap:anywhere]">{template.name}</p><p className="mt-1 text-xs text-muted-foreground">{templateCategoryLabel(template.category)} · {template.language}</p></div>{template.id === templateId && <Check className="h-4 w-4 shrink-0 text-primary" aria-hidden="true" />}</div>
                    </button>
                  ))}
                  {approvedTemplates.length === 0 && <div className="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground">No hay plantillas aprobadas para enviar en este canal. Creá una en Plantillas de Meta y esperá la aprobación.</div>}
                </div>
              </div>

              {selectedTemplate && (
                <div className="space-y-4 rounded-xl border bg-muted/25 p-5">
                  <div className="flex items-center gap-2"><MessageCircle className="h-4 w-4 text-muted-foreground" /><p className="text-sm font-semibold">Vista previa y variables</p></div>
                  <div className="space-y-3 rounded-2xl rounded-tl-sm border bg-card p-4 text-sm leading-6 text-card-foreground shadow-xs">
                    <TemplateHeaderPreview template={selectedTemplate} file={mediaFile} url={normalizedMediaUrl} />
                    <p>{buildTemplatePreview(selectedTemplate.components, paramValues.map((value, index) => paramSources[index] === "contact_name" ? "María" : paramSources[index] === "contact_phone" ? "+54 9 11…" : value)) || "Plantilla sin texto de cuerpo"}</p>
                  </div>
                  {mediaFormat && <div className="space-y-2"><Label>Archivo de encabezado ({mediaFormat.toLowerCase()})</Label>{hasDefaultHeader && <p className="text-xs text-muted-foreground">Se envía el archivo de la plantilla. Elegí otro solo si querés reemplazarlo.</p>}<div className="flex items-center gap-2"><Input type="file" onChange={(event) => setMediaFile(event.target.files?.[0] ?? null)} /><FileUp className="h-4 w-4 text-muted-foreground" /></div>{!mediaFile && <Input value={mediaUrl} onChange={(event) => setMediaUrl(event.target.value)} placeholder="o pegá una URL pública (https://...)" aria-invalid={mediaUrlInvalid} />}{mediaUrlInvalid && <p className="text-xs text-destructive">Pegá la dirección completa del archivo, empezando con https://</p>}</div>}
                  {bodyParams.names.map((paramName, index) => (
                    <div key={paramName} className="grid gap-2 sm:grid-cols-[150px_1fr]">
                      <div><Label>Variable {`{{${paramName}}}`}</Label><Select value={paramSources[index]} onValueChange={(value: ParamSource) => setParamSources((current) => current.map((source, sourceIndex) => sourceIndex === index ? value : source))}><SelectTrigger className="mt-1"><SelectValue /></SelectTrigger><SelectContent><SelectItem value="contact_name">Nombre del contacto</SelectItem><SelectItem value="contact_phone">Teléfono</SelectItem><SelectItem value="custom">Valor fijo</SelectItem></SelectContent></Select></div>
                      {paramSources[index] === "custom" && <div className="self-end space-y-1.5"><Input value={paramValues[index]} onChange={(event) => setParamValues((current) => current.map((value, valueIndex) => valueIndex === index ? event.target.value : value))} placeholder="Valor para todos los contactos" />{/* + Nombre / + Vendedor / + Empresa: cada contacto recibe el suyo (los resuelve el back al enviar). */}<VariableButtons onInsert={(token) => setParamValues((current) => current.map((value, valueIndex) => valueIndex === index ? insertAtCursor(null, value, token).next : value))} /></div>}
                    </div>
                  ))}
                  {quickReplyButtons.length > 0 && (
                    <div className="space-y-3 border-t pt-4">
                      <div><Label>Etiquetar según la respuesta</Label><p className="mt-1 text-xs text-muted-foreground">El contacto recibe la etiqueta cuando toca el botón.</p></div>
                      {tags.length === 0 && <p className="text-sm text-muted-foreground">No hay etiquetas creadas.</p>}
                      {tags.length > 0 && quickReplyButtons.map((button) => (
                        <div key={button.index} className="grid items-center gap-2 sm:grid-cols-[150px_1fr]">
                          <span className="truncate text-sm font-medium" title={button.text}>{button.text}</span>
                          <Select
                            value={replyTags[button.index] ? String(replyTags[button.index]) : "none"}
                            onValueChange={(value) => setReplyTags((current) => {
                              const next = { ...current }
                              if (value === "none") delete next[button.index]
                              else next[button.index] = Number(value)
                              return next
                            })}
                          >
                            <SelectTrigger aria-label={`Etiqueta para «${button.text}»`}><SelectValue /></SelectTrigger>
                            <SelectContent>
                              <SelectItem value="none">Sin etiqueta</SelectItem>
                              {tags.map((tag) => <SelectItem key={tag.id} value={String(tag.id)}>{tag.name}</SelectItem>)}
                            </SelectContent>
                          </Select>
                        </div>
                      ))}
                    </div>
                  )}
                </div>
              )}
            </div>
          )}

          {step === 1 && (
            <div className="space-y-6">
              <div className="grid gap-5 md:grid-cols-2">
                <div className="space-y-2"><Label htmlFor="broadcast-name">Nombre interno de la difusión</Label><Input id="broadcast-name" value={name} onChange={(event) => { setName(event.target.value); setEstimate(null) }} placeholder="Descuento 10% · lunes 08:00" /><p className="text-xs text-muted-foreground">Solo lo verá tu equipo; no se envía a Meta.</p></div>
                <div className="space-y-2"><Label>Etapa del embudo</Label><Select value={stageId} onValueChange={(value) => { setStageId(value); setEstimate(null) }}><SelectTrigger><SelectValue /></SelectTrigger><SelectContent><SelectItem value="all">Todas las etapas</SelectItem>{stages.map((stage) => <SelectItem key={stage.id} value={String(stage.id)}>{stage.name}</SelectItem>)}</SelectContent></Select></div>
              </div>

              <div className="space-y-2">
                <div>
                  <Label>{t("contactType.label")}</Label>
                  <p className="text-xs text-muted-foreground">{t("contactType.broadcastHint")}</p>
                </div>
                <div className="flex flex-wrap gap-2" role="group" aria-label={t("contactType.label")}>
                  {CONTACT_TYPES.map((type) => {
                    const selected = contactTypes.includes(type)
                    return <button key={type} type="button" aria-pressed={selected} onClick={() => { setContactTypes((current) => selected ? current.filter((item) => item !== type) : CONTACT_TYPES.filter((item) => item === type || current.includes(item))); setEstimate(null) }} className={cn("rounded-full border px-3 py-1.5 text-xs font-medium outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50", selected ? "border-success/30 bg-success/10 text-success" : "hover:bg-muted")}>{selected ? <Check className="mr-1 inline h-3 w-3" /> : null}{contactTypeLabel(type)}</button>
                  })}
                </div>
              </div>

              <div className="space-y-4">
                <div>
                  <Label>Etiquetas del CRM</Label>
                  <p className="text-xs text-muted-foreground">Incluí segmentos relevantes y excluí los que no deben recibir esta difusión.</p>
                </div>
                <div className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
                  <div className="space-y-2">
                    <div className="flex items-start justify-between gap-3">
                      <div>
                        <p className="text-sm font-medium">Incluir</p>
                        <p className="text-xs text-muted-foreground">Coincide con cualquiera de estas etiquetas.</p>
                      </div>
                      {tags.length > 0 ? <Button type="button" size="sm" variant="ghost" aria-pressed={allIncludedTagsSelected} onClick={toggleAllIncludedTags} className="h-7 shrink-0 px-2 text-xs">{allIncludedTagsSelected ? "Quitar todas" : "Todas"}</Button> : null}
                    </div>
                    <div className="flex flex-wrap gap-2">
                      {tags.map((tag) => {
                        const selected = tagIds.includes(tag.id)
                        return <button key={tag.id} type="button" aria-pressed={selected} onClick={() => toggleIncludedTag(tag.id)} className={cn("rounded-full border px-3 py-1.5 text-xs font-medium outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50", selected ? "border-success/30 bg-success/10 text-success" : "hover:bg-muted")}>{selected ? <Check className="mr-1 inline h-3 w-3" /> : null}{tag.name}</button>
                      })}
                      {tags.length === 0 ? <span className="text-sm text-muted-foreground">No hay etiquetas creadas.</span> : null}
                    </div>
                  </div>
                  <div className="space-y-2 sm:border-l sm:pl-4">
                    <div className="flex items-start justify-between gap-3">
                      <div>
                        <p className="text-sm font-medium">Excluir</p>
                        <p className="text-xs text-muted-foreground">Estos contactos quedan fuera aunque coincidan con otros filtros.</p>
                      </div>
                      {tags.length > 0 ? <Button type="button" size="sm" variant="ghost" aria-pressed={allExcludedTagsSelected} onClick={toggleAllExcludedTags} className="h-7 shrink-0 px-2 text-xs">{allExcludedTagsSelected ? "Quitar todas" : "Todas"}</Button> : null}
                    </div>
                    <div className="flex flex-wrap gap-2">
                      {tags.map((tag) => {
                        const selected = excludedTagIds.includes(tag.id)
                        return <button key={tag.id} type="button" aria-pressed={selected} onClick={() => toggleExcludedTag(tag.id)} className={cn("rounded-full border px-3 py-1.5 text-xs font-medium outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50", selected ? "border-destructive bg-destructive/10 text-destructive" : "hover:bg-muted")}>{selected ? <Trash2 className="mr-1 inline h-3 w-3" /> : null}{tag.name}</button>
                      })}
                      {tags.length === 0 ? <span className="text-sm text-muted-foreground">No hay etiquetas creadas.</span> : null}
                    </div>
                  </div>
                </div>
              </div>

              <div className="space-y-3 rounded-lg border p-4">
                <div className="flex items-center justify-between"><div><Label>Campos del contacto</Label><p className="text-xs text-muted-foreground">Filtrá por ciudad, empresa u otro dato guardado.</p></div><Button type="button" size="sm" variant="outline" onClick={() => setCustomFilters((current) => [...current, { field: "name", operator: "contains", value: "" }])}><Plus className="mr-1 h-3.5 w-3.5" />Agregar filtro</Button></div>
                {customFilters.map((filter, index) => {
                  const fieldType = rangeableFieldType(filter.field)
                  const isRangeOperator = filter.operator === "between"
                  const rangeValue = typeof filter.value === "object" ? filter.value : {}
                  const inputType = fieldType === "date" ? "date" : fieldType === "number" ? "number" : "text"

                  return (
                    <div key={index} className="grid gap-2 md:grid-cols-[1fr_150px_1fr_40px]">
                      <Select
                        value={filter.field}
                        onValueChange={(value) => {
                          // Cambiar a un campo que no acepta rango descarta un
                          // operador de rango que ya no tendría sentido — el
                          // backend lo ignoraría igual, pero mejor no dejarlo
                          // seleccionado en la UI.
                          const nextFieldType = rangeableFieldType(value)
                          const stillRangeable = nextFieldType !== null
                          updateFilter(index, {
                            field: value,
                            operator: stillRangeable ? filter.operator : "contains",
                            value: stillRangeable && isRangeOperator ? filter.value : "",
                          })
                        }}
                      >
                        <SelectTrigger><SelectValue /></SelectTrigger>
                        <SelectContent>
                          <SelectItem value="name">Nombre</SelectItem>
                          <SelectItem value="phone">Teléfono</SelectItem>
                          <SelectItem value="email">Email</SelectItem>
                          <SelectItem value="source">Origen</SelectItem>
                          {fields.map((field) => <SelectItem key={field.key} value={field.key}>{field.label}</SelectItem>)}
                        </SelectContent>
                      </Select>
                      <Select
                        value={filter.operator}
                        onValueChange={(value: BroadcastFilter["operator"]) => {
                          const becomingRange = value === "between"
                          const wasRange = isRangeOperator
                          updateFilter(index, {
                            operator: value,
                            // El shape de value cambia entre string y {from,to}:
                            // al cruzar esa frontera se resetea para no dejar
                            // basura de la forma anterior.
                            value: becomingRange === wasRange ? filter.value : becomingRange ? {} : "",
                          })
                        }}
                      >
                        <SelectTrigger><SelectValue /></SelectTrigger>
                        <SelectContent>
                          <SelectItem value="contains">Contiene</SelectItem>
                          <SelectItem value="equals">Es igual a</SelectItem>
                          <SelectItem value="not_equals">No es igual a</SelectItem>
                          {fieldType && (
                            <>
                              <SelectItem value="between">Entre</SelectItem>
                              <SelectItem value="greater_or_equal">Desde</SelectItem>
                              <SelectItem value="less_or_equal">Hasta</SelectItem>
                            </>
                          )}
                        </SelectContent>
                      </Select>
                      {isRangeOperator ? (
                        <div className="grid grid-cols-2 gap-2">
                          <Input
                            type={inputType}
                            value={rangeValue.from ?? ""}
                            onChange={(event) => updateFilter(index, { value: { ...rangeValue, from: event.target.value || undefined } })}
                            placeholder="Desde"
                          />
                          <Input
                            type={inputType}
                            value={rangeValue.to ?? ""}
                            onChange={(event) => updateFilter(index, { value: { ...rangeValue, to: event.target.value || undefined } })}
                            placeholder="Hasta"
                          />
                        </div>
                      ) : (
                        <Input
                          type={inputType}
                          value={typeof filter.value === "string" ? filter.value : ""}
                          onChange={(event) => updateFilter(index, { value: event.target.value })}
                          placeholder="Mar del Plata"
                        />
                      )}
                      <Button type="button" size="icon" variant="ghost" onClick={() => { setCustomFilters((current) => current.filter((_, filterIndex) => filterIndex !== index)); setEstimate(null) }} aria-label="Eliminar filtro"><Trash2 className="h-4 w-4" /></Button>
                    </div>
                  )
                })}
                {customFilters.length === 0 && <p className="py-3 text-center text-sm text-muted-foreground">Sin filtros de campo: se usará toda la audiencia con consentimiento del CRM.</p>}
              </div>
            </div>
          )}

          {step === 2 && estimate && (
            <div className="grid gap-6 lg:grid-cols-[1fr_0.9fr]">
              <div className="space-y-5">
                <div><h3 className="font-semibold">¿Cuándo querés lanzarla?</h3><p className="text-sm text-muted-foreground">Podés enviarla ahora o dejarla lista para otro momento.</p></div>
                <div className="grid gap-3 sm:grid-cols-2">
                  <button type="button" aria-pressed={launch === "now"} onClick={() => setLaunch("now")} className={cn("rounded-xl border p-4 text-left outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50", launch === "now" ? "border-primary bg-accent" : "hover:bg-muted/50")}><Send className="mb-3 h-5 w-5 text-muted-foreground" aria-hidden="true" /><p className="font-medium">Enviar ahora</p><p className="mt-1 text-xs text-muted-foreground">Se encola al confirmar.</p></button>
                  <button type="button" aria-pressed={launch === "scheduled"} onClick={() => setLaunch("scheduled")} className={cn("rounded-xl border p-4 text-left outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50", launch === "scheduled" ? "border-primary bg-accent" : "hover:bg-muted/50")}><CalendarDays className="mb-3 h-5 w-5 text-muted-foreground" aria-hidden="true" /><p className="font-medium">Programar</p><p className="mt-1 text-xs text-muted-foreground">Elegí fecha y hora.</p></button>
                </div>
                {launch === "scheduled" && <div className="space-y-2"><Label htmlFor="scheduled-at">Fecha y hora de lanzamiento</Label><Input id="scheduled-at" type="datetime-local" value={scheduledAt} onChange={(event) => setScheduledAt(event.target.value)} /></div>}
                <div className="space-y-2"><Label>Intervalo entre mensajes</Label><Select value={String(intervalSeconds)} onValueChange={(value) => setIntervalSeconds(Number(value) as BroadcastPayload["interval_seconds"])}><SelectTrigger><SelectValue /></SelectTrigger><SelectContent>{intervals.map((interval) => <SelectItem key={interval.value} value={String(interval.value)}>{interval.label}</SelectItem>)}</SelectContent></Select><p className="flex items-center gap-1 text-xs text-muted-foreground"><Clock3 className="h-3.5 w-3.5" />{durationLabel}. Elegí un ritmo cómodo para responder.</p></div>
              </div>

              <div className="rounded-xl border bg-muted/40 p-6">
                <p className="text-sm font-semibold text-muted-foreground">Resumen</p>
                <h3 className="mt-3 text-xl font-semibold [overflow-wrap:anywhere]">{name}</h3><p className="mt-1 text-sm text-muted-foreground">{selectedTemplate?.name} · se envía desde {channel.name}</p>
                <StatStrip
                  className="mt-6"
                  stats={[
                    { label: "Contactos estimados", value: estimate.audience_count.toLocaleString("es-AR") },
                    { label: "Costo estimado", value: formatCurrency(estimate.estimated_cost_usd, "USD") },
                  ]}
                />
                <p className="mt-3 text-xs leading-5 text-muted-foreground">Estimación calculada a USD {estimate.cost_per_message_usd.toLocaleString("es-AR", { maximumFractionDigits: 4 })} por mensaje. El gasto final refleja los envíos procesados.</p>

                {estimate.audience_count === 0 && (
                  <div role="alert" className="mt-3 rounded-lg border border-warning/30 bg-warning/10 p-4 text-xs leading-5 text-foreground">
                    <p className="flex items-center gap-2 text-sm font-medium text-warning"><AlertTriangle className="h-4 w-4 shrink-0" />Ningún contacto cumple estos filtros</p>
                    <p className="mt-1.5">
                      {estimate.without_consent_count > 0 && !includeWithoutConsent
                        ? "Podés incluir a los contactos sin consentimiento registrado o volver a Audiencia y ampliar los filtros."
                        : "Volvé a Audiencia y ampliá los filtros para poder enviar."}
                    </p>
                  </div>
                )}

                {estimate.total_contacts_with_phone > estimate.audience_count && (
                  <p className="mt-3 text-xs leading-5 text-muted-foreground">
                    {estimate.audience_count.toLocaleString("es-AR")} de {estimate.total_contacts_with_phone.toLocaleString("es-AR")} contactos del CRM entran en esta difusión.
                    {estimate.filters_applied.pipeline_stage_restricts_to_existing_conversations && " La etapa del embudo elegida solo alcanza a contactos que ya tienen una conversación."}
                  </p>
                )}

                {estimate.contacts_without_conversation_count > 0 && (
                  <div className="mt-3 rounded-lg border bg-card p-4">
                    <p className="flex items-center gap-2 text-sm font-medium">
                      <Info className="h-4 w-4 shrink-0" />
                      Se van a crear {estimate.contacts_without_conversation_count.toLocaleString("es-AR")} conversaciones nuevas
                    </p>
                    <p className="mt-1.5 text-xs leading-5 text-muted-foreground">
                      Esos contactos no hablaron antes con {channel.name}: van a recibir el mensaje desde un número que no conocen,
                      y su respuesta va a abrir una conversación nueva en tu bandeja.
                    </p>
                  </div>
                )}

                {estimate.without_consent_count > 0 && (
                  <div className={cn("mt-3 rounded-lg border p-4", includeWithoutConsent ? "border-warning/30 bg-warning/10" : "bg-card")}>
                    <p className={cn("flex items-center gap-2 text-sm font-medium", includeWithoutConsent && "text-warning")}>
                      {includeWithoutConsent ? <AlertTriangle className="h-4 w-4 shrink-0" /> : <Info className="h-4 w-4 shrink-0" />}
                      {estimate.without_consent_count.toLocaleString("es-AR")} {estimate.without_consent_count === 1 ? "contacto" : "contactos"} sin consentimiento {includeWithoutConsent ? (estimate.without_consent_count === 1 ? "incluido" : "incluidos") : (estimate.without_consent_count === 1 ? "queda fuera" : "quedan fuera")}
                    </p>
                    <p className={cn("mt-1.5 text-xs leading-5", includeWithoutConsent ? "text-foreground" : "text-muted-foreground")}>
                      Meta exige consentimiento para recibir marketing. Sin él puede bloquear tus plantillas por días y, si se repite, toda la cuenta.
                      El daño de calidad afecta a todos los números de la cartera.
                    </p>
                    <label className="mt-3 flex items-start gap-2 text-xs font-medium text-foreground">
                      <Checkbox checked={includeWithoutConsent} disabled={estimating} onCheckedChange={(checked) => toggleIncludeWithoutConsent(checked === true)} className="mt-0.5" />
                      Incluirlos igual: entiendo el riesgo de bloqueo.
                    </label>
                  </div>
                )}

                {estimate.excluded_duplicate_count > 0 && (
                  <div className="mt-3 rounded-lg border bg-card p-4">
                    <p className="flex items-center gap-2 text-sm font-medium">
                      <Info className="h-4 w-4 shrink-0" />
                      {estimate.excluded_duplicate_count.toLocaleString("es-AR")} {estimate.excluded_duplicate_count === 1 ? "contacto duplicado" : "contactos duplicados"}
                    </p>
                    <p className="mt-1.5 text-xs leading-5 text-muted-foreground">
                      Tienen el mismo número guardado más de una vez: se unificaron para no enviarles el mensaje dos veces.
                    </p>
                  </div>
                )}

                {estimate.capped && <Badge variant="outline" className="mt-3 border-warning/30 bg-warning/10 text-warning">Audiencia limitada a 5.000 contactos</Badge>}

                {audienceSizeConfirmationRequired && (
                  <div className="mt-3 rounded-lg border border-warning/30 bg-warning/10 p-4">
                    <p className="flex items-center gap-2 text-sm font-medium text-warning">
                      <AlertTriangle className="h-4 w-4 shrink-0" />
                      Confirmá el volumen de esta difusión
                    </p>
                    <p className="mt-1.5 text-xs leading-5 text-foreground">
                      Vas a enviar {estimate.audience_count.toLocaleString("es-AR")} mensajes por un total estimado de {formatCurrency(estimate.estimated_cost_usd, "USD")}.
                    </p>
                    <label className="mt-3 flex items-start gap-2 text-xs font-medium text-foreground">
                      <Checkbox checked={acknowledgeAudienceSize} onCheckedChange={(checked) => setAcknowledgeAudienceSize(checked === true)} className="mt-0.5" />
                      Confirmo el envío a esta cantidad de contactos.
                    </label>
                  </div>
                )}

                {estimate.messaging_limit.exceeded && estimate.messaging_limit.limit !== null && (
                  <div className="mt-3 rounded-lg border border-warning/30 bg-warning/10 p-4">
                    <p className="flex items-center gap-2 text-sm font-medium text-warning">
                      <AlertTriangle className="h-4 w-4 shrink-0" />
                      Supera tu límite de Meta
                    </p>
                    <p className="mt-1.5 text-xs leading-5 text-foreground">
                      Meta te permite {estimate.messaging_limit.limit.toLocaleString("es-AR")} destinatarios únicos cada 24 horas.
                      Los {(estimate.audience_count - estimate.messaging_limit.limit).toLocaleString("es-AR")} restantes van a fallar.
                      El límite se comparte entre todos los números de tu cuenta, no es exclusivo de {channel.name}.
                    </p>
                    <label className="mt-3 flex items-start gap-2 text-xs font-medium text-foreground">
                      <Checkbox checked={acknowledgeMessagingLimit} onCheckedChange={(checked) => setAcknowledgeMessagingLimit(checked === true)} className="mt-0.5" />
                      Entiendo que parte de los mensajes va a fallar y quiero enviar igual.
                    </label>
                  </div>
                )}

                {estimate.excluded_us_count > 0 && (
                  <div className="mt-3 rounded-lg border bg-card p-4">
                    <p className="flex items-center gap-2 text-sm font-medium">
                      <Info className="h-4 w-4 shrink-0" />
                      {estimate.excluded_us_count.toLocaleString("es-AR")} {estimate.excluded_us_count === 1 ? "contacto excluido" : "contactos excluidos"}
                    </p>
                    <p className="mt-1.5 text-xs leading-5 text-muted-foreground">
                      Meta no entrega plantillas de marketing a números de Estados Unidos, así que
                      {estimate.excluded_us_count === 1 ? " ese contacto queda fuera" : " esos contactos quedan fuera"} de la difusión.
                      Con plantillas de utilidad o autenticación sí los alcanzás.
                    </p>
                  </div>
                )}

                {durationSeconds > 3600 && (
                  <div className="mt-3 rounded-lg border bg-card p-4">
                    <p className="flex items-center gap-2 text-sm font-medium">
                      <Clock3 className="h-4 w-4 shrink-0" />
                      Esta difusión va a tardar {durationLabel.toLowerCase()}
                    </p>
                    <p className="mt-1.5 text-xs leading-5 text-muted-foreground">
                      Con este intervalo, el último mensaje sale bastante después del primero. Si necesitás que llegue antes, elegí un intervalo más corto.
                    </p>
                  </div>
                )}

                {!estimate.messaging_limit.known && (
                  <p className="mt-3 text-xs leading-5 text-muted-foreground">
                    No se pudo leer tu límite de envío de Meta, así que no verificamos si esta audiencia lo supera.
                  </p>
                )}
              </div>
            </div>
          )}
        </div>

        <DialogFooter className="flex-row items-center justify-between border-t px-6 py-4 sm:justify-between">
          <Button variant="ghost" disabled={submitting || estimating} onClick={() => step === 0 ? onOpenChange(false) : setStep((current) => current - 1)}>{step > 0 && <ArrowLeft className="mr-2 h-4 w-4" />}{step === 0 ? "Cancelar" : "Atrás"}</Button>
          {step < 2 ? (
            <Button onClick={goForward} disabled={(step === 0 && !templateReady) || (step === 1 && !audienceReady) || estimating}>
              {estimating ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <ArrowRight className="mr-2 h-4 w-4" />}
              {step === 1 ? "Calcular audiencia" : "Continuar"}
            </Button>
          ) : (
            <Button
              onClick={handleSubmit}
              disabled={
                !estimate?.audience_count
                || !launchReady
                || submitting
                || estimating
                || (Boolean(estimate?.messaging_limit.exceeded) && !acknowledgeMessagingLimit)
                || (audienceSizeConfirmationRequired && !acknowledgeAudienceSize)
              }
            >
              {submitting ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Send className="mr-2 h-4 w-4" />}
              {launch === "now" ? "Confirmar y enviar" : "Programar difusión"}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
