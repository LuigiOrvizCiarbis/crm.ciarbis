"use client"

import { useCallback, useEffect, useMemo, useState, type ReactNode } from "react"
import {
  Ban,
  CalendarClock,
  ChevronDown,
  ClipboardList,
  FileText,
  Flag,
  Handshake,
  LifeBuoy,
  Loader2,
  Mail,
  Maximize2,
  MapPin,
  MessageSquareReply,
  Phone,
  Plus,
  Presentation,
  StickyNote,
  Users,
  Video,
  X,
} from "lucide-react"
import { Button } from "@/components/ui/button"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs"
import { ContactAvatar } from "@/components/contact-avatar"
import { LeadScoreBadge } from "@/components/Badges"
import { TagChips } from "@/components/tags/TagChips"
import { TagPicker } from "@/components/tags/TagPicker"
import { NewTaskModal } from "@/components/tasks/NewTaskModal"
import { ExtractDocumentDialog } from "@/components/contacts/ExtractDocumentDialog"
import { ContactOpportunitiesSection } from "@/components/contacts/ContactOpportunitiesSection"
import { ContactTypeEditor } from "@/components/contacts/ContactType"
import { AddNoteForm } from "@/components/chat/timeline/AddNoteForm"
import { ActivityForm } from "@/components/activities/ActivityForm"
import { ACTIVITY_TYPE_LABEL, type ActivityType } from "@/lib/api/activities"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { usePermission } from "@/hooks/usePermission"
import { effectivePriority, useContactPriorities } from "@/hooks/useContactPriorities"
import { useAuthStore } from "@/store/useAuthStore"
import { getContact, type Contact } from "@/lib/api/contacts"
import { setContactPriority } from "@/lib/api/contact-priorities"
import { getContactTimeline, type TimelineEvent } from "@/lib/api/timeline"
import type { TaskType } from "@/lib/types/task"
import type { ContactPriority } from "@/data/types"
import { cn } from "@/lib/utils"
import { ContactHistoryList } from "./ContactHistoryList"
import { ContactDangerMenu } from "./ContactDangerMenu"

export interface ContactProfileProps {
  contactId: number
  /** "drawer": panel ancho sobre el chat o la lista; "page": /contactos/[id]. */
  variant: "drawer" | "page"
  /** Chat desde el que se abrió: las tareas nuevas quedan vinculadas a ese chat. */
  conversationId?: number
  onClose?: () => void
  onOpenFullPage?: () => void
  /** El chat o la lista reflejan el bloqueo sin recargar. */
  onBlockedChange?: (contactId: number, blockedAt: string | null) => void
  onPriorityChange?: (contactId: number, priority: ContactPriority | null) => void
  onDeleted?: (contactId: number) => void
  /** Etiquetas, oportunidades u otros datos cambiaron (la lista de Contactos se actualiza). */
  onChanged?: () => void
}

/** Lo que agrega "Agregar nuevo": un registro del historial (nota/llamada) o una tarea agendada. */
type AddKind = "note" | "call" | "email" | "meeting" | "demo" | "proposal" | "visit" | "videocall" | "followup" | "support" | "file"

const TASK_KINDS: Partial<Record<AddKind, { type: TaskType; titleKey?: string }>> = {
  meeting: { type: "reunion" },
  demo: { type: "demo" },
  proposal: { type: "propuesta" },
  visit: { type: "visita" },
  videocall: { type: "reunion", titleKey: "contactProfile.add.videocallTitle" },
  followup: { type: "seguimiento", titleKey: "contactProfile.add.followupTitle" },
  support: { type: "soporte" },
}

const CUSTOM_PROFILE_KEYS = ["apellido", "puesto", "tipo", "que_busca"]

function textOf(value: unknown): string | null {
  if (value === null || value === undefined || value === "") return null
  if (Array.isArray(value)) return value.length ? value.join(", ") : null
  if (typeof value === "object") return null
  return String(value)
}

/**
 * Perfil del contacto, el mismo en el panel ancho (desde el chat o Contactos) y
 * en la página completa. Izquierda: Datos, Qué busca, Etiquetas y Notas.
 * Derecha: Línea de tiempo / Tareas con "Agregar nuevo". Bloquear y eliminar
 * viven acá solamente, en "⋯", con doble confirmación.
 */
export function ContactProfile({
  contactId,
  variant,
  conversationId,
  onClose,
  onOpenFullPage,
  onBlockedChange,
  onPriorityChange,
  onDeleted,
  onChanged,
}: ContactProfileProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const currentUserId = useAuthStore((state) => state.user?.id)
  const canUpdateContact = usePermission("contacts.update")
  const [contact, setContact] = useState<Contact | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [reloadKey, setReloadKey] = useState(0)
  const [events, setEvents] = useState<TimelineEvent[]>([])
  const [eventsLoading, setEventsLoading] = useState(true)
  const [eventsError, setEventsError] = useState<string | null>(null)
  const [tab, setTab] = useState<"timeline" | "tasks">("timeline")
  // Lo que se está registrando: una nota (texto libre) o una actividad (llamada, reunión, videollamada).
  const [composer, setComposer] = useState<"note" | ActivityType | null>(null)
  const [task, setTask] = useState<{ type: TaskType; name?: string; nonce: number } | null>(null)
  const [extractOpen, setExtractOpen] = useState(false)
  const [savingPriority, setSavingPriority] = useState(false)
  const { priorities } = useContactPriorities()

  useEffect(() => {
    let cancelled = false
    getContact(contactId)
      .then((data) => {
        if (cancelled) return
        setContact(data)
        setLoadError(null)
      })
      .catch(() => {
        if (!cancelled) setLoadError(t("contactPanel.loadError"))
      })
    return () => {
      cancelled = true
    }
  }, [contactId, reloadKey, t])

  const loadEvents = useCallback(() => {
    setEventsLoading(true)
    setEventsError(null)
    getContactTimeline(contactId)
      .then(setEvents)
      .catch((error: unknown) => {
        setEvents([])
        setEventsError(error instanceof Error ? error.message : t("chats.unknownError"))
      })
      .finally(() => setEventsLoading(false))
  }, [contactId, t])

  useEffect(() => {
    loadEvents()
  }, [loadEvents])

  const taskEvents = useMemo(() => events.filter((event) => event.type === "task"), [events])
  const latestNotes = useMemo(
    () => events.filter((event): event is Extract<TimelineEvent, { type: "note" }> => event.type === "note").slice(0, 3),
    [events],
  )

  // Memoizado: el modal vuelve a aplicar lo precargado cada vez que cambia este objeto
  // y, si no, le pisaría al operador lo que escribe cuando el perfil se refresca.
  const contactName = contact?.name ?? ""
  const taskPrefill = useMemo(() => ({
    ...(conversationId
      ? { relationType: "chat" as const, relationId: String(conversationId) }
      : { relationType: "contact" as const, relationId: String(contactId) }),
    relationLabel: contactName,
    lockRelation: true,
    ...(task ? { type: task.type } : {}),
    ...(task?.name ? { name: task.name } : {}),
    ...(currentUserId ? { assigneeId: String(currentUserId) } : {}),
  }), [conversationId, contactId, contactName, task, currentUserId])

  if (loadError && !contact) {
    return (
      <div className="flex flex-1 flex-col items-center justify-center gap-3 p-8 text-center">
        <p className="text-sm text-destructive">{loadError}</p>
        <Button size="sm" variant="outline" onClick={() => setReloadKey((key) => key + 1)}>
          {t("chats.retry")}
        </Button>
      </div>
    )
  }
  if (!contact) {
    return (
      <div role="status" aria-label={t("chats.loading")} className="flex flex-1 items-center justify-center p-8 text-muted-foreground">
        <Loader2 className="size-6 animate-spin" aria-hidden="true" />
      </div>
    )
  }

  const custom = contact.custom_data ?? {}
  const nameParts = contact.name.trim().split(/\s+/)
  const lastName = textOf(custom.apellido) ?? (nameParts.length > 1 ? nameParts.slice(1).join(" ") : null)
  const firstName = textOf(custom.apellido) ? contact.name : nameParts[0] ?? contact.name
  const currentPriority = effectivePriority(priorities, contact.priority_id ?? null)
  const opportunities = contact.opportunities ?? []
  const lookingFor = textOf(custom.que_busca)
    ?? (opportunities.map((item) => item.product_name).filter(Boolean).join(", ") || null)
  const extraFields = Object.entries(custom).filter(([key, value]) => !CUSTOM_PROFILE_KEYS.includes(key) && key !== "tags" && textOf(value) !== null)
  const telHref = contact.phone ? `tel:${contact.phone.replace(/[^\d+]/g, "")}` : null
  const mailHref = contact.email ? `mailto:${contact.email}` : null

  const afterHistoryChange = () => {
    setComposer(null)
    loadEvents()
  }

  const handlePriority = async (rawId: string) => {
    const next = priorities.find((priority) => String(priority.id) === rawId)
    if (!next || next.id === currentPriority?.id) return
    setSavingPriority(true)
    try {
      const saved = await setContactPriority(contact.id, next.id)
      setContact((prev) => (prev ? { ...prev, priority_id: saved?.id ?? null } : prev))
      onPriorityChange?.(contact.id, saved)
      addToast({ type: "success", title: t("chats.priorityUpdated"), description: `${t("chats.priorityChangedTo")} ${next.name}` })
    } catch (error) {
      addToast({ type: "error", title: t("chats.priorityUpdateError"), description: error instanceof Error ? error.message : undefined })
    } finally {
      setSavingPriority(false)
    }
  }

  const add = (kind: AddKind) => {
    if (kind === "note" || kind === "call") {
      setTab("timeline")
      setComposer(kind)
      return
    }
    if (kind === "email") {
      if (mailHref) window.open(mailHref, "_self")
      return
    }
    if (kind === "file") {
      setExtractOpen(true)
      return
    }
    const config = TASK_KINDS[kind]
    if (!config) return
    setTask((prev) => ({
      type: config.type,
      name: config.titleKey ? t(config.titleKey, { name: contact.name }) : undefined,
      nonce: (prev?.nonce ?? 0) + 1,
    }))
  }

  // Nota, llamada, reunión y videollamada ya hechas se registran con los botones de al lado;
  // este menú queda para lo que se agenda (tareas), el mail y los archivos.
  const addItems: { kind: AddKind; icon: typeof StickyNote; label: string; disabled?: boolean }[] = [
    { kind: "email", icon: Mail, label: t("contactProfile.add.email"), disabled: !mailHref },
    { kind: "meeting", icon: CalendarClock, label: t("contactProfile.add.meeting") },
    { kind: "demo", icon: Presentation, label: t("contactProfile.add.demo") },
    { kind: "proposal", icon: Handshake, label: t("contactProfile.add.proposal") },
    { kind: "visit", icon: MapPin, label: t("contactProfile.add.visit") },
    { kind: "videocall", icon: Video, label: t("contactProfile.add.videocall") },
    { kind: "followup", icon: MessageSquareReply, label: t("contactProfile.add.followup") },
    { kind: "support", icon: LifeBuoy, label: t("contactProfile.add.support") },
    { kind: "file", icon: FileText, label: t("contactProfile.add.file") },
  ]

  const addMenu = (
    <DropdownMenu modal={false}>
      <DropdownMenuTrigger asChild>
        <Button size="sm" className="h-8 gap-1.5" aria-label={t("contactProfile.add.button")}>
          <Plus className="size-4" aria-hidden="true" />
          {t("contactProfile.add.button")}
          <ChevronDown className="size-3.5 opacity-70" aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-56">
        {addItems.map(({ kind, icon: Icon, label, disabled }, index) => (
          <div key={kind}>
            {index === 1 && <DropdownMenuSeparator />}
            {kind === "file" && <DropdownMenuSeparator />}
            <DropdownMenuItem disabled={disabled} onSelect={() => add(kind)}>
              <Icon className="mr-2 size-4 text-muted-foreground" aria-hidden="true" />
              {label}
            </DropdownMenuItem>
          </div>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )

  const field = (label: string, value: ReactNode, testId?: string) => (
    <div className="grid grid-cols-[6.5rem_1fr] items-start gap-2 py-1 text-sm" data-testid={testId}>
      <dt className="text-xs leading-5 text-muted-foreground">{label}</dt>
      <dd className="min-w-0 break-words">{value ?? <span className="text-muted-foreground">—</span>}</dd>
    </div>
  )

  // Prioridad del contacto (la misma de la bandeja de chats): visible y editable desde el perfil.
  const priorityControl = (
    <span className="inline-flex items-center gap-1.5 rounded-md border border-border px-2 py-0.5">
      <Flag className="size-3.5 text-muted-foreground" aria-hidden="true" />
      <span aria-hidden="true" className="size-2 rounded-full bg-muted-foreground" style={currentPriority?.color ? { backgroundColor: currentPriority.color } : undefined} />
      <select
        aria-label={t("chats.priorityLabel")}
        value={currentPriority ? String(currentPriority.id) : ""}
        onChange={(event) => void handlePriority(event.target.value)}
        disabled={savingPriority || priorities.length === 0 || !canUpdateContact}
        className="max-w-36 bg-transparent text-sm text-foreground focus-visible:outline-none"
        data-testid="profile-priority"
      >
        {priorities.map((priority) => (
          <option key={priority.id} value={String(priority.id)}>{priority.name}</option>
        ))}
      </select>
    </span>
  )

  return (
    <div className={cn("flex min-h-0 flex-1 flex-col", variant === "page" && "rounded-xl border border-border bg-card")} data-testid="contact-profile">
      {/* Cabecera: quién es, prioridad y acciones del perfil. */}
      <header className={cn("flex items-center gap-3 border-b border-border px-5 py-3", variant === "drawer" && "pr-14")}>
        <ContactAvatar contactId={contact.id} name={contact.name} imageUrl={contact.avatar_url} className="size-11 shrink-0" fallbackClassName="text-sm font-semibold" />
        <div className="min-w-0 flex-1">
          <div className="flex min-w-0 items-center gap-2">
            <h2 className="truncate text-lg font-semibold leading-tight">{contact.name}</h2>
            {contact.blocked_at && (
              <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-destructive/10 px-2 py-0.5 text-[11px] font-medium text-destructive">
                <Ban className="size-3" aria-hidden="true" />
                {t("contactPanel.blockedBadge")}
              </span>
            )}
          </div>
          <p className="truncate text-xs text-muted-foreground tabular-nums">
            {[contact.phone, contact.email].filter(Boolean).join(" · ") || "—"}
          </p>
        </div>
        {variant === "drawer" && onOpenFullPage && (
          <Button variant="ghost" size="sm" className="h-8 gap-1.5 px-2" onClick={onOpenFullPage} title={t("contactProfile.openFullPage")} aria-label={t("contactProfile.openFullPage")}>
            <Maximize2 className="size-4" aria-hidden="true" />
            <span className="hidden lg:inline">{t("contactProfile.openFullPage")}</span>
          </Button>
        )}
        <ContactDangerMenu
          contact={contact}
          onBlockedChange={(updated) => {
            setContact((prev) => (prev ? { ...prev, blocked_at: updated.blocked_at ?? null } : prev))
            onBlockedChange?.(updated.id, updated.blocked_at ?? null)
          }}
          onDeleted={onDeleted}
        />
        {variant === "page" && onClose && (
          <Button variant="ghost" size="sm" className="size-8 p-0" onClick={onClose} aria-label={t("contactProfile.close")}>
            <X className="size-4" aria-hidden="true" />
          </Button>
        )}
      </header>

      <div className="grid min-h-0 flex-1 grid-cols-1 overflow-y-auto md:grid-cols-[minmax(260px,320px)_1fr] md:overflow-hidden">
        {/* Izquierda: Datos, Qué busca, Etiquetas, Notas. */}
        <aside className="space-y-5 border-border p-5 md:overflow-y-auto md:border-r" aria-label={t("contactProfile.sections.data")}>
          <section>
            <h3 className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{t("contactProfile.sections.data")}</h3>
            <dl>
              {field(t("chats.priorityLabel"), priorityControl)}
              {field(t("contactProfile.fields.firstName"), firstName, "profile-first-name")}
              {field(t("contactProfile.fields.lastName"), lastName)}
              {field(t("contactProfile.fields.position"), textOf(custom.puesto))}
              {field(t("contactPanel.email"), contact.email ? <a href={mailHref ?? undefined} className="hover:underline">{contact.email}</a> : null)}
              {field(t("contactPanel.phone"), contact.phone ? <a href={telHref ?? undefined} className="tabular-nums hover:underline">{contact.phone}</a> : null)}
              {field(t("contactProfile.fields.type"), textOf(custom.tipo))}
              {field(t("contactProfile.fields.seller"), contact.assigned_user?.name ?? null)}
              {field(t("contactPanel.source"), contact.source ? contact.source.charAt(0).toUpperCase() + contact.source.slice(1) : null)}
              {field(t("contactProfile.fields.score"), contact.lead_score ? <LeadScoreBadge score={contact.lead_score} title={`${t("chats.leadScore")}: ${contact.lead_score}/100`} /> : null)}
              {extraFields.map(([key, value]) => (
                <div key={key}>{field(key.replace(/[_-]+/g, " ").replace(/^\w/, (c) => c.toUpperCase()), textOf(value))}</div>
              ))}
            </dl>
            <div className="mt-3">
              <ContactTypeEditor
                key={`type-${contact.id}`}
                contactId={contact.id}
                value={contact}
                onSaved={(fields) => {
                  setContact((prev) => (prev ? { ...prev, ...fields } : prev))
                  onChanged?.()
                }}
              />
            </div>
            <div className="mt-3">
              <ContactOpportunitiesSection
                contact={{ id: contact.id, name: contact.name, conversations: contact.conversations?.map((item) => ({ id: item.id })) }}
                opportunities={opportunities}
                onChange={(update) => setContact((prev) => (prev ? { ...prev, opportunities: update(prev.opportunities ?? []) } : prev))}
                onSaved={() => {
                  loadEvents()
                  // Ganar, reabrir o borrar una oportunidad puede cambiar el tipo de contacto en el backend.
                  setReloadKey((key) => key + 1)
                  onChanged?.()
                }}
              />
            </div>
          </section>

          <section>
            <h3 className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{t("contactProfile.sections.lookingFor")}</h3>
            <p className={cn("text-sm", !lookingFor && "text-muted-foreground")} data-testid="profile-looking-for">
              {lookingFor ?? t("contactProfile.lookingForEmpty")}
            </p>
          </section>

          <section>
            <div className="mb-1 flex items-center justify-between">
              <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{t("contactPanel.tags")}</h3>
              <TagPicker
                target="contact"
                targetId={contact.id}
                value={contact.tags ?? []}
                onChange={(tags) => {
                  setContact((prev) => (prev ? { ...prev, tags } : prev))
                  onChanged?.()
                }}
                buttonLabel=""
                compact
              />
            </div>
            <TagChips tags={contact.tags ?? []} emptyLabel={t("contactProfile.noTags")} />
          </section>

          <section>
            <div className="mb-1 flex items-center justify-between">
              <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{t("contactProfile.sections.notes")}</h3>
              <Button variant="ghost" size="sm" className="h-7 gap-1 px-2 text-xs" onClick={() => add("note")}>
                <Plus className="size-3.5" aria-hidden="true" />
                {t("contactProfile.add.note")}
              </Button>
            </div>
            {latestNotes.length === 0 ? (
              <p className="text-sm text-muted-foreground">{t("contactProfile.noNotes")}</p>
            ) : (
              <ul className="space-y-2">
                {latestNotes.map((note) => (
                  <li key={note.id} className="rounded-md bg-muted/50 px-2.5 py-1.5 text-sm">
                    <p className="line-clamp-3 whitespace-pre-line break-words">{note.body}</p>
                    <p className="mt-0.5 text-[11px] text-muted-foreground tabular-nums">
                      {new Date(note.occurredAt).toLocaleString("es-AR", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" })}
                      {note.author ? ` · ${note.author}` : ""}
                    </p>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </aside>

        {/* Derecha: historial y tareas. */}
        <section className="flex min-h-[420px] min-w-0 flex-col md:min-h-0" aria-label={t("contactProfile.sections.activity")}>
          <Tabs value={tab} onValueChange={(value) => setTab(value as "timeline" | "tasks")} className="flex min-h-0 flex-1 flex-col gap-0">
            <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-2">
              <TabsList>
                <TabsTrigger value="timeline">{t("contactProfile.tabs.timeline")}</TabsTrigger>
                <TabsTrigger value="tasks">
                  {t("contactProfile.tabs.tasks")}
                  {taskEvents.length > 0 && <span className="ml-1 tabular-nums text-muted-foreground">{taskEvents.length}</span>}
                </TabsTrigger>
              </TabsList>
              {addMenu}
            </div>

            {/* Registrar lo que ya pasó: cada tipo por separado (las notas siguen siendo texto libre). */}
            <div className="flex flex-wrap gap-1.5 border-b border-border px-4 py-2" role="group" aria-label="Registrar">
              {([
                ["note", StickyNote, t("contactProfile.add.note")],
                ["call", Phone, ACTIVITY_TYPE_LABEL.call],
                ["meeting", Users, ACTIVITY_TYPE_LABEL.meeting],
                ["videocall", Video, ACTIVITY_TYPE_LABEL.videocall],
              ] as const).map(([kind, Icon, label]) => (
                <Button
                  key={kind}
                  variant={composer === kind ? "secondary" : "outline"}
                  size="sm"
                  className="h-8 gap-1.5 px-2.5 text-xs"
                  aria-pressed={composer === kind}
                  data-testid={`profile-register-${kind}`}
                  onClick={() => {
                    setTab("timeline")
                    setComposer(composer === kind ? null : kind)
                  }}
                >
                  <Plus className="size-3.5" aria-hidden="true" />
                  <Icon className="size-3.5" aria-hidden="true" />
                  {label}
                </Button>
              ))}
            </div>

            {composer && (
              <div className="border-b border-border bg-muted/30 px-4 py-3" data-testid={`profile-composer-${composer}`}>
                <div className="mb-2 flex items-center justify-between">
                  <p className="text-sm font-medium">
                    {composer === "note" ? t("contactProfile.add.noteTitle") : `Registrar ${ACTIVITY_TYPE_LABEL[composer].toLowerCase()}`}
                  </p>
                  <div className="flex items-center gap-1">
                    {composer === "call" && telHref && (
                      <Button asChild variant="outline" size="sm" className="h-7 gap-1 px-2 text-xs">
                        <a href={telHref}>
                          <Phone className="size-3.5" aria-hidden="true" />
                          {t("contactPanel.call")}
                        </a>
                      </Button>
                    )}
                    <Button variant="ghost" size="sm" className="size-7 p-0" onClick={() => setComposer(null)} aria-label={t("common.cancel")}>
                      <X className="size-4" aria-hidden="true" />
                    </Button>
                  </div>
                </div>
                {composer === "note" ? (
                  <AddNoteForm
                    contactId={contact.id}
                    autoFocus
                    placeholder={t("contactProfile.add.notePlaceholder")}
                    submitLabel={t("contactProfile.add.noteSave")}
                    onCreated={afterHistoryChange}
                  />
                ) : (
                  // Sin oportunidad explícita: el back la ata a la única abierta del contacto, si hay una.
                  <ActivityForm
                    key={composer}
                    type={composer}
                    contactId={contact.id}
                    conversationId={conversationId ?? null}
                    onCreated={afterHistoryChange}
                  />
                )}
              </div>
            )}

            <TabsContent value="timeline" className="m-0 min-h-0 flex-1 overflow-y-auto">
              <ContactHistoryList
                events={events}
                isLoading={eventsLoading}
                error={eventsError}
                emptyText={t("timeline.empty")}
                contactName={contact.name}
                onRetry={loadEvents}
              />
            </TabsContent>
            <TabsContent value="tasks" className="m-0 min-h-0 flex-1 overflow-y-auto">
              <div className="flex justify-end gap-2 px-4 pt-3">
                <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => setTask((prev) => ({ type: "seguimiento", nonce: (prev?.nonce ?? 0) + 1 }))}>
                  <ClipboardList className="size-4" aria-hidden="true" />
                  {t("chats.createTask")}
                </Button>
              </div>
              <ContactHistoryList
                events={taskEvents}
                isLoading={eventsLoading}
                error={eventsError}
                emptyText={t("timeline.noTasks")}
                contactName={contact.name}
                onRetry={loadEvents}
              />
            </TabsContent>
          </Tabs>
        </section>
      </div>

      {task && (
        <NewTaskModal
          key={task.nonce}
          open
          onOpenChange={(open) => {
            if (!open) setTask(null)
          }}
          onCreateTask={() => loadEvents()}
          prefilledData={taskPrefill}
        />
      )}

      {extractOpen && (
        <ExtractDocumentDialog
          open
          onOpenChange={(open) => {
            if (!open) setExtractOpen(false)
          }}
          contactId={contact.id}
          currentCustomData={custom}
          onConfirmed={(customData) => {
            setContact((prev) => (prev ? { ...prev, custom_data: customData } : prev))
            onChanged?.()
          }}
        />
      )}
    </div>
  )
}
