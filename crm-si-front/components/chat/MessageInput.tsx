"use client"

import { Button } from "@/components/ui/button"
import { Textarea } from "@/components/ui/textarea"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from "@/components/ui/sheet"
import { EmojiPicker } from "./EmojiPicker"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { useTranslation } from "@/hooks/useTranslation"
import { useToast } from "@/components/Toast"
import { Paperclip, Smile, Send, X, Pencil, Check, Languages, Loader2, RotateCcw, Plus, FileText, Sparkles, UserRound, CalendarClock, ClipboardList, Reply, ShoppingCart, NotebookPen } from "lucide-react"
import { KeyboardEvent, SyntheticEvent, useMemo, useRef, useState, useEffect } from "react"
import dynamic from "next/dynamic"
import Image from "next/image"
import { Message, TranslationLanguage } from "@/data/types"
import { getMessageHotkeys, type MessageHotkey } from "@/lib/api/message-hotkeys"
import { expandHotkey, expandMessageVariables, parseSlashCommand, type HotkeyExpansionContext } from "@/lib/utils/hotkeys"
import { HotkeyAutocomplete } from "./HotkeyAutocomplete"
import type { ManualAiDraft } from "@/lib/api/manual-ai-drafts"
import { VoiceRecorder } from "./VoiceRecorder"
import { QuotedMessage, toReplyPreview } from "./QuotedMessage"
import { AudioPlayer } from "./AudioPlayer"
import { ContactShareDialog } from "./ContactShareDialog"
import { FlowPickerDialog } from "./FlowPickerDialog"
import { usePermission } from "@/hooks/usePermission"
import type { SendFlowInput } from "@/lib/api/whatsapp-flows"
import { ScheduleMessagePicker } from "./ScheduleMessagePicker"
import { MessagingWindowBanner } from "./MessagingWindowBanner"
import { OutsideWindowNotice } from "./OutsideWindowNotice"
import { VariableButtons, focusAt, insertAtCursor } from "./VariableButtons"
import type { OutsideWindowStatus } from "@/lib/api/outside-window"
import { ContactBlockedBanner } from "./ContactBlockedBanner"
import { useComposerStore } from "@/store/useComposerStore"
import type { MessagingWindowStatus } from "@/hooks/useMessagingWindowStatus"
import { ChannelType } from "@/data/enums"
import { attachmentAccept, attachmentKind, attachmentProblem, documentExtensionsFor } from "@/lib/chat-attachments"
import { formatFileSize } from "@/lib/api/media-assets"
import type { Note } from "@/lib/api/notes"
import type { GifResult, LibrarySticker } from "@/lib/api/composer"
import { ComposerExtrasBar, type ComposerMoreItem } from "./ComposerExtrasBar"

const TemplatePicker = dynamic(
  () => import("./TemplatePicker").then(m => m.TemplatePicker),
  { ssr: false }
)

interface MessageInputProps {
  onSend: (content: string, media?: File, voice?: boolean) => void | Promise<void>
  disabled?: boolean
  placeholder?: string
  channelId?: number | null
  conversationId?: number | null
  onSendTemplate?: (content: string) => (() => void) | void
  /** Las plantillas son exclusivas de WhatsApp. En Instagram se oculta el picker. */
  supportsTemplates?: boolean
  editingMessage?: Message | null
  onCancelEdit?: () => void
  /** Mensaje que se está citando: el destino lo maneja la página, acá sólo el banner. */
  replyingTo?: Message | null
  onCancelReply?: () => void
  contactName?: string | null
  expansionContext?: HotkeyExpansionContext
  contactLanguage: TranslationLanguage
  onContactLanguageChange: (language: TranslationLanguage) => void | Promise<void>
  onTranslateDraft: (content: string, targetLanguage: TranslationLanguage) => Promise<string>
  aiDraft?: ManualAiDraft | null
  onRequestAiDraft?: () => void
  onCancelAiDraft?: () => void
  onUseAiDraft?: () => void
  supportsVoice?: boolean
  supportsContactSharing?: boolean
  onShareContacts?: (ids: number[]) => void | Promise<void>
  supportsFlows?: boolean
  onSendFlow?: (input: SendFlowInput) => Promise<void>
  /** Envía el catálogo de WhatsApp; la página agrega el mensaje y apaga la IA como con los formularios. */
  onSendCatalog?: () => Promise<void>
  /** Devuelve true si se programó, para limpiar el composer sólo en ese caso. */
  onSchedule?: (content: string, scheduledFor: Date, media?: File) => Promise<boolean>
  windowExpiresAt?: string | null
  /** "closed" bloquea el texto libre; las plantillas siguen disponibles. */
  windowStatus?: MessagingWindowStatus
  humanAgentExpiresAt?: string | null
  channelType?: ChannelType
  /** El backend rechaza cualquier envío: se apaga todo el composer (plantillas, flujos, catálogo, programar). */
  isContactBlocked?: boolean
  /**
   * WhatsApp fuera de las 24 h: en vez del cartel de error se escribe como siempre;
   * sale un saludo y el mensaje queda en cola hasta que el cliente responda.
   */
  outsideWindow?: OutsideWindowStatus | null
  /** Plantilla sugerida elegida en lugar del saludo automático (null = saludo). */
  outsideTemplateId?: number | null
  onOutsideTemplateChange?: (templateId: number | null) => void
  /** Owner/admin: manda a aprobar el saludo del canal. */
  onRequestGreeting?: () => Promise<void>
  /** V5.23: notas internas del chat (la más nueva primero) y alta desde el composer. */
  notes?: Note[]
  onCreateNote?: (body: string) => Promise<void>
  /** Solo en canales que los admiten (stickers: WhatsApp; GIF: con key de GIPHY). */
  onSendSticker?: (sticker: LibrarySticker) => Promise<void>
  onSendGif?: (gif: GifResult) => Promise<void>
}

interface SlashState {
  query: string
  start: number
  end: number
}

export function MessageInput({
  onSend,
  disabled: disabledProp = false,
  placeholder,
  channelId,
  conversationId,
  onSendTemplate,
  supportsTemplates = true,
  editingMessage,
  onCancelEdit,
  replyingTo,
  onCancelReply,
  contactName,
  expansionContext,
  contactLanguage,
  onContactLanguageChange,
  onTranslateDraft,
  aiDraft,
  onRequestAiDraft,
  onCancelAiDraft,
  onUseAiDraft,
  supportsVoice = false,
  supportsContactSharing = false,
  onShareContacts,
  supportsFlows = false,
  onSendFlow,
  onSendCatalog,
  onSchedule,
  windowExpiresAt,
  windowStatus,
  humanAgentExpiresAt,
  channelType,
  isContactBlocked = false,
  outsideWindow = null,
  outsideTemplateId = null,
  onOutsideTemplateChange,
  onRequestGreeting,
  notes = [],
  onCreateNote,
  onSendSticker,
  onSendGif,
}: MessageInputProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const hasFlowSendPermission = usePermission("flows.send")
  // El borrador vive en el store del composer: escribir no re-renderiza la página.
  const value = useComposerStore((state) => state.draft)
  const onChange = useComposerStore((state) => state.setDraft)
  // Fuera de las 24 h con saludo aprobado (o una plantilla sugerida elegida) se escribe igual.
  const canQueueOutside = !!outsideWindow
    && (outsideWindow.opener_sent || !!outsideWindow.greeting || outsideTemplateId !== null)
  const resolvedPlaceholder = isContactBlocked
    ? t("chats.contactBlockedPlaceholder")
    : canQueueOutside
      ? t("chats.outsideWindow.placeholder")
      : placeholder ?? t("chats.messagePlaceholder")
  const disabled = disabledProp || isContactBlocked
  const fileInputRef = useRef<HTMLInputElement>(null)
  const inputRef = useRef<HTMLTextAreaElement>(null)
  const [selectedMedia, setSelectedMedia] = useState<File | null>(null)
  const [mediaPreview, setMediaPreview] = useState<string | null>(null)
  const [hotkeys, setHotkeys] = useState<MessageHotkey[]>([])
  const [slashState, setSlashState] = useState<SlashState | null>(null)
  const [activeHotkeyIndex, setActiveHotkeyIndex] = useState(0)
  const [isTranslating, setIsTranslating] = useState(false)
  const [translationError, setTranslationError] = useState<string | null>(null)
  const [originalDraft, setOriginalDraft] = useState<string | null>(null)
  const [translatedLanguage, setTranslatedLanguage] = useState<TranslationLanguage | null>(null)
  const [isTranslationOpen, setIsTranslationOpen] = useState(false)
  const [isActionsOpen, setIsActionsOpen] = useState(false)
  const [isEmojiSheetOpen, setIsEmojiSheetOpen] = useState(false)
  const [isTranslationSheetOpen, setIsTranslationSheetOpen] = useState(false)
  const [isTemplateDialogOpen, setIsTemplateDialogOpen] = useState(false)
  const [isVoiceComposerActive, setIsVoiceComposerActive] = useState(false)
  const [isContactShareOpen, setIsContactShareOpen] = useState(false)
  const [isScheduleOpen, setIsScheduleOpen] = useState(false)
  const [isScheduleSheetOpen, setIsScheduleSheetOpen] = useState(false)
  const [isFlowDialogOpen, setIsFlowDialogOpen] = useState(false)
  // Nota interna: el texto se guarda en el chat y el cliente no lo ve.
  const [noteMode, setNoteMode] = useState(false)
  const [isSavingNote, setIsSavingNote] = useState(false)

  const isEditing = !!editingMessage
  // Texto, adjuntos y voz: abiertos fuera de las 24 h si el mensaje puede ir a la cola.
  const composerDisabled = disabled || (windowStatus === "closed" && !canQueueOutside)
  // Catálogo, contactos y programar exigen la ventana abierta: no pasan por la cola.
  const windowBlocked = disabled || windowStatus === "closed"
  const canOpenTemplates = !isContactBlocked && !!(supportsTemplates && channelId && conversationId && onSendTemplate)
  const canSendFlows = !isContactBlocked && !!(supportsFlows && channelId && onSendFlow) && hasFlowSendPermission
  const canSendCatalog = !isContactBlocked && !!(conversationId && onSendCatalog) && channelType === ChannelType.WHATSAPP && hasFlowSendPermission
  const [isSendingCatalog, setIsSendingCatalog] = useState(false)
  const handleSendCatalog = async () => {
    if (!onSendCatalog || isSendingCatalog) return
    setIsSendingCatalog(true)
    try {
      await onSendCatalog()
    } catch (error) {
      addToast({ type: "error", title: t("chats.catalog.sendError"), description: error instanceof Error ? error.message : undefined })
    } finally {
      setIsSendingCatalog(false)
    }
  }
  const selectedKind = selectedMedia ? attachmentKind(selectedMedia) : null
  const isAudio = selectedKind === "audio"

  useEffect(() => {
    let cancelled = false
    getMessageHotkeys().then((data) => {
      if (!cancelled) setHotkeys(data)
    })
    return () => {
      cancelled = true
    }
  }, [])

  const matchingHotkeys = useMemo(() => {
    if (!slashState) return []
    const q = slashState.query
    return hotkeys.filter((h) => h.trigger.startsWith(q))
  }, [hotkeys, slashState])

  useEffect(() => {
    setActiveHotkeyIndex(0)
  }, [slashState?.query])

  const isHotkeyDropdownOpen = !!slashState && !isEditing

  const closeHotkeyDropdown = () => setSlashState(null)

  const detectSlashFromInput = (nextValue: string, cursorPos: number) => {
    const match = parseSlashCommand(nextValue, cursorPos)
    setSlashState(match)
  }

  const applyHotkey = (hotkey: MessageHotkey) => {
    if (!slashState) return
    const expanded = expandHotkey(hotkey.content, expansionContext ?? {})
    const next = `${value.slice(0, slashState.start)}${expanded}${value.slice(slashState.end)}`
    const cursor = slashState.start + expanded.length

    onChange(next)
    setSlashState(null)

    requestAnimationFrame(() => {
      inputRef.current?.focus()
      inputRef.current?.setSelectionRange(cursor, cursor)
    })
  }
  const isImage = selectedKind === "image"
  const isVideo = selectedKind === "video"
  const isDocument = selectedKind === "document"

  useEffect(() => {
    if (selectedMedia) {
      const url = URL.createObjectURL(selectedMedia)
      setMediaPreview(url)
      return () => URL.revokeObjectURL(url)
    }
    setMediaPreview(null)
  }, [selectedMedia])

  useEffect(() => {
    if (editingMessage || replyingTo) {
      inputRef.current?.focus()
    }
  }, [editingMessage, replyingTo])

  useEffect(() => {
    setOriginalDraft(null)
    setTranslatedLanguage(null)
    setTranslationError(null)
  }, [conversationId])

  useEffect(() => {
    if (!value && !isTranslating) {
      setOriginalDraft(null)
      setTranslatedLanguage(null)
      setTranslationError(null)
    }
  }, [value, isTranslating])

  const stopPropagation = (e: SyntheticEvent) => {
    e.stopPropagation()
  }

  const handleKeyDown = (e: KeyboardEvent<HTMLTextAreaElement>) => {
    e.stopPropagation()

    if (isHotkeyDropdownOpen) {
      if (e.key === "ArrowDown") {
        e.preventDefault()
        if (matchingHotkeys.length > 0) {
          setActiveHotkeyIndex((i) => (i + 1) % matchingHotkeys.length)
        }
        return
      }
      if (e.key === "ArrowUp") {
        e.preventDefault()
        if (matchingHotkeys.length > 0) {
          setActiveHotkeyIndex((i) => (i - 1 + matchingHotkeys.length) % matchingHotkeys.length)
        }
        return
      }
      if (e.key === "Enter" || e.key === "Tab") {
        const target = matchingHotkeys[activeHotkeyIndex]
        if (target) {
          e.preventDefault()
          applyHotkey(target)
          return
        }
      }
      if (e.key === "Escape") {
        e.preventDefault()
        closeHotkeyDropdown()
        return
      }
    }

    if (e.key === "Enter" && !e.shiftKey) {
      e.preventDefault()
      handleSend()
    }
    if (e.key === "Escape" && isEditing && onCancelEdit) {
      e.preventDefault()
      onCancelEdit()
    }
    if (e.key === "Escape" && !isEditing && replyingTo && onCancelReply) {
      e.preventDefault()
      onCancelReply()
    }
  }

  const handleInputChange = (e: React.ChangeEvent<HTMLTextAreaElement>) => {
    const nextValue = e.target.value
    onChange(nextValue)
    const cursorPos = e.target.selectionStart ?? nextValue.length
    detectSlashFromInput(nextValue, cursorPos)
  }

  const handleInputSelect = (e: SyntheticEvent<HTMLTextAreaElement>) => {
    const input = e.currentTarget
    const cursorPos = input.selectionStart ?? value.length
    detectSlashFromInput(value, cursorPos)
  }

  const resetComposerExtras = () => {
    setSelectedMedia(null)
    setOriginalDraft(null)
    setTranslatedLanguage(null)
    setTranslationError(null)
  }

  const handleSend = () => {
    if (noteMode) {
      void handleSaveNote()
      return
    }
    if (!value.trim() && !selectedMedia) return
    // {{nombre}}, {{vendedor}}, {{empresa}}: lo que se ve en la burbuja es lo que le llega al cliente.
    onSend(expandMessageVariables(value.trim(), expansionContext ?? {}), selectedMedia || undefined)
    resetComposerExtras()
  }

  const handleSaveNote = async () => {
    const body = value.trim()
    if (!body || !onCreateNote || isSavingNote) return
    setIsSavingNote(true)
    try {
      await onCreateNote(body)
      onChange("")
      setNoteMode(false)
      addToast({ type: "success", title: t("chats.note.saved") })
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : t("chats.note.saveError") })
    } finally {
      setIsSavingNote(false)
    }
  }

  const handleInsertVariable = (token: string) => {
    const { next, cursor } = insertAtCursor(inputRef.current, value, token)
    onChange(next)
    focusAt(inputRef.current, cursor)
  }

  const handleSchedule = async (scheduledFor: Date) => {
    if (!onSchedule) return
    const scheduled = await onSchedule(value.trim(), scheduledFor, selectedMedia || undefined)
    if (!scheduled) return
    setIsScheduleOpen(false)
    setIsScheduleSheetOpen(false)
    resetComposerExtras()
  }

  const handleTranslateDraft = async () => {
    const source = value
    if (!source.trim() || isEditing || isAudio || isTranslating) return

    setIsTranslating(true)
    setTranslationError(null)
    try {
      const translated = await onTranslateDraft(source, contactLanguage)
      setOriginalDraft((current) => current ?? source)
      setTranslatedLanguage(contactLanguage)
      onChange(translated)
      closeTranslationSurfaces()
      requestAnimationFrame(() => inputRef.current?.focus())
    } catch (error) {
      setTranslationError(error instanceof Error ? error.message : t("chats.translationError"))
    } finally {
      setIsTranslating(false)
    }
  }

  const restoreOriginalDraft = () => {
    if (originalDraft === null) return
    onChange(originalDraft)
    setOriginalDraft(null)
    setTranslatedLanguage(null)
    setTranslationError(null)
    requestAnimationFrame(() => inputRef.current?.focus())
  }

  // El aviso sale al adjuntar, antes de enviar: formato que el canal no
  // recibe o archivo por encima del tope.
  const acceptMediaFile = (file: File) => {
    const problem = attachmentProblem(file, channelType)
    if (problem?.kind === "tooLarge") {
      addToast({ type: "error", title: t("chats.attachmentTooLarge", { mb: problem.maxMb }), description: file.name })
      return false
    }
    if (problem?.kind === "videoFormat") {
      addToast({ type: "error", title: t("chats.videoFormatUnsupported", { formats: problem.formats }), description: file.name })
      return false
    }
    if (problem?.kind === "videoChannel") {
      addToast({ type: "error", title: t("chats.videoChannelUnsupported"), description: file.name })
      return false
    }
    if (problem?.kind === "documentChannel") {
      addToast({
        type: "error",
        title: channelType === ChannelType.INSTAGRAM ? t("chats.documentInstagramPdfOnly") : t("chats.documentChannelUnsupported"),
        description: file.name,
      })
      return false
    }
    if (problem?.kind === "unsupported") {
      // La pista lista sólo lo que este canal recibe.
      const hint = documentExtensionsFor(channelType).length === 0
        ? t("chats.attachmentFormatsHintMediaOnly")
        : channelType === ChannelType.INSTAGRAM
          ? t("chats.attachmentFormatsHintInstagram")
          : t("chats.attachmentFormatsHint")
      addToast({ type: "error", title: t("chats.attachmentUnsupported"), description: hint })
      return false
    }

    setSelectedMedia(file)
    return true
  }

  const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0]
    if (!file) return

    acceptMediaFile(file)
    if (fileInputRef.current) fileInputRef.current.value = ""
  }

  const handlePaste = (e: React.ClipboardEvent<HTMLTextAreaElement>) => {
    if (isEditing || isAudio) return

    const imageItem = Array.from(e.clipboardData.items).find((item) =>
      item.type.startsWith("image/")
    )
    if (!imageItem) return

    const file = imageItem.getAsFile()
    if (!file) return

    e.preventDefault()
    acceptMediaFile(file)
  }

  const canSend = isAudio ? selectedMedia : value.trim() || selectedMedia
  const emojiPickerDisabled = composerDisabled || isAudio
  // Programar no cita: con una respuesta abierta se ofrece sólo el envío en vivo.
  const canSchedule = !!onSchedule && !isEditing && !replyingTo && !windowBlocked && !!canSend

  const handleEmojiSelect = (emoji: string) => {
    const input = inputRef.current
    const selectionStart = input?.selectionStart ?? value.length
    const selectionEnd = input?.selectionEnd ?? value.length
    const nextValue = `${value.slice(0, selectionStart)}${emoji}${value.slice(selectionEnd)}`
    const nextCursorPosition = selectionStart + emoji.length

    onChange(nextValue)
    setIsEmojiSheetOpen(false)

    requestAnimationFrame(() => {
      inputRef.current?.focus()
      inputRef.current?.setSelectionRange(nextCursorPosition, nextCursorPosition)
    })
  }

  /** El traductor vive en un popover (escritorio) y una hoja (móvil): cerramos ambos. */
  const closeTranslationSurfaces = () => {
    setIsTranslationOpen(false)
    setIsTranslationSheetOpen(false)
  }

  /** Mismo cuerpo para el popover de escritorio y la hoja móvil. */
  const translationPanel = (
    <div className="space-y-3">
      <div className="space-y-1.5">
        <p className="text-xs font-medium text-muted-foreground">
          {t("chats.contactLanguage")}
        </p>
        <Select
          value={contactLanguage}
          onValueChange={(next) => void onContactLanguageChange(next as TranslationLanguage)}
          disabled={disabled || isTranslating}
        >
          <SelectTrigger className="h-10 w-full text-sm sm:h-9" aria-label={t("chats.contactLanguage")}>
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {(["es", "en", "pt", "fr", "it", "de", "zh"] as TranslationLanguage[]).map((lang) => (
              <SelectItem key={lang} value={lang}>
                {t(`chats.language.${lang}`)}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      {originalDraft !== null ? (
        <Button
          type="button"
          variant="outline"
          size="sm"
          className="h-10 w-full gap-2 sm:h-9"
          onClick={() => {
            restoreOriginalDraft()
            closeTranslationSurfaces()
          }}
          disabled={disabled || isTranslating}
        >
          <RotateCcw className="h-3.5 w-3.5" />
          {t("chats.restoreOriginal")}
        </Button>
      ) : (
        <Button
          type="button"
          size="sm"
          className="h-10 w-full gap-2 sm:h-9"
          onClick={() => void handleTranslateDraft()}
          disabled={disabled || isTranslating || isAudio || !value.trim()}
        >
          {isTranslating ? (
            <Loader2 className="h-3.5 w-3.5 animate-spin motion-reduce:animate-none" />
          ) : (
            <Languages className="h-3.5 w-3.5" />
          )}
          {isTranslating ? t("chats.translating") : t("chats.translateDraft")}
        </Button>
      )}

      {translationError && (
        <p className="text-[11px] text-destructive" role="status">
          {translationError}
        </p>
      )}
    </div>
  )

  /**
   * Menú "Más" de la fila del composer (V5.23): lo que se usa poco sale de la
   * primera vista. La plantilla de WhatsApp Business ("enviar WP BSS") la
   * reemplaza el flujo fuera de las 24 h, así que vive acá.
   */
  const moreItems: ComposerMoreItem[] = [
    ...(canOpenTemplates ? [{
      key: "template",
      label: t("chats.templatesBusiness"),
      Icon: FileText,
      disabled,
      onClick: () => setIsTemplateDialogOpen(true),
    }] : []),
    ...(canSendFlows ? [{
      key: "flow",
      label: t("chats.flows.send"),
      Icon: ClipboardList,
      disabled,
      title: windowStatus === "closed" ? t("chats.flows.windowClosed") : undefined,
      onClick: () => setIsFlowDialogOpen(true),
    }] : []),
    ...(canSendCatalog ? [{
      key: "catalog",
      label: t("chats.catalog.send"),
      Icon: ShoppingCart,
      disabled: windowBlocked || isSendingCatalog,
      title: windowStatus === "closed" ? t("chats.catalog.windowClosed") : undefined,
      onClick: () => void handleSendCatalog(),
    }] : []),
    ...(supportsContactSharing && onShareContacts ? [{
      key: "contacts",
      label: t("chats.shareContacts"),
      Icon: UserRound,
      disabled: windowBlocked,
      onClick: () => setIsContactShareOpen(true),
    }] : []),
  ]

  /** Acciones de la hoja inferior, en grilla. Sólo móvil. */
  const composerActions = [
    {
      key: "attach",
      label: t("chats.attachFile"),
      Icon: Paperclip,
      tone: "bg-primary/10 text-primary",
      disabled: composerDisabled,
      onClick: () => {
        setIsActionsOpen(false)
        fileInputRef.current?.click()
      },
    },
    ...(canOpenTemplates
      ? [{
          key: "template",
          label: t("chats.templates"),
          Icon: FileText,
          tone: "bg-muted text-foreground",
          disabled: disabled,
          onClick: () => {
            setIsActionsOpen(false)
            setIsTemplateDialogOpen(true)
          },
        }]
      : []),
    ...(supportsContactSharing && onShareContacts ? [{
      key: "contacts",
      label: "Compartir contactos",
      Icon: UserRound,
      tone: "bg-primary/10 text-primary",
      disabled: composerDisabled,
      onClick: () => { setIsActionsOpen(false); setIsContactShareOpen(true) },
    }] : []),
    ...(canSendFlows ? [{
      key: "flow",
      label: t("chats.flows.send"),
      Icon: ClipboardList,
      tone: "bg-primary/10 text-primary",
      disabled,
      onClick: () => { setIsActionsOpen(false); setIsFlowDialogOpen(true) },
    }] : []),
    ...(canSendCatalog ? [{
      key: "catalog",
      label: t("chats.catalog.send"),
      Icon: ShoppingCart,
      tone: "bg-primary/10 text-primary",
      disabled: windowBlocked || isSendingCatalog,
      onClick: () => { setIsActionsOpen(false); void handleSendCatalog() },
    }] : []),
    {
      key: "emoji",
      label: t("chats.emojiPickerTitle"),
      Icon: Smile,
      tone: "bg-muted text-foreground",
      disabled: emojiPickerDisabled,
      onClick: () => {
        setIsActionsOpen(false)
        setIsEmojiSheetOpen(true)
      },
    },
    {
      key: "translate",
      label: t("chats.translateAction"),
      Icon: Languages,
      tone: translatedLanguage ? "bg-primary/10 text-primary" : "bg-muted text-foreground",
      disabled: composerDisabled,
      onClick: () => {
        setIsActionsOpen(false)
        setIsTranslationSheetOpen(true)
      },
    },
    ...(onSchedule ? [{
      key: "schedule",
      label: t("chats.scheduleAction"),
      Icon: CalendarClock,
      tone: "bg-muted text-foreground",
      disabled: !canSchedule,
      onClick: () => {
        setIsActionsOpen(false)
        setIsScheduleSheetOpen(true)
      },
    }] : []),
    ...(onRequestAiDraft ? [{
      key: "ai-draft",
      label: t("chats.aiDraftGenerate"),
      Icon: Sparkles,
      tone: "bg-ai/10 text-ai",
      disabled: composerDisabled,
      onClick: () => {
        setIsActionsOpen(false)
        if (aiDraft?.status === "pending") onCancelAiDraft?.()
        else if (aiDraft?.content) onUseAiDraft?.()
        else onRequestAiDraft()
      },
    }] : []),
  ]

  return (
    <div className="border-t border-border bg-card sticky bottom-0 md:relative">
      {isContactBlocked ? (
        <ContactBlockedBanner />
      ) : outsideWindow && windowStatus === "closed" ? (
        <OutsideWindowNotice
          status={outsideWindow}
          selectedTemplateId={outsideTemplateId}
          onSelectTemplate={onOutsideTemplateChange}
          onRequestGreeting={onRequestGreeting}
          onOpenTemplates={canOpenTemplates ? () => setIsTemplateDialogOpen(true) : undefined}
        />
      ) : channelType != null && (windowStatus === "closed" || windowStatus === "human_agent") && (
        <MessagingWindowBanner
          status={windowStatus}
          channelType={channelType}
          humanAgentExpiresAt={humanAgentExpiresAt ?? null}
          onOpenTemplates={canOpenTemplates ? () => setIsTemplateDialogOpen(true) : undefined}
        />
      )}
      {/* Edit mode banner */}
      {isEditing && (
        <div className="px-4 pt-3 flex items-center gap-2 text-sm text-muted-foreground">
          <Pencil className="h-4 w-4 shrink-0" />
          <span className="truncate flex-1">
            {t("chats.editingMessage")}: {editingMessage.content}
          </span>
          <button
            onClick={onCancelEdit}
            className="shrink-0 hover:text-foreground transition-colors"
            aria-label={t("chats.cancelEditing")}
          >
            <X className="w-4 h-4" aria-hidden="true" />
          </button>
        </div>
      )}

      {replyingTo && !isEditing && (
        <div className="px-4 pt-3 flex items-start gap-2">
          <Reply className="mt-1 h-4 w-4 shrink-0 text-muted-foreground" aria-hidden="true" />
          <QuotedMessage quoted={toReplyPreview(replyingTo)} contactName={contactName} channelType={channelType} className="flex-1 min-w-0" />
          <button
            onClick={onCancelReply}
            className="mt-1 shrink-0 text-muted-foreground hover:text-foreground transition-colors"
            aria-label={t("chats.cancelReply")}
          >
            <X className="w-4 h-4" aria-hidden="true" />
          </button>
        </div>
      )}

      {mediaPreview && !isEditing && (
        <div className="px-4 pt-3 flex items-end gap-2">
          <div className="relative inline-block">
            {isImage ? (
              <Image
                src={mediaPreview}
                alt="Preview"
                width={120}
                height={120}
                className="rounded-lg object-cover max-h-[120px] w-auto"
              />
            ) : isVideo ? (
              <video
                src={mediaPreview}
                controls
                preload="metadata"
                className="max-h-[160px] max-w-[260px] rounded-lg bg-black"
                aria-label={selectedMedia?.name}
              />
            ) : isDocument ? (
              <div className="flex min-w-[220px] max-w-[320px] items-center gap-2 rounded-lg border border-border bg-background p-2.5">
                <FileText className="h-8 w-8 shrink-0 text-muted-foreground" aria-hidden="true" />
                <span className="min-w-0">
                  <span className="block truncate text-sm font-medium" title={selectedMedia?.name}>{selectedMedia?.name}</span>
                  <span className="block text-xs text-muted-foreground">{formatFileSize(selectedMedia?.size)}</span>
                </span>
              </div>
            ) : (
              <div className="min-w-[240px] max-w-[320px] rounded-lg border border-border bg-background p-3">
                <AudioPlayer src={mediaPreview} filename={selectedMedia?.name} />
              </div>
            )}
            <button
              onClick={() => setSelectedMedia(null)}
              className="absolute -top-2 -right-2 bg-destructive text-destructive-foreground rounded-full p-0.5 hover:opacity-80"
              aria-label={t("chats.removeAttachment")}
            >
              <X className="w-3 h-3" aria-hidden="true" />
            </button>
          </div>
        </div>
      )}
      {/* Estado de traducción fuera del popover: el chip resume qué pasó cuando
          el panel ya se cerró. Con el popover abierto no se duplica. */}
      {!isEditing && !isTranslationOpen && (translatedLanguage || translationError) && (
        <div
          className="flex items-center gap-2 px-4 pt-2 text-[11px] text-muted-foreground"
          aria-live="polite"
        >
          {translationError ? (
            <span className="truncate text-destructive" role="status">
              {translationError}
            </span>
          ) : (
            <>
              <span className="inline-flex items-center gap-1.5 rounded-full bg-muted px-2 py-0.5 font-medium">
                <Languages className="h-3 w-3 shrink-0" />
                {t(`chats.language.${translatedLanguage}`)}
              </span>
              {originalDraft !== null && (
                <button
                  type="button"
                  onClick={restoreOriginalDraft}
                  disabled={disabled || isTranslating}
                  className="shrink-0 underline underline-offset-2 transition-colors hover:text-foreground disabled:opacity-50"
                >
                  {t("chats.restoreOriginal")}
                </button>
              )}
            </>
          )}
        </div>
      )}
      <div className="px-3 py-2.5 sm:p-4">
        {!isEditing && !isVoiceComposerActive && (
          <ComposerExtrasBar
            noteMode={noteMode}
            onToggleNote={() => {
              setNoteMode((current) => !current)
              requestAnimationFrame(() => inputRef.current?.focus())
            }}
            canNote={!!onCreateNote}
            notes={notes}
            onSendSticker={onSendSticker}
            onSendGif={onSendGif}
            mediaDisabled={windowBlocked || noteMode || !!selectedMedia}
            onEmojiSelect={handleEmojiSelect}
            emojiDisabled={(noteMode ? disabled : emojiPickerDisabled)}
            moreItems={noteMode ? [] : moreItems}
          />
        )}
        <div className="flex items-end gap-1 sm:gap-2">
          {!isEditing && !isVoiceComposerActive && (
            <>
              <input
                ref={fileInputRef}
                type="file"
                accept={attachmentAccept(channelType)}
                className="hidden"
                onChange={handleFileSelect}
              />
              {/* En móvil las acciones secundarias suben desde el borde inferior,
                  al alcance del pulgar. Con cinco botones inline al textarea le
                  quedaban 150px de 366. */}
              <Sheet open={isActionsOpen} onOpenChange={setIsActionsOpen}>
                <SheetTrigger asChild>
                  <Button
                    variant="ghost"
                    size="sm"
                    className="h-10 w-10 shrink-0 p-0 sm:hidden"
                    disabled={disabled}
                    aria-label={t("chats.moreActions")}
                  >
                    <Plus className="w-4 h-4" />
                  </Button>
                </SheetTrigger>
                <SheetContent side="bottom" className="gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)]">
                  <SheetHeader className="pb-2">
                    <SheetTitle className="text-base">{t("chats.moreActions")}</SheetTitle>
                  </SheetHeader>
                  <div className="grid grid-cols-4 gap-2 px-4 pb-6">
                    {composerActions.map((action) => (
                      <button
                        key={action.key}
                        type="button"
                        disabled={action.disabled}
                        onClick={action.onClick}
                        className="flex flex-col items-center gap-1.5 rounded-lg py-2 transition-colors hover:bg-accent disabled:pointer-events-none disabled:opacity-40 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                      >
                        <span className={`flex h-12 w-12 items-center justify-center rounded-full ${action.tone}`}>
                          <action.Icon className="h-5 w-5" />
                        </span>
                        <span className="text-[11px] leading-tight text-muted-foreground">
                          {action.label}
                        </span>
                      </button>
                    ))}
                  </div>
                </SheetContent>
              </Sheet>

              {/* Hoja de emojis: en móvil sube desde abajo, en escritorio es popover. */}
              <Sheet open={isEmojiSheetOpen} onOpenChange={setIsEmojiSheetOpen}>
                <SheetContent side="bottom" className="gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)]">
                  <SheetHeader className="pb-2">
                    <SheetTitle className="text-base">{t("chats.emojiPickerTitle")}</SheetTitle>
                  </SheetHeader>
                  <div className="px-4 pb-6">
                    <EmojiPicker size="touch" onSelect={handleEmojiSelect} />
                  </div>
                </SheetContent>
              </Sheet>

              {onSchedule && (
                <Sheet open={isScheduleSheetOpen} onOpenChange={setIsScheduleSheetOpen}>
                  <SheetContent side="bottom" className="gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)]">
                    <SheetHeader className="pb-2">
                      <SheetTitle className="text-base">{t("chats.scheduleMessage")}</SheetTitle>
                    </SheetHeader>
                    <div className="px-4 pb-6">
                      <ScheduleMessagePicker windowExpiresAt={windowExpiresAt} onConfirm={handleSchedule} />
                    </div>
                  </SheetContent>
                </Sheet>
              )}

              {/* Hoja del traductor en móvil. */}
              <Sheet open={isTranslationSheetOpen} onOpenChange={setIsTranslationSheetOpen}>
                <SheetContent side="bottom" className="gap-0 rounded-t-2xl pb-[env(safe-area-inset-bottom)]">
                  <SheetHeader className="pb-2">
                    <SheetTitle className="text-base">{t("chats.translateDraft")}</SheetTitle>
                  </SheetHeader>
                  <div className="px-4 pb-6">
                    {translationPanel}
                  </div>
                </SheetContent>
              </Sheet>

              <Button
                variant="ghost"
                size="sm"
                className={`hidden shrink-0 sm:h-8 sm:w-auto sm:px-2.5 ${noteMode ? "" : "sm:inline-flex"}`}
                disabled={composerDisabled}
                onClick={() => fileInputRef.current?.click()}
                aria-label={t("chats.attachFile")}
              >
                <Paperclip className="w-4 h-4" />
              </Button>
              {/* Plantillas, formularios, catálogo y contactos: en el menú "Más" de la fila
                  de arriba (escritorio) y en la hoja "+" (móvil). El selector de plantillas
                  queda montado sin botón propio. */}
              {supportsTemplates && channelId && conversationId && onSendTemplate && (
                <TemplatePicker
                  channelId={channelId}
                  conversationId={conversationId}
                  onSend={onSendTemplate}
                  disabled={disabled}
                  open={isTemplateDialogOpen}
                  onOpenChange={setIsTemplateDialogOpen}
                  hideTrigger
                />
              )}
              <Popover open={isTranslationOpen} onOpenChange={setIsTranslationOpen}>
                <PopoverTrigger asChild>
                  <Button
                    variant="ghost"
                    size="sm"
                    disabled={composerDisabled}
                    aria-label={t("chats.translateDraft")}
                    title={t("chats.translateDraft")}
                    className={`h-10 w-10 shrink-0 p-0 sm:inline-flex sm:h-8 sm:w-auto sm:px-2.5 ${
                      value.trim() || translatedLanguage ? "inline-flex" : "hidden"
                    } ${translatedLanguage ? "text-primary" : ""}`}
                  >
                    {isTranslating ? (
                      <Loader2 className="w-4 h-4 animate-spin motion-reduce:animate-none" />
                    ) : (
                      <Languages className="w-4 h-4" />
                    )}
                  </Button>
                </PopoverTrigger>
                <PopoverContent align="start" className="w-64 p-3">
                  {translationPanel}
                </PopoverContent>
              </Popover>
              {!isEditing && onRequestAiDraft && (
                <Button
                  type="button"
                  variant="ghost"
                  size="sm"
                  className={`h-10 w-10 shrink-0 p-0 sm:h-8 sm:w-8 ${aiDraft?.content ? "bg-ai/10 text-ai hover:bg-ai/15 hover:text-ai" : ""}`}
                  disabled={composerDisabled}
                  onClick={() => {
                    if (aiDraft?.status === "pending") onCancelAiDraft?.()
                    else if (aiDraft?.content) onUseAiDraft?.()
                    else onRequestAiDraft()
                  }}
                  aria-label={aiDraft?.status === "pending" ? t("chats.aiDraftCancel") : aiDraft?.content ? t("chats.aiDraftUse") : t("chats.aiDraftGenerate")}
                  title={aiDraft?.status === "pending" ? t("chats.aiDraftCancel") : aiDraft?.content ? t("chats.aiDraftUse") : t("chats.aiDraftGenerate")}
                  aria-busy={aiDraft?.status === "pending"}
                >
                  {aiDraft?.status === "pending" ? <Loader2 className="h-4 w-4 animate-spin motion-reduce:animate-none" /> : <Sparkles className="h-4 w-4" />}
                </Button>
              )}
            </>
          )}
          {!isVoiceComposerActive && <div className="relative flex-1">
            <Textarea
              ref={inputRef}
              rows={1}
              placeholder={
                noteMode
                  ? t("chats.note.placeholder")
                  : isEditing
                  ? t("chats.editingMessage")
                  : isAudio
                    ? (t("chats.audioPlaceholder") || "Audio listo para enviar")
                    : (selectedMedia ? (t("chats.captionPlaceholder") || "Agregar descripción...") : resolvedPlaceholder)
              }
              aria-label={noteMode ? t("chats.note.placeholder") : undefined}
              data-note-mode={noteMode ? "" : undefined}
              className={`w-full min-h-9 max-h-32 resize-none py-2 [field-sizing:content] ${
                noteMode ? "border-amber-300 bg-amber-50 placeholder:text-amber-800/60 focus-visible:ring-amber-300/50 dark:border-amber-500/40 dark:bg-amber-500/10" : ""
              }`}
              value={value}
              onChange={handleInputChange}
              onSelect={handleInputSelect}
              onPaste={handlePaste}
              onBlur={() => requestAnimationFrame(closeHotkeyDropdown)}
              onKeyDown={handleKeyDown}
              onKeyUp={stopPropagation}
              disabled={noteMode ? disabled || isSavingNote : composerDisabled || isAudio}
            />
            {isHotkeyDropdownOpen && (
              <HotkeyAutocomplete
                hotkeys={matchingHotkeys}
                activeIndex={activeHotkeyIndex}
                onActiveIndexChange={setActiveHotkeyIndex}
                onSelect={applyHotkey}
                anchorRef={inputRef}
              />
            )}
          </div>}
          {supportsVoice && !isEditing && !selectedMedia && !noteMode && (
            <VoiceRecorder
              conversationId={conversationId}
              disabled={composerDisabled}
              canRecord={!value.trim()}
              onActiveChange={setIsVoiceComposerActive}
              onSend={(file) => onSend("", file, true)}
            />
          )}
          {onSchedule && !isEditing && !replyingTo && !isVoiceComposerActive && !noteMode && (
            <Popover open={isScheduleOpen} onOpenChange={setIsScheduleOpen}>
              <PopoverTrigger asChild>
                <Button
                  variant="ghost"
                  size="sm"
                  className="hidden shrink-0 sm:inline-flex sm:h-8 sm:w-auto sm:px-2.5"
                  disabled={!canSchedule}
                  aria-label={t("chats.scheduleMessage")}
                  title={t("chats.scheduleMessage")}
                >
                  <CalendarClock className="w-4 h-4" />
                </Button>
              </PopoverTrigger>
              <PopoverContent align="end" side="top" className="w-80 p-3">
                <p className="mb-2 text-sm font-medium">{t("chats.scheduleMessage")}</p>
                <ScheduleMessagePicker windowExpiresAt={windowExpiresAt} onConfirm={handleSchedule} />
              </PopoverContent>
            </Popover>
          )}
          {!isVoiceComposerActive && (noteMode ? (
            <Button
              size="sm"
              className="h-10 shrink-0 gap-1.5 bg-amber-500 px-3 text-white hover:bg-amber-600 sm:h-8"
              onClick={handleSend}
              disabled={disabled || !value.trim() || isSavingNote}
              aria-label={t("chats.note.save")}
            >
              {isSavingNote ? <Loader2 className="h-4 w-4 animate-spin" /> : <NotebookPen className="h-4 w-4" />}
              <span className="hidden sm:inline">{t("chats.note.save")}</span>
            </Button>
          ) : <Button
            size="sm"
            className="h-10 w-10 shrink-0 p-0 sm:h-8 sm:w-auto sm:px-3"
            onClick={handleSend}
            disabled={composerDisabled || !canSend}
            aria-label={isEditing ? t("chats.save") : t("chats.send")}
          >
            {isEditing ? <Check className="w-4 h-4" /> : <Send className="w-4 h-4" />}
          </Button>)}
        </div>
        {!isVoiceComposerActive && !isAudio && (
          <VariableButtons className="mt-1.5 sm:pl-1" onInsert={handleInsertVariable} disabled={composerDisabled} />
        )}
      </div>
      {supportsContactSharing && onShareContacts && <ContactShareDialog open={isContactShareOpen} onOpenChange={setIsContactShareOpen} onSend={onShareContacts} disabled={windowBlocked} />}
      {canSendFlows && channelId && onSendFlow && <FlowPickerDialog open={isFlowDialogOpen} onOpenChange={setIsFlowDialogOpen} channelId={channelId} onSend={onSendFlow} windowClosed={windowStatus === "closed"} disabled={disabled} />}
    </div>
  )
}
