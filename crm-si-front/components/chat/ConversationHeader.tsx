import { ContactAvatar } from "@/components/contact-avatar"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { LeadScoreBadge } from "@/components/Badges"
import { ArrowLeft, Info, History, Pencil, Check, X, User, Users, Plus, Bot, MoreVertical, ReceiptText, CalendarOff, Search, Ban } from "lucide-react"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { AdReferral, Conversation } from "@/data/types"
import { useEffect, useRef, useState } from "react"
import { AdReferralBadge } from "./AdReferralBadge"
import { PlatformIcon } from "./PlatformIcon"
import { PlatformChatAnchor } from "./PlatformChatAnchor"
import { platformChatLink } from "@/lib/utils/channelHelpers"
import { ContactHistoryDrawer } from "./ContactHistoryDrawer"
import { ContactTimeline } from "./timeline/ContactTimeline"
import { NewTaskModal } from "@/components/tasks/NewTaskModal"
import { CalendarAvailabilityBlockDialog } from "@/components/calendar/CalendarAvailabilityBlockDialog"
import { CreateInvoiceDialog } from "./CreateInvoiceDialog"
import { useAuthStore } from "@/store/useAuthStore"
import { useTranslation } from "@/hooks/useTranslation"
import { useBlockContact } from "@/components/contacts/BlockContactDialog"
import { useToast } from "@/components/Toast"

interface ConversationHeaderProps {
  conversation: Conversation
  isContactInfoOpen: boolean
  onBack: () => void
  /** Recibe el control que lo abrió para devolverle el foco cuando el panel se muestra como sheet. */
  onToggleContactInfo: (trigger: HTMLElement | null) => void
  onRenameContact?: (name: string) => Promise<void> | void
  onRenameGroup?: (subject: string) => Promise<void> | void
  onToggleAiAutoreply?: (enabled: boolean) => Promise<void> | void
  /**
   * Por qué el bot no contesta acá aunque el chat lo tenga prendido: IA pausada
   * en Configuración (`tenant`) o apagada en el canal (`channel`).
   */
  aiBlockedBy?: "tenant" | "channel" | null
  onSearchMessages: () => void
  /** Último anuncio de origen; viene del detalle de la conversación, no de la lista. */
  adReferral?: AdReferral | null
  /** Se llama con el `blocked_at` que devolvió el backend tras bloquear/desbloquear. */
  onContactBlockedChange?: (contactId: number, blockedAt: string | null) => void
}

export function ConversationHeader({
  conversation,
  isContactInfoOpen,
  onBack,
  onToggleContactInfo,
  onRenameContact,
  onRenameGroup,
  onToggleAiAutoreply,
  aiBlockedBy = null,
  onSearchMessages,
  adReferral,
  onContactBlockedChange,
}: ConversationHeaderProps) {
  const [historyOpen, setHistoryOpen] = useState(false)
  const [timelineOpen, setTimelineOpen] = useState(false)
  const [taskModalOpen, setTaskModalOpen] = useState(false)
  const [invoiceDialogOpen, setInvoiceDialogOpen] = useState(false)
  const [calendarBlockDialogOpen, setCalendarBlockDialogOpen] = useState(false)
  const isGroup = conversation.kind === "group"
  const contactId = conversation.contact_id ?? Number(conversation.contact?.id)
  const hasContactId = !isGroup && Boolean(contactId) && !Number.isNaN(contactId)
  const displayName = isGroup
    ? conversation.group?.subject ?? "Grupo"
    : conversation.contact?.name ?? ""
  const onRename = isGroup ? onRenameGroup : onRenameContact
  const [isEditingName, setIsEditingName] = useState(false)
  const [nameDraft, setNameDraft] = useState(displayName)
  const [isSavingName, setIsSavingName] = useState(false)
  const nameInputRef = useRef<HTMLInputElement>(null)
  const moreActionsRef = useRef<HTMLButtonElement>(null)
  const currentUser = useAuthStore((state) => state.user)
  const permissions = useAuthStore((state) => state.permissions)
  const role = useAuthStore((state) => state.role)
  const canCreateInvoice = hasContactId && (role?.is_owner === true || (permissions ?? []).includes("invoices.manage"))
  const { t } = useTranslation()
  const { addToast } = useToast()
  // Lo que ve el operador es si el bot contesta de verdad: el flag del chat
  // queda guardado y vuelve a valer cuando se prende la IA del canal o del tenant.
  const aiBlocked = aiBlockedBy !== null
  const aiOn = !aiBlocked && Boolean(conversation.aiAutoreplyEnabled)
  const aiHint = t(
    aiBlockedBy === "tenant" ? "chats.channelAi.tenantPaused"
      : aiBlockedBy === "channel" ? "chats.channelAi.conversationBlocked"
        : "chats.aiAutoreplyHint",
  )
  const leadScore = conversation.leadScore ?? 0
  const platformLink = platformChatLink(conversation)
  const platformLinkTitle = platformLink ? t(`chats.platformLink.${platformLink.channel}.title`) : ""
  const isBlocked = !isGroup && Boolean(conversation.contact?.blocked_at)
  const { toggleBlock, canBlock, pending: isBlockPending, dialog: blockDialog } = useBlockContact({
    onChanged: (contact) => onContactBlockedChange?.(contact.id, contact.blocked_at ?? null),
  })
  const showBlockControl = hasContactId && canBlock
  const handleToggleBlock = () => {
    if (!showBlockControl) return
    toggleBlock({ id: contactId, name: conversation.contact?.name, blocked_at: conversation.contact?.blocked_at })
  }
  const blockLabel = isBlocked ? t("chats.unblockContact") : t("chats.blockContact")

  useEffect(() => {
    if (isEditingName) {
      nameInputRef.current?.focus()
      nameInputRef.current?.select()
    }
  }, [isEditingName])

  const startEditingName = () => {
    setNameDraft(displayName)
    setIsEditingName(true)
  }

  const cancelEditingName = () => {
    setIsEditingName(false)
    setNameDraft(displayName)
  }

  const saveName = async () => {
    const trimmed = nameDraft.trim()
    if (!trimmed || trimmed === displayName) {
      cancelEditingName()
      return
    }
    try {
      setIsSavingName(true)
      await onRename?.(trimmed)
      setIsEditingName(false)
    } finally {
      setIsSavingName(false)
    }
  }

  const handleNameKeyDown = (event: React.KeyboardEvent<HTMLInputElement>) => {
    if (event.key === "Enter") {
      event.preventDefault()
      void saveName()
    } else if (event.key === "Escape") {
      event.preventDefault()
      cancelEditingName()
    }
  }

  return (
    // Los textos de las acciones dependen del ancho del panel del chat, no de la ventana: con la
    // barra lateral y la bandeja abiertas, en una laptop el panel queda angosto.
    <div className="@container border-b border-border bg-card px-3 py-2.5 sm:p-4">
      <div className="flex min-w-0 items-center justify-between gap-3">
        <div className="flex min-w-0 flex-1 items-center gap-2.5 sm:gap-3">
          <Button
            variant="ghost"
            size="sm"
            className="h-10 w-10 shrink-0 rounded-full p-0 sm:h-8 sm:w-auto sm:rounded-md sm:px-2.5"
            onClick={onBack}
            aria-label={t("chats.back")}
          >
            <ArrowLeft className="w-4 h-4" />
          </Button>
          {isGroup ? (
            <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-muted ring-1 ring-border">
              <Users className="h-5 w-5 text-muted-foreground" />
            </div>
          ) : (
            <ContactAvatar
              contactId={conversation.contact?.id}
              name={conversation.contact?.name}
              imageUrl={conversation.contact?.avatar_url}
              className="h-10 w-10 shrink-0 ring-1 ring-border"
              fallbackClassName="text-sm font-semibold"
            />
          )}
          {/* Contenedor propio: el badge del anuncio se adapta al ancho que le dejan las acciones, no al de la ventana.
              El mínimo deja el nombre a la vista: las acciones muestran sus textos sólo cuando sobra ancho. */}
          <div className="@container min-w-28 flex-1">
            <div className="flex min-w-0 items-center gap-1.5 sm:gap-2">
              {isEditingName ? (
                <div className="flex min-w-0 flex-1 items-center gap-1">
                  <Input
                    ref={nameInputRef}
                    value={nameDraft}
                    onChange={(e) => setNameDraft(e.target.value)}
                    onKeyDown={handleNameKeyDown}
                    disabled={isSavingName}
                    maxLength={255}
                    className="h-8 min-w-0 flex-1 px-2 text-sm font-medium sm:w-48 sm:flex-none"
                    aria-label={t("chats.editContactName")}
                  />
                  <Button
                    variant="ghost"
                    size="sm"
                    className="h-8 w-8 shrink-0 p-0 text-primary"
                    onClick={() => void saveName()}
                    disabled={isSavingName}
                    title={t("chats.save")}
                    aria-label={t("chats.save")}
                  >
                    <Check className="w-4 h-4" aria-hidden="true" />
                  </Button>
                  <Button
                    variant="ghost"
                    size="sm"
                    className="h-8 w-8 shrink-0 p-0"
                    onClick={cancelEditingName}
                    disabled={isSavingName}
                    title={t("chats.cancel")}
                    aria-label={t("chats.cancel")}
                  >
                    <X className="w-4 h-4" aria-hidden="true" />
                  </Button>
                </div>
              ) : (
                <div className="group flex min-w-0 items-center gap-0.5">
                  <h3 className="truncate text-sm font-semibold leading-tight sm:text-base sm:font-medium">
                    {displayName}
                  </h3>
                  {onRename && (
                    <Button
                      variant="ghost"
                      size="sm"
                      className="h-7 w-7 shrink-0 rounded-full p-0 text-muted-foreground opacity-100 transition-opacity md:opacity-0 md:group-hover:opacity-100 focus-visible:opacity-100"
                      onClick={startEditingName}
                      title={t("chats.editContactName")}
                      aria-label={t("chats.editContactName")}
                    >
                      <Pencil className="w-3.5 h-3.5" aria-hidden="true" />
                    </Button>
                  )}
                </div>
              )}
              {/* 0 es "todavía sin puntaje", igual que en la lista: no se muestra. */}
              {leadScore > 0 && (
                <LeadScoreBadge
                  score={leadScore}
                  className="hidden cursor-help sm:inline-flex"
                  title={`${t("chats.leadScore")}: ${leadScore}/100 - ${t("chats.leadScoreHint")}`}
                />
              )}
              {isBlocked && (
                <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-destructive/10 px-2 py-0.5 text-[11px] font-medium text-destructive">
                  <Ban className="h-3 w-3" aria-hidden="true" />
                  {t("chats.blockedBadge")}
                </span>
              )}
            </div>
            {/* El anuncio va junto al teléfono: en la fila del nombre competía con las acciones y lo truncaba.
                Si no entra al lado del número queda solo el ícono, y si tampoco entra se oculta
                (el anuncio sigue en el panel del contacto). */}
            <div className="mt-0.5 flex min-w-0 items-center gap-2">
              <p className="min-w-0 truncate text-xs text-muted-foreground">
                {isGroup
                  ? `${conversation.group?.total_participant_count ?? 0} participantes`
                  : conversation.contact?.phone || t("chats.online")}
              </p>
              {!isGroup && adReferral && (
                <AdReferralBadge
                  referral={adReferral}
                  className="hidden @min-[8.5rem]:inline-flex"
                  labelClassName="sr-only @min-[12.5rem]:not-sr-only"
                />
              )}
            </div>
          </div>
        </div>
        {/* Panel angosto (teléfono, o laptop con la bandeja abierta): a la vista quedan buscar en el hilo
            y el estado de la IA, que se usan mientras se lee (la IA dice si el bot está contestando por vos);
            el resto son acciones puntuales y viven en el menú. */}
        <div className="flex shrink-0 items-center gap-0.5 @2xl:hidden">
          <Button
            variant="ghost"
            size="sm"
            className="h-10 w-10 shrink-0 rounded-full p-0 text-muted-foreground"
            onClick={onSearchMessages}
            title={t("chats.searchInChat")}
            aria-label={t("chats.searchInChat")}
          >
            <Search className="h-[18px] w-[18px]" aria-hidden="true" />
          </Button>
          {onToggleAiAutoreply && (
            // aria-disabled y no disabled: un botón deshabilitado no recibe toques ni foco, y en
            // táctil el title no se ve; así el toque explica por qué el bot no contesta.
            <Button
              variant="ghost"
              size="sm"
              className={`h-10 w-10 shrink-0 rounded-full p-0 ${
                aiOn ? "bg-ai/10 text-ai" : "text-muted-foreground"
              } ${aiBlocked ? "opacity-50" : ""}`}
              onClick={() => {
                if (aiBlocked) {
                  addToast({ type: "info", title: aiHint })
                  return
                }
                void onToggleAiAutoreply(!conversation.aiAutoreplyEnabled)
              }}
              aria-disabled={aiBlocked}
              aria-pressed={aiOn}
              title={aiHint}
              aria-label={t("chats.aiAutoreply")}
            >
              <Bot className="h-[18px] w-[18px]" aria-hidden="true" />
            </Button>
          )}
          <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
              <Button
                ref={moreActionsRef}
                variant="ghost"
                size="sm"
                className="h-11 w-11 shrink-0 rounded-full p-0"
                aria-label={t("chats.moreActions")}
              >
                <MoreVertical className="h-[18px] w-[18px]" aria-hidden="true" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-56">
              {platformLink && (
                <DropdownMenuItem className="min-h-11" asChild>
                  <PlatformChatAnchor link={platformLink} title={platformLinkTitle}>
                    <PlatformIcon type={platformLink.channel} className="mr-2 h-4 w-4" aria-hidden="true" />
                    {t(`chats.platformLink.${platformLink.channel}.menu`)}
                  </PlatformChatAnchor>
                </DropdownMenuItem>
              )}
              {canCreateInvoice && <DropdownMenuItem onSelect={() => setInvoiceDialogOpen(true)}>
                <ReceiptText className="mr-2 h-4 w-4" />
                {t("chats.createInvoice")}
              </DropdownMenuItem>}
              <DropdownMenuItem onSelect={() => setTaskModalOpen(true)}>
                <Plus className="mr-2 h-4 w-4" />
                {t("chats.createTask")}
              </DropdownMenuItem>
              <DropdownMenuItem className="min-h-11" onSelect={() => setCalendarBlockDialogOpen(true)}>
                <CalendarOff className="mr-2 h-4 w-4" aria-hidden="true" />
                {t("calendarAvailability.entry")}
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={() => setTimelineOpen(true)} disabled={!hasContactId}>
                <User className="mr-2 h-4 w-4" />
                {t("timeline.title")}
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={() => setHistoryOpen(true)} disabled={!hasContactId}>
                <History className="mr-2 h-4 w-4" />
                {t("chats.viewFullHistory")}
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={() => onToggleContactInfo(moreActionsRef.current)}>
                <Info className="mr-2 h-4 w-4" />
                {t("chats.contactInfo")}
              </DropdownMenuItem>
              {showBlockControl && (
                <DropdownMenuItem
                  className={isBlocked ? undefined : "text-destructive focus:text-destructive"}
                  onSelect={handleToggleBlock}
                  disabled={isBlockPending}
                >
                  <Ban className="mr-2 h-4 w-4" aria-hidden="true" />
                  {blockLabel}
                </DropdownMenuItem>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        </div>

        <div className="hidden items-center gap-1 @2xl:flex @3xl:gap-2">
          {onToggleAiAutoreply && (
            <label
              className="flex cursor-pointer items-center gap-1.5 rounded-md px-2 py-1 text-xs text-muted-foreground hover:bg-muted/60 has-[:disabled]:cursor-not-allowed has-[:disabled]:hover:bg-transparent"
              title={aiHint}
            >
              <Bot className={`h-4 w-4 ${aiOn ? "text-ai" : ""}`} />
              <span className={`hidden @4xl:inline ${aiOn ? "text-foreground" : ""}`}>{t("chats.aiAutoreply")}</span>
              <Switch
                checked={aiOn}
                disabled={aiBlocked}
                onCheckedChange={(checked) => void onToggleAiAutoreply(checked)}
                aria-label={t("chats.aiAutoreply")}
                className="data-[state=checked]:bg-ai"
              />
            </label>
          )}
          <Button
            variant="ghost"
            size="sm"
            className="gap-2"
            onClick={() => setTaskModalOpen(true)}
            title={t("chats.createTask")}
            aria-label={t("chats.createTask")}
          >
            <Plus className="w-4 h-4" aria-hidden="true" />
            <span className="hidden @4xl:inline">{t("chats.createTask")}</span>
          </Button>
          <Button
            type="button"
            variant="ghost"
            size="sm"
            className="min-h-11 min-w-11 shrink-0 gap-2"
            onClick={() => setCalendarBlockDialogOpen(true)}
            title={t("calendarAvailability.entry")}
            aria-label={t("calendarAvailability.entry")}
          >
            <CalendarOff className="h-4 w-4" aria-hidden="true" />
            <span className="hidden @7xl:inline">{t("calendarAvailability.entry")}</span>
          </Button>
          {canCreateInvoice && <Button
            variant="ghost"
            size="sm"
            className="gap-2"
            onClick={() => setInvoiceDialogOpen(true)}
            title={t("chats.createInvoice")}
            aria-label={t("chats.createInvoice")}
          >
            <ReceiptText className="h-4 w-4" />
            <span className="hidden @5xl:inline">{t("chats.createInvoice")}</span>
          </Button>}
          {/* Sale del CRM: va con el ícono del canal, en su color, para distinguirlo de las acciones de acá. */}
          {platformLink && (
            <Button variant="ghost" size="sm" asChild>
              <PlatformChatAnchor link={platformLink} title={platformLinkTitle} aria-label={platformLinkTitle}>
                <PlatformIcon type={platformLink.channel} className="h-4 w-4" aria-hidden="true" />
              </PlatformChatAnchor>
            </Button>
          )}
          <Button
            variant="ghost"
            size="sm"
            onClick={onSearchMessages}
            title={t("chats.searchInChat")}
            aria-label={t("chats.searchInChat")}
          >
            <Search className="w-4 h-4" aria-hidden="true" />
          </Button>
          {hasContactId && (
            <Button
              variant="ghost"
              size="sm"
              onClick={() => setTimelineOpen(true)}
              title={t("timeline.title")}
              aria-label={t("timeline.title")}
            >
              <User className="w-4 h-4" aria-hidden="true" />
            </Button>
          )}
          {hasContactId && (
            <Button
              variant="ghost"
              size="sm"
              onClick={() => setHistoryOpen(true)}
              title={t("chats.viewFullHistory")}
              aria-label={t("chats.viewFullHistory")}
            >
              <History className="w-4 h-4" aria-hidden="true" />
            </Button>
          )}
          {showBlockControl && (
            <Button
              variant="ghost"
              size="sm"
              className={isBlocked ? "text-destructive" : undefined}
              onClick={handleToggleBlock}
              disabled={isBlockPending}
              title={blockLabel}
              aria-label={blockLabel}
            >
              <Ban className="w-4 h-4" aria-hidden="true" />
            </Button>
          )}
          <Button
            variant="ghost"
            size="sm"
            onClick={(event) => onToggleContactInfo(event.currentTarget)}
            aria-pressed={isContactInfoOpen}
            title={t("chats.contactInfo")}
            aria-label={t("chats.contactInfo")}
          >
            <Info className="w-4 h-4" aria-hidden="true" />
          </Button>
        </div>
      </div>

      {hasContactId && conversation.contact && (
        <ContactHistoryDrawer
          open={historyOpen}
          onOpenChange={setHistoryOpen}
          contactId={conversation.contact.id}
          contactName={conversation.contact.name}
        />
      )}

      {hasContactId && (
        <ContactTimeline
          open={timelineOpen}
          onOpenChange={setTimelineOpen}
          contactId={contactId}
          conversationId={conversation.id}
          contactName={conversation.contact?.name ?? ""}
        />
      )}

      <NewTaskModal
        open={taskModalOpen}
        onOpenChange={setTaskModalOpen}
        onCreateTask={() => {}}
        prefilledData={{
          relationType: "chat",
          relationId: String(conversation.id),
          relationLabel: displayName,
          lockRelation: true,
          ...(currentUser ? { assigneeId: String(currentUser.id) } : {}),
        }}
      />
      <CalendarAvailabilityBlockDialog
        open={calendarBlockDialogOpen}
        onOpenChange={setCalendarBlockDialogOpen}
      />
      {invoiceDialogOpen && hasContactId && conversation.contact && <CreateInvoiceDialog
        key={contactId}
        open={invoiceDialogOpen}
        onOpenChange={setInvoiceDialogOpen}
        contact={{ id: contactId, name: conversation.contact.name, phone: conversation.contact.phone }}
      />}
      {hasContactId && blockDialog}
    </div>
  )
}
