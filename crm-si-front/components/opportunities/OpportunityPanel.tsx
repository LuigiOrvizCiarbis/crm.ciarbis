"use client"

import { useCallback, useEffect, useMemo, useState } from "react"
import { CalendarClock, Check, Loader2, MessageSquare, Phone, StickyNote } from "lucide-react"
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet"
import { Button } from "@/components/ui/button"
import { Textarea } from "@/components/ui/textarea"
import { ContactAvatar } from "@/components/contact-avatar"
import { AddNoteForm } from "@/components/chat/timeline/AddNoteForm"
import { TimelineEvent } from "@/components/chat/timeline/TimelineEvent"
import { NewTaskModal } from "@/components/tasks/NewTaskModal"
import { SaleAmountFields, editableOpportunityTitle } from "@/components/opportunities/SaleAmountFields"
import { createNote } from "@/lib/api/notes"
import { getContactTimeline, type TimelineEvent as TimelineEventData } from "@/lib/api/timeline"
import { formatCurrency, resolveCurrency, type CurrencyCode } from "@/lib/currency"
import { useAuthStore } from "@/store/useAuthStore"
import { cn } from "@/lib/utils"

/** Lo que el panel necesita de una oportunidad del tablero. */
export interface PanelOpportunity {
  id: number
  title: string
  status: "open" | "won" | "lost" | "archived"
  value?: string | number | null
  currency?: CurrencyCode | null
  pipeline_stage_id: number | null
  conversation_id?: number | string | null
  conversation?: { id: number } | null
  contact: { id: number | string; name: string; phone: string | null; email?: string | null; avatar_url?: string | null }
}

export interface PanelStage {
  id: number
  title: string
  color: string
}

type Composer = "note" | "call" | null

/**
 * Resultado de una llamada. Las notas no tienen columna de resultado: va al
 * principio del texto de la llamada ("No atendió — ..."), que es lo que se ve en el historial.
 */
const CALL_RESULTS = ["Atendió", "No atendió", "Volver a llamar", "Número equivocado"] as const

const STATUS_LABEL: Record<PanelOpportunity["status"], string> = {
  open: "Abierta",
  won: "Ganada",
  lost: "Perdida",
  archived: "Archivada",
}

function dayLabel(iso: string): string {
  return new Date(iso).toLocaleDateString("es-AR", { weekday: "long", day: "numeric", month: "long" })
}

/**
 * Panel de la oportunidad, sin salir del Embudo: a la derecha en desktop y como
 * hoja de abajo en el celular. Acciones rápidas (nota, llamada, tarea, valor, etapa,
 * chat) e historial del contacto: notas, llamadas, tareas y cambios de etapa.
 */
export function OpportunityPanel({
  opportunity,
  stages,
  isMobile,
  resolveStageColor,
  onClose,
  onMoveStage,
  onSaveValue,
  onOpenChat,
}: {
  opportunity: PanelOpportunity | null
  stages: PanelStage[]
  isMobile: boolean
  resolveStageColor: (color: string) => string
  onClose: () => void
  onMoveStage: (opportunityId: number, stageId: number) => Promise<void>
  /** Ausente sin permiso para editar la oportunidad. */
  onSaveValue?: (value: number | null, currency: CurrencyCode, title: string) => Promise<boolean>
  onOpenChat: (conversationId: number) => void
}) {
  const currentUser = useAuthStore((state) => state.user)
  const [events, setEvents] = useState<TimelineEventData[]>([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [composer, setComposer] = useState<Composer>(null)
  const [taskOpen, setTaskOpen] = useState(false)

  const contactId = opportunity ? Number(opportunity.contact.id) : null
  const conversationId = opportunity ? Number(opportunity.conversation?.id ?? opportunity.conversation_id) || null : null

  const loadHistory = useCallback(() => {
    if (!contactId) return
    setLoading(true)
    setError(null)
    getContactTimeline(contactId, ["note", "task", "stage"])
      .then(setEvents)
      .catch((reason: unknown) => {
        setEvents([])
        setError(reason instanceof Error ? reason.message : "No se pudo cargar el historial")
      })
      .finally(() => setLoading(false))
  }, [contactId])

  useEffect(() => {
    setComposer(null)
    if (contactId) loadHistory()
  }, [contactId, loadHistory])

  const grouped = useMemo(() => {
    const map = new Map<string, TimelineEventData[]>()
    for (const event of events) {
      const key = dayLabel(event.occurredAt)
      map.set(key, [...(map.get(key) ?? []), event])
    }
    return Array.from(map.entries())
  }, [events])

  const afterSave = () => {
    setComposer(null)
    loadHistory()
  }

  return (
    <Sheet open={opportunity !== null} onOpenChange={(open) => { if (!open) onClose() }}>
      <SheetContent
        side={isMobile ? "bottom" : "right"}
        className={cn(
          "flex flex-col gap-0 p-0",
          isMobile ? "max-h-[92dvh] rounded-t-2xl pb-[env(safe-area-inset-bottom)]" : "w-full sm:max-w-md",
        )}
        data-testid="opportunity-panel"
      >
        {opportunity && (
          <>
            <SheetHeader className="border-b border-border px-4 py-3 pr-12">
              <div className="flex items-center gap-3">
                <ContactAvatar
                  contactId={opportunity.contact.id}
                  name={opportunity.contact.name}
                  imageUrl={opportunity.contact.avatar_url}
                  className="size-10 shrink-0"
                  fallbackClassName="text-xs font-semibold"
                />
                <div className="min-w-0 flex-1 text-left">
                  <SheetTitle className="truncate text-base">{opportunity.contact.name}</SheetTitle>
                  <SheetDescription className="truncate text-xs">
                    {opportunity.title} · {STATUS_LABEL[opportunity.status]}
                    {opportunity.value ? ` · ${formatCurrency(Number(opportunity.value), resolveCurrency(opportunity.currency))}` : ""}
                  </SheetDescription>
                </div>
              </div>
            </SheetHeader>

            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
              {/* Acciones rápidas: lo que un vendedor registra sin ir al chat. */}
              <div className="grid grid-cols-4 gap-1.5 border-b border-border px-4 py-3">
                <QuickAction icon={StickyNote} label="Nota" active={composer === "note"} onClick={() => setComposer(composer === "note" ? null : "note")} />
                <QuickAction icon={Phone} label="Llamada" active={composer === "call"} onClick={() => setComposer(composer === "call" ? null : "call")} />
                <QuickAction icon={CalendarClock} label="Tarea" onClick={() => setTaskOpen(true)} />
                <QuickAction
                  icon={MessageSquare}
                  label={conversationId ? "Chat" : "Sin chat"}
                  disabled={!conversationId}
                  onClick={() => conversationId && onOpenChat(conversationId)}
                />
              </div>

              {composer === "note" && contactId && (
                <div className="border-b border-border px-4 py-3">
                  <AddNoteForm contactId={contactId} conversationId={conversationId ?? undefined} onCreated={afterSave} autoFocus />
                </div>
              )}
              {composer === "call" && contactId && (
                <div className="border-b border-border px-4 py-3">
                  <CallForm contactId={contactId} conversationId={conversationId} onCreated={afterSave} />
                </div>
              )}

              <section className="space-y-2 border-b border-border px-4 py-3" aria-labelledby="opportunity-panel-stage">
                <h3 id="opportunity-panel-stage" className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Etapa</h3>
                <div className="flex flex-wrap gap-1.5">
                  {stages.map((stage) => {
                    const current = stage.id === opportunity.pipeline_stage_id
                    return (
                      <button
                        key={stage.id}
                        type="button"
                        aria-pressed={current}
                        disabled={current}
                        onClick={() => void onMoveStage(opportunity.id, stage.id)}
                        className={cn(
                          "inline-flex h-8 items-center gap-1.5 rounded-full border px-3 text-xs transition-colors",
                          current ? "border-primary bg-primary/10 font-medium text-foreground" : "hover:bg-muted",
                        )}
                      >
                        <span className="size-2 rounded-full" style={{ backgroundColor: resolveStageColor(stage.color) }} aria-hidden="true" />
                        {stage.title}
                        {current && <Check className="size-3.5" aria-hidden="true" />}
                      </button>
                    )
                  })}
                </div>
              </section>

              {onSaveValue && (
                <section className="border-b border-border px-4 py-3" aria-label="Valor de la oportunidad">
                  <ValueEditor key={opportunity.id} opportunity={opportunity} onSave={onSaveValue} />
                </section>
              )}

              <section className="px-4 py-3" aria-labelledby="opportunity-panel-history">
                <h3 id="opportunity-panel-history" className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                  Historial del contacto
                </h3>
                {loading ? (
                  <div className="flex justify-center py-8 text-muted-foreground"><Loader2 className="size-5 animate-spin" /></div>
                ) : error ? (
                  <p className="py-6 text-center text-sm text-destructive">{error}</p>
                ) : grouped.length === 0 ? (
                  <p className="py-6 text-center text-sm text-muted-foreground">Todavía no hay notas, llamadas, tareas ni cambios de etapa.</p>
                ) : (
                  <div className="space-y-5">
                    {grouped.map(([day, dayEvents]) => (
                      <div key={day} className="space-y-3">
                        <p className="text-xs font-medium capitalize text-muted-foreground">{day}</p>
                        {dayEvents.map((event) => <TimelineEvent key={event.id} event={event} />)}
                      </div>
                    ))}
                  </div>
                )}
              </section>
            </div>

            <NewTaskModal
              open={taskOpen}
              onOpenChange={setTaskOpen}
              onCreateTask={loadHistory}
              prefilledData={{
                type: "seguimiento",
                name: `Seguimiento a ${opportunity.contact.name}`,
                relationType: "pipeline",
                relationId: String(opportunity.id),
                relationLabel: opportunity.title || opportunity.contact.name,
                lockRelation: true,
                ...(currentUser ? { assigneeId: String(currentUser.id) } : {}),
              }}
            />
          </>
        )}
      </SheetContent>
    </Sheet>
  )
}

function QuickAction({
  icon: Icon,
  label,
  active,
  disabled,
  onClick,
}: {
  icon: typeof Phone
  label: string
  active?: boolean
  disabled?: boolean
  onClick: () => void
}) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={disabled}
      aria-pressed={active}
      className={cn(
        "flex min-h-14 flex-col items-center justify-center gap-1 rounded-lg border text-xs transition-colors disabled:opacity-50",
        active ? "border-primary bg-primary/10 text-foreground" : "border-border hover:bg-muted",
      )}
    >
      <Icon className="size-4" aria-hidden="true" />
      {label}
    </button>
  )
}

/** Llamada registrada: resultado + comentario, guardada como nota de tipo "call". */
function CallForm({ contactId, conversationId, onCreated }: { contactId: number; conversationId: number | null; onCreated: () => void }) {
  const [result, setResult] = useState<(typeof CALL_RESULTS)[number]>("Atendió")
  const [comment, setComment] = useState("")
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const save = async () => {
    setSaving(true)
    setError(null)
    try {
      const trimmed = comment.trim()
      await createNote({
        body: trimmed ? `${result} — ${trimmed}` : result,
        contact_id: contactId,
        conversation_id: conversationId,
        kind: "call",
      })
      onCreated()
    } catch {
      setError("No se pudo registrar la llamada")
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="space-y-2">
      <div role="radiogroup" aria-label="Resultado de la llamada" className="flex flex-wrap gap-1.5">
        {CALL_RESULTS.map((option) => (
          <button
            key={option}
            type="button"
            role="radio"
            aria-checked={result === option}
            onClick={() => setResult(option)}
            className={cn(
              "h-8 rounded-full border px-3 text-xs transition-colors",
              result === option ? "border-primary bg-primary text-primary-foreground" : "hover:bg-muted",
            )}
          >
            {option}
          </button>
        ))}
      </div>
      <Textarea
        value={comment}
        onChange={(event) => setComment(event.target.value)}
        placeholder="Comentario: qué hablaron, próximo paso…"
        aria-label="Comentario de la llamada"
        rows={3}
        maxLength={4900}
        disabled={saving}
      />
      {error && <p className="text-xs text-destructive">{error}</p>}
      <div className="flex justify-end">
        <Button size="sm" onClick={() => void save()} disabled={saving}>
          {saving && <Loader2 className="mr-2 size-4 animate-spin" />}
          Registrar llamada
        </Button>
      </div>
    </div>
  )
}

function ValueEditor({
  opportunity,
  onSave,
}: {
  opportunity: PanelOpportunity
  onSave: (value: number | null, currency: CurrencyCode, title: string) => Promise<boolean>
}) {
  const [title, setTitle] = useState(editableOpportunityTitle(opportunity.title))
  const [amount, setAmount] = useState<number | null>(opportunity.value ? Number(opportunity.value) : null)
  const [currency, setCurrency] = useState<CurrencyCode>(resolveCurrency(opportunity.currency))
  const [saving, setSaving] = useState(false)

  return (
    <form
      className="space-y-3"
      onSubmit={async (event) => {
        event.preventDefault()
        setSaving(true)
        await onSave(amount, currency, title)
        setSaving(false)
      }}
    >
      <SaleAmountFields
        title={title}
        onTitleChange={setTitle}
        amount={amount}
        onAmountChange={setAmount}
        currency={currency}
        onCurrencyChange={setCurrency}
        disabled={saving}
      />
      <div className="flex justify-end">
        <Button type="submit" size="sm" variant="outline" disabled={saving}>
          {saving && <Loader2 className="mr-2 size-4 animate-spin" />}
          Guardar valor
        </Button>
      </div>
    </form>
  )
}
