import { memo, useEffect, useMemo, useRef, useState, type KeyboardEvent } from "react"
import { Card } from "@/components/ui/card"
import { ContactAvatar } from "@/components/contact-avatar"
import { Badge } from "@/components/ui/badge"
import { LeadScoreBadge } from "@/components/Badges"
import { PlatformIcon } from "@/components/chat/PlatformIcon"
import { EmptyState } from "@/components/EmptyState"
import { SkeletonList } from "@/components/Skeleton"
import { AlertCircle, Bot, Check, Loader2, Megaphone, MessageSquare, Users } from "lucide-react"
import { Conversation, Channel } from "@/data/types"
import { channelTypeToFilterType } from "@/data/enums"
import { useTranslation } from "@/hooks/useTranslation"
import { formatCount } from "@/lib/format-count"
import { FitTagChips } from "@/components/tags/FitTagChips"
import { chatListExtraValue, resolveChatListExtraField } from "@/lib/chats/list-extra-field"
import { useAuthStore } from "@/store/useAuthStore"
import { formatPhoneNumber, getChannelLabel, isChannelAiEnabled } from "@/lib/utils/channelHelpers"

/** Tono de la pill de canal: verde WhatsApp, magenta Instagram, azul Facebook/Messenger, ámbar mail, pizarra el resto. */
const CHANNEL_PILL_TONE: Record<string, string> = {
  whatsapp: "border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:border-emerald-400/35 dark:bg-emerald-400/10 dark:text-emerald-300",
  instagram: "border-pink-500/40 bg-pink-500/10 text-pink-700 dark:border-pink-400/35 dark:bg-pink-400/10 dark:text-pink-300",
  facebook: "border-blue-500/40 bg-blue-500/10 text-blue-700 dark:border-blue-400/35 dark:bg-blue-400/10 dark:text-blue-300",
  mail: "border-amber-500/40 bg-amber-500/10 text-amber-700 dark:border-amber-400/35 dark:bg-amber-400/10 dark:text-amber-300",
}
const CHANNEL_PILL_FALLBACK =
  "border-slate-500/40 bg-slate-500/10 text-slate-700 dark:border-slate-400/35 dark:bg-slate-400/10 dark:text-slate-300"

/** Canal del chat como pill con ícono, borde de 1px y tinte del color del tipo de canal. */
function ChannelPill({ channel, withIdentifier = false, narrow = false }: { channel: Channel; withIdentifier?: boolean; narrow?: boolean }) {
  const type = channelTypeToFilterType(channel.type)
  // Si la lista mezcla canales, el número o la cuenta del canal (getChannelLabel, de main) distingue dos canales con el mismo nombre.
  const label = withIdentifier ? getChannelLabel(channel) : { short: channel.name, full: channel.name }
  return (
    <span
      className={`inline-flex h-5 ${narrow ? 'max-w-[7.5rem]' : 'max-w-[10rem]'} min-w-0 shrink-0 items-center gap-1 rounded-full border px-2 text-[11px] font-medium ${CHANNEL_PILL_TONE[type] ?? CHANNEL_PILL_FALLBACK}`}
      title={label.full}
    >
      <PlatformIcon type={type} className="size-3 shrink-0" aria-hidden="true" />
      <span className="truncate">{label.short}</span>
    </span>
  )
}

interface ConversationCardProps {
  conversation: Conversation
  channel?: Channel
  /** El bot contesta este chat: prendido en el chat, en su canal y en el tenant. */
  aiOn: boolean
  isSelected: boolean
  onClick: (id: number) => void
  /** Roving tabindex: solo la opción activa del listbox entra en el orden de tabulación. */
  tabIndex: 0 | -1
  onFocusOption: (id: number) => void
  selectionMode?: boolean
  isChecked?: boolean
  onToggleSelect?: (id: number) => void
  compact?: boolean
  /** La vista mezcla canales: el chip dice a qué canal (y número) entró el chat. */
  showChannelLabel?: boolean
  /** Dato del contacto que el usuario eligió ver junto al nombre (Ajustes › Lista de chats). */
  extraFieldKey?: string | null
}

const ConversationCard = memo(function ConversationCard({
  conversation,
  channel,
  aiOn,
  isSelected,
  onClick,
  tabIndex,
  onFocusOption,
  selectionMode = false,
  isChecked = false,
  onToggleSelect,
  compact = false,
  showChannelLabel = false,
  extraFieldKey = null,
}: ConversationCardProps) {
  const { t, language } = useTranslation()
  const cardRef = useRef<HTMLDivElement>(null)

  // El chat abierto (p. ej. desde un deep-link) puede estar fuera de vista:
  // lo traemos sin mover la lista si ya se ve.
  useEffect(() => {
    if (isSelected) cardRef.current?.scrollIntoView({ block: "nearest" })
  }, [isSelected])

  const isGroup = conversation.kind === "group"
  const contactName = isGroup
    ? conversation.group?.subject || "Grupo"
    : conversation.contact?.name || t("chats.unnamedContact")
  const contactPhone = isGroup
    ? `${conversation.group?.total_participant_count ?? 0} participantes`
    : formatPhoneNumber(conversation.contact?.phone)
  const leadScore = conversation.leadScore ?? null
  const unreadCount = conversation.unread_count ?? 0
  const isUnread = unreadCount > 0 || Boolean(conversation.unread) || Boolean(conversation.manual_unread)
  const adReferral = isGroup ? null : conversation.adReferral
  const adReferralLabel = adReferral
    ? [t(adReferral.source_type === "post" ? "chats.fromPost" : "chats.fromAd"), adReferral.headline].filter(Boolean).join(": ")
    : null
  const unreadSrText = isUnread
    ? unreadCount > 0
      ? t("chats.unreadBadgeAria", { count: unreadCount })
      : t("chats.unreadDotAria")
    : null

  const formatLastMessageAt = (iso?: string | null) => {
    if (!iso) return "--:--"
    const date = new Date(iso)
    const now = new Date()
    const isSameDay =
      date.getFullYear() === now.getFullYear() &&
      date.getMonth() === now.getMonth() &&
      date.getDate() === now.getDate()

    if (isSameDay) {
      return date.toLocaleTimeString(language, { hour: "2-digit", minute: "2-digit" })
    }

    const yesterday = new Date(now)
    yesterday.setDate(now.getDate() - 1)
    const isYesterday =
      date.getFullYear() === yesterday.getFullYear() &&
      date.getMonth() === yesterday.getMonth() &&
      date.getDate() === yesterday.getDate()

    if (isYesterday) return t("chats.yesterday")

    const diffDays = Math.floor((now.getTime() - date.getTime()) / (1000 * 60 * 60 * 24))
    if (diffDays < 7) {
      return date.toLocaleDateString(language, { weekday: "short" })
    }

    return date.toLocaleDateString(language, { day: "2-digit", month: "2-digit" })
  }

  const handleCardClick = () => {
    if (selectionMode) {
      onToggleSelect?.(conversation.id)
    } else {
      onClick(conversation.id)
    }
  }

  const handleKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    if (event.key !== "Enter" && event.key !== " ") return
    event.preventDefault()
    handleCardClick()
  }

  // Sin nombre propio, el teléfono hace de nombre; con nombre, el teléfono queda en el tooltip.
  const hasOwnName = isGroup || Boolean(conversation.contact?.name?.trim())
  const primaryLabel = hasOwnName ? contactName : contactPhone || contactName
  const nameTooltip = isGroup ? `${contactName} · ${contactPhone}` : hasOwnName && contactPhone ? `${contactName} · ${contactPhone}` : undefined
  const hasTags = Boolean(conversation.tags && conversation.tags.length > 0)
  const extraValue = chatListExtraValue(conversation, extraFieldKey)

  // Leído vs. no leído (como WhatsApp, Telegram o Gmail): la señal principal es la negrita y el
  // globito con la cantidad, no el color solo (accesibilidad). El fondo apenas tintado es un extra.
  return (
    <Card
      ref={cardRef}
      role="option"
      aria-selected={selectionMode ? isChecked : isSelected}
      tabIndex={tabIndex}
      data-conversation-id={conversation.id}
      // Fila densa (3 renglones como máximo): unos 8 chats a la vista en un escritorio de 1080 px.
      className={`gap-0 ${compact ? 'px-3 py-2' : 'px-3 py-2'} cursor-pointer outline-none hover:bg-accent transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 brand:rounded-none brand:border-0 brand:border-b brand:border-border brand:bg-transparent brand:shadow-none brand:focus-visible:ring-inset ${isSelected ? 'bg-accent border-primary brand:bg-accent' : ''} ${isChecked ? 'bg-primary/5 border-primary/40 brand:bg-primary/5' : ''} ${isUnread && !isSelected && !isChecked ? 'bg-primary/[0.04] brand:bg-primary/[0.04] dark:bg-primary/[0.08] dark:brand:bg-primary/[0.08]' : ''}`}
      onClick={handleCardClick}
      onKeyDown={handleKeyDown}
      onFocus={() => onFocusOption(conversation.id)}
    >
      <div className="flex items-start gap-2.5">
        {/* Indicador visual: el estado lo anuncia aria-selected de la opción.
            Un control interactivo dentro de una opción sería inválido. */}
        {selectionMode && (
          <span
            aria-hidden="true"
            className={`mt-2.5 flex size-4 shrink-0 items-center justify-center rounded-[4px] border shadow-xs ${isChecked ? 'border-primary bg-primary text-primary-foreground' : 'border-input dark:bg-input/30'}`}
          >
            {isChecked && <Check className="size-3.5" />}
          </span>
        )}
        {/* El canal ya va en la pill de la tercera línea: el avatar queda solo. */}
        {isGroup ? (
          <div className="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-full bg-muted">
            <Users className="h-4 w-4 text-muted-foreground" />
          </div>
        ) : (
          <ContactAvatar
            contactId={conversation.contact?.id}
            name={contactName}
            imageUrl={conversation.contact?.avatar_url}
            className="mt-0.5 size-9 shrink-0"
          />
        )}

        <div className="min-w-0 flex-1">
          {/* Línea 1: nombre (o teléfono si no tiene nombre) y hora. */}
          <div className="flex h-5 items-center justify-between gap-2">
            <div className="flex min-w-0 flex-1 items-center gap-1.5">
              <span
                className={`min-w-0 truncate text-sm leading-5 ${hasOwnName ? '' : 'tabular-nums tracking-tight'} ${isUnread ? 'font-bold text-foreground' : 'font-normal text-foreground/80'}`}
                title={nameTooltip}
              >
                {primaryLabel}
              </span>
              {/* El dato extra se achica antes que el nombre. */}
              {extraValue && (
                <span className="min-w-0 shrink-[3] truncate text-xs leading-5 text-muted-foreground" title={extraValue}>
                  · {extraValue}
                </span>
              )}
              {aiOn && (
                <Bot className="size-3.5 shrink-0 text-ai" role="img" aria-label={t("chats.list.aiOn")}>
                  <title>{t("chats.list.aiOn")}</title>
                </Bot>
              )}
              {/* Solo el ícono: un pill con texto le quitaría lugar al nombre en la tarjeta. */}
              {adReferralLabel && (
                <Megaphone className="size-3.5 shrink-0 text-primary" role="img" aria-label={adReferralLabel}>
                  <title>{adReferralLabel}</title>
                </Megaphone>
              )}
              {leadScore != null && leadScore > 0 && (
                <LeadScoreBadge
                  score={leadScore}
                  className="cursor-help shrink-0"
                  title={`${t("chats.leadScore")}: ${leadScore}/100`}
                />
              )}
            </div>
            <span className={`shrink-0 text-[11px] tabular-nums ${isUnread ? 'text-primary font-bold' : 'text-muted-foreground'}`}>
              {formatLastMessageAt(conversation.last_message_at)}
            </span>
          </div>
          {/* Línea 2: vista previa del último mensaje y no leídos. */}
          <div className="flex h-[18px] min-w-0 items-center gap-2">
            <p className={`flex min-w-0 flex-1 items-center gap-1.5 text-xs leading-[18px] ${isUnread ? 'text-foreground font-semibold' : 'font-normal text-muted-foreground'}`}>
              {/* Pendiente pide que alguien la tome; tomada todavía espera la primera respuesta. */}
              {conversation.humanHandoff && (
                <span
                  className={`shrink-0 rounded-full border px-1.5 text-[11px] font-medium leading-4 ${
                    conversation.humanHandoff.status === "pending"
                      ? "border-warning/30 bg-warning/10 text-warning"
                      : "border-border bg-muted text-muted-foreground"
                  }`}
                >
                  {t(conversation.humanHandoff.status === "pending" ? "chats.list.handedOff" : "chats.list.taken")}
                </span>
              )}
              <span className="truncate">{conversation.last_message}</span>
            </p>
            {unreadSrText && <span className="sr-only">{unreadSrText}</span>}
            {isUnread && (
              unreadCount > 0 ? (
                <Badge
                  aria-hidden="true"
                  className="h-[18px] min-w-[18px] shrink-0 rounded-full px-1.5 text-[10px] font-semibold bg-primary hover:bg-primary text-primary-foreground border-0 tabular-nums"
                >
                  {formatCount(unreadCount, language)}
                </Badge>
              ) : (
                <span aria-hidden="true" className="h-2 w-2 shrink-0 rounded-full bg-primary" />
              )
            )}
          </div>
          {/* Línea 3: canal y etiquetas; entran las que caben y el resto va en «+N». */}
          {(channel || hasTags) && (
            <div className="mt-1 flex h-5 min-w-0 items-center gap-1 overflow-hidden">
              {channel && <ChannelPill channel={channel} withIdentifier={showChannelLabel} narrow={hasTags} />}
              {hasTags && <FitTagChips tags={conversation.tags ?? []} />}
            </div>
          )}
        </div>
      </div>
    </Card>
  )
})

interface ConversationListboxProps {
  label: string
  conversations: Conversation[]
  channelMap: Map<number, Channel>
  aiActive: boolean
  selectedConversationId?: number | null
  onConversationClick: (conversationId: number) => void
  selectionMode?: boolean
  selectedIds?: Set<number>
  onToggleSelect?: (conversationId: number) => void
  compact: boolean
  showChannelLabel: boolean
  extraFieldKey?: string | null
  className: string
}

/**
 * Listbox de WAI-ARIA con roving tabindex: un solo tab stop para toda la
 * lista; flechas, Inicio y Fin mueven el foco; Enter o Espacio abren la
 * conversación (o la marcan en modo selección). Mover el foco no abre el
 * chat: abrirlo carga el hilo, así que pide una acción explícita.
 */
function ConversationListbox({
  label,
  conversations,
  channelMap,
  aiActive,
  selectedConversationId,
  onConversationClick,
  selectionMode = false,
  selectedIds,
  onToggleSelect,
  compact,
  showChannelLabel,
  extraFieldKey = null,
  className,
}: ConversationListboxProps) {
  const listRef = useRef<HTMLDivElement>(null)
  const [activeId, setActiveId] = useState<number | null>(null)

  const ids = useMemo(() => conversations.map((conversation) => conversation.id), [conversations])
  const idSet = useMemo(() => new Set(ids), [ids])

  // La opción tabulable sigue al foco; si esa conversación ya no está en la
  // lista, cae en la abierta y, si tampoco, en la primera.
  const tabStopId =
    activeId !== null && idSet.has(activeId)
      ? activeId
      : selectedConversationId != null && idSet.has(selectedConversationId)
        ? selectedConversationId
        : ids[0] ?? null

  const handleKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    if (ids.length === 0) return
    const current = tabStopId === null ? -1 : ids.indexOf(tabStopId)
    let next: number
    switch (event.key) {
      case "ArrowDown":
        next = Math.min(current + 1, ids.length - 1)
        break
      case "ArrowUp":
        next = Math.max(current - 1, 0)
        break
      case "Home":
        next = 0
        break
      case "End":
        next = ids.length - 1
        break
      default:
        return
    }
    event.preventDefault()
    const nextId = ids[next]
    setActiveId(nextId)
    listRef.current?.querySelector<HTMLElement>(`[data-conversation-id="${nextId}"]`)?.focus()
  }

  return (
    <div
      ref={listRef}
      role="listbox"
      aria-label={label}
      aria-multiselectable={selectionMode || undefined}
      onKeyDown={handleKeyDown}
      className={className}
    >
      {conversations.map((conversation) => {
        // Primero el canal del estado de la página: refleja al toque cambios como apagar la IA.
        const channel = channelMap.get(conversation.channelId) ?? conversation.channel
        return (
        <ConversationCard
          key={conversation.id}
          conversation={conversation}
          channel={channel}
          aiOn={aiActive && Boolean(conversation.aiAutoreplyEnabled) && isChannelAiEnabled(channel)}
          isSelected={selectedConversationId === conversation.id}
          onClick={onConversationClick}
          tabIndex={conversation.id === tabStopId ? 0 : -1}
          onFocusOption={setActiveId}
          selectionMode={selectionMode}
          isChecked={selectedIds?.has(conversation.id) ?? false}
          onToggleSelect={onToggleSelect}
          compact={compact}
          showChannelLabel={showChannelLabel}
          extraFieldKey={extraFieldKey}
        />
        )
      })}
    </div>
  )
}

interface ConversationListProps {
  conversations: Conversation[]
  channels: Channel[]
  /** IA del tenant configurada y prendida; si no, ningún chat muestra el bot activo. */
  aiActive?: boolean
  isLoading?: boolean
  selectedConversationId?: number | null
  onConversationClick: (conversationId: number) => void
  emptyState?: {
    title: string
    description: string
    action?: { label: string; onClick: () => void }
  }
  /** Falló la carga inicial: se muestra el error con reintento en vez del vacío. */
  onRetryLoad?: () => void
  loadFailed?: boolean
  selectionMode?: boolean
  selectedIds?: Set<number>
  onToggleSelect?: (conversationId: number) => void
  messageResults?: Conversation[]
  isSearchingMessages?: boolean
  hasMore?: boolean
  isLoadingMore?: boolean
  onLoadMore?: () => void
  /** Variante angosta para la columna junto a un hilo abierto. */
  compact?: boolean
  /** La lista junta chats de más de un canal: cada tarjeta muestra el suyo. */
  showChannelLabel?: boolean
}

export function ConversationList({
  conversations,
  channels,
  aiActive = true,
  isLoading = false,
  selectedConversationId,
  onConversationClick,
  emptyState,
  onRetryLoad,
  loadFailed = false,
  selectionMode = false,
  selectedIds,
  onToggleSelect,
  messageResults = [],
  isSearchingMessages = false,
  hasMore = false,
  isLoadingMore = false,
  onLoadMore,
  compact = false,
  showChannelLabel = false,
}: ConversationListProps) {
  const { t } = useTranslation()
  const extraFieldKey = useAuthStore((state) =>
    resolveChatListExtraField(state.user?.preferences?.chat_list_extra_field, state.user?.tenant?.chat_list_extra_field),
  )
  const resolvedEmptyState: NonNullable<ConversationListProps["emptyState"]> = emptyState ?? {
    title: t("chats.empty.inbox.title"),
    description: t("chats.empty.inbox.description"),
  }

  // Build a channel lookup map for O(1) access
  const channelMap = useMemo(() => {
    const map = new Map<number, Channel>()
    for (const ch of channels) {
      map.set(ch.id, ch)
    }
    return map
  }, [channels])

  // A conversation can be returned more than once while API and realtime
  // updates overlap. Render each conversation only once so its React identity
  // remains stable; preserve the API's first (highest-ranked) occurrence.
  const uniqueConversations = useMemo(() => {
    const seenIds = new Set<number>()
    return conversations.filter((conversation) => {
      if (seenIds.has(conversation.id)) return false
      seenIds.add(conversation.id)
      return true
    })
  }, [conversations])

  // Los resultados por mensaje muestran el fragmento encontrado en lugar del
  // último mensaje.
  const uniqueMessageResults = useMemo(() => {
    const seenIds = new Set<number>()
    return messageResults.flatMap((conversation) => {
      if (seenIds.has(conversation.id)) return []
      seenIds.add(conversation.id)
      return conversation.matchedMessageSnippet
        ? [{ ...conversation, last_message: conversation.matchedMessageSnippet }]
        : [conversation]
    })
  }, [messageResults])
  const loadMoreRef = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const target = loadMoreRef.current
    if (!target || !hasMore || isLoadingMore || !onLoadMore) return

    const observer = new IntersectionObserver(([entry]) => {
      if (entry.isIntersecting) onLoadMore()
    }, { rootMargin: "240px" })
    observer.observe(target)
    return () => observer.disconnect()
  }, [hasMore, isLoadingMore, onLoadMore])

  if (isLoading) {
    return (
      <div className="flex-1 p-4 overflow-y-auto">
        <SkeletonList count={5} />
      </div>
    )
  }

  const hasMessageResults = uniqueMessageResults.length > 0

  if (loadFailed && uniqueConversations.length === 0) {
    return (
      <div className="flex-1 p-4 overflow-y-auto">
        <EmptyState
          icon={AlertCircle}
          title={t("chats.loadConversationsError")}
          description={t("chats.channelErrorNetwork")}
          action={onRetryLoad ? { label: t("chats.retry"), onClick: onRetryLoad } : undefined}
        />
      </div>
    )
  }

  if (uniqueConversations.length === 0 && !hasMessageResults && !isSearchingMessages) {
    return (
      <div className="flex-1 p-4 overflow-y-auto">
        <EmptyState
          icon={MessageSquare}
          title={resolvedEmptyState.title}
          description={resolvedEmptyState.description}
          action={resolvedEmptyState.action}
        />
      </div>
    )
  }

  return (
    <div className={`flex-1 overflow-y-auto ${compact ? 'p-2' : 'p-4'} brand:p-0`}>
      <ConversationListbox
        label={t("chats.conversationListLabel")}
        conversations={uniqueConversations}
        channelMap={channelMap}
        aiActive={aiActive}
        selectedConversationId={selectedConversationId}
        onConversationClick={onConversationClick}
        selectionMode={selectionMode}
        selectedIds={selectedIds}
        onToggleSelect={onToggleSelect}
        compact={compact}
        showChannelLabel={showChannelLabel}
        extraFieldKey={extraFieldKey}
        className={`${compact ? 'space-y-1' : 'space-y-1.5'} brand:space-y-0`}
      />
      {hasMore && (
        <div ref={loadMoreRef} className="flex h-16 items-center justify-center" aria-live="polite">
          {isLoadingMore && <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />}
        </div>
      )}
      {(hasMessageResults || isSearchingMessages) && (
        <div className="mt-4">
          <div className="flex items-center gap-2 px-1 pb-2 brand:px-4 brand:pt-2">
            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
              {t("chats.messageResults")}
            </p>
            {isSearchingMessages && <Loader2 className="h-3 w-3 animate-spin text-muted-foreground" />}
          </div>
          <ConversationListbox
            label={t("chats.messageResults")}
            conversations={uniqueMessageResults}
            channelMap={channelMap}
            aiActive={aiActive}
            selectedConversationId={selectedConversationId}
            onConversationClick={onConversationClick}
            compact={compact}
            showChannelLabel={showChannelLabel}
            extraFieldKey={extraFieldKey}
            className="space-y-2 brand:space-y-0"
          />
        </div>
      )}
    </div>
  )
}
