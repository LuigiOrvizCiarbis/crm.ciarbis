"use client"

import dynamic from "next/dynamic"
import { SidebarLayout } from "@/components/SidebarLayout"
import { BrandPilot } from "@/components/brand/BrandPilot"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { HeaderSearch, PageHeader } from "@/components/shell/PageHeader"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"

const ContactInfoPanel = dynamic(
  () => import("@/components/ContactInfoPanel").then(m => m.ContactInfoPanel),
  { loading: () => null }
)
const GroupPanel = dynamic(
  () => import("@/components/groups/GroupPanel").then(m => m.GroupPanel),
  { loading: () => null }
)
const NewGroupDialog = dynamic(
  () => import("@/components/groups/NewGroupDialog").then(m => m.NewGroupDialog),
  { loading: () => null }
)
import { useChatState } from "@/hooks/useChatState"
import { useToast } from "@/components/Toast"
import type { ChannelConnectedDetail, ChannelErrorDetail, ConnectedChannel } from "@/lib/channel-error"
import { hasPermission } from "@/lib/permissions"
import { formatCount } from "@/lib/format-count"
import {
  announceBulkOperation,
  BULK_CONFIRM_THRESHOLD,
  BULK_FINISHED_EVENT,
  BULK_QUEUED_EVENT,
  describeBulkResult,
} from "@/lib/conversation-bulk"
import { AiFeedbackRating, AiInterventionReason, Channel, Conversation, ContactPriority, ConversationView, Message, TranslationLanguage } from "@/data/types"
import { ChannelType } from "@/data/enums"
import { useState, useEffect, useCallback, useRef, useMemo, useSyncExternalStore } from "react"
import { useSearchParams, useRouter } from "next/navigation"
import { ChatQuickBar } from "@/components/ChatQuickBar"
import { ChatEmptyPanel } from "@/components/chat/ChatEmptyPanel"
import {
  archiveConversation,
  setAiAutoreply,
  BulkSelectionChangedError,
  runConversationBulkAction,
  type BulkConversationTarget,
  type ConversationBulkOperation,
  ConversationUnavailableError,
  getConversationMessages,
  getConversationsCursorPage,
  getConversationCounts,
  type ConversationCounts,
  type ConversationListFilters,
  getConversationWithMessages,
  markConversationAsRead,
  markConversationAsUnread,
  searchConversationsByContent,
  setConversationTranslationLanguage,
  translateDraft,
} from "@/lib/api/conversations"
const BulkTagsConversationsDialog = dynamic(
  () => import("@/components/chat/BulkTagsConversationsDialog").then(m => m.BulkTagsConversationsDialog),
  { loading: () => null }
)
const BulkAssignConversationsDialog = dynamic(
  () => import("@/components/chat/BulkAssignConversationsDialog").then(m => m.BulkAssignConversationsDialog),
  { loading: () => null }
)
const BulkStageDialog = dynamic(
  () => import("@/components/opportunities/BulkStageDialog").then(m => m.BulkStageDialog),
  { loading: () => null }
)
const ForwardMessageDialog = dynamic(
  () => import("@/components/chat/ForwardMessageDialog").then(m => m.ForwardMessageDialog),
  { loading: () => null }
)
const BroadcastDialog = dynamic(
  () => import("@/components/chat/BroadcastDialog").then(m => m.BroadcastDialog),
  { loading: () => null }
)
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog"

import { sendMessage, sendContactsMessage, saveSharedContact, sendMailMessage, editMessage, deleteMessage, translateMessage, reactToMessage, sendAiMessageFeedback, sendAiInterventionReason, type SendMailMessageInput } from "@/lib/api/messages"
import { sendFlowMessage, type SendFlowInput } from "@/lib/api/whatsapp-flows"
import { ConversationHeader } from "@/components/chat/ConversationHeader"
import { PendingAiBookingsBanner } from "@/components/chat/PendingAiBookingsBanner"
import { WhatsAppCheckoutCard } from "@/components/chat/WhatsAppCheckoutCard"
import { sendWhatsAppCatalog } from "@/lib/api/whatsapp-checkouts"
import { HumanHandoffBanner } from "@/components/chat/HumanHandoffBanner"
import { MessageList } from "@/components/chat/MessageList"
import { applyReactionToggle } from "@/components/chat/messageThreadUtils"
import { MessageInput } from "@/components/chat/MessageInput"
import { toReplyPreview } from "@/components/chat/QuotedMessage"
import { MailMessageInput } from "@/components/chat/MailMessageInput"
import { AiInterventionPrompt } from "@/components/chat/AiInterventionPrompt"
import { useAiInterventionPrompt } from "@/hooks/useAiInterventionPrompt"
import { ConversationList } from "@/components/chat/ConversationList"
import { ChatListResizeHandle } from "@/components/chat/ChatListResizeHandle"
import { CHAT_LIST_WIDTH_CLASSES, CHAT_LIST_WIDTH_VAR, resolveChatListWidth } from "@/lib/chat-list-width"
import { ConversationViewTabs } from "@/components/chat/ConversationViewTabs"
import { useChatAppearanceContext } from "@/store/useChatAppearanceStore"
import { ChannelScopeMenu } from "@/components/chat/ChannelScopeMenu"
import { getChannels, getChannelsWithAiStatus, type TenantAiStatus } from "@/lib/api/channels"
import { updateContact } from "@/lib/api/contacts"
import { updateWhatsAppGroup } from "@/lib/api/whatsapp-groups"
import { isExpectedBusinessErrorMessage } from "@/lib/observability/sentry"
import { useChatsChannelScope } from "@/hooks/useChatsChannelScope"
import { normalizeScope, resolveScopeChannelIds, scopeTypeOf, type ScopeChannelType } from "@/lib/chats/channel-scope"
import { TagFilterMenu } from "@/components/tags/TagFilterMenu"
import { StageFilterMenu, matchesStageFilter } from "@/components/chat/StageFilterMenu"
import { AdFilterMenu, matchesAdFilter } from "@/components/chat/AdFilterMenu"
import { PriorityFilterMenu, matchesPriorityFilter } from "@/components/chat/PriorityFilterMenu"
import { PeriodPicker } from "@/components/reports/PeriodPicker"
import { useTenantTimezone } from "@/hooks/useTenantTimezone"
import { HISTORIC_PERIOD, isInListPeriod, isListPeriodActive, type ListPeriod } from "@/lib/report-periods"
import { useContactPriorities } from "@/hooks/useContactPriorities"
import { Sheet, SheetContent, SheetTitle } from "@/components/ui/sheet"
import { useSSEMessages, type MessageStatusUpdate, type MessageReactionUpdate, type HumanHandoffUpdate } from "@/hooks/useSSEMessages"
import { useTenantEvent } from "@/hooks/useTenantEvent"
import { getPusher } from "@/lib/pusher"
import { cancelManualAiDraft, getManualAiDraft, requestManualAiDraft, type ManualAiDraft } from "@/lib/api/manual-ai-drafts"
import { useTranslation } from "@/hooks/useTranslation"
import { useAuthStore } from "@/store/useAuthStore"
import { useComposerStore } from "@/store/useComposerStore"
import { useFacebookSDK } from "@/hooks/useFacebookSDK"
import { useInstagramLogin } from "@/hooks/useInstagramLogin"
import { InstagramPageSelectDialog } from "@/components/chat/InstagramPageSelectDialog"
import { useMessengerLogin } from "@/hooks/useMessengerLogin"
import { MessengerPageSelectDialog } from "@/components/chat/MessengerPageSelectDialog"
import { MailConnectDialog } from "@/components/chat/MailConnectDialog"
import { ChannelAccessDialog } from "@/components/chat/ChannelAccessDialog"
import { MailReviewInbox } from "@/components/chat/MailReviewInbox"
import { getMailIntakeCount } from "@/lib/api/mail-intakes"
import { setActiveConversationId } from "@/lib/activeConversation"
import { useNotificationsStore } from "@/store/useNotificationsStore"
import { useScheduledMessages } from "@/hooks/useScheduledMessages"
import { useMessagingWindowStatus } from "@/hooks/useMessagingWindowStatus"
import { createScheduledMessage, supportsScheduledMessages } from "@/lib/api/scheduled-messages"
import { attachmentKind } from "@/lib/chat-attachments"
import { ScheduledMessagesBar } from "@/components/chat/ScheduledMessagesBar"
import { PendingReplyMessages } from "@/components/chat/PendingReplyMessages"
import { ScrollableFilterRow } from "@/components/chat/ScrollableFilterRow"
import { useOutsideWindow } from "@/hooks/useOutsideWindow"
import { requestGreetingTemplates, sendOutsideWindowMessage } from "@/lib/api/outside-window"
import { channelFeatureKey, getComposerFeatures, sendGif, sendSticker, type ComposerFeatures, type GifResult, type LibrarySticker } from "@/lib/api/composer"
import { createNote, getNotes, type Note } from "@/lib/api/notes"
import { EmptyState } from "@/components/EmptyState"
import { SkeletonList } from "@/components/Skeleton"
import {
  AlertCircle,
  Archive,
  ArchiveRestore,
  Bot,
  CheckSquare,
  ChevronDown,
  Facebook,
  Instagram,
  Loader2,
  Mail,
  MessageCircle,
  MailOpen,
  Megaphone,
  MoreHorizontal,
  Search,
  Tags,
  Trash2,
  UserPlus,
  Columns3,
  Users,
  X,
  Zap,
} from "lucide-react"
import { channelIconClass, isChannelAiEnabled } from "@/lib/utils/channelHelpers"

/** Vistas que dependen de la hora (8 min de espera, el minuto de gracia): sólo el backend las resuelve. */
type ServerResolvedView = "priority" | "delayed"
const isServerResolvedView = (view: ConversationView): view is ServerResolvedView => view === "priority" || view === "delayed"
/** Cada cuánto se vuelven a pedir Prioritarios/Demorados y sus números: el paso del tiempo no avisa por evento. */
const SERVER_VIEW_REFRESH_MS = 30_000

/** Ancho de la columna de la lista en escritorio: el mismo con o sin un chat abierto. Se ajusta arrastrando el borde. */
const LIST_COLUMN_WIDTH = CHAT_LIST_WIDTH_CLASSES
const LIST_COLUMN_ID = "chat-list-column"

/**
 * Si una conversación entra en la vista. "Por revisar" muestra mails, no conversaciones.
 * Prioritarios y Demorados usan los ids que devolvió el backend (`serverIds`).
 */
function matchesConversationView(conversation: Conversation, view: ConversationView, serverIds: Set<number> | null): boolean {
  switch (view) {
    case "priority":
    case "delayed":
      return !conversation.archived && Boolean(serverIds?.has(conversation.id))
    case "archived":
      return Boolean(conversation.archived)
    case "review":
      return false
    case "unread":
      return Boolean(conversation.unread) && !conversation.archived
    case "waiting":
      return Boolean(conversation.humanHandoff) && !conversation.archived
    default:
      return !conversation.archived
  }
}

/**
 * Proveedor OAuth a conectar. Ojo: NO es lo mismo que el FilterType de los
 * filtros de la bandeja — Messenger se conecta como "messenger" pero sus
 * conversaciones se filtran como "facebook" (que es el ChannelType).
 */
type ConnectableChannel = "whatsapp" | "instagram" | "messenger" | "mail"

/** Reconectar un canal es volver a conectarlo con su proveedor: Facebook entra por Messenger. */
const CONNECTABLE_BY_SCOPE_TYPE: Record<ScopeChannelType, ConnectableChannel> = {
  whatsapp: "whatsapp",
  instagram: "instagram",
  facebook: "messenger",
  mail: "mail",
}

type BroadcastTarget =
  | { channelId: number; target: BulkConversationTarget; count: number | null; skippedCount: number }
  | { error: "mixedChannels" | "noWhatsApp" | "matchingNeedsSingleNumber" }

/** Acciones de un clic: con muchos chats se confirman antes de aplicarse. */
type OneClickBulkAction =
  | { action: "archive"; params: { archived: boolean } }
  | { action: "read"; params: { read: boolean } }
  | { action: "ai-autoreply"; params: { enabled: boolean } }

function oneClickBulkKey({ action, params }: OneClickBulkAction): string {
  if (action === "archive") return params.archived ? "archive" : "unarchive"
  if (action === "read") return params.read ? "read" : "unread"
  return params.enabled ? "enableAi" : "disableAi"
}

/**
 * Canales conectables. Está acá y se mapea en los 3 menús (desktop, móvil y
 * sidebar) para que agregar un canal no sean tres ediciones separadas.
 */
const CONNECTABLE_CHANNELS: {
  key: ConnectableChannel
  label: string
  Icon: typeof MessageCircle
  iconClassName: string
}[] = [
  { key: "whatsapp", label: "WhatsApp", Icon: MessageCircle, iconClassName: channelIconClass("whatsapp") },
  { key: "instagram", label: "Instagram", Icon: Instagram, iconClassName: channelIconClass("instagram") },
  { key: "messenger", label: "Messenger", Icon: Facebook, iconClassName: channelIconClass("facebook") },
  { key: "mail", label: "Email", Icon: Mail, iconClassName: channelIconClass("mail") },
]

interface ChatsCompactHeaderProps {
  searchQuery: string
  onSearchChange: (query: string) => void
  onConnectChannel: (channelType?: ConnectableChannel) => void
  /**
   * En mobile la vista es una pila: al abrir un hilo, la lista de
   * conversaciones deja de estar en pantalla y este encabezado pierde sentido
   * (su buscador filtra una lista invisible). Se oculta por CSS, no
   * desmontando, para que el texto tipeado siga ahí al volver.
   */
  hideOnMobile?: boolean
}

function ChatsCompactHeader({
  searchQuery,
  onSearchChange,
  onConnectChannel,
  hideOnMobile = false,
}: ChatsCompactHeaderProps) {
  const { t } = useTranslation()

  // Desde tablet, título, búsqueda y "Conectar canal" van dentro del header global (PageHeader).
  // En el teléfono no hay header global: queda la barra de siempre.
  const mobileBar = (
    <div className={`sticky top-0 z-40 border-b border-border bg-background ${hideOnMobile ? "hidden" : ""}`}>
      <div className="flex h-18.75 items-center gap-3 px-4">
        {/* Sin ícono ni subtítulo: el ✦ es el símbolo de la IA, y "Bandeja omnicanal" repetía el título. */}
        <h1 className="shrink-0 text-lg font-semibold tracking-tight text-foreground">Chats</h1>

        <div className="ml-auto flex shrink-0 items-center gap-2">
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="icon" aria-label={t("chats.headerActions")}>
                <MoreHorizontal className="h-4 w-4" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              {CONNECTABLE_CHANNELS.map(({ key, label, Icon, iconClassName }) => (
                <DropdownMenuItem key={key} onClick={() => onConnectChannel(key)}>
                  <Icon className={`mr-2 h-4 w-4 ${iconClassName}`} />
                  {t("chats.connectChannelNamed", { name: label })}
                </DropdownMenuItem>
              ))}
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      </div>

      <div className="border-t border-border px-4 pb-3">
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={searchQuery}
            placeholder={t("chats.searchPlaceholder")}
            className="h-9 border-border bg-muted/40 pl-9 shadow-none"
            onChange={(event) => onSearchChange(event.target.value)}
          />
        </div>
      </div>
    </div>
  )

  return (
    <PageHeader
      title="Chats"
      search={<HeaderSearch value={searchQuery} onChange={onSearchChange} placeholder={t("chats.searchPlaceholder")} />}
      actions={
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button variant="outline" size="sm" className="h-8 gap-2 bg-transparent">
              <Zap className="h-4 w-4" aria-hidden="true" />
              {t("chats.connectChannel")}
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            {CONNECTABLE_CHANNELS.map(({ key, label, Icon, iconClassName }) => (
              <DropdownMenuItem key={key} onClick={() => onConnectChannel(key)}>
                <Icon className={`mr-2 h-4 w-4 ${iconClassName}`} />
                {label}
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      }
      mobile={mobileBar}
    />
  )
}

const EMPTY_MESSAGES: Message[] = []

/** Lo necesario para reintentar un envío fallido sin volver a adjuntar el archivo. */
interface PendingSend {
  conversationId: number
  content: string
  media?: File
  voice: boolean
  replyTo: Message | null
  /** Vista previa de la conversación antes del envío, para volver a ella si falla. */
  previousPreview?: string
  /** blob: del adjunto que muestra la burbuja optimista; se revoca cuando la burbuja ya no lo usa. */
  previewUrl?: string
}

/** Vista previa del último mensaje en la lista de conversaciones. */
function outgoingPreview(content: string, media?: File): string {
  if (!media) return content
  switch (attachmentKind(media)) {
    case "audio":
      return "🎵 Audio"
    case "document":
      return `📄 ${content || media.name}`
    case "video":
      return `🎥 ${content || "Video"}`
    default:
      return `📷 ${content || "Imagen"}`
  }
}

/**
 * Reemplaza sólo el mensaje que coincide. Sin coincidencia o sin cambios devuelve
 * la misma conversación: React no re-renderiza y las demás burbujas (memoizadas)
 * conservan su referencia.
 */
function patchConversationMessage<C extends { messages?: Message[] }>(
  conversation: C | null,
  matches: (message: Message) => boolean,
  update: (message: Message) => Message,
): C | null {
  const messages = conversation?.messages
  if (!conversation || !messages) return conversation
  const index = messages.findIndex(matches)
  if (index === -1) return conversation
  const next = update(messages[index])
  if (next === messages[index]) return conversation
  const patched = messages.slice()
  patched[index] = next
  return { ...conversation, messages: patched }
}

// El panel de contacto va al costado desde lg; por debajo se abre como sheet.
const LG_VIEWPORT_QUERY = "(min-width: 1024px)"
function subscribeToLgViewport(onChange: () => void) {
  const mql = window.matchMedia(LG_VIEWPORT_QUERY)
  mql.addEventListener("change", onChange)
  return () => mql.removeEventListener("change", onChange)
}
const getLgViewportSnapshot = () => window.matchMedia(LG_VIEWPORT_QUERY).matches
const getLgViewportServerSnapshot = () => true

export default function ChatsPage() {
  const { addToast, removeToast } = useToast()
  const { t, language } = useTranslation()
  const router = useRouter()
  const searchParams = useSearchParams()
  const { chatStates, ...chatHandlers } = useChatState()
  const { user, permissions } = useAuthStore()
  const { launchWhatsAppSignup, isFacebookSDKLoaded } = useFacebookSDK()
  const {
    launchInstagramLogin,
    isFacebookSDKLoaded: isInstagramSDKLoaded,
    pageOptions: instagramPageOptions,
    selectPage: selectInstagramPage,
    cancelPageSelection: cancelInstagramPageSelection,
  } = useInstagramLogin()
  const {
    launchMessengerLogin,
    pageOptions: messengerPageOptions,
    selectPage: selectMessengerPage,
    cancelPageSelection: cancelMessengerPageSelection,
  } = useMessengerLogin()
  const currentUserId = user?.id
  const isAdmin = (permissions ?? []).includes("conversations.view_any")
  const canSendMessage = (permissions ?? []).includes("conversations.send_message")
  // Sin permiso para listar canales (p. ej. Member), /api/channels da 403: no se pide y el menú
  // "Canales" se arma con los canales de los chats que ya puede ver. No abre acceso nuevo.
  const canListChannels = (permissions ?? []).some((p) => p === "channels.view_any" || p === "channels.view_assigned")
  const canUpdateChannels = (permissions ?? []).includes("channels.update")
  const canDisconnectChannels = (permissions ?? []).includes("channels.disconnect")
  const canCreateGroups = (permissions ?? []).includes("whatsapp_groups.create")
  const canChangeStage = (permissions ?? []).includes("conversations.change_stage")

  const chatIdFromUrl = searchParams.get("chat")



  const chatIdNumber = chatIdFromUrl ? parseInt(chatIdFromUrl, 10) : null


  const [isContactInfoOpen, setIsContactInfoOpen] = useState(false)
  // Conversación con el buscador del hilo abierto: con el id (y no un booleano) cambiar de chat lo cierra solo.
  const [threadSearchFor, setThreadSearchFor] = useState<number | null>(null)
  const contactInfoTriggerRef = useRef<HTMLElement | null>(null)
  const isLgViewport = useSyncExternalStore(subscribeToLgViewport, getLgViewportSnapshot, getLgViewportServerSnapshot)
  const [isMailConnectOpen, setMailConnectOpen] = useState(false)
  const [tagFilterSlugs, setTagFilterSlugs] = useState<string[]>([])
  const [stageFilter, setStageFilter] = useState<string[]>([])
  const [adFilter, setAdFilter] = useState<string[]>([])
  // Prioridad del cliente (ids); sin prioridad cuenta como Baja.
  const [priorityFilter, setPriorityFilter] = useState<string[]>([])
  // Fecha del último mensaje (Períodos, V5.28); Histórico = sin filtro. La filtra el back.
  const [periodFilter, setPeriodFilter] = useState<ListPeriod>(HISTORIC_PERIOD)
  const periodActive = isListPeriodActive(periodFilter)
  const timezone = useTenantTimezone()
  const { priorities: contactPriorities } = useContactPriorities()
  const [viewType, setViewType] = useState<ConversationView>("inbox")
  const [mailReviewCount, setMailReviewCount] = useState(0)
  const [searchQuery, setSearchQuery] = useState("")
  const [messageSearchResults, setMessageSearchResults] = useState<Conversation[]>([])
  const [isSearchingMessages, setIsSearchingMessages] = useState(false)
  const [isLoading, setIsLoading] = useState(false)
  // true desde el inicio: la bandeja espera los canales para resolver una selección por tipo.
  const [isChannelsLoading, setIsChannelsLoading] = useState(true)
  // Escribe el borrador del composer sin suscribirse: tipear no re-renderiza la página.
  const setMessage = useComposerStore((state) => state.setDraft)
  const [channels, setChannels] = useState<Channel[]>([])
  // "active" hasta que llegan los canales: mantiene los switches como estaban antes de saberlo.
  const [tenantAiStatus, setTenantAiStatus] = useState<TenantAiStatus>("active")
  const [conversations, setConversations] = useState<Conversation[]>([])
  const [currentConversation, setCurrentConversation] = useState<Conversation | null>(null)
  const [selectedConversationId, setSelectedConversationId] = useState<number | null>(chatIdNumber)
  // Se incrementa con cada mensaje de sistema de la conversación abierta para
  // que el banner de turnos de la IA y la tarjeta del pedido vuelvan a consultar.
  const [systemEventsRefreshKey, setSystemEventsRefreshKey] = useState(0)

  // Un deep link puede apuntar a una conversación que todavía no llegó en la paginación:
  // mientras tanto el hilo usa la conversación cargada por id.
  const activeConversation = useMemo(
    () => conversations.find((c) => c.id === selectedConversationId)
      ?? (currentConversation?.id === selectedConversationId ? currentConversation : undefined),
    [conversations, currentConversation, selectedConversationId],
  )
  // Detalle (con mensajes) del chat abierto; null mientras se carga, para no mostrar el hilo anterior.
  const loadedConversation = currentConversation?.id === selectedConversationId ? currentConversation : null
  // V5.23: notas internas del chat abierto (el cliente no las ve) y qué ofrece el composer.
  const [chatNotes, setChatNotes] = useState<{ conversationId: number | null; notes: Note[] }>({ conversationId: null, notes: [] })
  const [composerFeatures, setComposerFeatures] = useState<ComposerFeatures | null>(null)
  useEffect(() => {
    getComposerFeatures().then(setComposerFeatures).catch(() => setComposerFeatures(null))
  }, [])
  useEffect(() => {
    if (!selectedConversationId) return
    let cancelled = false
    getNotes({ conversationId: selectedConversationId })
      .then((notes) => { if (!cancelled) setChatNotes({ conversationId: selectedConversationId, notes }) })
      .catch(() => { if (!cancelled) setChatNotes({ conversationId: selectedConversationId, notes: [] }) })
    return () => { cancelled = true }
  }, [selectedConversationId])
  const openChatNotes = chatNotes.conversationId === selectedConversationId ? chatNotes.notes : []
  const openChannelKey = activeConversation?.channel?.type ? channelFeatureKey(activeConversation.channel.type) : null
  const canSendStickers = !!openChannelKey && !!composerFeatures?.sticker_channels.includes(openChannelKey)
  const canSendGifs = !!openChannelKey && !!composerFeatures?.gifs && composerFeatures.gif_channels.includes(openChannelKey)
  // Apariencia (globos y fondo): se resuelve por chat abierto, su canal y la vista que se mira.
  useChatAppearanceContext(selectedConversationId, activeConversation?.channelId, viewType)
  const { replyId: aiInterventionReplyId, dismiss: dismissAiIntervention } = useAiInterventionPrompt(loadedConversation)

  const hotkeyExpansionContext = useMemo(() => ({
    contactName: (currentConversation ?? activeConversation)?.contact?.name ?? null,
    userName: user?.name ?? null,
    tenantName: user?.tenant?.name ?? null,
  }), [activeConversation, currentConversation, user])

  const handleConversationTagsChange = useCallback((tags: NonNullable<Conversation["tags"]>) => {
    if (!selectedConversationId) return

    setConversations((prev) => prev.map((conversation) => (
      conversation.id === selectedConversationId ? { ...conversation, tags } : conversation
    )))
    setCurrentConversation((prev) => (prev ? { ...prev, tags } : prev))
  }, [selectedConversationId])

  const handleRenameContact = useCallback(async (name: string) => {
    if (!selectedConversationId) return

    const target = conversationsRef.current.find((c) => c.id === selectedConversationId)
    const contactId = target?.contact_id ?? (target?.contact?.id ? Number(target.contact.id) : undefined)
    if (!contactId || Number.isNaN(contactId)) {
      addToast({ type: "error", title: t("chats.renameContactError") })
      return
    }

    const belongsToContact = (c: Conversation) => (
      (c.contact_id ?? (c.contact?.id ? Number(c.contact.id) : undefined)) === contactId
    )

    const previousNames = new Map(
      conversationsRef.current
        .filter(belongsToContact)
        .map((c) => [c.id, c.contact?.name ?? ""] as const)
    )

    setConversations((prev) => prev.map((c) => (
      belongsToContact(c) && c.contact ? { ...c, contact: { ...c.contact, name } } : c
    )))
    setCurrentConversation((prev) => (
      prev && belongsToContact(prev) && prev.contact ? { ...prev, contact: { ...prev.contact, name } } : prev
    ))

    try {
      await updateContact(contactId, { name })
      addToast({ type: "success", title: t("chats.renameContactSuccess") })
    } catch (error) {
      setConversations((prev) => prev.map((c) => (
        previousNames.has(c.id) && c.contact ? { ...c, contact: { ...c.contact, name: previousNames.get(c.id)! } } : c
      )))
      setCurrentConversation((prev) => (
        prev && previousNames.has(prev.id) && prev.contact
          ? { ...prev, contact: { ...prev.contact, name: previousNames.get(prev.id)! } }
          : prev
      ))
      addToast({
        type: "error",
        title: t("chats.renameContactError"),
        description: error instanceof Error ? error.message : undefined,
      })
    }
  }, [selectedConversationId, addToast, t])

  // La foto la cambia el panel del contacto; la bandeja y el encabezado la
  // reflejan sin esperar a la próxima recarga de conversaciones.
  const handleContactAvatarChange = useCallback((contactId: number, avatarUrl: string | null) => {
    const withAvatar = (c: Conversation): Conversation => (
      c.contact && (c.contact_id ?? Number(c.contact.id)) === contactId
        ? { ...c, contact: { ...c.contact, avatar_url: avatarUrl } }
        : c
    )
    setConversations((prev) => prev.map(withAvatar))
    setCurrentConversation((prev) => (prev ? withAvatar(prev) : prev))
  }, [])

  // Sin evento realtime para contactos: el bloqueo se refleja con lo que devolvió el backend.
  const handleContactBlockedChange = useCallback((contactId: number, blockedAt: string | null) => {
    const withBlocked = (c: Conversation): Conversation => (
      c.contact && (c.contact_id ?? Number(c.contact.id)) === contactId
        ? { ...c, contact: { ...c.contact, blocked_at: blockedAt } }
        : c
    )
    setConversations((prev) => prev.map(withBlocked))
    setCurrentConversation((prev) => (prev ? withBlocked(prev) : prev))
  }, [])

  const handleRenameGroup = useCallback(async (subject: string) => {
    if (!selectedConversationId) return

    const previous = conversationsRef.current.find((c) => c.id === selectedConversationId)?.group?.subject
    setConversations((prev) => prev.map((c) => (
      c.id === selectedConversationId && c.group ? { ...c, group: { ...c.group, subject } } : c
    )))
    setCurrentConversation((prev) => (
      prev && prev.id === selectedConversationId && prev.group ? { ...prev, group: { ...prev.group, subject } } : prev
    ))

    try {
      const groupId = conversationsRef.current.find((c) => c.id === selectedConversationId)?.group?.id
      if (!groupId) return
      await updateWhatsAppGroup(groupId, { subject })
      addToast({ type: "success", title: t("chats.groupRenamed") })
    } catch (error) {
      if (previous !== undefined) {
        setConversations((prev) => prev.map((c) => (
          c.id === selectedConversationId && c.group ? { ...c, group: { ...c.group, subject: previous } } : c
        )))
        setCurrentConversation((prev) => (
          prev && prev.id === selectedConversationId && prev.group ? { ...prev, group: { ...prev.group, subject: previous } } : prev
        ))
      }
      addToast({
        type: "error",
        title: t("chats.groupRenameError"),
        description: error instanceof Error ? error.message : undefined,
      })
    }
  }, [selectedConversationId, addToast, t])


  const [page, setPage] = useState(1)
  const [hasMore, setHasMore] = useState(true)
  const [isLoadingMoreMessages, setIsLoadingMoreMessages] = useState(false)
  const [hasMoreConversations, setHasMoreConversations] = useState(false)
  const [isLoadingMoreConversations, setIsLoadingMoreConversations] = useState(false)
  const conversationRequestVersion = useRef(0)
  const conversationCursorRef = useRef<string | null>(null)
  const hasMoreConversationsRef = useRef(false)
  const isLoadingMoreConversationsRef = useRef(false)
  const [editingMessage, setEditingMessage] = useState<Message | null>(null)
  // Mensaje citado por el próximo envío en vivo (texto/imagen/audio).
  const [replyingTo, setReplyingTo] = useState<Message | null>(null)
  // Estado vigente para los callbacks de envíos en vuelo, que cierran sobre valores viejos.
  const selectedConversationIdRef = useRef(selectedConversationId)
  const editingMessageRef = useRef(editingMessage)
  useEffect(() => {
    selectedConversationIdRef.current = selectedConversationId
    editingMessageRef.current = editingMessage
  }, [selectedConversationId, editingMessage])

  /**
   * Vuelve a citar tras un envío fallido, salvo que el usuario ya haya seguido:
   * eligió otra cita, está editando o cambió de conversación.
   */
  const restoreReplyTarget = useCallback((target: Message | null) => {
    if (!target || editingMessageRef.current) return
    if (target.conversation_id !== selectedConversationIdRef.current) return
    setReplyingTo((current) => current ?? target)
  }, [])

  /** Cierra la cita abierta tras un envío que no la usa (plantilla, contactos, flow), si sigue siendo la misma. */
  const dropReplyTarget = useCallback((target: Message | null) => {
    if (!target) return
    setReplyingTo((current) => (current?.id === target.id ? null : current))
  }, [])

  const [aiDraft, setAiDraft] = useState<ManualAiDraft | null>(null)

  const [selectionMode, setSelectionMode] = useState(false)
  const [selectedConversationIds, setSelectedConversationIds] = useState<Set<number>>(new Set())
  // "Todos los que coinciden" con la vista y los filtros: el backend los resuelve al aplicar, también los no cargados.
  const [allMatching, setAllMatching] = useState(false)
  // Destildados con "todos los que coinciden": quedan afuera de la acción.
  const [excludedConversationIds, setExcludedConversationIds] = useState<Set<number>>(new Set())
  const [pendingBulkConfirm, setPendingBulkConfirm] = useState<OneClickBulkAction | null>(null)
  // Al eliminar todos, el backend avisó que ya no son los confirmados: se vuelve a preguntar con este número.
  const [deleteCountOverride, setDeleteCountOverride] = useState<number | null>(null)
  const [bulkTagsOpen, setBulkTagsOpen] = useState(false)
  const [bulkAssignOpen, setBulkAssignOpen] = useState(false)
  // Canal recién conectado al que hay que elegirle quién lo ve y su responsable.
  const [accessChannel, setAccessChannel] = useState<ConnectedChannel | null>(null)
  const [bulkStageOpen, setBulkStageOpen] = useState(false)
  const [bulkDeleteOpen, setBulkDeleteOpen] = useState(false)
  const [broadcastOpen, setBroadcastOpen] = useState(false)
  const [bulkSubmitting, setBulkSubmitting] = useState(false)
  const [newGroupOpen, setNewGroupOpen] = useState(false)
  const [groupsOnly, setGroupsOnly] = useState(false)
  // Un fallo de carga no debe verse como "no hay conversaciones".
  const [conversationsLoadFailed, setConversationsLoadFailed] = useState(false)
  const [channelsLoadFailed, setChannelsLoadFailed] = useState(false)
  // "unavailable": 404/403, reintentar no sirve; "failed": error recuperable.
  const [conversationLoadError, setConversationLoadError] = useState<"unavailable" | "failed" | null>(null)
  const [conversationReloadKey, setConversationReloadKey] = useState(0)
  const [channelsReloadKey, setChannelsReloadKey] = useState(0)
  const [loadMoreMessagesFailed, setLoadMoreMessagesFailed] = useState(false)

  const conversationsRef = useRef(conversations);
  useEffect(() => {
    conversationsRef.current = conversations;
  }, [conversations]);
  // Hilo visible para los envíos en vuelo: al volver a un chat se recarga del
  // back y los optimistas ya no están.
  const currentConversationRef = useRef(currentConversation);
  useEffect(() => {
    currentConversationRef.current = currentConversation;
  }, [currentConversation]);

  // La búsqueda se aplica en el backend cuando se deja de escribir, así no se pide la lista en cada tecla.
  const [settledSearch, setSettledSearch] = useState("")
  useEffect(() => {
    const timer = setTimeout(() => setSettledSearch(searchQuery.trim()), 350)
    return () => clearTimeout(timer)
  }, [searchQuery])

  // Canales de la bandeja: la selección guardada del usuario contra los canales que puede ver.
  const [channelScope, setChannelScope] = useChatsChannelScope()
  // "Todos los WhatsApp" son ids recién con los canales cargados: hasta entonces la lista espera (salvo con "Todos").
  const scopeResolvable = channelScope === null || !isChannelsLoading || channels.length > 0
  // La selección que vale: sin canales vigentes (ids viejos, carga fallida) cae a "Todos", y el menú muestra lo mismo que se pide.
  const effectiveScope = useMemo(
    () => (scopeResolvable ? normalizeScope(channelScope, channels) : channelScope),
    [scopeResolvable, channelScope, channels],
  )
  const scopeChannelKey = useMemo(() => {
    const ids = resolveScopeChannelIds(effectiveScope, channels)
    return ids === null ? "all" : ids.join(",")
  }, [effectiveScope, channels])
  // Tildar varios canales seguidos es un solo pedido: la lista toma la selección cuando se calma.
  const [settledChannelKey, setSettledChannelKey] = useState<string | null>(null)
  if (settledChannelKey === null && scopeResolvable) setSettledChannelKey(scopeChannelKey)
  useEffect(() => {
    if (settledChannelKey === null || settledChannelKey === scopeChannelKey) return
    const timer = setTimeout(() => setSettledChannelKey(scopeChannelKey), 300)
    return () => clearTimeout(timer)
  }, [scopeChannelKey, settledChannelKey])
  const listReady = settledChannelKey !== null
  const listChannelIds = useMemo(
    () => (settledChannelKey && settledChannelKey !== "all" ? settledChannelKey.split(",").map(Number) : undefined),
    [settledChannelKey],
  )
  // Con un solo canal en la lista ya se sabe de dónde es cada chat; si mezcla varios, cada tarjeta lo dice.
  const listMixesChannels = listChannelIds ? listChannelIds.length > 1 : channels.length !== 1

  // Filtros que aplica el backend: así la lista y los conteos cubren todos los chats, no sólo las páginas cargadas.
  const listFilters = useMemo<ConversationListFilters>(
    () => ({ tags: tagFilterSlugs, stages: stageFilter, ads: adFilter, priorities: priorityFilter, channelIds: listChannelIds, groupsOnly, term: settledSearch, period: periodFilter }),
    [tagFilterSlugs, stageFilter, adFilter, priorityFilter, listChannelIds, groupsOnly, settledSearch, periodFilter],
  )
  const listFiltersRef = useRef(listFilters)
  const viewTypeRef = useRef(viewType)
  useEffect(() => {
    listFiltersRef.current = listFilters
    viewTypeRef.current = viewType
  }, [listFilters, viewType])

  // Vista y filtros: qué chats muestra la lista y sobre cuáles se calcularon los números.
  const listScopeKey = useMemo(() => JSON.stringify([viewType, listFilters]), [viewType, listFilters])

  // Los números de la bandeja (etapas, anuncios y vistas) salen del backend, sobre todos los chats.
  // null mientras llega el primero; undefined si falló (los menús se muestran sin números).
  const [chatCounts, setChatCounts] = useState<ConversationCounts | null | undefined>(null)
  // Con qué vista y filtros se pidieron: hasta que llega la respuesta nueva quedan los anteriores.
  const [chatCountsScopeKey, setChatCountsScopeKey] = useState<string | null>(null)
  const [chatCountsVersion, setChatCountsVersion] = useState(0)
  const refreshChatCounts = useCallback(() => setChatCountsVersion((version) => version + 1), [])
  useEffect(() => {
    if (!listReady) return
    const controller = new AbortController()
    getConversationCounts({ view: viewType, filters: listFilters }, controller.signal)
      .then((counts) => {
        setChatCounts(counts)
        setChatCountsScopeKey(listScopeKey)
      })
      .catch(() => {
        if (!controller.signal.aborted) setChatCounts(undefined)
      })
    return () => controller.abort()
  }, [listReady, viewType, listFilters, listScopeKey, chatCountsVersion])
  // Lo que mostraría la vista actual con los filtros elegidos: el botón "Mostrar N resultados" de los menús.
  const viewResultCount = viewType === "review" ? undefined : chatCounts?.views[viewType]
  // Para elegir "todos" sólo vale el total de estos filtros: uno viejo mostraría y confirmaría otro número.
  const matchingTotal = chatCountsScopeKey === listScopeKey ? viewResultCount : undefined

  // Otra vista u otros filtros son otros chats: la selección arranca de nuevo, sin salir del modo selección.
  const [selectionScope, setSelectionScope] = useState(listScopeKey)
  if (selectionScope !== listScopeKey) {
    setSelectionScope(listScopeKey)
    setSelectedConversationIds(new Set())
    setAllMatching(false)
    setExcludedConversationIds(new Set())
  }
  // null: todos los que coinciden, pero el total todavía no llegó o no se pudo contar.
  const selectedCount = allMatching
    ? (matchingTotal == null ? null : Math.max(matchingTotal - excludedConversationIds.size, 0))
    : selectedConversationIds.size
  const hasSelection = selectedCount !== 0
  const bulkTarget = useMemo<BulkConversationTarget>(
    () => (allMatching
      ? { matching: { view: viewType, filters: listFilters }, excludedIds: Array.from(excludedConversationIds) }
      : { ids: Array.from(selectedConversationIds) }),
    [allMatching, viewType, listFilters, excludedConversationIds, selectedConversationIds],
  )

  // Cada mensaje puede mover los números (no leídos, derivadas, chats nuevos): se piden de nuevo cuando la ráfaga se calma.
  const countsRefreshTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)
  // Algún mensaje de la ráfaga dejó un chat leído: al calmarse se avisa también a los otros contadores.
  const unreadChangedInBurst = useRef(false)
  const scheduleChatCountsRefresh = useCallback(() => {
    clearTimeout(countsRefreshTimer.current)
    countsRefreshTimer.current = setTimeout(() => {
      if (!unreadChangedInBurst.current) {
        refreshChatCounts()
        return
      }
      unreadChangedInBurst.current = false
      // Esta pantalla también escucha el evento: refresca sus números por ahí.
      window.dispatchEvent(new Event("conversations:unread-changed"))
    }, 1500)
  }, [refreshChatCounts])
  useEffect(() => {
    // Marcar como leído/no leído avisa por este evento.
    window.addEventListener("conversations:unread-changed", refreshChatCounts)
    return () => {
      window.removeEventListener("conversations:unread-changed", refreshChatCounts)
      clearTimeout(countsRefreshTimer.current)
    }
  }, [refreshChatCounts])

  /**
   * Una derivación nueva puede caer en un chat que quedó más abajo de las páginas cargadas.
   * Se piden aparte las que esperan a una persona: se suman a la lista y corrigen el estado de
   * derivación de las que ya estaban (si la respuesta vino completa, las demás no esperan).
   */
  const awaitingRequestVersion = useRef(0)
  const syncAwaitingHuman = useCallback(async () => {
    const requestVersion = ++awaitingRequestVersion.current
    try {
      // Con la vista y los filtros de la lista: sin ellos, una búsqueda mostraría además todas las derivadas.
      const result = await getConversationsCursorPage({
        awaitingHuman: true,
        perPage: 100,
        view: viewTypeRef.current,
        filters: listFiltersRef.current,
      })
      if (requestVersion !== awaitingRequestVersion.current) return
      const waiting = new Map(result.data.map((conversation) => [conversation.id, conversation]))
      setConversations((current) => {
        const knownIds = new Set(current.map((conversation) => conversation.id))
        const updated = current.map((conversation) => {
          const match = waiting.get(conversation.id)
          if (match) return { ...conversation, humanHandoff: match.humanHandoff }
          return !result.hasMore && conversation.humanHandoff ? { ...conversation, humanHandoff: null } : conversation
        })
        return [...updated, ...result.data.filter((conversation) => !knownIds.has(conversation.id))]
      })
    } catch {
      // Es un complemento de la lista: si falla, la bandeja sigue con lo que ya cargó.
    }
  }, [])

  /**
   * Prioritarios y Demorados: se piden al backend (los resuelve con la hora del servidor), se suman
   * a la lista y se guardan sus ids. Son filtros: los chats siguen en la bandeja.
   */
  const [serverView, setServerView] = useState<{ view: ServerResolvedView; ids: Set<number> } | null>(null)
  const serverViewRequestVersion = useRef(0)
  const syncServerView = useCallback(async (view: ServerResolvedView) => {
    const requestVersion = ++serverViewRequestVersion.current
    try {
      const result = await getConversationsCursorPage({ view, perPage: 100, filters: listFiltersRef.current })
      if (requestVersion !== serverViewRequestVersion.current) return
      const fresh = new Map(result.data.map((conversation) => [conversation.id, conversation]))
      setConversations((current) => {
        const knownIds = new Set(current.map((conversation) => conversation.id))
        const updated = current.map((conversation) => {
          const match = fresh.get(conversation.id)
          return match
            ? { ...conversation, contact: match.contact, awaitingReplySince: match.awaitingReplySince, lastRepliedAt: match.lastRepliedAt }
            : conversation
        })
        return [...updated, ...result.data.filter((conversation) => !knownIds.has(conversation.id))]
      })
      setServerView({ view, ids: new Set(fresh.keys()) })
    } catch {
      // Si falla, queda lo último que se supo; el próximo ciclo reintenta.
    }
  }, [])
  // En esas pestañas, el paso del tiempo cambia quién está: lista y números cada 30 s.
  useEffect(() => {
    if (!listReady || !isServerResolvedView(viewType)) return
    const view = viewType
    void syncServerView(view)
    const interval = setInterval(() => {
      void syncServerView(view)
      refreshChatCounts()
    }, SERVER_VIEW_REFRESH_MS)
    return () => clearInterval(interval)
  }, [listReady, viewType, listFilters, syncServerView, refreshChatCounts])

  const loadConversationPage = useCallback(async (reset = false) => {
    if (!reset && (!hasMoreConversationsRef.current || isLoadingMoreConversationsRef.current)) return

    const requestVersion = reset ? ++conversationRequestVersion.current : conversationRequestVersion.current
    if (reset) {
      setIsLoading(true)
      setConversationsLoadFailed(false)
      conversationCursorRef.current = null
      setHasMoreConversations(false)
      hasMoreConversationsRef.current = false
    } else {
      setIsLoadingMoreConversations(true)
      isLoadingMoreConversationsRef.current = true
    }

    try {
      // La vista la filtra el backend: un no leído viejo puede estar muchas páginas más abajo.
      const result = await getConversationsCursorPage({
        cursor: reset ? null : conversationCursorRef.current,
        view: viewType,
        filters: listFilters,
      })
      if (requestVersion !== conversationRequestVersion.current) return

      setConversations((current) => {
        if (reset) return result.data
        const knownIds = new Set(current.map((conversation) => conversation.id))
        return [...current, ...result.data.filter((conversation) => !knownIds.has(conversation.id))]
      })
      conversationCursorRef.current = result.nextCursor
      setHasMoreConversations(result.hasMore)
      hasMoreConversationsRef.current = result.hasMore
      // Después del reset, para que no lo pise.
      if (reset) void syncAwaitingHuman()
    } catch {
      if (requestVersion === conversationRequestVersion.current) {
        // La carga inicial ya muestra el error en la lista con "Reintentar"; el toast queda solo para "cargar más".
        if (reset) {
          setConversations([])
          setConversationsLoadFailed(true)
        } else {
          addToast({ type: "error", title: t("chats.loadConversationsError") })
        }
      }
    } finally {
      if (requestVersion === conversationRequestVersion.current) {
        setIsLoading(false)
        setIsLoadingMoreConversations(false)
        isLoadingMoreConversationsRef.current = false
      }
    }
  }, [addToast, listFilters, viewType, syncAwaitingHuman, t])

  const isTemplateFallbackContent = useCallback((content?: string) => {
    if (!content) return false;
    const raw = content.trim();
    const normalized = raw.replace(/^[^A-Za-z0-9]+/, "").trim();
    const isLegacyTemplatePrefix = normalized.startsWith("Template:");
    const isSingleLineTemplateWithoutBody = raw.startsWith("📋") && !raw.includes("\n");
    return isLegacyTemplatePrefix || isSingleLineTemplateWithoutBody;
  }, []);

  const normalizeIncomingTemplateContent = useCallback(
    (incomingContent?: string, optimisticContent?: string) => {
      if (!incomingContent) return incomingContent ?? "";
      if (!optimisticContent) return incomingContent;

      const incomingIsFallback = isTemplateFallbackContent(incomingContent);
      const optimisticHasPreview =
        optimisticContent.startsWith("📋") && optimisticContent.includes("\n");

      // Si el backend devolvió fallback corto del template, conservamos el preview optimista.
      if (incomingIsFallback && optimisticHasPreview) {
        return optimisticContent;
      }

      return incomingContent;
    },
    [isTemplateFallbackContent]
  );

  const getRealtimeMessagePreview = useCallback(
    (incomingMessage: Message, currentPreview?: string) => {
      const fallbackPreview = incomingMessage.message_type === "sticker"
        ? "🏷️ Sticker"
        : incomingMessage.content;

      return normalizeIncomingTemplateContent(fallbackPreview, currentPreview);
    },
    [normalizeIncomingTemplateContent]
  );

  // Declarado antes de handleRealTimeMessage: su lista de deps lo referencia.
  const scheduledMessages = useScheduledMessages(selectedConversationId);
  const { noteInbound } = scheduledMessages;
  const windowStatus = useMessagingWindowStatus(scheduledMessages.window);
  // WhatsApp individual fuera de las 24 h: saludo automático + mensaje en cola.
  const outsideWindow = useOutsideWindow(
    selectedConversationId,
    windowStatus === "closed"
      && activeConversation?.channel?.type === ChannelType.WHATSAPP
      && activeConversation?.kind !== "group",
  );
  const [outsideTemplate, setOutsideTemplate] = useState<{ conversationId: number | null; id: number | null }>({ conversationId: null, id: null });
  const outsideTemplateId = outsideTemplate.conversationId === selectedConversationId ? outsideTemplate.id : null;

  const handleRealTimeMessage = useCallback((newMessage: Message) => {
    if (newMessage.direction === "inbound" && selectedConversationId === newMessage.conversation_id) {
      setAiDraft(null)
      noteInbound(newMessage)
    }
    // 1. Actualizar el chat abierto (si coincide el ID)
    if (selectedConversationId === newMessage.conversation_id) {
      setCurrentConversation((prev) => {
        if (!prev) return prev;

        const messages = prev.messages || [];

        // Evitar duplicados
        if (messages.some((m: Message) => m.id === newMessage.id)) {
          return prev;
        }

        // Reemplazar mensaje optimista si existe
        const optimisticIndex = messages.findIndex((m: any) => {
          if (m.status !== 'sending') return false;
          const timeDiff = Math.abs(new Date(m.created_at).getTime() - new Date(newMessage.created_at).getTime());
          if (timeDiff > 10000) return false;
          // El epígrafe de un documento de Instagram/Messenger llega como texto
          // aparte con el mismo contenido: no debe ocupar el lugar del documento.
          if (m.message_type && newMessage.message_type && m.message_type !== newMessage.message_type) return false;
          // Exact match
          if (m.content === newMessage.content) return true;
          // Ahí el documento vuelve sin epígrafe: se reconoce por el nombre del archivo.
          if (m.message_type === 'document' && m.media_filename === newMessage.media_filename) return true;
          // Template match: both start with 📋
          if (m.content?.startsWith('📋') && newMessage.content?.startsWith('📋')) return true;
          return false;
        });

        if (optimisticIndex !== -1) {
          const updatedMessages = [...messages];
          const optimisticMessage = messages[optimisticIndex] as any;
          updatedMessages[optimisticIndex] = {
            ...newMessage,
            content: normalizeIncomingTemplateContent(
              newMessage.content,
              optimisticMessage?.content
            ),
          };
          return { ...prev, messages: updatedMessages };
        }

        return { ...prev, messages: [...messages, newMessage] };
      });

      if (newMessage.sender_type === "system") {
        setSystemEventsRefreshKey((k) => k + 1);
      }
    }

    // 2. Actualizar la lista de conversaciones (Sidebar)
    setConversations(prevConversations => {
      const index = prevConversations.findIndex(c => c.id === newMessage.conversation_id);
      if (index === -1) return prevConversations;

      const updatedConversation = {
        ...prevConversations[index],
        last_message: getRealtimeMessagePreview(
          newMessage,
          prevConversations[index].last_message
        ),
        updated_at: newMessage.created_at,
      };

      const newConversations = [...prevConversations];
      newConversations.splice(index, 1);
      return [updatedConversation, ...newConversations];
    });
  }, [getRealtimeMessagePreview, normalizeIncomingTemplateContent, selectedConversationId, noteInbound]);

  const handleRealTimeEdit = useCallback((updatedMsg: Message) => {
    setCurrentConversation((prev) =>
      patchConversationMessage(prev, (m) => m.id === updatedMsg.id, (m) => ({
        ...m,
        content: updatedMsg.content,
        edited_at: updatedMsg.edited_at,
        original_content: updatedMsg.original_content ?? m.original_content,
        interactive: updatedMsg.interactive ?? m.interactive,
      })),
    );
  }, []);

  const handleRealTimeDelete = useCallback((data: { id: number; conversation_id: number }) => {
    setCurrentConversation((prev) =>
      patchConversationMessage(prev, (m) => m.id === data.id, (m) =>
        m.deleted_at ? m : { ...m, deleted_at: new Date().toISOString() },
      ),
    );
  }, []);

  const handleRealTimeStatus = useCallback((status: MessageStatusUpdate) => {
    setCurrentConversation((prev) =>
      patchConversationMessage(prev, (m) => String(m.id) === String(status.id), (m) => {
        const next = {
          delivered_at: status.delivered_at ?? m.delivered_at,
          read_at: status.read_at ?? m.read_at,
          played_at: status.played_at ?? m.played_at,
          failed_at: status.failed_at ?? m.failed_at,
          error_message: status.error_message ?? m.error_message,
        };
        // Los webhooks repiten estados (p. ej. "delivered" dos veces): sin cambios, sin render.
        const unchanged = (Object.keys(next) as (keyof typeof next)[]).every((key) => next[key] === m[key]);
        return unchanged ? m : { ...m, ...next };
      }),
    );
  }, []);

  // El evento trae el estado completo de reacciones del mensaje, no un delta:
  // siempre pisa cualquier proyección optimista local, sin reconciliación
  // heurística.
  const handleRealTimeReaction = useCallback((data: MessageReactionUpdate) => {
    setCurrentConversation((prev) =>
      patchConversationMessage(prev, (m) => String(m.id) === String(data.message_id), (m) => ({
        ...m,
        reaction_summary: data.reactions,
      })),
    );
  }, []);

  // La derivación cambia por otros (la IA la crea, otro agente la toma, un
  // mensaje humano la resuelve): el evento trae el estado completo y se pisa
  // en la conversación abierta y en la lista.
  const handleRealTimeHumanHandoff = useCallback((data: HumanHandoffUpdate) => {
    const patch = (c: Conversation): Conversation => ({
      ...c,
      humanHandoff: data.human_handoff ?? null,
      assigneeId: data.assigned_to ?? undefined,
      ...(data.ai_autoreply_enabled !== undefined ? { aiAutoreplyEnabled: data.ai_autoreply_enabled } : {}),
    });
    setCurrentConversation((prev) => (prev && prev.id === data.conversation_id ? patch(prev) : prev));
    setConversations((prev) => prev.map((c) => (c.id === data.conversation_id ? patch(c) : c)));
  }, []);

  useSSEMessages({
    conversationId: selectedConversationId,
    onMessage: handleRealTimeMessage,
    onEdited: handleRealTimeEdit,
    onDeleted: handleRealTimeDelete,
    onStatus: handleRealTimeStatus,
    onReaction: handleRealTimeReaction,
    onScheduledMessage: scheduledMessages.upsert,
    onHumanHandoff: handleRealTimeHumanHandoff,
    // Cambios del pedido sin mensaje de sistema (cancelado en Woo, vencido con la ventana cerrada).
    onCheckoutUpdated: () => setSystemEventsRefreshKey((k) => k + 1),
  });

  const awaitingSyncTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const mergeLatestTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const serverViewSyncTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  useEffect(() => () => {
    clearTimeout(awaitingSyncTimer.current ?? undefined)
    clearTimeout(mergeLatestTimer.current)
    clearTimeout(serverViewSyncTimer.current)
  }, []);

  /**
   * Llegó un mensaje de un chat que no está en la lista: puede ser nuevo o haber quedado en
   * páginas sin cargar o fuera de los filtros. Se pide la primera página con los filtros activos
   * y se suman arriba los que falten, sin perder lo ya cargado. Si mientras tanto se recargó la
   * lista (otro filtro, otro canal), la respuesta ya no vale.
   */
  const mergeLatestConversations = useCallback(() => {
    clearTimeout(mergeLatestTimer.current)
    mergeLatestTimer.current = setTimeout(() => {
      const requestVersion = conversationRequestVersion.current
      getConversationsCursorPage({ view: viewTypeRef.current, filters: listFiltersRef.current })
        .then((page) => {
          if (requestVersion !== conversationRequestVersion.current) return
          const known = new Set(conversationsRef.current.map((conversation) => conversation.id))
          const fresh = page.data.filter((conversation) => !known.has(conversation.id))
          if (fresh.length === 0) return
          const freshIds = new Set(fresh.map((conversation) => conversation.id))
          setConversations((current) => [...fresh, ...current.filter((conversation) => !freshIds.has(conversation.id))])
        })
        .catch(() => {})
    }, 1500)
  }, [])

  const handleTenantMessage = useCallback((message: Message) => {
    // Un mensaje entrante o una respuesta mueven Prioritarios y Demorados.
    const currentView = viewTypeRef.current
    if (isServerResolvedView(currentView)) {
      clearTimeout(serverViewSyncTimer.current)
      serverViewSyncTimer.current = setTimeout(() => void syncServerView(currentView), 1500)
    }
    // Un mensaje de la IA puede venir con una derivación nueva: se revisa la lista de las que esperan.
    if (message.sender_type === "system") {
      if (awaitingSyncTimer.current) clearTimeout(awaitingSyncTimer.current)
      awaitingSyncTimer.current = setTimeout(() => void syncAwaitingHuman(), 1500)
    }
    // Cualquier respuesta de una persona cierra la derivación en el backend.
    const answeredByHuman = message.sender_type === "user" && message.direction === "outbound"
    // Respuesta desde WhatsApp Web / app (coexistencia): el backend marcó leído el chat,
    // porque Meta no avisa de lecturas hechas ahí.
    const readInNativeApp = answeredByHuman && Boolean(message.sent_from_native_app)
    if (readInNativeApp) unreadChangedInBurst.current = true
    scheduleChatCountsRefresh()
    if (!conversationsRef.current.some((conversation) => conversation.id === message.conversation_id)) {
      mergeLatestConversations()
      return
    }
    setConversations(prev => {
      const idx = prev.findIndex(c => c.id === message.conversation_id);
      if (idx === -1) return prev;
      const updated = {
        ...prev[idx],
        ...(answeredByHuman ? { humanHandoff: null } : {}),
        ...(readInNativeApp ? { unread: false, unread_count: 0, manual_unread: false } : {}),
        last_message: getRealtimeMessagePreview(
          message,
          prev[idx].last_message
        ),
        updated_at: message.created_at,
      };
      const next = [...prev];
      next.splice(idx, 1);
      return [updated, ...next];
    });
  }, [getRealtimeMessagePreview, syncAwaitingHuman, syncServerView, scheduleChatCountsRefresh, mergeLatestConversations]);

  useTenantEvent<Message>("message.received", handleTenantMessage)

  const handleLoadMoreMessages = useCallback(async () => {
    if (!selectedConversationId || isLoadingMoreMessages || !hasMore) return

    setIsLoadingMoreMessages(true)
    setLoadMoreMessagesFailed(false)
    try {
      const nextPage = page + 1
      // Llamamos a la API pidiendo la siguiente página
      const response = await getConversationMessages(selectedConversationId, nextPage)

      // Asumiendo que Laravel devuelve { data: [], last_page: X }
      // Si tu API devuelve directo el array, ajusta esto.
      const newMessages = response.data || []
      const lastPage = response.last_page || 1

      if (newMessages.length > 0) {
        setCurrentConversation((prev) => {
          if (!prev) return prev;

          const existingIds = new Set((prev.messages || []).map((m) => m.id));
          const uniqueNewMessages = (newMessages as Message[]).filter((m) => !existingIds.has(m.id));
          const combinedMessages = [...uniqueNewMessages, ...(prev.messages || [])].sort((a, b) => a.id - b.id);

          return { ...prev, messages: combinedMessages };
        });

        setPage(nextPage)
        setHasMore(nextPage < lastPage)
      } else {
        setHasMore(false)
      }

    } catch (error) {
      console.error("Error cargando más mensajes:", error)
      addToast({ type: "error", title: t("chats.loadHistoryError") })
      // Corta la carga automática al scrollear: sin esto reintenta en bucle.
      setLoadMoreMessagesFailed(true)
    } finally {
      setIsLoadingMoreMessages(false)
    }
  }, [addToast, hasMore, isLoadingMoreMessages, page, selectedConversationId, t])


  const tagFilteredConversations = useMemo(() => {
    if (tagFilterSlugs.length === 0 && stageFilter.length === 0 && adFilter.length === 0 && priorityFilter.length === 0 && !periodActive) return conversations

    const selected = new Set(tagFilterSlugs)
    const stages = new Set(stageFilter)
    const ads = new Set(adFilter)
    const priorityKeys = new Set(priorityFilter)
    return conversations.filter((conversation) => (
      (selected.size === 0 || conversation.tags?.some((tag) => selected.has(tag.slug)))
      && matchesStageFilter(conversation, stages)
      && matchesAdFilter(conversation, ads)
      && matchesPriorityFilter(conversation, priorityKeys, contactPriorities)
      // Un chat que se movió en vivo (mensaje nuevo) puede salir del período elegido.
      && isInListPeriod(conversation.last_message_at || conversation.created_at, periodFilter, timezone)
    ))
  }, [conversations, tagFilterSlugs, stageFilter, adFilter, priorityFilter, contactPriorities, periodActive, periodFilter, timezone])

  const conversationViewCounts = {
    inbox: chatCounts?.views.inbox ?? null,
    unread: chatCounts?.views.unread ?? null,
    waiting: chatCounts?.views.waiting ?? null,
    priority: chatCounts?.views.priority ?? null,
    delayed: chatCounts?.views.delayed ?? null,
    archived: chatCounts?.views.archived ?? null,
    review: mailReviewCount,
  }

  const serverViewIds = serverView && serverView.view === viewType ? serverView.ids : null
  // Prioritarios/Demorados todavía sin la primera respuesta del backend: se muestra cargando, no "vacío".
  const awaitingServerView = isServerResolvedView(viewType) && serverViewIds === null
  const visibleConversations = useMemo(
    () => tagFilteredConversations.filter((conversation) => matchesConversationView(conversation, viewType, serverViewIds)),
    [tagFilteredConversations, viewType, serverViewIds],
  )

  useEffect(() => {
    getMailIntakeCount().then(({ data }) => setMailReviewCount(data.pending)).catch(() => undefined)
  }, [])

  // Chats cuyo historial de mensajes coincide con la búsqueda, con los filtros de la bandeja.
  // El backend deja afuera los que ya trae la lista, así cada chat aparece una sola vez.
  useEffect(() => {
    if (settledSearch.length < 2) {
      setMessageSearchResults([])
      setIsSearchingMessages(false)
      return
    }

    let cancelled = false
    setIsSearchingMessages(true)
    searchConversationsByContent(settledSearch, { view: viewType, filters: listFilters })
      .then((results) => {
        if (!cancelled) setMessageSearchResults(results)
      })
      .catch(() => {
        if (!cancelled) setMessageSearchResults([])
      })
      .finally(() => {
        if (!cancelled) setIsSearchingMessages(false)
      })

    return () => {
      cancelled = true
    }
  }, [settledSearch, viewType, listFilters])

  // Channels and the first lightweight cursor page are independent.
  useEffect(() => {
    let cancelled = false;
    if (!canListChannels) {
      setChannelsLoadFailed(false)
      setIsChannelsLoading(false)
      return
    }
    (async () => {
      setIsChannelsLoading(true)
      setChannelsLoadFailed(false)
      const [channelsResult] = await Promise.allSettled([
        getChannelsWithAiStatus(),
      ])
      if (cancelled) return

      if (channelsResult.status === "fulfilled") {
        setChannels(channelsResult.value.channels)
        setTenantAiStatus(channelsResult.value.aiStatus)
      } else {
        setChannelsLoadFailed(true)
        addToast({ type: "error", title: t("chats.loadAccountsError"), description: t("chats.loadAccountsErrorDesc") })
      }

      setIsChannelsLoading(false)
    })()
    return () => { cancelled = true }
  }, [channelsReloadKey, canListChannels])

  // Sin permiso para listar canales: los canales salen de los chats cargados (se acumulan al paginar).
  useEffect(() => {
    if (canListChannels) return
    setChannels((previous) => {
      const byId = new Map(previous.map((channel) => [channel.id, channel]))
      let changed = false
      for (const conversation of conversations) {
        const channel = conversation.channel
        if (channel && !byId.has(channel.id)) {
          byId.set(channel.id, channel)
          changed = true
        }
      }
      return changed ? [...byId.values()].sort((a, b) => a.name.localeCompare(b.name)) : previous
    })
  }, [conversations, canListChannels])

  // Channel connection events
  useEffect(() => {
    const CONNECTING_TOAST_ID = "channel-connecting"

    const onConnecting = () => {
      addToast({ id: CONNECTING_TOAST_ID, type: "loading", title: t("chats.channelConnecting"), description: t("chats.channelConnectingDesc") })
    }

    const onConnected = async (event: Event) => {
      removeToast(CONNECTING_TOAST_ID)
      const channel = (event as CustomEvent<ChannelConnectedDetail>).detail?.channel
      // Un canal nuevo pide su responsable; si no se elige, queda el owner.
      if (channel?.created && hasPermission("channels.manage_users", useAuthStore.getState().permissions)) {
        setAccessChannel(channel)
      }
      try {
        const data = await getChannels()
        setChannels(data)
        addToast({ type: "success", title: t("chats.channelConnected"), description: t("chats.channelConnectedDesc") })
      } catch (e) {
        console.error("Error refetching channels:", e)
      }
    }

    const onError = (event: Event) => {
      removeToast(CONNECTING_TOAST_ID)
      const detail = (event as CustomEvent<ChannelErrorDetail>).detail
      // `message` es texto redactado por el backend; `code` se traduce al idioma activo.
      const description = detail?.message
        || (detail?.code ? t(`chats.${detail.code}`) : t("chats.channelErrorDesc"))
      addToast({ type: "error", title: t("chats.channelError"), description })
    }

    window.addEventListener("channel-connecting", onConnecting)
    window.addEventListener("channel-connected", onConnected)
    window.addEventListener("channel-error", onError)
    return () => {
      window.removeEventListener("channel-connecting", onConnecting)
      window.removeEventListener("channel-connected", onConnected)
      window.removeEventListener("channel-error", onError)
    }
  }, [])

  useEffect(() => {
    if (chatIdFromUrl) {
      const id = parseInt(chatIdFromUrl, 10)
      setSelectedConversationId(id)
    } else {
      setSelectedConversationId(null)
    }
  }, [chatIdFromUrl])

  // Primera página con cada cambio de vista o filtros (incluida la selección de canales), cuando ya se sabe cuáles son.
  useEffect(() => {
    if (listReady) void loadConversationPage(true)
  }, [loadConversationPage, listReady]);

  // Single effect: fetch conversation with messages when selected
  useEffect(() => {
    if (!selectedConversationId) {
      setCurrentConversation(null);
      setReplyingTo(null);
      setAiDraft(null);
      return;
    }

    // Clear stale data immediately so we never show conversation A under conversation B's header
    setCurrentConversation(null);
    setReplyingTo(null);
    setConversationLoadError(null);
    setLoadMoreMessagesFailed(false);

    let cancelled = false;
    (async () => {
      try {
        const [data, draft] = await Promise.all([
          getConversationWithMessages(selectedConversationId),
          getManualAiDraft(selectedConversationId).catch(() => null),
        ]);
        if (!cancelled) { setCurrentConversation(data); setAiDraft(draft); }
      } catch (error) {
        if (cancelled) return;
        setCurrentConversation(null);
        if (error instanceof ConversationUnavailableError) {
          setConversationLoadError("unavailable");
          return;
        }
        setConversationLoadError("failed");
        addToast({
          type: "error",
          title: t("chats.loadConversationError"),
          description: error instanceof Error ? error.message : t("chats.unknownError"),
        });
      }
    })();
    return () => { cancelled = true };
  }, [selectedConversationId, conversationReloadKey]);

  // La conversación abierta por deep link puede no estar en la primera página: se suma a la
  // lista (en su lugar por fecha) para que las acciones que leen la lista funcionen. Si luego
  // llega por paginación, loadConversationPage ya descarta ids repetidos.
  useEffect(() => {
    if (!currentConversation || currentConversation.id !== selectedConversationId) return;
    if (listChannelIds && !listChannelIds.includes(currentConversation.channelId)) return;
    if (isLoading || conversations.some((c) => c.id === currentConversation.id)) return;
    // Con búsqueda, la lista es lo que encontró el backend: sumar el chat abierto la contradiría.
    if (settledSearch) return;

    // Sin mensajes: la lista sólo necesita el resumen.
    const entry: Conversation = { ...currentConversation, messages: undefined };
    const entryTime = new Date(entry.last_message_at || entry.timestamp || 0).getTime();
    setConversations((prev) => {
      if (prev.some((c) => c.id === entry.id)) return prev;
      const index = prev.findIndex((c) => new Date(c.last_message_at || c.timestamp || 0).getTime() < entryTime);
      if (index === -1) return [...prev, entry];
      return [...prev.slice(0, index), entry, ...prev.slice(index)];
    });
  }, [conversations, currentConversation, isLoading, listChannelIds, selectedConversationId, settledSearch]);

  useEffect(() => {
    const userId = user?.id;
    if (!userId) return;
    const pusher = getPusher();
    const channel = pusher.subscribe(`private-App.Models.User.${userId}`);
    const onDraft = (event: { draft: ManualAiDraft }) => {
      if (event.draft.conversation_id === selectedConversationId) setAiDraft(event.draft.status === "cancelled" ? null : event.draft);
    };
    channel.bind("manual-ai-draft.updated", onDraft);
    // Sólo unbind: el canal del usuario lo comparte el listener global de
    // notificaciones (AppShell); desuscribirlo acá lo dejaría sordo.
    return () => { channel.unbind("manual-ai-draft.updated", onDraft); };
  }, [user?.id, selectedConversationId]);

  useEffect(() => {
    setActiveConversationId(selectedConversationId);
    if (selectedConversationId) {
      useNotificationsStore.getState().markGroupRead(`conversation:${selectedConversationId}`).catch(() => {});
    }
    return () => setActiveConversationId(null);
  }, [selectedConversationId]);

  useEffect(() => {
    if (!selectedConversationId || aiDraft?.status !== "pending") return;
    const timer = window.setInterval(() => {
      getManualAiDraft(selectedConversationId).then(setAiDraft).catch(() => {});
    }, 2500);
    return () => window.clearInterval(timer);
  }, [selectedConversationId, aiDraft?.status]);

  const latestInboundMessage = useMemo(() => {
    const latest = [...(currentConversation?.messages ?? [])].filter((item) => !item.deleted_at).reverse()[0]
    return latest?.direction === "inbound" && (latest.message_type === "text" || latest.message_type === "image") ? latest : undefined
  }, [currentConversation?.messages]);
  const handleRequestAiDraft = useCallback(async () => {
    if (!selectedConversationId || !latestInboundMessage) return;
    try {
      const draft = await requestManualAiDraft(selectedConversationId, latestInboundMessage.id);
      setAiDraft(draft);
    } catch (error) {
      addToast({ type: "error", title: t("chats.aiDraftError"), description: error instanceof Error ? error.message : undefined });
    }
  }, [selectedConversationId, latestInboundMessage, addToast, t]);
  const handleCancelAiDraft = useCallback(async () => {
    if (!selectedConversationId) return;
    await cancelManualAiDraft(selectedConversationId).catch(() => {});
    setAiDraft(null);
  }, [selectedConversationId]);
  const handleUseAiDraft = useCallback(() => {
    if (aiDraft?.content && !useComposerStore.getState().draft.trim()) setMessage(aiDraft.content);
  }, [aiDraft?.content, setMessage]);


  const handleConnectChannel = (channelType: ConnectableChannel = "whatsapp") => {
    if (channelType === "messenger") {
      // El flujo de Messenger es popup + redirect, no depende del SDK JS.
      launchMessengerLogin()
      return
    }

    if (channelType === "mail") {
      setMailConnectOpen(true)
      return
    }

    const sdkLoaded = channelType === "instagram" ? isInstagramSDKLoaded : isFacebookSDKLoaded
    if (!sdkLoaded) {
      addToast({
        type: "loading",
        title: t("chats.facebookLoadingTitle"),
        description: t("chats.facebookLoadingDesc"),
      })
      return
    }

    if (channelType === "instagram") {
      launchInstagramLogin()
    } else {
      launchWhatsAppSignup()
    }
  }

  const handleConversationClick = useCallback((conversationId: number) => {
    setSelectedConversationId(conversationId)
    router.push(`/chats?chat=${conversationId}`)

    const target = conversationsRef.current.find((c) => c.id === conversationId)
    if (target?.unread || (target?.unread_count ?? 0) > 0 || target?.manual_unread) {
      setConversations((prev) => prev.map((c) => (
        c.id === conversationId ? { ...c, unread: false, unread_count: 0, manual_unread: false } : c
      )))

      markConversationAsRead(conversationId)
        .then(() => {
          if (typeof window !== "undefined") {
            window.dispatchEvent(new Event("conversations:unread-changed"))
          }
        })
        .catch((err) => {
          console.warn("markConversationAsRead failed", err)
        })
    }
  }, [router])

  const handleToggleReadStatus = useCallback((conversationId: number) => {
    const target = conversationsRef.current.find((c) => c.id === conversationId)
    if (!target) {
      return
    }

    const originalUnread = Boolean(target.unread)
    const originalUnreadCount = target.unread_count ?? 0
    const originalManualUnread = Boolean(target.manual_unread)
    const isCurrentlyUnread = originalUnread || originalUnreadCount > 0 || originalManualUnread

    setConversations((prev) => prev.map((c) => (
      c.id === conversationId
        ? { ...c, unread: !isCurrentlyUnread, unread_count: isCurrentlyUnread ? 0 : c.unread_count, manual_unread: !isCurrentlyUnread }
        : c
    )))

    const action = isCurrentlyUnread
      ? markConversationAsRead(conversationId)
      : markConversationAsUnread(conversationId)

    const revertOptimisticUpdate = () => {
      setConversations((prev) => prev.map((c) => (
        c.id === conversationId
          ? { ...c, unread: originalUnread, unread_count: originalUnreadCount, manual_unread: originalManualUnread }
          : c
      )))
    }

    action
      .then((marked) => {
        if (marked === 0) {
          revertOptimisticUpdate()
          return
        }

        if (typeof window !== "undefined") {
          window.dispatchEvent(new Event("conversations:unread-changed"))
        }
      })
      .catch((err) => {
        console.warn("toggle read status failed", err)
        revertOptimisticUpdate()
      })
  }, [])

  /** La prioridad es del cliente: se actualizan todos sus chats cargados. */
  const applyContactPriority = (contactId: string, priority: ContactPriority | null) => {
    const withPriority = (conversation: Conversation): Conversation =>
      conversation.contact && String(conversation.contact_id ?? conversation.contact.id) === contactId
        ? { ...conversation, contact: { ...conversation.contact, priority_id: priority?.id ?? null, priority } }
        : conversation
    setConversations(prev => prev.map(withPriority))
    setCurrentConversation(prev => prev ? withPriority(prev) : prev)
    refreshChatCounts()
    if (isServerResolvedView(viewType)) void syncServerView(viewType)
  }

  const handleBackToConversations = useCallback(() => {
    setSelectedConversationId(null)
    router.replace("/chats")
  }, [router])

  const handleThreadSearchOpenChange = useCallback((open: boolean) => {
    setThreadSearchFor(open ? selectedConversationId : null)
  }, [selectedConversationId])

  // Devuelve el rollback que TemplatePicker invoca si el envío falla.
  const handleSendTemplate = (content: string) => {
    if (!selectedConversationId) return;
    const conversationId = selectedConversationId;
    const previousLastMessage = conversationsRef.current.find((c) => c.id === conversationId)?.last_message;
    // La plantilla no cita: se cierra la respuesta abierta y vuelve si el envío falla.
    const replyTarget = replyingTo;
    dropReplyTarget(replyTarget);

    const tempId = `temp-${Date.now()}-${Math.random()}`;
    const optimisticMessage: any = {
      id: tempId,
      content,
      type: "text",
      created_at: new Date().toISOString(),
      status: "sending",
      conversation_id: conversationId,
      direction: "outbound",
      sender_type: "user",
    };

    setCurrentConversation((prev) => {
      if (!prev) return prev;
      // Handoff: enviar una plantilla también apaga la auto-respuesta IA en el backend.
      return { ...prev, aiAutoreplyEnabled: false, messages: [...(prev.messages || []), optimisticMessage] };
    });

    setConversations((prevConversations) => {
      const index = prevConversations.findIndex((c) => c.id === conversationId);
      if (index === -1) return prevConversations;
      const updated = { ...prevConversations[index], aiAutoreplyEnabled: false, last_message: content, updated_at: new Date().toISOString() };
      const next = [...prevConversations];
      next.splice(index, 1);
      return [updated, ...next];
    });

    // Igual que con los mensajes de texto: si falla, el optimista se quita del hilo.
    return () => {
      restoreReplyTarget(replyTarget);
      setCurrentConversation((prev) => (
        prev && prev.id === conversationId
          ? { ...prev, messages: (prev.messages || []).filter((m) => String(m.id) !== tempId) }
          : prev
      ));
      if (previousLastMessage === undefined) return;
      setConversations((prev) => prev.map((c) => (
        c.id === conversationId && c.last_message === content ? { ...c, last_message: previousLastMessage } : c
      )));
    };
  };

  const handleEditMessage = useCallback((msg: Message) => {
    setReplyingTo(null);
    setEditingMessage(msg);
    setMessage(msg.content || "");
  }, []);

  const handleCancelEdit = useCallback(() => {
    setEditingMessage(null);
    setMessage("");
  }, []);

  // Chats › Reenviar: mensaje elegido para mandar a otros chats.
  const [forwardingMessage, setForwardingMessage] = useState<Message | null>(null);
  const handleForwardMessage = useCallback((msg: Message) => setForwardingMessage(msg), []);

  const handleReplyMessage = useCallback((msg: Message) => {
    if (editingMessage) setMessage("");
    setEditingMessage(null);
    setReplyingTo(msg);
  }, [editingMessage]);

  const handleCancelReply = useCallback(() => setReplyingTo(null), []);

  const handleSaveEdit = async (content: string) => {
    if (!editingMessage) return;

    try {
      const updated = await editMessage(editingMessage.id, content);
      setCurrentConversation((prev) => {
        if (!prev) return prev;
        return {
          ...prev,
          messages: (prev.messages || []).map((m: Message) =>
            m.id === editingMessage.id
              ? {
                  ...m,
                  content: updated.content,
                  edited_at: updated.edited_at,
                  original_content: updated.original_content ?? m.original_content,
                }
              : m
          ),
        };
      });
      setEditingMessage(null);
      setMessage("");
      addToast({ type: "success", title: t("chats.messageEdited") });
    } catch (error) {
      console.error('[ChatsPage] Error editing message:', error);
      addToast({
        type: "error",
        title: t("chats.editMessageError"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
    }
  };

  const handleToggleArchive = useCallback(async () => {
    if (!selectedConversationId) return;

    const targetId = selectedConversationId;
    const current = conversationsRef.current.find((c) => c.id === targetId);
    const previous = Boolean(current?.archived);
    const next = !previous;

    setConversations((prev) => prev.map((c) =>
      c.id === targetId ? { ...c, archived: next } : c
    ));
    setCurrentConversation((prev) => (prev && prev.id === targetId ? { ...prev, archived: next } : prev));

    try {
      await archiveConversation(targetId, next);
      refreshChatCounts();
    } catch (error) {
      setConversations((prev) => prev.map((c) =>
        c.id === targetId ? { ...c, archived: previous } : c
      ));
      setCurrentConversation((prev) => (prev && prev.id === targetId ? { ...prev, archived: previous } : prev));
      addToast({
        type: "error",
        title: t("chats.archiveError"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
    }
  }, [selectedConversationId, addToast, t, refreshChatCounts]);

  const handleToggleAiAutoreply = useCallback(async (enabled: boolean) => {
    if (!selectedConversationId) return;

    const targetId = selectedConversationId;
    const current = conversationsRef.current.find((c) => c.id === targetId);
    const previous = Boolean(current?.aiAutoreplyEnabled);

    setConversations((prev) => prev.map((c) =>
      c.id === targetId ? { ...c, aiAutoreplyEnabled: enabled } : c
    ));
    setCurrentConversation((prev) => (prev && prev.id === targetId ? { ...prev, aiAutoreplyEnabled: enabled } : prev));

    try {
      await setAiAutoreply(targetId, enabled);
    } catch (error) {
      setConversations((prev) => prev.map((c) =>
        c.id === targetId ? { ...c, aiAutoreplyEnabled: previous } : c
      ));
      setCurrentConversation((prev) => (prev && prev.id === targetId ? { ...prev, aiAutoreplyEnabled: previous } : prev));
      addToast({
        type: "error",
        title: t("chats.aiAutoreplyError"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
    }
  }, [selectedConversationId, addToast, t]);

  const handleTranslateMessage = useCallback(
    (targetMessage: Message, targetLanguage: TranslationLanguage) => (
      translateMessage(targetMessage.id, targetLanguage)
    ),
    [],
  )

  const handleTranslateDraft = useCallback(async (
    content: string,
    targetLanguage: TranslationLanguage,
  ) => {
    if (!selectedConversationId) throw new Error(t("chats.noConversationSelected"))
    const result = await translateDraft(selectedConversationId, content, targetLanguage)
    return result.translated_content
  }, [selectedConversationId, t])

  const handleTranslationLanguageChange = useCallback(async (nextLanguage: TranslationLanguage) => {
    if (!selectedConversationId) return

    const targetId = selectedConversationId
    const previous = (currentConversation ?? activeConversation)?.contactLanguage ?? "es"

    setConversations((items) => items.map((conversation) => (
      conversation.id === targetId ? { ...conversation, contactLanguage: nextLanguage } : conversation
    )))
    setCurrentConversation((conversation) => (
      conversation?.id === targetId ? { ...conversation, contactLanguage: nextLanguage } : conversation
    ))

    try {
      await setConversationTranslationLanguage(targetId, nextLanguage)
    } catch (error) {
      setConversations((items) => items.map((conversation) => (
        conversation.id === targetId ? { ...conversation, contactLanguage: previous } : conversation
      )))
      setCurrentConversation((conversation) => (
        conversation?.id === targetId ? { ...conversation, contactLanguage: previous } : conversation
      ))
      addToast({
        type: "error",
        title: t("chats.languageSaveError"),
        description: error instanceof Error ? error.message : undefined,
      })
    }
  }, [activeConversation, addToast, currentConversation, selectedConversationId, t])

  const handleReactToMessage = useCallback(async (msg: Message, emoji: string) => {
    const previous = msg.reaction_summary ?? [];
    const optimistic = applyReactionToggle(previous, emoji, currentUserId);

    const patch = (summary: Message["reaction_summary"]) =>
      setCurrentConversation((prev) => {
        if (!prev) return prev;
        return {
          ...prev,
          messages: (prev.messages || []).map((m: Message) =>
            m.id === msg.id ? { ...m, reaction_summary: summary } : m
          ),
        };
      });

    patch(optimistic);

    try {
      const confirmed = await reactToMessage(msg.id, emoji);
      patch(confirmed);
    } catch (error) {
      // Rollback sobre el estado ACTUAL del mensaje, no sobre el snapshot de
      // antes del click: si un evento SSE actualizó reaction_summary mientras
      // el POST estaba en vuelo (reacción del contacto, otra pestaña), un
      // rollback a `previous` lo pisaría y lo perdería silenciosamente.
      setCurrentConversation((prev) => {
        if (!prev) return prev;
        return {
          ...prev,
          messages: (prev.messages || []).map((m: Message) => {
            if (m.id !== msg.id) return m;
            const current = m.reaction_summary ?? [];
            // Si el estado actual sigue siendo la proyección optimista propia
            // (nadie más lo tocó), se revierte al snapshot pre-click; si ya
            // cambió por SSE, se deja como está.
            return current === optimistic ? { ...m, reaction_summary: previous } : m;
          }),
        };
      });
      addToast({
        type: "error",
        title: t("chats.reactionError"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
    }
  }, [currentUserId, addToast, t]);

  // Un PUT de calificación por mensaje a la vez: dos en vuelo llegan sin orden
  // y la pantalla puede quedar distinta del servidor. El ref corta los clics
  // dentro del mismo render; el estado deshabilita los botones.
  const aiRatingsInFlightRef = useRef(new Set<number>());
  const [pendingAiRatingIds, setPendingAiRatingIds] = useState<ReadonlySet<number>>(() => new Set());
  // Último voto pedido por mensaje y si se guardó: el motivo del 👎 espera a ese voto.
  const lastAiRatingRef = useRef(new Map<number, { rating: AiFeedbackRating; saved: Promise<boolean> }>());

  const setAiRatingPending = useCallback((messageId: number, pending: boolean) => {
    if (pending) aiRatingsInFlightRef.current.add(messageId);
    else aiRatingsInFlightRef.current.delete(messageId);
    setPendingAiRatingIds(new Set(aiRatingsInFlightRef.current));
  }, []);

  const handleRateAiMessage = useCallback(async (msg: Message, rating: AiFeedbackRating) => {
    if (aiRatingsInFlightRef.current.has(msg.id)) return;
    setAiRatingPending(msg.id, true);
    const previous = msg.ai_feedback;
    const optimistic = [{ rating }];

    setCurrentConversation((prev) => {
      if (!prev) return prev;
      return {
        ...prev,
        messages: (prev.messages || []).map((m: Message) =>
          m.id === msg.id ? { ...m, ai_feedback: optimistic } : m
        ),
      };
    });

    const saved = sendAiMessageFeedback(msg.id, rating).then(() => true, (error: unknown) => {
      // Rollback sólo si nadie pisó la proyección optimista mientras el PUT estaba en vuelo.
      setCurrentConversation((prev) => {
        if (!prev) return prev;
        return {
          ...prev,
          messages: (prev.messages || []).map((m: Message) =>
            m.id === msg.id && m.ai_feedback === optimistic ? { ...m, ai_feedback: previous } : m
          ),
        };
      });
      addToast({
        type: "error",
        title: t("chats.aiFeedbackError"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
      return false;
    });
    lastAiRatingRef.current.set(msg.id, { rating, saved });
    await saved;
    setAiRatingPending(msg.id, false);
  }, [addToast, t, setAiRatingPending]);

  // Reenvía el 👎 con el motivo. Va después del 👎 que abrió la pregunta, y
  // sólo si ese sigue siendo el último voto y se guardó: si no, el motivo
  // pisaría un 👍 posterior o guardaría un 👎 que la pantalla dio por fallido.
  const handleExplainAiRating = useCallback(async (msg: Message, reason: AiInterventionReason, comment?: string) => {
    const vote = lastAiRatingRef.current.get(msg.id);
    if (!vote || vote.rating !== -1 || !(await vote.saved)) return;
    if (lastAiRatingRef.current.get(msg.id) !== vote || aiRatingsInFlightRef.current.has(msg.id)) return;

    setAiRatingPending(msg.id, true);
    try {
      await sendAiMessageFeedback(msg.id, -1, { reason, comment });
    } catch (error) {
      addToast({
        type: "error",
        title: t("chats.aiIntervention.error"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
    } finally {
      setAiRatingPending(msg.id, false);
    }
  }, [addToast, t, setAiRatingPending]);

  const handleExplainAiIntervention = useCallback(async (reason: AiInterventionReason, comment?: string) => {
    if (aiInterventionReplyId === null) return;
    dismissAiIntervention();
    try {
      await sendAiInterventionReason(aiInterventionReplyId, reason, comment);
    } catch (error) {
      addToast({
        type: "error",
        title: t("chats.aiIntervention.error"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
    }
  }, [aiInterventionReplyId, dismissAiIntervention, addToast, t]);

  const handleDeleteMessage = useCallback(async (msg: Message) => {
    try {
      await deleteMessage(msg.id);
      setCurrentConversation((prev) =>
        patchConversationMessage(prev, (m) => m.id === msg.id, (m) => ({ ...m, deleted_at: new Date().toISOString() })),
      );
      addToast({ type: "success", title: t("chats.messageDeletedSuccess") });
    } catch (error) {
      console.error('[ChatsPage] Error deleting message:', error);
      addToast({
        type: "error",
        title: t("chats.deleteMessageError"),
        description: error instanceof Error ? error.message : t("chats.unknownError"),
      });
    }
  }, [addToast, t]);

  /**
   * Envíos fallidos que siguen en el hilo con su error. El archivo vive acá
   * (el optimista no se persiste) para reintentar sin volver a adjuntarlo.
   */
  const failedSendsRef = useRef(new Map<string, PendingSend>());
  // Un fallido cuya burbuja dejó el hilo (cambio de chat, recarga) ya no se
  // puede reintentar: se suelta con su blob. Se poda contra el hilo y no contra
  // el chat elegido, porque el fallo puede guardarse justo antes de que el hilo
  // se reemplace.
  useEffect(() => {
    const failed = failedSendsRef.current;
    if (failed.size === 0) return;
    const inThread = new Set((currentConversation?.messages ?? []).map((m) => String(m.id)));
    for (const [tempId, pending] of failed) {
      if (inThread.has(tempId)) continue;
      if (pending.previewUrl) URL.revokeObjectURL(pending.previewUrl);
      failed.delete(tempId);
    }
  }, [currentConversation]);
  useEffect(() => {
    const failed = failedSendsRef.current;
    return () => {
      for (const pending of failed.values()) {
        if (pending.previewUrl) URL.revokeObjectURL(pending.previewUrl);
      }
    };
  }, []);

  const deliverMessage = useCallback(async (tempId: string, pending: PendingSend) => {
    const { conversationId, content, media, voice, replyTo, previewUrl } = pending;
    const isTemp = (m: Message) => String(m.id) === tempId;

    try {
      const savedMessage = await sendMessage(conversationId, content, media, voice, replyTo?.id);
      // La burbuja pasa a la URL del servidor (o ya no está): el blob sobra.
      if (previewUrl) URL.revokeObjectURL(previewUrl);

      setCurrentConversation((prev) => {
        // Si el usuario cambió de chat mientras se enviaba, el hilo abierto es otro.
        if (!prev || prev.id !== conversationId) return prev;
        // Handoff: al responder un agente, el backend apaga la auto-respuesta
        // IA. Reflejarlo aquí para que el switch no quede encendido (estado
        // obsoleto) hasta un refetch.
        const next = { ...prev, aiAutoreplyEnabled: false };
        // MessageSent llega por el socket antes que esta respuesta. Si no pudo
        // reemplazar al optimista (reintento, upload de más de 10 s), el mensaje
        // real ya está en el hilo: sólo sobra el temporal.
        const messages = prev.messages || [];
        if (messages.some((m) => m.id === savedMessage.id)) {
          return { ...next, messages: messages.filter((m) => !isTemp(m)) };
        }
        // En Instagram/Messenger el epígrafe de un documento llega como texto
        // propio y su MessageSent puede haber reemplazado ya al optimista: el
        // documento se agrega en vez de perderse.
        if (!messages.some(isTemp)) {
          return { ...next, messages: [...messages, savedMessage] };
        }
        return patchConversationMessage(
          next,
          isTemp,
          () => ({ ...savedMessage, content: normalizeIncomingTemplateContent(savedMessage.content, content) }),
        );
      });

      setConversations((prevConversations) => {
        const index = prevConversations.findIndex(c => c.id === conversationId);
        if (index === -1) return prevConversations;

        const updatedConversation = {
          ...prevConversations[index],
          aiAutoreplyEnabled: false,
          last_message: normalizeIncomingTemplateContent(
            outgoingPreview(savedMessage.content ?? "", media),
            prevConversations[index].last_message
          ),
          updated_at: savedMessage.created_at,
        };

        const newConversations = [...prevConversations];
        newConversations.splice(index, 1);
        return [updatedConversation, ...newConversations];
      });
    } catch (error) {
      const errorMessage = error instanceof Error ? error.message : undefined;

      if (!isExpectedBusinessErrorMessage(errorMessage)) {
        console.error('[ChatsPage] Error sending message:', error);
      }

      // El error queda en la burbuja. Si la burbuja ya no está en el hilo
      // visible (otro chat abierto, o se salió y se volvió y el hilo se
      // recargó sin el optimista), el aviso es el toast.
      const visible = currentConversationRef.current;
      if (visible?.id === conversationId && (visible.messages || []).some(isTemp)) {
        failedSendsRef.current.set(tempId, pending);
        setCurrentConversation((prev) =>
          patchConversationMessage(prev, isTemp, (m) => ({
            ...m,
            // Fuera de "sending": un MessageSent ajeno no debe confundirlo con un envío en curso.
            status: "failed",
            failed_at: new Date().toISOString(),
            error_message: errorMessage || t("chats.sendMessageErrorDesc"),
          })),
        );
      } else {
        // Sin burbuja no hay reintento: el toast nombra qué no salió.
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        addToast({
          type: "error",
          title: t("chats.sendMessageError"),
          description: [media?.name ?? content, errorMessage || t("chats.sendMessageErrorDesc")].filter(Boolean).join(" · "),
        });
      }

      // La lista vuelve a mostrar el último mensaje real, salvo que ya haya llegado otro.
      const { previousPreview } = pending;
      if (previousPreview !== undefined) {
        const failedPreview = outgoingPreview(content, media);
        setConversations((prev) => prev.map((c) => (
          c.id === conversationId && c.last_message === failedPreview ? { ...c, last_message: previousPreview } : c
        )));
      }
    }
  }, [addToast, t, normalizeIncomingTemplateContent]);

  /**
   * Fuera de las 24 h: el back manda el saludo (o la plantilla sugerida elegida)
   * y deja el mensaje "pendiente, sale cuando responda". El saludo llega al hilo
   * por la respuesta y también por Reverb (se deduplica por id).
   */
  const handleQueueOutsideWindow = async (conversationId: number, content: string, media?: File, voice = false) => {
    const previousDraft = content;
    setMessage("");
    setReplyingTo(null);
    try {
      const { scheduled, opener } = await sendOutsideWindowMessage(conversationId, { content, media, voice, templateId: outsideTemplateId });
      scheduledMessages.upsert(scheduled);
      if (opener) {
        setCurrentConversation((prev) => {
          if (!prev || prev.id !== conversationId || (prev.messages || []).some((m) => m.id === opener.id)) return prev;
          return { ...prev, aiAutoreplyEnabled: false, messages: [...(prev.messages || []), opener] };
        });
      }
      setOutsideTemplate({ conversationId: null, id: null });
      outsideWindow.refresh();
      addToast({ type: "success", title: t(opener ? "chats.outsideWindow.queuedWithGreetingToast" : "chats.outsideWindow.queuedToast") });
    } catch (error) {
      setMessage(previousDraft);
      addToast({ type: "error", title: error instanceof Error ? error.message : t("chats.sendMessageError") });
      outsideWindow.refresh();
    }
  };

  const handleRequestGreeting = async () => {
    const channelId = outsideWindow.status?.channel_id;
    if (!channelId) return;
    await requestGreetingTemplates(channelId);
    outsideWindow.refresh();
  };

  const handleSendMessage = async (content: string, media?: File, voice = false) => {
    if (!content && !media) return;
    if (!selectedConversationId) return;
    if (outsideWindow.status && !editingMessage) {
      await handleQueueOutsideWindow(selectedConversationId, content, media, voice);
      return;
    }

    const pending: PendingSend = {
      conversationId: selectedConversationId,
      content,
      media,
      voice,
      replyTo: replyingTo,
      previousPreview: conversationsRef.current.find((c) => c.id === selectedConversationId)?.last_message,
      previewUrl: media ? URL.createObjectURL(media) : undefined,
    };

    setMessage("");
    setReplyingTo(null);

    const tempId = `temp-${Date.now()}-${Math.random()}`;
    // Hasta que responde el back, el id es temporal (string): las burbujas lo
    // tratan como envío local.
    const optimisticMessage = {
      id: tempId,
      content,
      message_type: media ? attachmentKind(media) : "text",
      media_url: pending.previewUrl ?? null,
      media_filename: media?.name ?? null,
      media_mime_type: media?.type || null,
      created_at: new Date().toISOString(),
      // handleRealTimeMessage reemplaza al optimista "sending" cuando llega su MessageSent.
      status: "sending",
      conversation_id: selectedConversationId,
      direction: "outbound",
      sender_type: "user",
      sender_id: currentUserId,
      reply_to_message_id: pending.replyTo?.id ?? null,
      reply_to: pending.replyTo ? toReplyPreview(pending.replyTo) : null,
    } as unknown as Message;

    setCurrentConversation((prev) => {
      if (!prev) return prev;
      return { ...prev, messages: [...(prev.messages || []), optimisticMessage] };
    });

    setConversations((prevConversations) => {
      const index = prevConversations.findIndex(c => c.id === selectedConversationId);
      if (index === -1) return prevConversations;

      const updatedConversation = {
        ...prevConversations[index],
        last_message: outgoingPreview(content, media),
        updated_at: new Date().toISOString(),
      };

      const newConversations = [...prevConversations];
      newConversations.splice(index, 1);
      return [updatedConversation, ...newConversations];
    });

    await deliverMessage(tempId, pending);
  };

  const handleRetrySend = useCallback((failed: Message) => {
    const tempId = String(failed.id);
    const pending = failedSendsRef.current.get(tempId);
    if (!pending) return;
    failedSendsRef.current.delete(tempId);
    setCurrentConversation((prev) =>
      // created_at nuevo: el realtime sólo empareja optimistas dentro de ±10 s.
      patchConversationMessage(prev, (m) => String(m.id) === tempId, (m) => ({
        ...m,
        status: "sending",
        created_at: new Date().toISOString(),
        failed_at: null,
        error_message: null,
      })),
    );
    void deliverMessage(tempId, pending);
  }, [deliverMessage]);

  const handleDiscardFailedSend = useCallback((failed: Message) => {
    const tempId = String(failed.id);
    failedSendsRef.current.delete(tempId);
    if (failed.media_url?.startsWith("blob:")) URL.revokeObjectURL(failed.media_url);
    setCurrentConversation((prev) =>
      prev ? { ...prev, messages: (prev.messages || []).filter((m) => String(m.id) !== tempId) } : prev,
    );
  }, []);

  const handleScheduleMessage = async (content: string, scheduledFor: Date, media?: File): Promise<boolean> => {
    if (!selectedConversationId) return false;
    try {
      const scheduled = await createScheduledMessage(selectedConversationId, { content, scheduledFor, media });
      scheduledMessages.upsert(scheduled);
      setMessage("");
      addToast({
        type: "success",
        title: t("chats.scheduledToast", {
          when: scheduledFor.toLocaleString(language === "en" ? "en-US" : "es-AR", { dateStyle: "medium", timeStyle: "short" }),
        }),
      });
      return true;
    } catch (error) {
      addToast({
        type: "error",
        title: t("chats.sendMessageError"),
        description: error instanceof Error ? error.message : undefined,
      });
      return false;
    }
  };

  const handleShareContacts = async (contactIds: number[]) => {
    if (!selectedConversationId) return
    const replyTarget = replyingTo
    try {
      const savedMessage = await sendContactsMessage(selectedConversationId, contactIds)
      dropReplyTarget(replyTarget)
      setCurrentConversation((prev) => prev ? { ...prev, aiAutoreplyEnabled: false, messages: [...(prev.messages || []), savedMessage] } : prev)
      setConversations((prev) => {
        const index = prev.findIndex((conversation) => conversation.id === selectedConversationId)
        if (index < 0) return prev
        const next = [...prev]
        const current = next[index]
        next.splice(index, 1)
        return [{ ...current, last_message: `👤 ${contactIds.length} contactos compartidos`, updated_at: savedMessage.created_at, aiAutoreplyEnabled: false }, ...next]
      })
      addToast({ type: "success", title: t("chats.contactsSent") })
    } catch (error) {
      addToast({ type: "error", title: t("chats.contactsSendError"), description: error instanceof Error ? error.message : undefined })
    }
  }

  const handleSendFlow = async (input: SendFlowInput) => {
    if (!selectedConversationId) return
    const conversationId = selectedConversationId
    const replyTarget = replyingTo
    const savedMessage = await sendFlowMessage(conversationId, input)
    dropReplyTarget(replyTarget)
    setCurrentConversation((prev) => prev && prev.id === conversationId ? { ...prev, aiAutoreplyEnabled: false, messages: [...(prev.messages || []), savedMessage] } : prev)
    setConversations((prev) => {
      const index = prev.findIndex((conversation) => conversation.id === conversationId)
      if (index < 0) return prev
      const next = [...prev]
      const current = next[index]
      next.splice(index, 1)
      return [{ ...current, last_message: savedMessage.content, updated_at: savedMessage.created_at, aiAutoreplyEnabled: false }, ...next]
    })
    addToast({ type: "success", title: t("chats.flows.sent") })
  }

  const handleSendCatalog = async () => {
    if (!selectedConversationId) return
    const conversationId = selectedConversationId
    const savedMessage = await sendWhatsAppCatalog(conversationId)
    // El back apaga la IA al mandar el catálogo, igual que con los formularios.
    setCurrentConversation((prev) => prev && prev.id === conversationId ? { ...prev, aiAutoreplyEnabled: false, messages: [...(prev.messages || []), savedMessage] } : prev)
    setConversations((prev) => {
      const index = prev.findIndex((conversation) => conversation.id === conversationId)
      if (index < 0) return prev
      const next = [...prev]
      const current = next[index]
      next.splice(index, 1)
      return [{ ...current, last_message: savedMessage.content, updated_at: savedMessage.created_at, aiAutoreplyEnabled: false }, ...next]
    })
    addToast({ type: "success", title: t("chats.catalog.sent") })
  }

  /** V5.23: sticker o GIF ya enviado por el back; se suma al hilo y sube el chat en la bandeja. */
  const appendComposerMessage = (conversationId: number, savedMessage: Message, preview: string) => {
    setCurrentConversation((prev) => prev && prev.id === conversationId ? { ...prev, aiAutoreplyEnabled: false, messages: [...(prev.messages || []).filter((item) => item.id !== savedMessage.id), savedMessage] } : prev)
    setConversations((prev) => {
      const index = prev.findIndex((conversation) => conversation.id === conversationId)
      if (index < 0) return prev
      const next = [...prev]
      const current = next[index]
      next.splice(index, 1)
      return [{ ...current, last_message: preview, updated_at: savedMessage.created_at, aiAutoreplyEnabled: false }, ...next]
    })
  }

  const handleSendSticker = async (sticker: LibrarySticker) => {
    if (!selectedConversationId) return
    const conversationId = selectedConversationId
    const replyTarget = replyingTo
    try {
      const savedMessage = await sendSticker(conversationId, sticker.id, replyTarget?.id ?? null)
      dropReplyTarget(replyTarget)
      appendComposerMessage(conversationId, savedMessage, "🏷️ Sticker")
    } catch (error) {
      addToast({ type: "error", title: t("chats.stickers.sendError"), description: error instanceof Error ? error.message : undefined })
    }
  }

  const handleSendGif = async (gif: GifResult) => {
    if (!selectedConversationId) return
    const conversationId = selectedConversationId
    const replyTarget = replyingTo
    try {
      const savedMessage = await sendGif(conversationId, gif.id, replyTarget?.id ?? null)
      dropReplyTarget(replyTarget)
      appendComposerMessage(conversationId, savedMessage, "GIF")
    } catch (error) {
      addToast({ type: "error", title: t("chats.gifs.sendError"), description: error instanceof Error ? error.message : undefined })
    }
  }

  const handleCreateNote = async (body: string) => {
    if (!selectedConversationId) return
    const conversationId = selectedConversationId
    const contactId = activeConversation?.kind === "group" ? null : (activeConversation?.contact_id ?? (Number(activeConversation?.contact?.id) || null))
    const note = await createNote({ body, conversation_id: conversationId, contact_id: contactId })
    setChatNotes((prev) => prev.conversationId === conversationId ? { conversationId, notes: [note, ...prev.notes] } : prev)
  }

  const handleSaveSharedContact = useCallback(async (message: Message, index: number) => {
    try {
      await saveSharedContact(message.id, index)
      addToast({ type: "success", title: t("chats.contactSaved") })
    } catch (error) {
      addToast({ type: "error", title: t("chats.contactSaveError"), description: error instanceof Error ? error.message : undefined })
    }
  }, [addToast, t])

  const handleSendMail = async (input: SendMailMessageInput) => {
    if (!selectedConversationId) return

    const tempId = `temp-mail-${Date.now()}`
    const messages = currentConversation?.messages ?? []
    const latestSubject = [...messages].reverse().find((item) => item.mail_details?.subject)?.mail_details?.subject
      || t("chats.mailNoSubject")
    const optimisticMessage = {
      id: tempId,
      conversation_id: selectedConversationId,
      content: input.content,
      message_type: "text",
      direction: "outbound",
      sender_type: "user",
      sender_id: currentUserId,
      created_at: new Date().toISOString(),
      mail_details: {
        id: -1,
        message_id: -1,
        subject: latestSubject.startsWith("Re:") ? latestSubject : `Re: ${latestSubject}`,
        body_text: input.content,
        body_html: input.contentHtml,
        from: activeConversation?.channel?.mail_config
          ? { email: activeConversation.channel.mail_config.email_address, name: activeConversation.channel.mail_config.from_name }
          : null,
        to: [],
        cc: input.cc?.map((email) => ({ email })) ?? [],
        bcc: input.bcc?.map((email) => ({ email })) ?? [],
        has_remote_images: false,
      },
      mail_attachments: input.attachments?.map((file, index) => ({
        id: -(index + 1),
        conversation_id: selectedConversationId,
        content: "",
        message_type: "document" as const,
        media_filename: file.name,
        sender_type: "user" as const,
        direction: "outbound" as const,
        created_at: new Date().toISOString(),
      })) ?? [],
    } as unknown as Message

    setMessage("")
    setCurrentConversation((previous) => previous
      ? { ...previous, messages: [...(previous.messages ?? []), optimisticMessage] }
      : previous)

    try {
      const savedMessage = await sendMailMessage(selectedConversationId, input)
      setCurrentConversation((previous) => previous ? {
        ...previous,
        aiAutoreplyEnabled: false,
        messages: (previous.messages ?? []).map((item) => String(item.id) === tempId ? savedMessage : item),
      } : previous)
      setConversations((items) => items.map((conversation) => conversation.id === selectedConversationId
        ? {
            ...conversation,
            aiAutoreplyEnabled: false,
            last_message: `${savedMessage.mail_details?.subject || latestSubject} · ${savedMessage.content}`,
            updated_at: savedMessage.created_at,
          }
        : conversation))
    } catch (error) {
      setCurrentConversation((previous) => previous ? {
        ...previous,
        messages: (previous.messages ?? []).filter((item) => String(item.id) !== tempId),
      } : previous)
      setMessage(input.content)
      addToast({
        type: "error",
        title: t("chats.sendMessageError"),
        description: error instanceof Error ? error.message : t("chats.sendMessageErrorDesc"),
      })
      throw error
    }
  }



  const refreshConversations = useCallback(async () => {
    refreshChatCounts()
    await loadConversationPage(true)
  }, [loadConversationPage, refreshChatCounts])

  // Cambiaron los canales que ve el usuario (Ajustes > Equipo o su rol): se
  // recargan canales, bandeja, contadores y el chat abierto, que puede haber
  // dejado de estar disponible. Sin volver a iniciar sesión.
  useEffect(() => {
    const onAccessChanged = () => {
      setChannelsReloadKey((key) => key + 1)
      setConversationReloadKey((key) => key + 1)
      void refreshConversations()
    }
    window.addEventListener("channel-access-changed", onAccessChanged)
    return () => window.removeEventListener("channel-access-changed", onAccessChanged)
  }, [refreshConversations])

  // El historial de WhatsApp se importa sin avisar mensaje por mensaje: la bandeja se recarga al terminar.
  useTenantEvent("history.sync.completed", () => void refreshConversations())

  const handleClearSelection = useCallback(() => {
    setSelectedConversationIds(new Set())
    setAllMatching(false)
    setExcludedConversationIds(new Set())
  }, [])

  const handleToggleSelectionMode = useCallback(() => {
    setSelectionMode((prev) => {
      if (prev) handleClearSelection()
      return !prev
    })
    setSelectedConversationId(null)
    router.replace("/chats")
  }, [router, handleClearSelection])

  const handleToggleSelectConversation = useCallback((id: number) => {
    const toggle = (prev: Set<number>) => {
      const next = new Set(prev)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    }
    // Con "todos los que coinciden", destildar uno lo deja afuera de la acción.
    if (allMatching) setExcludedConversationIds(toggle)
    else setSelectedConversationIds(toggle)
  }, [allMatching])

  const allVisibleSelected = useMemo(
    () => visibleConversations.length > 0 && visibleConversations.every((c) => selectedConversationIds.has(c.id)),
    [visibleConversations, selectedConversationIds],
  )
  // Lo que la lista muestra tildado: con "todos los que coinciden", los cargados menos los destildados.
  const checkedConversationIds = useMemo(
    () => (allMatching
      ? new Set(visibleConversations.filter((c) => !excludedConversationIds.has(c.id)).map((c) => c.id))
      : selectedConversationIds),
    [allMatching, visibleConversations, excludedConversationIds, selectedConversationIds],
  )

  /** Tilda los chats cargados; si quedan páginas, la barra ofrece ampliar a todos los que coinciden. */
  const handleSelectAllVisible = useCallback(() => {
    setSelectedConversationIds((prev) => new Set([...prev, ...visibleConversations.map((c) => c.id)]))
  }, [visibleConversations])

  const handleSelectAllMatching = useCallback(() => {
    setSelectedConversationIds(new Set())
    setExcludedConversationIds(new Set())
    setAllMatching(true)
  }, [])

  const handleExitSelectionMode = useCallback(() => {
    setSelectionMode(false)
    handleClearSelection()
  }, [handleClearSelection])

  /** Marcar como leído mueve el contador de no leídos, que escucha este evento. */
  const notifyUnreadChanged = useCallback((action: string) => {
    if (action === "read") window.dispatchEvent(new Event("conversations:unread-changed"))
  }, [])

  // Una acción en segundo plano terminó (la sigue AppShell): la lista y los contadores se ponen al día.
  useEffect(() => {
    const onBulkFinished = () => { void refreshConversations() }
    window.addEventListener(BULK_FINISHED_EVENT, onBulkFinished)
    return () => window.removeEventListener(BULK_FINISHED_EVENT, onBulkFinished)
  }, [refreshConversations])

  /** Aplicada en el pedido: la lista y los contadores se ponen al día y se sale de la selección. */
  const handleBulkApplied = useCallback(() => {
    void refreshConversations()
    handleExitSelectionMode()
  }, [refreshConversations, handleExitSelectionMode])

  /** Muchos chats: sigue en segundo plano con su avance a la vista; la selección ya se usó. */
  const handleBulkQueued = useCallback((operation: ConversationBulkOperation) => {
    announceBulkOperation(BULK_QUEUED_EVENT, operation)
    handleExitSelectionMode()
  }, [handleExitSelectionMode])

  const runOneClickBulkAction = useCallback(async ({ action, params }: OneClickBulkAction) => {
    setPendingBulkConfirm(null)
    setBulkSubmitting(true)
    try {
      const outcome = await runConversationBulkAction(action, bulkTarget, params)
      if (outcome.kind === "queued") {
        handleBulkQueued(outcome.operation)
        return
      }
      addToast(describeBulkResult(action, outcome.result, t))
      notifyUnreadChanged(action)
      handleBulkApplied()
    } catch (err) {
      addToast({
        type: "error",
        title: t("chats.bulk.errors.apply"),
        description: err instanceof Error ? err.message : "",
      })
    } finally {
      setBulkSubmitting(false)
    }
  }, [bulkTarget, addToast, t, handleBulkQueued, notifyUnreadChanged, handleBulkApplied])

  /** Con muchos chats, o todos los que coinciden, se confirma antes: un clic errado no archiva miles. */
  const requestOneClickBulkAction = useCallback((pending: OneClickBulkAction) => {
    if (allMatching || (selectedCount ?? 0) > BULK_CONFIRM_THRESHOLD) setPendingBulkConfirm(pending)
    else void runOneClickBulkAction(pending)
  }, [allMatching, selectedCount, runOneClickBulkAction])

  const deleteCount = deleteCountOverride ?? selectedCount

  const handleBulkDeleteOpenChange = useCallback((open: boolean) => {
    if (bulkSubmitting) return
    setBulkDeleteOpen(open)
    if (!open) setDeleteCountOverride(null)
  }, [bulkSubmitting])

  const handleBulkDelete = useCallback(async () => {
    setBulkSubmitting(true)
    try {
      // Eliminar no se deshace: "todos" se aplica sólo si siguen siendo los que se confirmaron.
      const params = allMatching ? { expected_count: deleteCount ?? 0 } : {}
      const outcome = await runConversationBulkAction("delete", bulkTarget, params)
      setBulkDeleteOpen(false)
      setDeleteCountOverride(null)
      if (outcome.kind === "queued") {
        handleBulkQueued(outcome.operation)
        return
      }
      addToast(describeBulkResult("delete", outcome.result, t))
      handleBulkApplied()
    } catch (err) {
      if (err instanceof BulkSelectionChangedError) {
        setDeleteCountOverride(err.count)
        return
      }
      addToast({
        type: "error",
        title: t("chats.bulk.errors.delete"),
        description: err instanceof Error ? err.message : "",
      })
    } finally {
      setBulkSubmitting(false)
    }
  }, [allMatching, deleteCount, bulkTarget, addToast, t, handleBulkQueued, handleBulkApplied])

  // Destinatarios de la difusión: sólo las conversaciones de WhatsApp de la
  // selección; las de otros canales (o no cargadas en el estado local) se
  // omiten y el diálogo lo avisa. Las plantillas son por NÚMERO de WhatsApp
  // (whatsapp_config), no por canal: varios canales pueden compartir config,
  // así que se compara por config id (igual que el backend).
  const broadcastTarget = useMemo((): BroadcastTarget => {
    const configByChannelId = new Map(
      channels.map((ch) => [ch.id, ch.whatsapp_config?.id ?? null]),
    )

    // Con todos los que coinciden no se sabe de qué canal es cada chat: la
    // bandeja tiene que mirar un solo número de WhatsApp.
    if (allMatching) {
      const scopeChannelIds = listChannelIds ?? channels.map((ch) => ch.id)
      const scopeConfigIds = new Set(scopeChannelIds.map((id) => configByChannelId.get(id) ?? null))
      if (scopeChannelIds.length === 0 || scopeConfigIds.size !== 1 || scopeConfigIds.has(null)) {
        return { error: "matchingNeedsSingleNumber" }
      }
      return { channelId: scopeChannelIds[0], target: bulkTarget, count: selectedCount, skippedCount: 0 }
    }

    const conversationById = new Map(conversations.map((c) => [c.id, c]))
    let commonConfigId: number | null = null
    let channelId: number | null = null
    const ids: number[] = []
    for (const id of selectedConversationIds) {
      const conversation = conversationById.get(id)
      const conversationChannelId = conversation?.channel?.id ?? conversation?.channelId
      const configId = conversationChannelId == null ? null : configByChannelId.get(conversationChannelId) ?? null
      if (configId === null) continue
      if (commonConfigId === null) {
        commonConfigId = configId
        channelId = conversationChannelId ?? null
      } else if (commonConfigId !== configId) {
        return { error: "mixedChannels" }
      }
      ids.push(id)
    }
    if (channelId === null) return { error: "noWhatsApp" }
    return { channelId, target: { ids }, count: ids.length, skippedCount: selectedConversationIds.size - ids.length }
  }, [allMatching, listChannelIds, bulkTarget, selectedCount, selectedConversationIds, conversations, channels])

  const handleBroadcastClick = useCallback(() => {
    if ("error" in broadcastTarget) {
      addToast({ type: "info", title: t(`chats.broadcast.errors.${broadcastTarget.error}`) })
      return
    }
    setBroadcastOpen(true)
  }, [broadcastTarget, addToast, t])

  const viewOptions: { key: ConversationView; label: string; title: string; count: number | null }[] = [
    { key: "inbox", label: t("chats.views.inbox"), title: t("chats.views.inbox"), count: conversationViewCounts.inbox },
    { key: "unread", label: t("chats.views.unread"), title: t("chats.views.unread"), count: conversationViewCounts.unread },
    { key: "waiting", label: t("chats.views.waiting"), title: t("chats.views.waitingHint"), count: conversationViewCounts.waiting },
    { key: "priority", label: t("chats.views.priority"), title: t("chats.views.priorityHint"), count: conversationViewCounts.priority },
    { key: "delayed", label: t("chats.views.delayed"), title: t("chats.views.delayedHint"), count: conversationViewCounts.delayed },
    { key: "review", label: t("chats.views.review"), title: t("chats.views.review"), count: conversationViewCounts.review },
    { key: "archived", label: t("chats.views.archived"), title: t("chats.views.archived"), count: conversationViewCounts.archived },
  ]

  /** "Por revisar" muestra mails, no conversaciones: elegirla con un chat abierto vuelve a la bandeja. */
  const selectView = (view: ConversationView) => {
    if (view === "review" && selectedConversationId) handleBackToConversations()
    setViewType(view)
  }

  /** Vistas de la bandeja: una fila con scroll horizontal, etiquetas completas y contadores. */
  const renderViewTabs = () => (
    <ConversationViewTabs options={viewOptions} value={viewType} onChange={selectView} />
  )

  const canManageChannels = canUpdateChannels || canDisconnectChannels

  /** Desplegable de canales; "bar" va sobre la lista ancha, "rail" encabeza la columna con un chat abierto. */
  const renderChannelScopeMenu = (variant: "bar" | "rail") => (
    <ChannelScopeMenu
      channels={channels}
      scope={effectiveScope}
      onChange={setChannelScope}
      loading={isChannelsLoading}
      loadFailed={channelsLoadFailed}
      onRetry={() => setChannelsReloadKey((key) => key + 1)}
      unreadByChannel={chatCounts?.channels}
      variant={variant}
      canManage={canManageChannels}
      onReconnect={canUpdateChannels ? (channel) => {
        const type = scopeTypeOf(channel)
        if (type) handleConnectChannel(CONNECTABLE_BY_SCOPE_TYPE[type])
      } : undefined}
      resultCount={viewResultCount}
      footerAction={(
        // En escritorio "Conectar canal" ya está en el encabezado; en el teléfono va al pie del selector.
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button variant="outline" className="w-full justify-center gap-2 bg-transparent">
              <Zap className="h-4 w-4 text-primary" aria-hidden="true" />
              {t("chats.connectChannel")}
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="start" className="w-[--radix-dropdown-menu-trigger-width]">
            {CONNECTABLE_CHANNELS.map(({ key, label, Icon, iconClassName }) => (
              <DropdownMenuItem key={key} onClick={() => handleConnectChannel(key)}>
                <Icon className={`mr-2 h-4 w-4 ${iconClassName}`} aria-hidden="true" />
                {label}
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      )}
    />
  )

  /**
   * Sobre la lista: canales y filtros en una sola fila compacta (en escritorio
   * entran Canales, Etiquetas, Etapas y Anuncios a lo ancho de la columna; si
   * no alcanza, se desliza), las vistas debajo.
   */
  const renderListHeader = () => (
    <>
      <ScrollableFilterRow
        outerClassName="shrink-0 border-b border-border bg-card"
        className="flex flex-wrap items-center gap-2 px-4 py-2.5 md:flex-nowrap md:gap-1.5 md:overflow-x-auto md:px-3 md:py-2 md:[scrollbar-width:none] md:[&_button]:h-7 md:[&_button]:shrink-0 md:[&_button]:gap-1 md:[&_button]:px-2 md:[&_button]:text-xs md:[&_button_svg]:size-3.5 md:[&>div]:shrink-0"
      >
        {renderChannelScopeMenu("bar")}
        <TagFilterMenu
          selectedSlugs={tagFilterSlugs}
          onChange={setTagFilterSlugs}
          label={t("chats.tagsLabel")}
          align="start"
        />
        <PriorityFilterMenu selected={priorityFilter} onChange={setPriorityFilter} />
        <StageFilterMenu
          selected={stageFilter}
          onChange={setStageFilter}
          counts={chatCounts?.stages}
          countsLoading={chatCounts === null}
          resultCount={viewResultCount}
        />
        <AdFilterMenu
          selected={adFilter}
          onChange={setAdFilter}
          counts={chatCounts?.ads}
          resultCount={viewResultCount}
        />
        {/* Último: sin filtro es sólo el ícono, así no estira la fila de 460 px. */}
        <PeriodPicker
          id="chats-period-filter"
          value={periodFilter}
          onChange={setPeriodFilter}
          requireBothDates={false}
          compact
        />
      </ScrollableFilterRow>
      {renderViewTabs()}
    </>
  )

  /**
   * Columna de la lista: la misma con o sin un chat abierto (filtros, vistas,
   * acciones y tarjetas completas con canal y etiquetas).
   */
  // Ancho propio de la columna de la lista (preferencia del usuario); sin él, el de fábrica por pantalla.
  const ownListWidth = resolveChatListWidth(user)
  const listColumnStyle = ownListWidth ? ({ [CHAT_LIST_WIDTH_VAR]: `${ownListWidth}px` } as React.CSSProperties) : undefined

  const renderListColumnBody = () => (
    <>
      {renderListHeader()}

      {viewType === "review" && (
        <MailReviewInbox
          onCountChange={setMailReviewCount}
          canManageRules={canUpdateChannels}
          onAccepted={(conversationId) => {
            setViewType("inbox")
            handleConversationClick(conversationId)
          }}
        />
      )}

      {viewType !== "review" && (
        <>
          {selectionMode ? (
            // Modo selección: arriba qué está elegido (y "Eliminar", separado del resto); abajo las acciones.
            // Dos filas fijas en vez de una que se corta donde caiga según el ancho.
            <div className="border-b border-border bg-card px-2 py-1.5">
            <div className="flex items-center gap-1">
              <Button
                variant="ghost"
                size="sm"
                className="h-8 w-8 p-0"
                onClick={handleToggleSelectionMode}
                aria-label={t("chats.bulk.exitSelection")}
                title={t("chats.bulk.exitSelection")}
              >
                <X className="h-4 w-4" aria-hidden="true" />
              </Button>
              <span className="flex shrink-0 items-center gap-1.5 whitespace-nowrap px-1 text-sm font-medium tabular-nums" aria-live="polite">
                {selectedCount === null
                  ? t("chats.bulk.allMatching")
                  : t(`chats.bulk.selectedCount_${selectedCount === 1 ? "one" : "other"}`, { count: formatCount(selectedCount, language) })}
                {bulkSubmitting && <Loader2 className="h-3.5 w-3.5 animate-spin text-muted-foreground" aria-label={t("chats.bulk.applying")} />}
              </span>
              {visibleConversations.length > 0 && (
                <Button
                  variant="ghost"
                  size="sm"
                  className="text-muted-foreground"
                  onClick={allMatching || allVisibleSelected ? handleClearSelection : handleSelectAllVisible}
                  disabled={bulkSubmitting}
                >
                  {allMatching || allVisibleSelected ? t("chats.bulk.clear") : t("chats.bulk.selectAll")}
                </Button>
              )}
              {hasSelection && (
                <Button
                  size="sm"
                  variant="ghost"
                  className="ml-auto shrink-0 gap-1.5 text-destructive hover:bg-destructive/10 hover:text-destructive"
                  onClick={() => setBulkDeleteOpen(true)}
                  disabled={bulkSubmitting}
                  aria-label={t("chats.bulk.delete")}
                >
                  <Trash2 className="h-4 w-4" aria-hidden="true" />
                  {/* En el teléfono sólo el ícono: con el texto la fila no entra en 390 px. */}
                  <span className="hidden sm:inline">{t("chats.bulk.delete")}</span>
                </Button>
              )}
            </div>

              {/* Tildar las cargadas no alcanza a las páginas sin cargar: se ofrece ampliar a todas las que coinciden. */}
              {!allMatching && allVisibleSelected && hasMoreConversations && (
                <div className="mt-1 flex flex-wrap items-center gap-x-1.5 px-1 text-sm text-muted-foreground">
                  <span>{t("chats.bulk.loadedSelected", { count: formatCount(visibleConversations.length, language) })}</span>
                  <Button
                    variant="link"
                    size="sm"
                    className="h-auto p-0 font-medium"
                    onClick={handleSelectAllMatching}
                    disabled={bulkSubmitting}
                  >
                    {matchingTotal == null
                      ? t("chats.bulk.selectAllMatching")
                      : t("chats.bulk.selectAllMatchingCount", { count: formatCount(matchingTotal, language) })}
                  </Button>
                </div>
              )}

              {hasSelection && (
                // En el teléfono las acciones se deslizan en una fila: apiladas ocupaban tres renglones.
                <div className="-mx-2 mt-1.5 flex items-center gap-1 overflow-x-auto border-t border-border px-2 pt-1.5 [scrollbar-width:none] sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0">
                  <Button size="sm" variant="ghost" className="gap-1.5" onClick={() => setBulkTagsOpen(true)} disabled={bulkSubmitting}>
                    <Tags className="h-4 w-4" aria-hidden="true" />
                    {t("chats.bulk.editTags")}
                  </Button>
                  <Button size="sm" variant="ghost" className="gap-1.5" onClick={() => setBulkAssignOpen(true)} disabled={bulkSubmitting}>
                    <UserPlus className="h-4 w-4" aria-hidden="true" />
                    {t("chats.bulk.assign")}
                  </Button>
                  {canChangeStage && (
                    <Button size="sm" variant="ghost" className="gap-1.5" onClick={() => setBulkStageOpen(true)} disabled={bulkSubmitting}>
                      <Columns3 className="h-4 w-4" aria-hidden="true" />
                      {t("chats.bulk.changeStage")}
                    </Button>
                  )}
                  <Button
                    size="sm"
                    variant="ghost"
                    className="gap-1.5"
                    onClick={() => requestOneClickBulkAction({ action: "archive", params: { archived: viewType !== "archived" } })}
                    disabled={bulkSubmitting}
                  >
                    {viewType === "archived" ? <ArchiveRestore className="h-4 w-4" aria-hidden="true" /> : <Archive className="h-4 w-4" aria-hidden="true" />}
                    {viewType === "archived" ? t("chats.bulk.unarchive") : t("chats.bulk.archive")}
                  </Button>
                  <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                      <Button size="sm" variant="ghost" className="gap-1.5" disabled={bulkSubmitting}>
                        <MailOpen className="h-4 w-4" aria-hidden="true" />
                        {t("chats.bulk.markAs")}
                        <ChevronDown className="h-3.5 w-3.5 text-muted-foreground" aria-hidden="true" />
                      </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start">
                      <DropdownMenuItem onSelect={() => requestOneClickBulkAction({ action: "read", params: { read: true } })}>
                        <MailOpen className="mr-2 h-4 w-4" aria-hidden="true" />
                        {t("chats.bulk.read")}
                      </DropdownMenuItem>
                      <DropdownMenuItem onSelect={() => requestOneClickBulkAction({ action: "read", params: { read: false } })}>
                        <Mail className="mr-2 h-4 w-4" aria-hidden="true" />
                        {t("chats.bulk.unread")}
                      </DropdownMenuItem>
                    </DropdownMenuContent>
                  </DropdownMenu>
                  <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                      <Button size="sm" variant="ghost" className="gap-1.5" disabled={bulkSubmitting}>
                        <Bot className="h-4 w-4 text-ai" aria-hidden="true" />
                        {t("chats.bulk.aiAssistant")}
                        <ChevronDown className="h-3.5 w-3.5 text-muted-foreground" aria-hidden="true" />
                      </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start">
                      <DropdownMenuItem onSelect={() => requestOneClickBulkAction({ action: "ai-autoreply", params: { enabled: true } })}>
                        <Bot className="mr-2 h-4 w-4 text-ai" aria-hidden="true" />
                        {t("chats.bulk.enableAi")}
                      </DropdownMenuItem>
                      <DropdownMenuItem onSelect={() => requestOneClickBulkAction({ action: "ai-autoreply", params: { enabled: false } })}>
                        <Bot className="mr-2 h-4 w-4 text-muted-foreground" aria-hidden="true" />
                        {t("chats.bulk.disableAi")}
                      </DropdownMenuItem>
                    </DropdownMenuContent>
                  </DropdownMenu>
                  <Button size="sm" variant="ghost" className="gap-1.5" onClick={handleBroadcastClick} disabled={bulkSubmitting}>
                    <Megaphone className="h-4 w-4" aria-hidden="true" />
                    {t("chats.bulk.broadcast")}
                  </Button>
                </div>
              )}
            </div>
          ) : (
            // Subencabezado compacto: acciones sobre la lista a la izquierda, total de la vista a la derecha.
            <div className="flex shrink-0 items-center gap-1 border-b border-border bg-card px-2 py-1 md:px-3">
              <Button variant="ghost" size="sm" onClick={handleToggleSelectionMode} className="h-7 gap-1.5 px-2 text-xs text-muted-foreground hover:text-foreground">
                <CheckSquare className="size-3.5" aria-hidden="true" />
                {t("chats.bulk.selectMode")}
              </Button>
              {canCreateGroups && (
                <Button variant="ghost" size="sm" className="h-7 gap-1.5 px-2 text-xs text-muted-foreground hover:text-foreground" onClick={() => setNewGroupOpen(true)}>
                  <UserPlus className="size-3.5" aria-hidden="true" />
                  {t("chats.newGroup")}
                </Button>
              )}
              <Button
                variant={groupsOnly ? "secondary" : "ghost"}
                size="sm"
                className={`h-7 gap-1.5 px-2 text-xs ${groupsOnly ? "bg-primary/10 text-primary hover:bg-primary/15" : "text-muted-foreground hover:text-foreground"}`}
                onClick={() => setGroupsOnly((prev) => !prev)}
                title={t("chats.groupsOnlyHint")}
                aria-pressed={groupsOnly}
              >
                <Users className="size-3.5" aria-hidden="true" />
                {t("chats.groups")}
              </Button>
              {/* Total de la vista contado en el backend, con la búsqueda y los filtros aplicados. */}
              {viewResultCount !== undefined && (
                <span className="ml-auto shrink-0 rounded-full border border-border bg-background px-2 py-0.5 text-[11px] font-semibold tabular-nums text-muted-foreground">
                  {viewResultCount}
                </span>
              )}
            </div>
          )}

          <ConversationList
            conversations={listedConversations}
            channels={channels}
            aiActive={tenantAiStatus === "active"}
            isLoading={isLoading || !listReady || awaitingServerView}
            selectedConversationId={selectedConversationId}
            onConversationClick={handleConversationClick}
            selectionMode={selectionMode}
            selectedIds={checkedConversationIds}
            showChannelLabel={listMixesChannels}
            onToggleSelect={handleToggleSelectConversation}
            messageResults={messageSearchResults}
            isSearchingMessages={isSearchingMessages}
            hasMore={hasMoreConversations}
            isLoadingMore={isLoadingMoreConversations}
            onLoadMore={() => { void loadConversationPage() }}
            loadFailed={conversationsLoadFailed}
            onRetryLoad={() => { void loadConversationPage(true) }}
            emptyState={
              searchQuery
                ? { title: t("chats.noSearchResults"), description: t("chats.noSearchResultsDesc") }
                : tagFilterSlugs.length > 0 || stageFilter.length > 0 || groupsOnly || adFilter.length > 0 || priorityFilter.length > 0 || periodActive
                ? {
                    title: t("chats.noSearchResults"),
                    description: t("chats.noFilterMatchesDesc"),
                    action: {
                      label: t("chats.clearFilters"),
                      onClick: () => {
                        setTagFilterSlugs([])
                        setStageFilter([])
                        setGroupsOnly(false)
                        setAdFilter([])
                        setPriorityFilter([])
                        setPeriodFilter(HISTORIC_PERIOD)
                      },
                    },
                  }
                // Lo que se pidió de verdad: una selección guardada sin canales vigentes ya cayó a "Todos".
                : listChannelIds !== undefined
                ? {
                    title: t("chats.channelScope.emptySelection.title"),
                    description: t("chats.channelScope.emptySelection.description"),
                    action: { label: t("chats.channelScope.emptySelection.action"), onClick: () => setChannelScope(null) },
                  }
                : !isChannelsLoading && !channelsLoadFailed && channels.length === 0
                ? {
                    title: t("chats.channelScope.noChannels.title"),
                    description: t(canManageChannels ? "chats.channelScope.noChannels.adminDesc" : "chats.channelScope.noChannels.employeeDesc"),
                    action: canManageChannels
                      ? { label: t("chats.connectChannel"), onClick: () => handleConnectChannel() }
                      : undefined,
                  }
                : { title: t(`chats.empty.${viewType}.title`), description: t(`chats.empty.${viewType}.description`) }
            }
          />
        </>
      )}
    </>
  )

  const listedConversations = groupsOnly
    ? visibleConversations.filter((c) => c.kind === "group")
    : visibleConversations

  return (
    <SidebarLayout>
      <BrandPilot />
      <ChatsCompactHeader
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        onConnectChannel={handleConnectChannel}
        hideOnMobile={Boolean(selectedConversationId)}
      />

      {/* `flex-1 min-h-0` en vez de `h-[calc(100vh-75px)]`: el 75px era un
          número mágico que sólo valía para el encabezado de escritorio. En
          mobile el encabezado mide 125px (trae el buscador) y desaparece del
          todo con un hilo abierto, así que ninguna constante sirve para los
          tres casos. El flex mide lo que sobra, siempre. */}
      <div className="flex min-h-0 flex-1 overflow-hidden bg-background">
        {selectedConversationId && (
          <aside
            id={LIST_COLUMN_ID}
            aria-label={t("chats.conversationRail.label")}
            className={`relative hidden min-h-0 shrink-0 flex-col border-r border-border bg-background md:flex ${LIST_COLUMN_WIDTH}`}
            style={listColumnStyle}
          >
            <div className="flex min-h-0 flex-1 flex-col overflow-hidden">{renderListColumnBody()}</div>
            <ChatListResizeHandle targetId={LIST_COLUMN_ID} width={ownListWidth} />
          </aside>
        )}

        {/* Panel principal */}
        <div className="flex-1 bg-background flex flex-col overflow-hidden min-h-0">

          {/* Sin chat abierto, en escritorio la lista conserva su columna y a la derecha va el panel vacío
              (como WhatsApp Web). "Por revisar" son mails y sigue a todo el ancho; en el teléfono, la lista ocupa todo. */}
          {!selectedConversationId && (
          <div className="flex min-h-0 flex-1 overflow-hidden">
          <div
            id={viewType === "review" ? undefined : LIST_COLUMN_ID}
            className={`flex min-h-0 min-w-0 flex-1 flex-col ${
              viewType === "review" ? "overflow-hidden" : `relative md:flex-none md:shrink-0 md:border-r md:border-border ${LIST_COLUMN_WIDTH}`
            }`}
            style={viewType === "review" ? undefined : listColumnStyle}
          >
          <div className="flex min-h-0 flex-1 flex-col overflow-hidden">{renderListColumnBody()}</div>
          {viewType !== "review" && <ChatListResizeHandle targetId={LIST_COLUMN_ID} width={ownListWidth} />}
          </div>
          {viewType !== "review" && (
            <ChatEmptyPanel
              className="hidden md:flex"
              onConnectChannel={canManageChannels ? () => handleConnectChannel() : undefined}
              onNewGroup={canCreateGroups ? () => setNewGroupOpen(true) : undefined}
            />
          )}
          </div>
          )}
          </div>
          {viewType !== "review" && (
            <ChatEmptyPanel
              className="hidden md:flex"
              onConnectChannel={canManageChannels ? () => handleConnectChannel() : undefined}
              onNewGroup={canCreateGroups ? () => setNewGroupOpen(true) : undefined}
            />
          )}
          </div>
          )}

          {/* El encabezado y el composer quedan montados al cambiar de chat: sólo el hilo espera al detalle. */}
          {selectedConversationId && activeConversation && !conversationLoadError && (

            <>
              <ConversationHeader
                key={`header-${selectedConversationId}`}
                conversation={activeConversation}
                isContactInfoOpen={isContactInfoOpen}
                onBack={handleBackToConversations}
                onToggleContactInfo={(trigger) => {
                  contactInfoTriggerRef.current = trigger
                  setIsContactInfoOpen(!isContactInfoOpen)
                }}
                onRenameContact={handleRenameContact}
                onRenameGroup={handleRenameGroup}
                // Siempre visible: sin IA configurada queda deshabilitado y al tocarlo explica qué falta.
                onToggleAiAutoreply={handleToggleAiAutoreply}
                aiBlockedBy={tenantAiStatus === "unconfigured"
                  ? "unconfigured"
                  : tenantAiStatus === "paused"
                  ? "tenant"
                  : isChannelAiEnabled(channels.find((c) => c.id === activeConversation.channelId)) ? null : "channel"}
                onSearchMessages={() => handleThreadSearchOpenChange(true)}
                // El detalle es más reciente que la tarjeta: si el contacto vuelve a entrar por otro anuncio,
                // la lista no se entera hasta recargar.
                adReferral={loadedConversation?.adReferral ?? null}
                // Perfil del contacto (panel ancho): bloqueo, prioridad y borrado se reflejan en el chat y la bandeja.
                onContactBlockedChange={handleContactBlockedChange}
                onContactPriorityChange={(contactId, priority) => applyContactPriority(String(contactId), priority)}
                onContactDeleted={() => {
                  handleBackToConversations()
                  void refreshConversations()
                  refreshChatCounts()
                }}
              />
              {/* Segunda fila de la cabecera: etapa, prioridad, responsable, etiquetas y acciones rápidas.
                  Va pegada a la primera; los avisos (derivación, turnos de la IA, checkout) quedan debajo. */}
              <ChatQuickBar
                chatId={selectedConversationId}
                channelId={activeConversation.channelId}
                contact={(() => {
                  const contactId = activeConversation.contact_id ?? Number(activeConversation.contact?.id)
                  return contactId ? { id: contactId, name: activeConversation.contact?.name ?? t("chats.contactFallback") } : null
                })()}
                value={{
                  stageId: (loadedConversation ?? activeConversation).pipeline_stage_id,
                  priorityId: (loadedConversation ?? activeConversation).contact?.priority_id ?? null,
                  assigneeId: (loadedConversation ?? activeConversation).assigneeId,
                  archived: (loadedConversation ?? activeConversation).archived,
                }}
                team={[]}
                onChangeStage={(stage) => {
                  chatHandlers.handleChangeStage(selectedConversationId)(stage)
                  setCurrentConversation(prev => prev ? { ...prev, pipeline_stage_id: stage } : prev)
                  // La lista también: el filtro de etapas lee de acá.
                  setConversations(prev => prev.map(c => c.id === selectedConversationId ? { ...c, pipeline_stage_id: stage } : c))
                }}
                onOpportunityStagesChange={(chatId, stageIds) => {
                  const known = conversations.find((c) => c.id === chatId)?.opportunity_stage_ids ?? []
                  const changed = known.length !== stageIds.length || stageIds.some((id) => !known.includes(id))
                  if (!changed) return
                  setConversations(prev => prev.map(c => c.id === chatId ? { ...c, opportunity_stage_ids: stageIds } : c))
                  refreshChatCounts()
                }}
                onChangePriority={(priority) => applyContactPriority(String(activeConversation.contact_id ?? activeConversation.contact?.id ?? ""), priority)}
                onChangeAssignee={(assigneeId) => {
                  chatHandlers.handleChangeAssignee(selectedConversationId)(assigneeId)
                  // Actualizar currentConversation localmente
                  setCurrentConversation(prev => prev ? { ...prev, assigneeId: String(assigneeId) } : prev)
                }}
                onToggleArchive={handleToggleArchive}
                isUnread={Boolean(activeConversation.unread || (activeConversation.unread_count ?? 0) > 0 || activeConversation.manual_unread)}
                onToggleReadStatus={() => handleToggleReadStatus(activeConversation.id)}
                tags={loadedConversation?.tags || activeConversation.tags || []}
                onTagsChange={handleConversationTagsChange}
              />
              {loadedConversation && (
                <HumanHandoffBanner
                  conversation={loadedConversation}
                  onUpdated={(updated) => {
                    setCurrentConversation(updated)
                    setConversations((prev) => prev.map((c) => (
                      c.id === updated.id ? { ...c, assigneeId: updated.assigneeId, humanHandoff: updated.humanHandoff } : c
                    )))
                  }}
                />
              )}
              <PendingAiBookingsBanner
                key={`ai-bookings-${selectedConversationId}`}
                conversationId={selectedConversationId}
                refreshKey={systemEventsRefreshKey}
              />
              {activeConversation?.channel?.type === ChannelType.WHATSAPP && (
                <WhatsAppCheckoutCard
                  key={`checkout-${selectedConversationId}`}
                  conversationId={selectedConversationId}
                  refreshKey={systemEventsRefreshKey}
                />
              )}
              {loadedConversation ? (
                <MessageList
                  key={`thread-${selectedConversationId}`}
                  messages={loadedConversation.messages ?? EMPTY_MESSAGES}
                  onLoadMore={handleLoadMoreMessages}
                  hasMore={hasMore}
                  isLoadingMore={isLoadingMoreMessages}
                  loadMoreFailed={loadMoreMessagesFailed}
                  onEditMessage={handleEditMessage}
                  onDeleteMessage={handleDeleteMessage}
                  onReactMessage={handleReactToMessage}
                  onRateAi={handleRateAiMessage}
                  onExplainAiRating={handleExplainAiRating}
                  pendingAiRatingIds={pendingAiRatingIds}
                  onReplyMessage={handleReplyMessage}
                  onForwardMessage={handleForwardMessage}
                  contactName={activeConversation.contact?.name}
                  onSaveContact={handleSaveSharedContact}
                  onRetrySend={handleRetrySend}
                  onDiscardFailedSend={handleDiscardFailedSend}
                  currentUserId={currentUserId}
                  isAdmin={isAdmin}
                  canSendMessage={canSendMessage}
                  translationLanguage={language}
                  onTranslateMessage={handleTranslateMessage}
                  channelType={activeConversation.channel?.type}
                  isGroupConversation={activeConversation.kind === "group"}
                  notes={openChatNotes}
                  searchOpen={threadSearchFor === selectedConversationId}
                  onSearchOpenChange={handleThreadSearchOpenChange}
                />
              ) : (
                <div role="status" aria-label={t("chats.loading")} className="flex-1 overflow-y-auto p-4">
                  <SkeletonList count={4} />
                </div>
              )}
              {aiInterventionReplyId !== null && (
                <AiInterventionPrompt
                  key={aiInterventionReplyId}
                  onSubmit={handleExplainAiIntervention}
                  onDismiss={dismissAiIntervention}
                />
              )}
              {activeConversation?.channel?.type === ChannelType.MAIL ? (
                <MailMessageInput
                  key={`composer-${selectedConversationId}`}
                  onSend={handleSendMail}
                  disabled={isLoading || !loadedConversation}
                  isContactBlocked={Boolean(activeConversation?.contact?.blocked_at)}
                  subject={[...(loadedConversation?.messages ?? [])]
                    .reverse()
                    .find((item) => item.mail_details?.subject)
                    ?.mail_details?.subject}
                  aiDraft={loadedConversation ? aiDraft : null}
                  onRequestAiDraft={latestInboundMessage ? handleRequestAiDraft : undefined}
                  onCancelAiDraft={handleCancelAiDraft}
                  onUseAiDraft={handleUseAiDraft}
                />
              ) : (
                <>
                <PendingReplyMessages
                  items={scheduledMessages.awaitingItems}
                  currentUserId={currentUserId}
                  onChanged={scheduledMessages.upsert}
                  onRemoved={scheduledMessages.remove}
                />
                <ScheduledMessagesBar
                  items={scheduledMessages.scheduledItems}
                  windowExpiresAt={scheduledMessages.window?.expiresAt ?? null}
                  currentUserId={currentUserId}
                  onChanged={scheduledMessages.upsert}
                  onRemoved={scheduledMessages.remove}
                />
                <MessageInput
                  key={`composer-${selectedConversationId}`}
                  onSend={editingMessage ? handleSaveEdit : handleSendMessage}
                  disabled={isLoading || !loadedConversation}
                  isContactBlocked={Boolean(activeConversation?.contact?.blocked_at)}
                  channelId={activeConversation?.channel?.id ?? activeConversation?.channelId}
                  conversationId={selectedConversationId}
                  onSendTemplate={handleSendTemplate}
                  supportsTemplates={activeConversation?.channel?.type === ChannelType.WHATSAPP}
                  supportsVoice={activeConversation?.channel?.type === ChannelType.WHATSAPP}
                  supportsContactSharing={activeConversation?.channel?.type === ChannelType.WHATSAPP}
                  onShareContacts={handleShareContacts}
                  supportsFlows={activeConversation?.channel?.type === ChannelType.WHATSAPP}
                  onSendFlow={handleSendFlow}
                  onSendCatalog={handleSendCatalog}
                  onSchedule={supportsScheduledMessages(activeConversation?.channel?.type) ? handleScheduleMessage : undefined}
                  windowExpiresAt={scheduledMessages.window?.expiresAt ?? null}
                  windowStatus={windowStatus}
                  humanAgentExpiresAt={scheduledMessages.window?.humanAgentExpiresAt ?? null}
                  channelType={activeConversation?.channel?.type}
                  editingMessage={editingMessage}
                  onCancelEdit={handleCancelEdit}
                  replyingTo={replyingTo}
                  onCancelReply={handleCancelReply}
                  contactName={activeConversation?.contact?.name}
                  expansionContext={hotkeyExpansionContext}
                  contactLanguage={(loadedConversation ?? activeConversation).contactLanguage ?? "es"}
                  onContactLanguageChange={handleTranslationLanguageChange}
                  onTranslateDraft={handleTranslateDraft}
                  aiDraft={loadedConversation ? aiDraft : null}
                  onRequestAiDraft={latestInboundMessage ? handleRequestAiDraft : undefined}
                  onCancelAiDraft={handleCancelAiDraft}
                  onUseAiDraft={handleUseAiDraft}
                  outsideWindow={outsideWindow.status}
                  outsideTemplateId={outsideTemplateId}
                  onOutsideTemplateChange={(id) => setOutsideTemplate({ conversationId: selectedConversationId, id })}
                  onRequestGreeting={handleRequestGreeting}
                  notes={openChatNotes}
                  onCreateNote={handleCreateNote}
                  onSendSticker={canSendStickers ? handleSendSticker : undefined}
                  onSendGif={canSendGifs ? handleSendGif : undefined}
                />
                </>
              )}
            </>


          )}

          {/* Mientras carga o si falla el hilo, el panel no queda en blanco. */}
          {selectedConversationId && !loadedConversation && (conversationLoadError || !activeConversation) && (
            conversationLoadError === "unavailable" ? (
              <div className="flex flex-1 flex-col items-center justify-center overflow-y-auto p-4">
                <EmptyState
                  icon={AlertCircle}
                  title={t("chats.conversationUnavailable")}
                  description={t("chats.conversationUnavailableDesc")}
                  action={{ label: t("chats.back"), onClick: handleBackToConversations }}
                />
              </div>
            ) : conversationLoadError === "failed" ? (
              <div className="flex flex-1 flex-col items-center justify-center overflow-y-auto p-4">
                <EmptyState
                  icon={AlertCircle}
                  title={t("chats.loadConversationError")}
                  description={t("chats.channelErrorNetwork")}
                  action={{ label: t("chats.retry"), onClick: () => setConversationReloadKey((key) => key + 1) }}
                />
                <Button variant="ghost" size="sm" onClick={handleBackToConversations}>
                  {t("chats.back")}
                </Button>
              </div>
            ) : (
              <div role="status" aria-label={t("chats.loading")} className="flex-1 overflow-y-auto p-4">
                <SkeletonList count={4} />
              </div>
            )
          )}

        </div>

        {/* Panel de información de contacto o de grupo: columna lateral desde lg,
            sheet a pantalla completa (max-w-md en tablet) por debajo. */}
        {selectedConversationId && activeConversation && (() => {
          const isGroup = activeConversation.kind === "group"
          const contactId = activeConversation.contact_id ?? Number(activeConversation.contact?.id)
          if (isGroup ? !activeConversation.group : !contactId || Number.isNaN(contactId)) return null
          const panelClassName = isLgViewport ? undefined : "w-full border-l-0"
          const panel = isGroup && activeConversation.group ? (
            <GroupPanel
              groupId={activeConversation.group.id}
              isOpen={isContactInfoOpen}
              onClose={() => setIsContactInfoOpen(false)}
              onDeleted={() => {
                setIsContactInfoOpen(false)
                handleBackToConversations()
              }}
              className={panelClassName}
            />
          ) : (
            <ContactInfoPanel
              contactId={contactId}
              isOpen={isContactInfoOpen}
              onClose={() => setIsContactInfoOpen(false)}
              onAvatarChange={handleContactAvatarChange}
              blockedAt={activeConversation.contact?.blocked_at ?? null}
              onBlockedChange={handleContactBlockedChange}
              className={panelClassName}
            />
          )

          if (isLgViewport) return panel

          // El panel ya trae su propio botón de cerrar: se oculta el de la sheet.
          return (
            <Sheet open={isContactInfoOpen} onOpenChange={setIsContactInfoOpen}>
              <SheetContent
                side="right"
                aria-describedby={undefined}
                className="w-full gap-0 p-0 sm:max-w-md [&>button:last-child]:hidden"
                onCloseAutoFocus={(event) => {
                  const trigger = contactInfoTriggerRef.current
                  if (trigger?.isConnected) {
                    event.preventDefault()
                    trigger.focus()
                  }
                }}
              >
                <SheetTitle className="sr-only">
                  {isGroup ? (activeConversation.group?.subject ?? t("chats.contactInfo")) : t("chats.contactInfo")}
                </SheetTitle>
                {panel}
              </SheetContent>
            </Sheet>
          )
        })()}
      </div>

      <BulkTagsConversationsDialog
        open={bulkTagsOpen}
        onOpenChange={setBulkTagsOpen}
        target={bulkTarget}
        count={selectedCount}
        onSuccess={handleBulkApplied}
        onQueued={handleBulkQueued}
      />

      <BulkAssignConversationsDialog
        open={bulkAssignOpen}
        onOpenChange={setBulkAssignOpen}
        target={bulkTarget}
        count={selectedCount}
        onSuccess={handleBulkApplied}
        onQueued={handleBulkQueued}
      />

      {bulkStageOpen ? (
        <BulkStageDialog
          open
          onOpenChange={setBulkStageOpen}
          description={selectedCount === null
            ? t("chats.bulk.stage.subtitleAll")
            : t("chats.bulk.stage.subtitle", { count: formatCount(selectedCount, language) })}
          hint={t("chats.bulk.stage.hint")}
          defaultPipelineOnly
          onApply={async (stageId, value) => {
            const outcome = await runConversationBulkAction("stage", bulkTarget, { pipeline_stage_id: stageId, value })
            if (outcome.kind === "queued") {
              handleBulkQueued(outcome.operation)
              return null
            }
            const { updated = 0, failed, failures = [] } = outcome.result
            return { updated, failed, failures }
          }}
          onSuccess={handleBulkApplied}
        />
      ) : null}

      {/* key: con otro mensaje el diálogo arranca de cero (búsqueda, elegidos y resultados). */}
      <ForwardMessageDialog
        key={forwardingMessage?.id ?? "none"}
        message={forwardingMessage}
        sourceConversationId={selectedConversationId ?? null}
        onOpenChange={(open) => { if (!open) setForwardingMessage(null) }}
      />

      <BroadcastDialog
        open={broadcastOpen}
        onOpenChange={setBroadcastOpen}
        target={"error" in broadcastTarget ? { ids: [] } : broadcastTarget.target}
        count={"error" in broadcastTarget ? 0 : broadcastTarget.count}
        skippedCount={"error" in broadcastTarget ? 0 : broadcastTarget.skippedCount}
        channelId={"error" in broadcastTarget ? null : broadcastTarget.channelId}
        onSuccess={handleBulkApplied}
        onQueued={handleBulkQueued}
      />

      <NewGroupDialog
        open={newGroupOpen}
        onOpenChange={setNewGroupOpen}
        channels={channels}
        defaultChannelId={listChannelIds?.length === 1 ? listChannelIds[0] : undefined}
        onCreated={async () => {
          await refreshConversations()
        }}
      />

      <InstagramPageSelectDialog
        pages={instagramPageOptions}
        onSelect={selectInstagramPage}
        onCancel={cancelInstagramPageSelection}
      />

      <MessengerPageSelectDialog
        pages={messengerPageOptions}
        onSelect={selectMessengerPage}
        onCancel={cancelMessengerPageSelection}
      />

      <MailConnectDialog open={isMailConnectOpen} onOpenChange={setMailConnectOpen} />
      <ChannelAccessDialog channel={accessChannel} onClose={() => setAccessChannel(null)} />

      {pendingBulkConfirm && (
        <AlertDialog open onOpenChange={(open) => { if (!open) setPendingBulkConfirm(null) }}>
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>{t(`chats.bulk.confirm.${oneClickBulkKey(pendingBulkConfirm)}`)}</AlertDialogTitle>
              <AlertDialogDescription>
                {/* Sólo "todos los que coinciden" llega a chats sin cargar; tildados a mano son los de la lista. */}
                {selectedCount === null
                  ? t("chats.bulk.confirm.countAll")
                  : t(`chats.bulk.confirm.${allMatching ? "countMatching" : "count"}_${selectedCount === 1 ? "one" : "other"}`, { count: formatCount(selectedCount, language) })}
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>{t("chats.bulk.dialog.cancel")}</AlertDialogCancel>
              <AlertDialogAction onClick={() => void runOneClickBulkAction(pendingBulkConfirm)}>
                {t("chats.bulk.confirm.apply")}
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      )}

      <AlertDialog open={bulkDeleteOpen} onOpenChange={handleBulkDeleteOpenChange}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("chats.bulk.deleteConfirmTitle")}</AlertDialogTitle>
            <AlertDialogDescription>
              {deleteCountOverride !== null && (
                <span className="mb-1 block font-medium text-foreground">{t("chats.bulk.deleteSelectionChanged")}</span>
              )}
              {deleteCount === null
                ? t("chats.bulk.deleteConfirmDescAll")
                : t(`chats.bulk.deleteConfirmDesc_${deleteCount === 1 ? "one" : "other"}`, { count: formatCount(deleteCount, language) })}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={bulkSubmitting}>
              {t("chats.bulk.dialog.cancel")}
            </AlertDialogCancel>
            <AlertDialogAction
              onClick={(e) => { e.preventDefault(); handleBulkDelete() }}
              disabled={bulkSubmitting}
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
            >
              {bulkSubmitting && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {t("chats.bulk.delete")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </SidebarLayout>
  )
}
