"use client"

import { useEffect, useState } from "react"
import { FileText, Loader2 } from "lucide-react"

import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import type { WhatsAppTemplate } from "@/data/types"
import { useTranslation } from "@/hooks/useTranslation"
import type { ForwardTemplateChoice } from "@/lib/api/message-forward"
import { getTemplates } from "@/lib/api/templates"
import {
  buildSendComponents,
  buildTemplatePreview,
  defaultParamSource,
  extractBodyParams,
  getHeaderMediaFormat,
  resolveParamValue,
  type ParamSource,
} from "@/lib/whatsapp-templates"

interface ForwardTemplateChooserProps {
  channelId: number
  channelLabel: string
  /** Cuántos chats elegidos de este canal van con plantilla. */
  chatCount: number
  /** Plantilla lista para enviar (con sus variables completas) o null si falta algo. */
  onChange: (choice: ForwardTemplateChoice | null) => void
}

/**
 * Reenviar › chats de WhatsApp fuera de las 24 h: elegir una plantilla aprobada del canal
 * y completar sus variables. Las de contacto (nombre, teléfono) se completan solas por
 * chat en el back. Una plantilla con archivo en el encabezado sólo sirve si ya tiene el
 * archivo cargado (el resto se manda desde el chat).
 */
export function ForwardTemplateChooser({ channelId, channelLabel, chatCount, onChange }: ForwardTemplateChooserProps) {
  const { t } = useTranslation()
  const [templates, setTemplates] = useState<WhatsAppTemplate[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [reload, setReload] = useState(0)
  const [selectedId, setSelectedId] = useState<string>("")
  const [sources, setSources] = useState<ParamSource[]>([])
  const [values, setValues] = useState<string[]>([])

  useEffect(() => {
    let cancelled = false
    getTemplates(channelId)
      .then((data) => {
        if (!cancelled) setTemplates(data)
      })
      .catch(() => {
        if (!cancelled) {
          setTemplates([])
          setFailed(true)
        }
      })
    return () => {
      cancelled = true
    }
  }, [channelId, reload])

  const selected = templates?.find((template) => String(template.id) === selectedId) ?? null
  const names = selected ? extractBodyParams(selected.components).names : []
  const needsMedia = selected ? getHeaderMediaFormat(selected.components) !== null && !selected.default_header_asset_id : false
  const missingValue = values.some((value, i) => sources[i] === "custom" && !value.trim())

  const pick = (id: string) => {
    setSelectedId(id)
    const template = templates?.find((item) => String(item.id) === id)
    const params = template ? extractBodyParams(template.components).names : []
    setSources(params.map(defaultParamSource))
    setValues(params.map(() => ""))
  }

  // Avisa arriba cada vez que la elección queda completa (o deja de estarlo).
  useEffect(() => {
    if (!selected || needsMedia || missingValue) {
      onChange(null)
      return
    }
    const resolved = values.map((value, i) => resolveParamValue(sources[i], value))
    onChange({ channel_id: channelId, template_id: selected.id, components: buildSendComponents(selected.components, resolved) })
    // onChange viene del padre y cambia en cada render: no debe disparar el efecto.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selected, needsMedia, missingValue, values, sources, channelId])

  const preview = selected
    ? buildTemplatePreview(
        selected.components,
        values.map((value, i) =>
          sources[i] === "contact_name"
            ? t("chats.forward.template.contactNameSample")
            : sources[i] === "contact_phone"
              ? t("chats.forward.template.contactPhoneSample")
              : value,
        ),
      )
    : ""

  return (
    <section className="space-y-2.5 rounded-md border border-border p-3" aria-label={t("chats.forward.template.title", { channel: channelLabel })}>
      <div className="flex items-start gap-2">
        <FileText className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
        <div className="min-w-0">
          <p className="text-sm font-medium">{t("chats.forward.template.title", { channel: channelLabel })}</p>
          <p className="text-xs text-muted-foreground">{t("chats.forward.template.forChats", { count: chatCount })}</p>
        </div>
      </div>

      {templates === null ? (
        <p role="status" className="flex items-center gap-2 text-xs text-muted-foreground">
          <Loader2 className="size-3.5 animate-spin" aria-hidden="true" />
          {t("chats.forward.template.loading")}
        </p>
      ) : failed ? (
        <div className="flex items-center gap-2 text-xs text-muted-foreground">
          {t("chats.forward.template.loadError")}
          <Button
            variant="outline"
            size="sm"
            className="h-7"
            onClick={() => {
              setFailed(false)
              setTemplates(null)
              setReload((value) => value + 1)
            }}
          >
            {t("chats.forward.retry")}
          </Button>
        </div>
      ) : templates.length === 0 ? (
        <p className="text-xs text-muted-foreground">{t("chats.forward.template.empty")}</p>
      ) : (
        <Select value={selectedId} onValueChange={pick}>
          <SelectTrigger aria-label={t("chats.forward.template.choose")}>
            <SelectValue placeholder={t("chats.forward.template.choose")} />
          </SelectTrigger>
          <SelectContent>
            {templates.map((template) => (
              <SelectItem key={template.id} value={String(template.id)}>
                {template.name} · {template.language}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      )}

      {selected && (
        <>
          {preview && <p className="whitespace-pre-wrap rounded bg-muted/50 px-2.5 py-2 text-xs">{preview}</p>}
          {needsMedia && <p className="text-xs text-amber-700 dark:text-amber-400">{t("chats.forward.template.needsMedia")}</p>}
          {names.map((name, i) => (
            <div key={`${selected.id}-${name}-${i}`} className="space-y-1">
              <p className="text-xs text-muted-foreground">{`{{${name}}}`}</p>
              <div className="flex gap-2">
                <Select
                  value={sources[i]}
                  onValueChange={(source) => setSources((current) => current.map((item, j) => (j === i ? (source as ParamSource) : item)))}
                >
                  <SelectTrigger className="w-44 shrink-0" aria-label={t("chats.forward.template.paramSource", { name })}>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="contact_name">{t("chats.forward.template.contactName")}</SelectItem>
                    <SelectItem value="contact_phone">{t("chats.forward.template.contactPhone")}</SelectItem>
                    <SelectItem value="custom">{t("chats.forward.template.custom")}</SelectItem>
                  </SelectContent>
                </Select>
                {sources[i] === "custom" && (
                  <Input
                    value={values[i] ?? ""}
                    onChange={(event) => {
                      const next = event.target.value
                      setValues((current) => current.map((item, j) => (j === i ? next : item)))
                    }}
                    placeholder={t("chats.forward.template.customPlaceholder")}
                    aria-label={t("chats.forward.template.paramValue", { name })}
                  />
                )}
              </div>
            </div>
          ))}
        </>
      )}
    </section>
  )
}
