"use client"

import { useCallback, useEffect, useMemo, useState } from "react"
import { AlertCircle, Check, CheckCircle2, Clock, FileText, Forward, Loader2, Search, Users } from "lucide-react"

import { ContactAvatar } from "@/components/contact-avatar"
import { ForwardTemplateChooser } from "@/components/chat/ForwardTemplateChooser"
import { PlatformIcon } from "@/components/chat/PlatformIcon"
import { useToast } from "@/components/Toast"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { Input } from "@/components/ui/input"
import { channelTypeToFilterType } from "@/data/enums"
import type { Conversation, Message } from "@/data/types"
import { useTranslation } from "@/hooks/useTranslation"
import { getConversationsCursorPage } from "@/lib/api/conversations"
import {
  FORWARD_MAX_TARGETS,
  checkForwardTargets,
  forwardMessage,
  type ForwardTargetResult,
  type ForwardTemplateChoice,
} from "@/lib/api/message-forward"
import { formatPhoneNumber, getChannelLabel } from "@/lib/utils/channelHelpers"
import { cn } from "@/lib/utils"

interface ForwardMessageDialogProps {
  /** Mensaje a reenviar; null cierra el diálogo. */
  message: Message | null
  /** Chat de origen: no se ofrece como destino. */
  sourceConversationId: number | null
  onOpenChange: (open: boolean) => void
}

const SEARCH_DEBOUNCE_MS = 300

/** Cómo puede recibir el reenvío cada chat, según el back. */
type TargetStatus =
  | { kind: "direct" }
  | { kind: "template"; channelId: number }
  /** WhatsApp fuera de las 24 h con saludo aprobado: sale el saludo y el mensaje queda en cola. */
  | { kind: "queued" }
  | { kind: "blocked"; reason: string; outside: boolean }

/**
 * Chats › Reenviar (como WhatsApp o Telegram): elegir uno o varios chats y
 * mandarles una copia del mensaje o archivo. Antes de enviar, el back revisa
 * cada chat con las reglas de su canal:
 * - arriba, los chats dentro de las 24 h: reciben la copia directo;
 * - abajo, separados, los de fuera de las 24 h: los de WhatsApp se pueden elegir y
 *   reciben la plantilla aprobada que se elige para su canal (con sus variables);
 *   los de Instagram/Messenger quedan deshabilitados con el motivo;
 * - los que no pueden por otra razón (formato, permisos) quedan deshabilitados con el motivo.
 * Montarlo con `key` por mensaje: así cada apertura arranca de cero.
 */
export function ForwardMessageDialog({ message, sourceConversationId, onOpenChange }: ForwardMessageDialogProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const open = message !== null

  const [query, setQuery] = useState("")
  const [term, setTerm] = useState("")
  const [chats, setChats] = useState<Conversation[]>([])
  const [loading, setLoading] = useState(false)
  const [loadFailed, setLoadFailed] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)
  const [selected, setSelected] = useState<Conversation[]>([])
  /** Qué puede recibir cada chat (caché de /forward/check). */
  const [statuses, setStatuses] = useState<Map<number, TargetStatus>>(new Map())
  const [sourceError, setSourceError] = useState<string | null>(null)
  const [sending, setSending] = useState(false)
  /** Resultado del último envío, por chat. */
  const [results, setResults] = useState<Map<number, ForwardTargetResult>>(new Map())
  /** Plantilla lista por canal de WhatsApp (null = falta elegirla o completarla). */
  const [templateChoices, setTemplateChoices] = useState<Map<number, ForwardTemplateChoice | null>>(new Map())

  useEffect(() => {
    const timer = setTimeout(() => setTerm(query.trim()), SEARCH_DEBOUNCE_MS)
    return () => clearTimeout(timer)
  }, [query])

  // Chats candidatos (los más recientes o los que coinciden con la búsqueda) y,
  // en el mismo paso, qué puede recibir cada uno.
  useEffect(() => {
    if (!open || !message) return
    const controller = new AbortController()
    setLoading(true)
    setLoadFailed(false)
    getConversationsCursorPage({ perPage: FORWARD_MAX_TARGETS + 1, filters: { term: term || undefined } })
      .then(async (page) => {
        const candidates = page.data.filter((chat) => chat.id !== sourceConversationId).slice(0, FORWARD_MAX_TARGETS)
        if (controller.signal.aborted) return
        setChats(candidates)
        const unknown = candidates.filter((chat) => !statuses.has(chat.id)).map((chat) => chat.id)
        if (unknown.length === 0) return
        const check = await checkForwardTargets(message.id, unknown, controller.signal)
        if (controller.signal.aborted) return
        setSourceError(check.sourceError)
        setStatuses((current) => {
          const next = new Map(current)
          check.results.forEach((result) => {
            next.set(
              result.conversation_id,
              !result.ok
                ? { kind: "blocked", reason: result.error ?? t("chats.forward.cantSend"), outside: Boolean(result.outside_window) }
                : result.queued
                  ? { kind: "queued" }
                  : result.needs_template && result.channel_id
                    ? { kind: "template", channelId: result.channel_id }
                    : { kind: "direct" },
            )
          })
          return next
        })
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted || (error instanceof DOMException && error.name === "AbortError")) return
        setLoadFailed(true)
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false)
      })
    return () => controller.abort()
    // `statuses` es caché: no debe volver a disparar la búsqueda.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, message, term, sourceConversationId, reloadKey])

  const selectedIds = useMemo(() => new Set(selected.map((chat) => chat.id)), [selected])
  const pending = selected.filter((chat) => !results.get(chat.id)?.ok)

  // Canales de WhatsApp de los elegidos que van con plantilla, con cuántos chats cada uno.
  const templateChannels = useMemo(() => {
    const byChannel = new Map<number, { label: string; count: number }>()
    pending.forEach((chat) => {
      const status = statuses.get(chat.id)
      if (status?.kind !== "template") return
      const entry = byChannel.get(status.channelId)
      byChannel.set(status.channelId, {
        label: entry?.label ?? (chat.channel ? getChannelLabel(chat.channel).short : "WhatsApp"),
        count: (entry?.count ?? 0) + 1,
      })
    })
    return [...byChannel.entries()].map(([channelId, entry]) => ({ channelId, ...entry }))
  }, [pending, statuses])
  const missingTemplate = templateChannels.some(({ channelId }) => !templateChoices.get(channelId))

  const setTemplateChoice = useCallback((channelId: number, choice: ForwardTemplateChoice | null) => {
    setTemplateChoices((current) => {
      if (current.get(channelId) === choice) return current
      const next = new Map(current)
      next.set(channelId, choice)
      return next
    })
  }, [])

  const toggle = (chat: Conversation) => {
    const status = statuses.get(chat.id)
    if (status?.kind === "blocked" || results.get(chat.id)?.ok) return
    setSelected((current) => current.some((item) => item.id === chat.id)
      ? current.filter((item) => item.id !== chat.id)
      : current.length < FORWARD_MAX_TARGETS ? [...current, chat] : current)
  }

  const submit = async () => {
    if (!message || pending.length === 0 || missingTemplate) return
    setSending(true)
    try {
      const templates = templateChannels
        .map(({ channelId }) => templateChoices.get(channelId))
        .filter((choice): choice is ForwardTemplateChoice => Boolean(choice))
      const sent = await forwardMessage(message.id, pending.map((chat) => chat.id), templates)
      const next = new Map(results)
      sent.forEach((result) => next.set(result.conversation_id, result))
      setResults(next)
      const okCount = sent.filter((result) => result.ok).length
      if (okCount === sent.length) {
        addToast({ type: "success", title: t("chats.forward.sentAll", { count: okCount }) })
        onOpenChange(false)
      } else if (okCount > 0) {
        addToast({ type: "warning", title: t("chats.forward.sentSome", { ok: okCount, total: sent.length }) })
      } else {
        addToast({ type: "error", title: t("chats.forward.sentNone") })
      }
    } catch (error) {
      addToast({
        type: "error",
        title: t("chats.forward.error"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setSending(false)
    }
  }

  // Los elegidos siguen a la vista aunque la búsqueda cambie. Arriba los que reciben la
  // copia directo (o todavía se están revisando); abajo los de fuera de la ventana.
  const rows = useMemo(() => {
    const listed = new Set(chats.map((chat) => chat.id))
    return [...selected.filter((chat) => !listed.has(chat.id)), ...chats]
  }, [chats, selected])
  const isOutside = (chat: Conversation) => {
    const status = statuses.get(chat.id)
    return status?.kind === "template" || status?.kind === "queued" || (status?.kind === "blocked" && status.outside)
  }
  const insideRows = rows.filter((chat) => !isOutside(chat))
  const outsideRows = rows
    .filter(isOutside)
    // Primero los que se pueden elegir (WhatsApp con plantilla), después los deshabilitados.
    .sort((a, b) => Number(statuses.get(a.id)?.kind === "blocked") - Number(statuses.get(b.id)?.kind === "blocked"))

  const renderRow = (chat: Conversation) => {
    const status = statuses.get(chat.id)
    return (
      <ForwardRow
        key={chat.id}
        chat={chat}
        checked={selectedIds.has(chat.id)}
        checking={status === undefined}
        reason={status?.kind === "blocked" ? status.reason : null}
        viaTemplate={status?.kind === "template"}
        viaQueue={status?.kind === "queued"}
        result={results.get(chat.id)}
        onToggle={() => toggle(chat)}
      />
    )
  }

  return (
    <Dialog open={open} onOpenChange={(next) => !sending && onOpenChange(next)}>
      <DialogContent className="max-w-lg">
        <DialogHeader>
          <DialogTitle>{t("chats.forward.title")}</DialogTitle>
          <DialogDescription>{t("chats.forward.description")}</DialogDescription>
        </DialogHeader>

        {message && <MessagePreview message={message} />}

        {sourceError ? (
          <p role="alert" className="flex items-start gap-2 rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive">
            <AlertCircle className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            {sourceError}
          </p>
        ) : (
          <>
            <div className="relative">
              <Search className="absolute left-3 top-2.5 size-4 text-muted-foreground" aria-hidden="true" />
              <Input
                className="pl-9"
                value={query}
                onChange={(event) => setQuery(event.target.value)}
                placeholder={t("chats.forward.searchPlaceholder")}
                aria-label={t("chats.forward.searchLabel")}
              />
            </div>
            <div className={cn("overflow-y-auto rounded-md border", templateChannels.length > 0 ? "max-h-56" : "max-h-80")} aria-busy={loading}>
              {loadFailed ? (
                <div className="flex flex-col items-center gap-3 p-8 text-center text-sm text-muted-foreground">
                  <p>{t("chats.forward.loadError")}</p>
                  <Button variant="outline" size="sm" onClick={() => setReloadKey((key) => key + 1)}>
                    {t("chats.forward.retry")}
                  </Button>
                </div>
              ) : loading && rows.length === 0 ? (
                <div role="status" aria-label={t("chats.forward.loading")} className="flex justify-center p-8">
                  <Loader2 className="size-5 animate-spin" aria-hidden="true" />
                </div>
              ) : rows.length === 0 ? (
                <p className="p-8 text-center text-sm text-muted-foreground">{t("chats.forward.empty")}</p>
              ) : (
                <>
                  {insideRows.length > 0 && (
                    <ul aria-label={t("chats.forward.listLabel")}>{insideRows.map(renderRow)}</ul>
                  )}
                  {outsideRows.length > 0 && (
                    <>
                      {/* Mismo separador que los días en la conversación. */}
                      <div role="separator" aria-label={t("chats.forward.outsideSection")} className="flex justify-center border-b py-2">
                        <span className="rounded-full bg-muted px-3 py-1 text-xs font-medium text-muted-foreground dark:bg-card">
                          {t("chats.forward.outsideSection")}
                        </span>
                      </div>
                      <ul aria-label={t("chats.forward.outsideListLabel")}>{outsideRows.map(renderRow)}</ul>
                    </>
                  )}
                </>
              )}
            </div>

            {templateChannels.length > 0 && (
              <div className="max-h-64 space-y-2 overflow-y-auto">
                {templateChannels.map(({ channelId, label, count }) => (
                  <ForwardTemplateChooser
                    key={channelId}
                    channelId={channelId}
                    channelLabel={label}
                    chatCount={count}
                    onChange={(choice) => setTemplateChoice(channelId, choice)}
                  />
                ))}
              </div>
            )}
          </>
        )}

        <DialogFooter className="items-center">
          <span className="mr-auto text-xs text-muted-foreground tabular-nums">
            {missingTemplate
              ? t("chats.forward.template.missing")
              : t("chats.forward.selectedCount", { count: selected.length, max: FORWARD_MAX_TARGETS })}
          </span>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={sending}>
            {results.size > 0 ? t("chats.forward.close") : t("chats.forward.cancel")}
          </Button>
          <Button disabled={pending.length === 0 || sending || Boolean(sourceError) || missingTemplate} onClick={() => void submit()}>
            {sending ? <Loader2 className="mr-2 size-4 animate-spin" aria-hidden="true" /> : <Forward className="mr-2 size-4" aria-hidden="true" />}
            {pending.length > 0 ? t("chats.forward.sendTo", { count: pending.length }) : t("chats.forward.send")}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function ForwardRow({
  chat,
  checked,
  checking,
  reason,
  viaTemplate,
  viaQueue,
  result,
  onToggle,
}: {
  chat: Conversation
  checked: boolean
  checking: boolean
  reason: string | null
  /** Fuera de las 24 h de WhatsApp: se elige igual y recibe la plantilla. */
  viaTemplate: boolean
  /** Fuera de las 24 h de WhatsApp con saludo: recibe el saludo y el mensaje sale cuando responda. */
  viaQueue: boolean
  result?: ForwardTargetResult
  onToggle: () => void
}) {
  const { t } = useTranslation()
  const isGroup = chat.kind === "group"
  const name = isGroup
    ? chat.group?.subject || t("chats.forward.group")
    : chat.contact?.name?.trim() || formatPhoneNumber(chat.contact?.phone) || t("chats.unnamedContact")
  const channel = chat.channel
  const channelLabel = channel ? getChannelLabel(channel).short : null
  const sent = result?.ok === true
  const failure = result && !result.ok ? result.error : null
  const disabled = Boolean(reason) || sent
  const note = failure ?? reason

  return (
    <li className="border-b last:border-0">
      <button
        type="button"
        role="checkbox"
        aria-checked={checked}
        aria-disabled={disabled || undefined}
        aria-describedby={note ? `forward-note-${chat.id}` : undefined}
        onClick={onToggle}
        className={cn(
          "flex w-full items-center gap-3 px-3 py-2 text-left outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-inset focus-visible:ring-ring/50",
          disabled ? "cursor-not-allowed" : "hover:bg-muted/60",
          checked && !sent && "bg-primary/5",
        )}
      >
        <span
          aria-hidden="true"
          className={cn(
            "flex size-4 shrink-0 items-center justify-center rounded-[4px] border",
            checked || sent ? "border-primary bg-primary text-primary-foreground" : "border-input",
            reason && "opacity-40",
          )}
        >
          {(checked || sent) && <Check className="size-3" strokeWidth={3} />}
        </span>
        {isGroup ? (
          <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted">
            <Users className="size-4 text-muted-foreground" aria-hidden="true" />
          </span>
        ) : (
          <ContactAvatar contactId={chat.contact?.id} name={name} imageUrl={chat.contact?.avatar_url} className="size-8 shrink-0" />
        )}
        <span className={cn("min-w-0 flex-1", reason && "opacity-70")}>
          <span className="block truncate text-sm font-medium">{name}</span>
          {channel && (
            <span className="flex min-w-0 items-center gap-1 text-xs text-muted-foreground">
              <PlatformIcon type={channelTypeToFilterType(channel.type)} className="size-3 shrink-0" aria-hidden="true" />
              <span className="truncate">{channelLabel}</span>
            </span>
          )}
          {note ? (
            <span id={`forward-note-${chat.id}`} className="mt-0.5 flex items-start gap-1 text-xs text-amber-700 dark:text-amber-400">
              <AlertCircle className="mt-0.5 size-3 shrink-0" aria-hidden="true" />
              <span>{note}</span>
            </span>
          ) : viaTemplate && !sent ? (
            <span className="mt-0.5 flex items-center gap-1 text-xs text-muted-foreground">
              <FileText className="size-3 shrink-0" aria-hidden="true" />
              <span>{t("chats.forward.viaTemplate")}</span>
            </span>
          ) : viaQueue && !sent ? (
            <span className="mt-0.5 flex items-center gap-1 text-xs text-muted-foreground">
              <Clock className="size-3 shrink-0" aria-hidden="true" />
              <span>{t("chats.forward.viaQueue")}</span>
            </span>
          ) : null}
        </span>
        {checking && !sent && <Loader2 className="size-3.5 shrink-0 animate-spin text-muted-foreground" aria-label={t("chats.forward.checking")} />}
        {sent && (
          <span className="flex shrink-0 items-center gap-1 text-xs font-medium text-emerald-700 dark:text-emerald-400">
            <CheckCircle2 className="size-3.5" aria-hidden="true" />
            {result?.via === "template" ? t("chats.forward.sentTemplate") : result?.via === "queued" ? t("chats.forward.sentQueued") : t("chats.forward.sent")}
          </span>
        )}
      </button>
    </li>
  )
}

/** Qué se va a reenviar: el texto o el tipo de archivo con su nombre. */
function MessagePreview({ message }: { message: Message }) {
  const { t } = useTranslation()
  const kind = message.message_type ?? "text"
  const label =
    kind === "image" ? t("chats.forward.kind.image")
      : kind === "video" ? t("chats.forward.kind.video")
      : kind === "document" ? t("chats.forward.kind.document")
        : kind === "audio" ? t("chats.forward.kind.audio")
          : kind === "contacts" ? t("chats.forward.kind.contacts")
            : null
  const text = [message.media_filename, message.content !== message.media_filename ? message.content : null]
    .filter(Boolean)
    .join(" · ")

  return (
    <div className="rounded-md border-l-4 border-primary/60 bg-muted/50 px-3 py-2">
      <p className="text-xs font-medium text-muted-foreground">{t("chats.forward.preview")}</p>
      <p className="line-clamp-3 whitespace-pre-wrap break-words text-sm">
        {label && <span className="font-medium">{label}{text ? " · " : ""}</span>}
        {text}
      </p>
    </div>
  )
}
