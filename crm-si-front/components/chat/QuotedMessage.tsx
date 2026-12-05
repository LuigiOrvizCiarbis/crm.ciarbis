"use client"

import type { Message, MessageReplyPreview } from "@/data/types"
import type { ChannelType } from "@/data/enums"
import { nativeAppStyle } from "@/lib/utils/channelHelpers"
import { useTranslation } from "@/hooks/useTranslation"
import { useAuthStore } from "@/store/useAuthStore"
import { senderEdge, senderEdgeOnAccent, senderHueStyle, senderInk } from "@/lib/senderColor"
import { parseTemplateContent } from "./messageThreadUtils"

type TFunction = (key: string) => string

/** Recorta un mensaje a los campos que necesita la cita (mismo shape que `reply_to` del back). */
export function toReplyPreview(message: Message): MessageReplyPreview {
  return {
    id: message.id,
    conversation_id: message.conversation_id,
    content: message.content,
    message_type: message.message_type,
    sender_type: message.sender_type,
    sender_id: message.sender_id,
    sender: message.sender,
    direction: message.direction,
    sent_from_native_app: message.sent_from_native_app,
    media_url: message.media_url,
    media_full_url: message.media_full_url,
    media_mime_type: message.media_mime_type,
    media_filename: message.media_filename,
    deleted_at: message.deleted_at,
  }
}

function quoteAuthor(
  quoted: MessageReplyPreview,
  contactName: string | null | undefined,
  currentUserId: number | undefined,
  t: TFunction,
): string {
  if (quoted.direction === "outbound") {
    if (quoted.sender_type === "system") return t("chats.aiBadge")
    const isMine = quoted.sender_id == null || quoted.sender_id === currentUserId
    return isMine ? t("chats.replyAuthorYou") : quoted.sender?.name || t("chats.replyAuthorAgent")
  }
  return quoted.sender?.name || contactName || t("chats.replyAuthorContact")
}

/**
 * Autor citado con color propio: otro agente, o un participante de grupo (el back
 * sólo adjunta `sender` a contactos en grupos). Las citas propias y las del
 * contacto de un chat directo quedan con el acento de siempre.
 */
function quoteHueId(quoted: MessageReplyPreview, currentUserId: number | undefined): number | null {
  if (quoted.sender_id == null || quoted.sender_type === "system") return null
  if (quoted.direction === "outbound") return quoted.sender_id === currentUserId ? null : quoted.sender_id
  return quoted.sender ? quoted.sender_id : null
}

function quoteSnippet(quoted: MessageReplyPreview, t: TFunction): string {
  const content = quoted.content
  if (quoted.deleted_at) return t("chats.messageDeleted")
  switch (quoted.message_type) {
    case "image":
      return `📷 ${content || t("chats.quotedImage")}`
    case "sticker":
      return `🏷️ ${t("chats.quotedSticker")}`
    case "video":
      return `🎥 ${content || t("chats.quotedVideo")}`
    case "audio":
      return `🎵 ${t("chats.quotedAudio")}`
    case "document":
      return `📄 ${quoted.media_filename || content || t("chats.quotedDocument")}`
    case "contacts":
      return `👤 ${content || t("chats.quotedContacts")}`
    case "flow":
    case "flow_response":
      return `📋 ${content || t("chats.quotedFlow")}`
  }
  const template = parseTemplateContent(content || "")
  if (template.isTemplate) return template.title || template.body
  return content || t("chats.messageWithoutText")
}

interface QuotedMessageProps {
  quoted: MessageReplyPreview
  contactName?: string | null
  /** Canal del chat: autor y color de una cita escrita en su app nativa. */
  channelType?: ChannelType
  onAccent?: boolean
  onClick?: () => void
  className?: string
}

/** Cita estilo WhatsApp: autor + extracto, con miniatura si es imagen/sticker. */
export function QuotedMessage({ quoted, contactName, channelType, onAccent = false, onClick, className }: QuotedMessageProps) {
  const { t } = useTranslation()
  const currentUserId = useAuthStore((state) => state.user?.id)
  const thumbnail =
    (quoted.message_type === "image" || quoted.message_type === "sticker") && !quoted.deleted_at
      ? quoted.media_full_url || quoted.media_url
      : null
  // Escrita en la app nativa del canal: se cita con la app y su color, no con el dueño del canal.
  const nativeApp = quoted.direction === "outbound" && quoted.sent_from_native_app ? nativeAppStyle(channelType) : null
  const hueId = nativeApp ? null : quoteHueId(quoted, currentUserId)
  const edge = nativeApp
    ? nativeApp.outline
    : hueId == null
      ? onAccent ? "border-primary-foreground/60" : "border-primary"
      : onAccent ? senderEdgeOnAccent : senderEdge
  const surface = onAccent ? "bg-primary-foreground/15" : "bg-background/60"
  // Sobre la burbuja propia el nombre queda en el texto del acento: el tono del autor no contrasta ahí.
  const authorColor = onAccent ? "" : nativeApp ? nativeApp.text : hueId != null ? senderInk : ""
  const author = nativeApp ? t(nativeApp.labelKey) : quoteAuthor(quoted, contactName, currentUserId, t)
  const style = hueId == null ? undefined : senderHueStyle(hueId)
  const classes = `flex w-full min-w-[8rem] items-stretch gap-2 rounded-md border-l-4 px-2 py-1 text-left ${edge} ${surface} ${className ?? ""}`

  const inner = (
    <>
      <span className="flex min-w-0 flex-1 flex-col">
        <span className={`text-[11px] font-semibold ${authorColor}`}>{author}</span>
        <span className="text-xs opacity-80 line-clamp-2 whitespace-pre-wrap [overflow-wrap:anywhere]">
          {quoteSnippet(quoted, t)}
        </span>
      </span>
      {thumbnail && (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={thumbnail} alt="" className="h-10 w-10 shrink-0 rounded object-cover" />
      )}
    </>
  )

  if (onClick) {
    return (
      <button type="button" onClick={onClick} aria-label={t("chats.goToQuotedMessage")} className={classes} style={style}>
        {inner}
      </button>
    )
  }
  return <div className={classes} style={style}>{inner}</div>
}
