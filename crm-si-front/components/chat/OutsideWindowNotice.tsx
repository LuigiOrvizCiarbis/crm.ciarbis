"use client"

import { useState } from "react"
import { Clock, Hourglass, Loader2, Send, Sparkles } from "lucide-react"
import { Button } from "@/components/ui/button"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import type { OutsideWindowStatus, OutsideWindowTemplate } from "@/lib/api/outside-window"
import { cn } from "@/lib/utils"

interface OutsideWindowNoticeProps {
  status: OutsideWindowStatus
  /** null = saludo automático. */
  selectedTemplateId: number | null
  onSelectTemplate?: (templateId: number | null) => void
  onRequestGreeting?: () => Promise<void>
  /** Selector completo de plantillas, para quien quiera elegir otra a mano. */
  onOpenTemplates?: () => void
}

/**
 * Aviso amable sobre el composer en un chat de WhatsApp fuera de las 24 h. No es
 * un error: el vendedor escribe como siempre, el CRM manda un saludo aprobado y
 * el mensaje sale apenas el cliente responde. Las plantillas que cargó
 * marketing aparecen como sugerencias con su nombre legible.
 */
export function OutsideWindowNotice({ status, selectedTemplateId, onSelectTemplate, onRequestGreeting, onOpenTemplates }: OutsideWindowNoticeProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [requesting, setRequesting] = useState(false)

  const selected = selectedTemplateId !== null
    ? status.suggestions.find((template) => template.id === selectedTemplateId) ?? null
    : status.greeting
  const canWrite = status.opener_sent || selected !== null

  const handleRequest = async () => {
    if (!onRequestGreeting || requesting) return
    setRequesting(true)
    try {
      await onRequestGreeting()
      addToast({ type: "success", title: t("chats.outsideWindow.requestedToast") })
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : t("chats.outsideWindow.requestError") })
    } finally {
      setRequesting(false)
    }
  }

  const message = status.opener_sent
    ? t("chats.outsideWindow.openerSent")
    : selected
      ? t("chats.outsideWindow.friendly")
      : status.greeting_state === "pending_review"
        ? t("chats.outsideWindow.greetingPending")
        : status.greeting_state === "rejected"
          ? t("chats.outsideWindow.greetingRejected")
          : t("chats.outsideWindow.greetingMissing")

  const chips: Array<{ key: string; template: OutsideWindowTemplate; id: number | null; label: string }> = [
    ...(status.greeting ? [{ key: "greeting", template: status.greeting, id: null, label: t("chats.outsideWindow.autoGreeting") }] : []),
    ...status.suggestions.map((template) => ({ key: `tpl-${template.id}`, template, id: template.id, label: template.label })),
  ]

  return (
    <div className="mx-3 mt-3 rounded-lg border border-primary/20 bg-primary/5 px-3 py-2.5 text-sm sm:mx-4" role="status" data-testid="outside-window-notice">
      <div className="flex items-start gap-2">
        {canWrite
          ? <Clock className="mt-0.5 h-4 w-4 shrink-0 text-primary" aria-hidden="true" />
          : <Hourglass className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" aria-hidden="true" />}
        <div className="min-w-0 flex-1 space-y-2">
          <p className="leading-snug">{message}</p>

          {!status.opener_sent && chips.length > 0 && (
            <div className="space-y-1.5">
              <p className="text-xs text-muted-foreground">{t("chats.outsideWindow.openWith")}</p>
              <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label={t("chats.outsideWindow.openWith")}>
                {chips.map((chip) => {
                  const active = chip.id === selectedTemplateId && (chip.id !== null || status.greeting !== null)
                  return (
                    <button
                      key={chip.key}
                      type="button"
                      role="radio"
                      aria-checked={active}
                      title={chip.template.preview}
                      onClick={() => onSelectTemplate?.(active && chip.id !== null ? null : chip.id)}
                      className={cn(
                        "inline-flex max-w-full items-center gap-1 rounded-full border px-2.5 py-1 text-xs transition-colors",
                        active ? "border-primary bg-primary text-primary-foreground" : "border-border bg-background hover:border-primary/60",
                      )}
                    >
                      {chip.id === null && <Sparkles className="h-3 w-3 shrink-0" aria-hidden="true" />}
                      <span className="truncate">{chip.label}</span>
                    </button>
                  )
                })}
              </div>
              {selected && (
                <p className="text-xs text-muted-foreground">
                  {t("chats.outsideWindow.willReceive")} <span className="italic text-foreground">“{selected.preview}”</span>
                </p>
              )}
            </div>
          )}

          {!canWrite && (
            <div className="flex flex-wrap items-center gap-2">
              {status.can_request_greeting && status.greeting_state !== "pending_review" ? (
                <Button size="sm" variant="default" className="h-8" onClick={() => void handleRequest()} disabled={requesting}>
                  {requesting ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Send className="h-3.5 w-3.5" />}
                  {t("chats.outsideWindow.requestGreeting")}
                </Button>
              ) : status.greeting_state !== "pending_review" ? (
                <span className="text-xs text-muted-foreground">{t("chats.outsideWindow.askAdmin")}</span>
              ) : null}
              {onOpenTemplates && (
                <Button size="sm" variant="outline" className="h-8" onClick={onOpenTemplates}>
                  {t("chats.windowSendTemplate")}
                </Button>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  )
}
