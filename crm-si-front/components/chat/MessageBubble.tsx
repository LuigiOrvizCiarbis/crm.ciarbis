"use client"

import { AiFeedbackRating, AiInterventionReason, Message, TranslationLanguage, SharedContact } from "@/data/types"
import { MessageStatus } from "./MessageStatus"
import { MessageReactions } from "./MessageReactions"
import { ReactionPicker } from "./ReactionPicker"
import { EmojiPicker } from "./EmojiPicker"
import { MoreHorizontal, Pencil, Trash2, Bot, Languages, EyeOff, Phone, Mail, Ban, AlertCircle, Reply, ShoppingCart, ThumbsDown, ThumbsUp, Forward } from "lucide-react"
import { RatingButton } from "@/components/RatingButton"
import { AiReasonPicker } from "./AiReasonPicker"
import { useTranslation } from "@/hooks/useTranslation"
import { useLongPress } from "@/hooks/useLongPress"
import { useSwipeToReply, SWIPE_REPLY_THRESHOLD } from "@/hooks/useSwipeToReply"
import { QuotedMessage } from "./QuotedMessage"
import { memo, useId, useRef, useState } from "react"
import { senderHueStyle, senderInk, senderTint } from "@/lib/senderColor"
import { channelKey, nativeAppStyle } from "@/lib/utils/channelHelpers"
import type { ChannelType } from "@/data/enums"
import { PlatformIcon } from "./PlatformIcon"
import {
  Sheet,
  SheetContent,
  SheetHeader,
  SheetTitle,
} from "@/components/ui/sheet"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Popover, PopoverContent, PopoverAnchor } from "@/components/ui/popover"
import { Button } from "@/components/ui/button"
import {
  parseTemplateContent,
  MessageBubbleImage,
  MessageBubbleSticker,
  MessageBubbleVideo,
  MessageBubbleDocument,
} from "./messageThreadUtils"
import { MessageText } from "./MessageText"
import { LinkPreviewCard } from "./LinkPreviewCard"
import { AudioPlayer } from "./AudioPlayer"
import { CatalogMessageCard, isCatalogInteractive } from "./CatalogMessageCard"
import { FlowMessageCard } from "./FlowMessageCard"
import { useChatAppearanceStore } from "@/store/useChatAppearanceStore"

export interface TranslationState {
  content?: string
  sourceContent: string
  targetLanguage: TranslationLanguage
  visible: boolean
  loading: boolean
  error?: string
}

interface MessageBubbleProps {
  message: Message
  /** Último de una tanda del mismo emisor: sólo ese lleva cola y hora. */
  isLastOfGroup: boolean
  /** Primero de la tanda: separa del bloque anterior. */
  isFirstOfGroup: boolean
  translationLanguage: TranslationLanguage
  translationState?: TranslationState
  normalizedQuery: string
  activeMatchKey: string | null
  onTranslate: (message: Message) => void
  onEdit?: (message: Message) => void
  onDelete?: (message: Message) => void
  onReact?: (message: Message, emoji: string) => void
  onSaveContact?: (message: Message, index: number) => void
  onRetrySend?: (message: Message) => void
  onDiscardFailedSend?: (message: Message) => void
  canEdit: boolean
  canDelete: boolean
  canTranslate: boolean
  canReact: boolean
  canReply: boolean
  onReply?: (message: Message) => void
  /** Reenviar a otros chats (Chats › Reenviar). */
  canForward?: boolean
  onForward?: (message: Message) => void
  onJumpToMessage?: (messageId: number) => void
  isHighlighted?: boolean
  contactName?: string | null
  currentUserId?: number
  /** Muestra el nombre de quien escribió sobre las burbujas inbound de un grupo. */
  isGroupConversation?: boolean
  /** Canal del chat: etiqueta y color de los mensajes escritos en su app nativa. */
  channelType?: ChannelType
  /** Calificación actual del operador sobre esta respuesta de la IA. */
  aiRating?: AiFeedbackRating | null
  /** Califica una respuesta de la IA (👍/👎); se envía como score a Langfuse. */
  onRateAi?: (message: Message, rating: AiFeedbackRating) => void
  /** Hay una calificación en vuelo: los botones se deshabilitan hasta que responda. */
  aiRatingPending?: boolean
  /** Qué salió mal en una respuesta calificada con 👎; se pregunta al marcarlo. */
  onExplainAiRating?: (message: Message, reason: AiInterventionReason, comment?: string) => void
}

/**
 * Memoizada: el hilo re-renderiza en cada mensaje nuevo, cambio de estado o
 * reacción; sólo la burbuja cuyo `message` (u otra prop) cambió vuelve a pintarse.
 * MessageList debe pasar callbacks estables y props de búsqueda acotadas a esta burbuja.
 */
export const MessageBubble = memo(function MessageBubble({
  message: msg,
  isLastOfGroup,
  isFirstOfGroup,
  translationLanguage,
  translationState,
  normalizedQuery,
  activeMatchKey,
  onTranslate,
  onEdit,
  onDelete,
  onReact,
  canEdit,
  canDelete,
  canTranslate,
  canReact,
  canReply,
  onReply,
  canForward = false,
  onForward,
  onJumpToMessage,
  isHighlighted = false,
  contactName,
  currentUserId,
  isGroupConversation = false,
  channelType,
  onSaveContact,
  onRetrySend,
  onDiscardFailedSend,
  aiRating = null,
  onRateAi,
  aiRatingPending = false,
  onExplainAiRating,
}: MessageBubbleProps) {
  const { t, language } = useTranslation()
  const bubbleAppearance = useChatAppearanceStore((state) => state.bubbles)
  const [showOriginal, setShowOriginal] = useState(false)
  const [askingAiReason, setAskingAiReason] = useState(false)
  const aiReasonTitleId = useId()
  const thumbsDownRef = useRef<HTMLSpanElement>(null)
  // Como Radix con un PopoverTrigger: al cerrar, el foco vuelve al 👎 salvo
  // que el operador haya hecho clic en otro lado.
  const aiReasonDismissedOutside = useRef(false)

  const isUser = msg.sender_type === "user"
  const isBot = msg.sender_type === "system" && msg.direction === "outbound"
  const isOwn = isUser || isBot
  const isDeleted = !!msg.deleted_at
  const isEdited = !!msg.edited_at && !isDeleted
  // Optimista: id temporal hasta que el back confirma el envío.
  const isLocal = typeof msg.id !== "number"
  const hasOriginalContent =
    isEdited && !!msg.original_content && msg.original_content !== msg.content

  const mediaUrl = msg.media_full_url || msg.media_url
  const isImage = msg.message_type === "image" && mediaUrl
  const isSticker = msg.message_type === "sticker" && mediaUrl
  const isAudio = msg.message_type === "audio" && mediaUrl
  const isVideo = msg.message_type === "video" && mediaUrl
  // El documento no depende de mediaUrl (público, legado): se sirve por el
  // endpoint autenticado /api/messages/{id}/media, así que basta con el tipo.
  const isDocument = msg.message_type === "document"
  const isContacts = msg.message_type === "contacts" && Array.isArray(msg.contacts)
  const isFlow = msg.message_type === "flow" || msg.message_type === "flow_response"
  const catalogInteractive = isCatalogInteractive(msg.interactive) ? msg.interactive : null

  const parsed = !isImage && !isSticker && !isAudio && !isVideo && !isDocument && !isContacts && !isFlow && !catalogInteractive && !isDeleted
    ? parseTemplateContent(msg.content || "")
    : { isTemplate: false, title: "", body: "" }

  const matchKeyPrefix = `msg-${msg.id}`
  const isCurrentTranslation =
    translationState?.sourceContent === msg.content &&
    translationState.targetLanguage === translationLanguage

  const reactions = msg.reaction_summary ?? []
  const myReaction = reactions.find((r) => !!currentUserId && (r.reactor_user_ids ?? []).includes(currentUserId))

  // Un mensaje sin ninguna otra acción (p.ej. imagen inbound sin texto) igual
  // necesita menú/long-press si se puede reaccionar: sin esto en hasActions,
  // esos mensajes se quedan sin forma de abrir el picker.
  const showForward = canForward && !!onForward
  const hasActions = canEdit || canDelete || canTranslate || canReact || canReply || showForward

  // El menú por hover es inalcanzable en touch: ahí las acciones se abren con
  // toque sostenido sobre la burbuja, igual que en WhatsApp.
  const [isActionSheetOpen, setIsActionSheetOpen] = useState(false)
  const longPress = useLongPress(() => {
    if (hasActions) setIsActionSheetOpen(true)
  })

  // Deslizar a la derecha responde (mobile). Convive con el long-press: este
  // se cancela apenas el dedo se mueve, así que un swipe nunca abre la hoja.
  const swipe = useSwipeToReply(() => onReply?.(msg), { enabled: canReply && !!onReply })
  const bubbleTouchHandlers = {
    onTouchStart: (e: React.TouchEvent) => {
      if (hasActions) longPress.onTouchStart(e)
      swipe.onTouchStart(e)
    },
    onTouchMove: (e: React.TouchEvent) => {
      if (hasActions) longPress.onTouchMove(e)
      swipe.onTouchMove(e)
    },
    onTouchEnd: () => {
      if (hasActions) longPress.onTouchEnd()
      swipe.onTouchEnd()
    },
    onTouchCancel: () => {
      if (hasActions) longPress.onTouchCancel()
      swipe.onTouchCancel()
    },
    ...(hasActions ? { onContextMenu: longPress.onContextMenu } : {}),
  }

  // Picker completo de emoji, separado del DropdownMenu/Sheet de acciones:
  // anidar un Popover/Sheet dentro de otro portal de Radix rompe el focus
  // trap, así que primero se cierra el contenedor de acciones y luego se abre
  // este.
  const [isEmojiPopoverOpen, setIsEmojiPopoverOpen] = useState(false)
  const [isEmojiSheetOpen, setIsEmojiSheetOpen] = useState(false)

  const handleReactSelect = (emoji: string) => {
    onReact?.(msg, emoji)
    setIsEmojiPopoverOpen(false)
    setIsEmojiSheetOpen(false)
  }

  const sheetActions = [
    ...(canReply && onReply
      ? [{
          key: "reply",
          label: t("chats.replyMessage"),
          Icon: Reply,
          destructive: false,
          onSelect: () => onReply(msg),
        }]
      : []),
    ...(showForward
      ? [{
          key: "forward",
          label: t("chats.forward.action"),
          Icon: Forward,
          destructive: false,
          onSelect: () => onForward!(msg),
        }]
      : []),
    ...(canTranslate
      ? [{
          key: "translate",
          label:
            isCurrentTranslation && translationState.visible
              ? t("chats.hideTranslation")
              : isCurrentTranslation && translationState.content
                ? t("chats.showTranslation")
                : t("chats.translateMessage"),
          Icon: isCurrentTranslation && translationState?.visible ? EyeOff : Languages,
          destructive: false,
          onSelect: () => onTranslate(msg),
        }]
      : []),
    ...(canEdit && onEdit
      ? [{
          key: "edit",
          label: t("chats.editMessage"),
          Icon: Pencil,
          destructive: false,
          onSelect: () => onEdit(msg),
        }]
      : []),
    ...(canDelete && onDelete
      ? [{
          key: "delete",
          label: t("chats.deleteMessage"),
          Icon: Trash2,
          destructive: true,
          onSelect: () => onDelete(msg),
        }]
      : []),
  ]

  const actionsMenu = hasActions ? (
    <Popover open={isEmojiPopoverOpen} onOpenChange={setIsEmojiPopoverOpen}>
      <PopoverAnchor asChild>
        <div
          className={`flex items-center opacity-0 transition-opacity group-hover/msg:opacity-100 focus-within:opacity-100 ${
            isOwn ? "mr-1 flex-row-reverse" : "ml-1"
          }`}
        >
          {canReply && onReply && (
            <Button
              variant="ghost"
              size="icon"
              className="h-7 w-7"
              aria-label={t("chats.replyMessage")}
              onClick={() => onReply(msg)}
            >
              <Reply className="h-4 w-4 text-muted-foreground" aria-hidden="true" />
            </Button>
          )}
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="icon" className="h-7 w-7" aria-label={t("chats.messageActions")}>
                <MoreHorizontal className="h-4 w-4 text-muted-foreground" aria-hidden="true" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align={isOwn ? "end" : "start"}>
              {canReact && onReact && (
                <>
                  <ReactionPicker
                    onSelect={handleReactSelect}
                    onMore={() => setIsEmojiPopoverOpen(true)}
                    currentEmoji={myReaction?.emoji}
                  />
                  <DropdownMenuSeparator />
                </>
              )}
              {canReply && onReply && (
                <DropdownMenuItem onClick={() => onReply(msg)}>
                  <Reply className="h-4 w-4 mr-2" />
                  {t("chats.replyMessage")}
                </DropdownMenuItem>
              )}
              {showForward && (
                <DropdownMenuItem onClick={() => onForward!(msg)}>
                  <Forward className="h-4 w-4 mr-2" />
                  {t("chats.forward.action")}
                </DropdownMenuItem>
              )}
              {canTranslate && (
                <DropdownMenuItem
                  onClick={() => onTranslate(msg)}
                  disabled={isCurrentTranslation && translationState.loading}
                >
                  {isCurrentTranslation && translationState.visible ? (
                    <EyeOff className="h-4 w-4 mr-2" />
                  ) : (
                    <Languages className="h-4 w-4 mr-2" />
                  )}
                  {isCurrentTranslation && translationState.visible
                    ? t("chats.hideTranslation")
                    : isCurrentTranslation && translationState.content
                      ? t("chats.showTranslation")
                      : t("chats.translateMessage")}
                </DropdownMenuItem>
              )}
              {canEdit && onEdit && (
                <DropdownMenuItem onClick={() => onEdit(msg)}>
                  <Pencil className="h-4 w-4 mr-2" />
                  {t("chats.editMessage")}
                </DropdownMenuItem>
              )}
              {canDelete && onDelete && (
                <DropdownMenuItem
                  className="text-destructive focus:text-destructive"
                  onClick={() => onDelete(msg)}
                >
                  <Trash2 className="h-4 w-4 mr-2" />
                  {t("chats.deleteMessage")}
                </DropdownMenuItem>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      </PopoverAnchor>
      {canReact && onReact && (
        <PopoverContent align={isUser ? "end" : "start"} className="w-80 p-3">
          <EmojiPicker onSelect={handleReactSelect} />
        </PopoverContent>
      )}
    </Popover>
  ) : null

  // Radio asimétrico: la esquina del lado del emisor se endereza sólo en el
  // último mensaje de la tanda, que es el que lleva la cola.
  const corner = !isLastOfGroup
    ? "rounded-2xl"
    : isOwn
      ? "rounded-2xl rounded-br-sm"
      : "rounded-2xl rounded-bl-sm"

  // Escrito en la app nativa del canal: Meta no dice quién, así que muestra la app y no al dueño del canal.
  const isNativeApp = isUser && !!msg.sent_from_native_app
  const nativeApp = isNativeApp ? nativeAppStyle(channelType) : null
  // Varios agentes responden en el mismo canal: cada tanda dice quién la escribió.
  // Sin sender_id es un optimista propio (algunos envíos no lo setean).
  const isMine = isUser && !isNativeApp && (msg.sender_id == null || msg.sender_id === currentUserId)
  const isOtherAgent = isUser && !isNativeApp && !isMine
  const authorLabel = !isUser || isNativeApp ? null : isMine ? t("chats.senderMe") : msg.sender?.name ?? null
  // Color por autor: otros agentes (burbuja teñida y nombre) y participantes de un grupo (sólo el nombre).
  const authorHueStyle =
    msg.sender_id != null && (isOtherAgent || (isGroupConversation && !isOwn)) ? senderHueStyle(msg.sender_id) : undefined

  // Lo propio va en el color de acción; lo de otro agente, en el tinte de su color; lo de la app
  // nativa, relleno como lo enviado y con borde del canal y el nombre de la app arriba (pedido de
  // Luigi 26/12: antes iba sin relleno y no tomaba el color de Apariencia).
  // La IA tiene su propio color: se distingue de lo que escribió una persona del equipo. Su relleno es
  // opaco (mezcla con el fondo) para que las texturas del chat no se vean a través (pedido de Luigi 26/12).
  // Un mensaje borrado pierde el color de su emisor: queda como hueco punteado, legible y sin peso.
  // Con un color de "Apariencia" para los enviados, todo lo que manda el equipo (vos u otro
  // agente) va en ese color; quién lo escribió lo dice el nombre arriba del globo, en su color.
  const paintsTeamOutgoing = !isDeleted && isOtherAgent && !!bubbleAppearance.outgoing
  const surface = isDeleted
    ? "border border-dashed border-border text-muted-foreground"
    : nativeApp
      ? `border ${nativeApp.outline} bg-primary text-primary-foreground`
      : isMine || paintsTeamOutgoing
        ? "bg-primary text-primary-foreground"
        : isOtherAgent
          ? senderTint
          : isBot
            ? "border border-ai/30 bg-[color-mix(in_oklab,var(--ai)_10%,var(--background))]"
            : "bg-muted"
  const onAccent = (isMine || paintsTeamOutgoing || !!nativeApp) && !isDeleted
  // Colores elegidos en "Apariencia": los enviados (equipo y app nativa) y el del cliente. La IA
  // conserva su color para seguir distinguiéndose.
  const isPlainIncoming = !isDeleted && !nativeApp && !isMine && !isOtherAgent && !isBot
  const appearanceStyle = onAccent ? bubbleAppearance.outgoing : isPlainIncoming ? bubbleAppearance.incoming : undefined

  const timestamp = msg.delivered_at || msg.created_at
  // Los mensajes fallidos siempre conservan su estado visible, aunque otro
  // mensaje del mismo emisor los siga dentro de la ventana de agrupación.
  const showStatusRow = isLastOfGroup || (msg.direction === "outbound" && !!msg.failed_at)
  const playsAudio = !isDeleted && Boolean(isAudio && mediaUrl)

  // La hora vive dentro de la burbuja, abajo a la derecha junto al estado. Normalmente sólo
  // el último de la tanda la muestra; los fallos mantienen su estado visible en cada mensaje.
  const statusContent = showStatusRow && (timestamp || msg.failed_at) ? (
    <>
      {isEdited && (hasOriginalContent ? (
        <button
          type="button"
          className="rounded-sm underline decoration-current/40 underline-offset-2 hover:decoration-current focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          onClick={() => setShowOriginal((value) => !value)}
          aria-expanded={showOriginal}
          title={showOriginal ? t("chats.hideOriginal") : t("chats.showOriginal")}
        >
          {t("chats.edited")}
        </button>
      ) : (
        <span>{t("chats.edited")}</span>
      ))}
      {timestamp && (
        <span className={`tabular-nums ${onAccent ? "text-primary-foreground" : ""}`}>
          {new Date(timestamp).toLocaleTimeString(language, { hour: "2-digit", minute: "2-digit" })}
        </span>
      )}
      <MessageStatus message={msg} onAccent={onAccent} />
    </>
  ) : null

  const body = isDeleted ? (
    <p className="flex items-center gap-1.5 text-sm italic">
      <Ban className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
      {t("chats.messageDeleted")}
    </p>
  ) : hasOriginalContent ? (
    <div>
      {/* El original queda a un toque de "editado": a la vista ensuciaba cada mensaje corregido. */}
      {showOriginal && (
        <p className="mb-1.5 border-b border-current/20 pb-1.5 text-xs line-through whitespace-pre-wrap [overflow-wrap:anywhere]">
          {msg.original_content}
        </p>
      )}
      <p className="text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">
        <MessageText
          content={msg.content || ""}
          query={normalizedQuery}
          activeMatchKey={activeMatchKey}
          matchKeyPrefix={matchKeyPrefix}
          onAccent={onAccent}
        />
      </p>
    </div>
  ) : isImage && mediaUrl ? (
    <div className="space-y-1">
      <MessageBubbleImage mediaUrl={mediaUrl} onAccent={onAccent} />
      {msg.content && (
        <p className="mt-1 text-sm">
          <MessageText
            content={msg.content}
            query={normalizedQuery}
            activeMatchKey={activeMatchKey}
            matchKeyPrefix={matchKeyPrefix}
            onAccent={onAccent}
          />
        </p>
      )}
    </div>
  ) : isSticker && mediaUrl ? (
    <div className="space-y-1">
      <MessageBubbleSticker mediaUrl={mediaUrl} />
      {msg.content && (
        <p className="mt-1 text-sm">
          <MessageText
            content={msg.content}
            query={normalizedQuery}
            activeMatchKey={activeMatchKey}
            matchKeyPrefix={matchKeyPrefix}
            onAccent={onAccent}
          />
        </p>
      )}
    </div>
  ) : isAudio && mediaUrl ? (
    <AudioPlayer src={mediaUrl} filename={msg.media_filename} onAccent={onAccent} meta={statusContent} />
  ) : isVideo && mediaUrl ? (
    <div className="space-y-1">
      <MessageBubbleVideo mediaUrl={mediaUrl} />
      {msg.content && (
        <p className="mt-1 text-sm">
          <MessageText
            content={msg.content}
            query={normalizedQuery}
            activeMatchKey={activeMatchKey}
            matchKeyPrefix={matchKeyPrefix}
            onAccent={onAccent}
          />
        </p>
      )}
    </div>
  ) : isDocument ? (
    <div className="space-y-1">
      <MessageBubbleDocument
        messageId={isLocal ? null : msg.id}
        filename={msg.media_filename}
        mimeType={msg.media_mime_type}
        onAccent={onAccent}
      />
      {msg.content && (
        <p className="mt-1 text-sm">
          <MessageText
            content={msg.content}
            query={normalizedQuery}
            activeMatchKey={activeMatchKey}
            matchKeyPrefix={matchKeyPrefix}
            onAccent={onAccent}
          />
        </p>
      )}
    </div>
  ) : isContacts ? (
    <div className="space-y-2">
      {(msg.contacts as SharedContact[]).map((contact, index) => (
        <div key={`${contact.name.formatted_name}-${index}`} className="min-w-56 rounded-lg border border-current/15 bg-background/40 p-2.5">
          <p className="text-sm font-semibold">{contact.name.formatted_name}</p>
          {contact.phones?.map((phone, phoneIndex) => phone.phone && <p key={`p-${phoneIndex}`} className="flex items-center gap-1.5 text-xs opacity-80"><Phone className="size-3 shrink-0" aria-hidden="true" />{phone.phone}</p>)}
          {contact.emails?.map((email, emailIndex) => email.email && <p key={`e-${emailIndex}`} className="flex items-center gap-1.5 text-xs opacity-80"><Mail className="size-3 shrink-0" aria-hidden="true" /><span className="min-w-0 truncate">{email.email}</span></p>)}
          {contact.org?.company && <p className="text-xs opacity-70">{contact.org.company}{contact.org.title ? ` · ${contact.org.title}` : ""}</p>}
          {msg.direction === "inbound" && onSaveContact && <button type="button" className="mt-2 text-xs font-medium underline underline-offset-2" onClick={() => onSaveContact(msg, index)}>Guardar en contactos</button>}
        </div>
      ))}
    </div>
  ) : isFlow ? (
    <FlowMessageCard message={msg} onAccent={onAccent} />
  ) : catalogInteractive ? (
    <CatalogMessageCard interactive={catalogInteractive} onAccent={onAccent}>
      <MessageText
        content={msg.content || ""}
        query={normalizedQuery}
        activeMatchKey={activeMatchKey}
        matchKeyPrefix={matchKeyPrefix}
        onAccent={onAccent}
      />
    </CatalogMessageCard>
  ) : parsed.isTemplate ? (
    <div className="space-y-1">
      <span className="text-xs font-medium opacity-75">{parsed.title}</span>
      {parsed.body && (
        <p className="text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">
          <MessageText
            content={parsed.body}
            query={normalizedQuery}
            activeMatchKey={activeMatchKey}
            matchKeyPrefix={matchKeyPrefix}
            onAccent={onAccent}
          />
        </p>
      )}
    </div>
  ) : (
    <div>
      <p className="text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">
        {msg.message_type === "order" && (
          <ShoppingCart className="mr-1 inline h-4 w-4 align-text-bottom" aria-hidden="true" />
        )}
        <MessageText
          content={msg.content || ""}
          query={normalizedQuery}
          activeMatchKey={activeMatchKey}
          matchKeyPrefix={matchKeyPrefix}
          onAccent={onAccent}
        />
      </p>
      {msg.link_preview && <LinkPreviewCard preview={msg.link_preview} onAccent={onAccent} />}
    </div>
  )

  return (
    <div
      data-message-id={msg.id}
      className={`group/msg relative flex ${isOwn ? "justify-end" : "justify-start"} ${
        isFirstOfGroup ? "mt-3" : "mt-0.5"
      }`}
    >
      {swipe.offset > 0 && (
        <span
          aria-hidden="true"
          className="pointer-events-none absolute left-1 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-full bg-muted text-muted-foreground"
          style={{ opacity: Math.min(swipe.offset / SWIPE_REPLY_THRESHOLD, 1) }}
        >
          <Reply className="h-4 w-4" />
        </span>
      )}

      {isOwn && actionsMenu}

      {/* Wrapper en columna: la burbuja y los chips de reacción son hermanos
          en flujo normal (no absolute), así una tanda de mensajes agrupados
          con mt-0.5 nunca queda tapada por los chips del anterior. */}
      <div
        className={`flex max-w-[80%] flex-col sm:max-w-[75%] ${isOwn ? "items-end" : "items-start"} ${
          swipe.dragging ? "" : "transition-transform duration-200 motion-reduce:transition-none"
        }`}
        style={{ transform: swipe.offset ? `translateX(${swipe.offset}px)` : undefined }}
      >
        <div
          className={`relative w-fit max-w-full overflow-visible break-words px-3 py-2 ${corner} ${surface} ${
            hasActions ? "[-webkit-touch-callout:none]" : ""
          } ${canReply && onReply ? "touch-pan-y" : ""} ${
            isHighlighted
              ? "ring-2 ring-primary/60 ring-offset-2 ring-offset-background transition-shadow motion-reduce:transition-none"
              : ""
          }`}
          style={appearanceStyle ? { ...authorHueStyle, ...appearanceStyle } : authorHueStyle}
          {...bubbleTouchHandlers}
        >
          {isBot && (
            <div className="mb-1 flex items-center gap-1 text-[11px] font-medium text-ai">
              <Bot className="h-3 w-3" />
              {t("chats.aiBadge")}
            </div>
          )}

          {authorLabel && isFirstOfGroup && (
            <div
              className={`mb-0.5 text-[11px] font-semibold ${
                paintsTeamOutgoing
                  ? "text-[color:var(--sender-ink-on-primary)]"
                  : onAccent
                    ? "text-primary-foreground/80"
                    : isOtherAgent
                      ? senderInk
                      : "text-muted-foreground"
              }`}
            >
              {authorLabel}
            </div>
          )}

          {nativeApp && (
            <div className="mb-0.5 flex items-center gap-1 text-[11px] font-semibold text-primary-foreground/85">
              <PlatformIcon type={channelKey(channelType)} className="h-3 w-3" aria-hidden="true" />
              {t(nativeApp.labelKey)}
            </div>
          )}

          {isGroupConversation && !isOwn && isFirstOfGroup && msg.sender?.name && (
            <div className={`mb-0.5 text-[11px] font-semibold ${senderInk}`}>
              {msg.sender.name}
            </div>
          )}

          {msg.forwarded_from_message_id && !isDeleted && (
            <div className={`mb-0.5 flex items-center gap-1 text-[11px] italic ${onAccent ? "text-primary-foreground/80" : "text-muted-foreground"}`}>
              <Forward className="h-3 w-3" aria-hidden="true" />
              {t("chats.forward.forwarded")}
            </div>
          )}

          {msg.reply_to && !isDeleted && (
            <QuotedMessage
              quoted={msg.reply_to}
              contactName={contactName}
              channelType={channelType}
              onAccent={onAccent}
              className="mb-1"
              onClick={onJumpToMessage ? () => onJumpToMessage(msg.reply_to!.id) : undefined}
            />
          )}

          {body}

          {translationState?.visible && isCurrentTranslation && (
            <div className="mt-2 border-t border-current/15 pt-2" aria-live="polite">
              <div className="mb-1 flex items-center justify-between gap-3 text-[11px] font-medium opacity-70">
                <span className="inline-flex items-center gap-1">
                  <Languages className="h-3 w-3" />
                  {t("chats.translationTo", { language: t(`chats.language.${translationLanguage}`) })}
                </span>
                {!translationState.loading && !translationState.error && (
                  <button
                    type="button"
                    className="rounded-sm underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    onClick={() => onTranslate(msg)}
                  >
                    {t("chats.hideTranslation")}
                  </button>
                )}
              </div>
            {translationState.loading ? (
              <div className="space-y-1.5 py-1" aria-label={t("chats.translating")}>
                <div className="h-3 w-full animate-pulse rounded-sm bg-current/10 motion-reduce:animate-none" />
                <div className="h-3 w-2/3 animate-pulse rounded-sm bg-current/10 motion-reduce:animate-none" />
              </div>
            ) : translationState.error ? (
              <div className="flex items-start justify-between gap-2 text-xs">
                <span className="opacity-80">{translationState.error}</span>
              </div>
            ) : (
              <p className="text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">
                <MessageText
                  content={translationState.content || ""}
                  query=""
                  activeMatchKey={null}
                  matchKeyPrefix={`${matchKeyPrefix}-translation`}
                  onAccent={onAccent}
                />
              </p>
            )}
          </div>
        )}

          {/* En los audios la hora va en la fila del reproductor. */}
          {statusContent && !playsAudio && (
            <div
              className={`mt-0.5 flex items-center justify-end gap-1 text-[11px] ${
                onAccent ? "" : "text-muted-foreground"
              }`}
            >
              {statusContent}
            </div>
          )}
        </div>

        {/* El motivo del fallo a la vista: sólo con el ícono, nadie se enteraba de que el mensaje no salió. */}
        {msg.direction === "outbound" && msg.failed_at && (
          <p className="mt-1 flex max-w-full items-start gap-1 text-xs text-destructive">
            <AlertCircle className="mt-px h-3.5 w-3.5 shrink-0" aria-hidden="true" />
            <span>
              {msg.error_message ? `${t("chats.messageFailed")}: ${msg.error_message}` : t("chats.messageFailed")}
            </span>
          </p>
        )}
        {msg.direction === "outbound" && msg.failed_at && isLocal && (onRetrySend || onDiscardFailedSend) && (
          <div className="mt-0.5 flex items-center gap-3 text-xs font-medium">
            {onRetrySend && (
              <button
                type="button"
                className="rounded-sm text-primary underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                onClick={() => onRetrySend(msg)}
              >
                {t("chats.retrySend")}
              </button>
            )}
            {onDiscardFailedSend && (
              <button
                type="button"
                className="rounded-sm text-muted-foreground underline-offset-2 hover:text-foreground hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                onClick={() => onDiscardFailedSend(msg)}
              >
                {t("chats.discardFailedSend")}
              </button>
            )}
          </div>
        )}

        {/* Siempre visible (no sólo al hover) para que funcione en mobile. */}
        {isBot && msg.ai_traced && !isDeleted && onRateAi && (
          <div className="mt-0.5 flex items-center gap-0.5">
            <RatingButton
              label={t("chats.aiFeedbackUp")}
              active={aiRating === 1}
              disabled={aiRatingPending}
              onClick={() => onRateAi(msg, 1)}
              icon={ThumbsUp}
            />
            {/* Si el 👎 falla y vuelve atrás, la pregunta se cierra: no hay voto que explicar. */}
            <Popover
              open={askingAiReason && aiRating === -1}
              onOpenChange={(open) => {
                if (open) aiReasonDismissedOutside.current = false
                setAskingAiReason(open)
              }}
            >
              <PopoverAnchor asChild>
                <span ref={thumbsDownRef} className="inline-flex">
                  <RatingButton
                    label={t("chats.aiFeedbackDown")}
                    active={aiRating === -1}
                    disabled={aiRatingPending}
                    onClick={() => {
                      // Se pregunta sólo al marcar el 👎, no al volver a tocarlo.
                      if (aiRating !== -1 && onExplainAiRating) {
                        aiReasonDismissedOutside.current = false
                        setAskingAiReason(true)
                      }
                      onRateAi(msg, -1)
                    }}
                    icon={ThumbsDown}
                  />
                </span>
              </PopoverAnchor>
              <PopoverContent
                side="top"
                align="start"
                className="w-80 p-3"
                aria-labelledby={aiReasonTitleId}
                onInteractOutside={() => {
                  aiReasonDismissedOutside.current = true
                }}
                onCloseAutoFocus={(event) => {
                  event.preventDefault()
                  if (!aiReasonDismissedOutside.current) thumbsDownRef.current?.querySelector("button")?.focus()
                }}
              >
                <p id={aiReasonTitleId} className="text-sm font-medium">{t("chats.aiFeedbackReason.title")}</p>
                <p className="text-xs text-muted-foreground">{t("chats.aiFeedbackReason.hint")}</p>
                <AiReasonPicker
                  onSubmit={(reason, comment) => {
                    setAskingAiReason(false)
                    onExplainAiRating?.(msg, reason, comment)
                  }}
                />
              </PopoverContent>
            </Popover>
          </div>
        )}

        <MessageReactions
          reactions={reactions}
          currentUserId={currentUserId}
          onToggle={(emoji) => onReact?.(msg, emoji)}
          disabled={!canReact || !onReact}
        />
      </div>

      {!isOwn && actionsMenu}

      <Sheet open={isActionSheetOpen} onOpenChange={setIsActionSheetOpen}>
        <SheetContent side="bottom" className="gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)]">
          <SheetHeader className="pb-1">
            <SheetTitle className="text-base">{t("chats.messageActions")}</SheetTitle>
            <p className="truncate text-left text-xs text-muted-foreground">
              {msg.content || t("chats.messageWithoutText")}
            </p>
          </SheetHeader>
          {canReact && onReact && (
            <div className="border-b border-border px-2 pb-3">
              <ReactionPicker
                size="touch"
                onSelect={(emoji) => {
                  setIsActionSheetOpen(false)
                  handleReactSelect(emoji)
                }}
                onMore={() => {
                  setIsActionSheetOpen(false)
                  setIsEmojiSheetOpen(true)
                }}
                currentEmoji={myReaction?.emoji}
              />
            </div>
          )}
          <div className="flex flex-col px-2 pb-6">
            {sheetActions.map((action) => (
              <button
                key={action.key}
                type="button"
                className={`flex items-center gap-3 rounded-lg px-3 py-3 text-left text-sm transition-colors hover:bg-accent ${
                  action.destructive ? "text-destructive" : ""
                }`}
                onClick={() => {
                  setIsActionSheetOpen(false)
                  action.onSelect()
                }}
              >
                <action.Icon className={`h-4 w-4 shrink-0 ${action.destructive ? "" : "text-muted-foreground"}`} />
                {action.label}
              </button>
            ))}
          </div>
        </SheetContent>
      </Sheet>

      {canReact && onReact && (
        <Sheet open={isEmojiSheetOpen} onOpenChange={setIsEmojiSheetOpen}>
          <SheetContent side="bottom" className="gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)]">
            <SheetHeader className="pb-2">
              <SheetTitle className="text-base">{t("chats.reactionsTitle")}</SheetTitle>
            </SheetHeader>
            <div className="px-4 pb-6">
              <EmojiPicker size="touch" onSelect={handleReactSelect} />
            </div>
          </SheetContent>
        </Sheet>
      )}
    </div>
  )
})
