"use client"

import { useCallback, useEffect, useRef, useState, type KeyboardEvent } from "react"
import { useRouter } from "next/navigation"
import { formatDistanceToNow } from "date-fns"
import { enUS, es } from "date-fns/locale"
import { Check, Loader2, MessageSquare, Sparkles, X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Skeleton } from "@/components/ui/skeleton"
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from "@/components/ui/sheet"
import { ContactAvatar } from "@/components/contact-avatar"
import { useTenantEvent } from "@/hooks/useTenantEvent"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { getPendingSuggestions, type LeadQualificationEvent, type ReviewQueueItem } from "@/lib/api/lead-qualifier"
import { cn } from "@/lib/utils"
import { SuggestionDetails } from "./SuggestionDetails"
import { useSuggestionReview, type ReviewDecision } from "./useSuggestionReview"

interface SuggestionReviewQueueProps {
  pipelineId: number
  pipelineName: string
  /** Con la IA apagada el botón sólo aparece si quedaron sugerencias por revisar. */
  qualifierEnabled: boolean
}

const EVENT_DEBOUNCE_MS = 500

/**
 * Cambios de sugerencias del embudo. Durante un análisis inicial llegan en
 * ráfaga (uno por lead): se recarga una sola vez cuando se calman.
 */
function usePipelineSuggestionEvents(pipelineId: number, onChange: () => void): void {
  const onChangeRef = useRef(onChange)
  const timerRef = useRef<number | undefined>(undefined)

  useEffect(() => {
    onChangeRef.current = onChange
  })

  useEffect(() => () => window.clearTimeout(timerRef.current), [])

  useTenantEvent<LeadQualificationEvent>("lead-qualification.updated", (event) => {
    if (event.pipeline_id !== pipelineId) return
    window.clearTimeout(timerRef.current)
    timerRef.current = window.setTimeout(() => onChangeRef.current(), EVENT_DEBOUNCE_MS)
  })
}

/** Botón "Sugerencias de IA (n)" del tablero; abre la cola de revisión del embudo. */
export function SuggestionReviewQueue({ pipelineId, pipelineName, qualifierEnabled }: SuggestionReviewQueueProps) {
  const { t } = useTranslation()
  const [open, setOpen] = useState(false)
  const [total, setTotal] = useState(0)
  // Sólo vale la última respuesta del contador; la cola abierta también lo actualiza y lo invalida.
  const countRequestRef = useRef(0)

  const refreshCount = useCallback(() => {
    const requestId = ++countRequestRef.current
    getPendingSuggestions(pipelineId, 1)
      .then((page) => {
        if (requestId === countRequestRef.current) setTotal(page.total)
      })
      .catch(() => {})
  }, [pipelineId])

  useEffect(() => {
    refreshCount()
  }, [refreshCount])

  // Con la cola abierta, ella trae el total junto con la lista: no hace falta otro pedido.
  usePipelineSuggestionEvents(pipelineId, () => {
    if (!open) refreshCount()
  })

  const reportTotal = useCallback((count: number) => {
    countRequestRef.current++
    setTotal(count)
  }, [])

  const reportResolved = useCallback(() => {
    countRequestRef.current++
    setTotal((current) => Math.max(0, current - 1))
  }, [])

  if (!qualifierEnabled && total === 0) return null

  return (
    <Sheet open={open} onOpenChange={setOpen}>
      <SheetTrigger asChild>
        <Button
          variant="outline"
          size="sm"
          className="relative size-10 bg-transparent xl:size-9 2xl:w-auto"
          title={t("leadQualifier.queue.open")}
          aria-label={total > 0 ? t(`leadQualifier.queue.openCount_${total === 1 ? "one" : "other"}`, { count: total }) : t("leadQualifier.queue.open")}
        >
          <Sparkles className="size-4 text-ai 2xl:mr-2" aria-hidden="true" />
          <span className="hidden 2xl:inline">{t("leadQualifier.queue.open")}</span>
          {total > 0 && (
            <span aria-hidden="true" className="absolute -right-1.5 -top-1.5 flex min-w-5 items-center justify-center rounded-full bg-ai px-1 text-xs font-medium tabular-nums text-ai-foreground 2xl:static 2xl:ml-2">
              {total}
            </span>
          )}
        </Button>
      </SheetTrigger>
      {/* El foco va a la primera sugerencia cuando carga (no al botón Cerrar): así los atajos funcionan de entrada. */}
      <SheetContent side="right" className="w-full gap-0 p-0 sm:max-w-3xl" onOpenAutoFocus={(event) => event.preventDefault()}>
        {open && (
          <ReviewQueue
            pipelineId={pipelineId}
            pipelineName={pipelineName}
            onTotalLoaded={reportTotal}
            onResolved={reportResolved}
            onOpenChat={() => setOpen(false)}
          />
        )}
      </SheetContent>
    </Sheet>
  )
}

type LoadStatus = "loading" | "error" | "ready"

function ReviewQueue({ pipelineId, pipelineName, onTotalLoaded, onResolved, onOpenChat }: {
  pipelineId: number
  pipelineName: string
  onTotalLoaded: (total: number) => void
  onResolved: () => void
  onOpenChat: () => void
}) {
  const { t } = useTranslation()
  const router = useRouter()
  const canReview = usePermission("opportunities.change_stage")
  const { pendingDecision, review, dialog } = useSuggestionReview()
  const [items, setItems] = useState<ReviewQueueItem[]>([])
  const [total, setTotal] = useState(0)
  const [status, setStatus] = useState<LoadStatus>("loading")
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const itemRefs = useRef(new Map<number, HTMLButtonElement>())
  // Sólo vale la última recarga: una vieja que llega tarde pisaría lo resuelto después.
  const listRequestRef = useRef(0)
  // Las decisiones se aplican sobre la lista vigente al volver del servidor, no sobre la del clic.
  const itemsRef = useRef(items)
  useEffect(() => {
    itemsRef.current = items
  })

  // Recargar no vuelve al esqueleto: un error sólo se muestra si nunca hubo lista.
  const load = useCallback(async () => {
    const requestId = ++listRequestRef.current
    try {
      const page = await getPendingSuggestions(pipelineId)
      if (requestId !== listRequestRef.current) return
      setItems(page.items)
      setTotal(page.total)
      onTotalLoaded(page.total)
      setStatus("ready")
    } catch {
      if (requestId !== listRequestRef.current) return
      setStatus((current) => (current === "ready" ? current : "error"))
    }
  }, [pipelineId, onTotalLoaded])

  useEffect(() => {
    void load()
  }, [load])

  const retry = () => {
    setStatus("loading")
    void load()
  }

  // Otra persona resolvió una o la IA dejó otra: la cola se actualiza sin perder la selección.
  usePipelineSuggestionEvents(pipelineId, () => void load())

  const selectedIndex = Math.max(0, items.findIndex((item) => item.id === selectedId))
  const selected = items[selectedIndex] ?? null
  const selectedItemId = selected?.id

  const focusedOnLoad = useRef(false)
  useEffect(() => {
    if (status !== "ready" || selectedItemId === undefined || focusedOnLoad.current) return
    focusedOnLoad.current = true
    itemRefs.current.get(selectedItemId)?.focus()
  }, [status, selectedItemId])

  const select = (index: number) => {
    const target = items[index]
    if (!target) return
    setSelectedId(target.id)
    itemRefs.current.get(target.id)?.focus()
  }

  const decide = async (decision: ReviewDecision) => {
    if (!selected || pendingDecision || !canReview) return
    const result = await review(selected, decision, {
      contactName: selected.opportunity.contact?.name ?? t("leadQualifier.queue.unnamed"),
      value: selected.opportunity.value,
    })
    if (!result) return

    // Una recarga en vuelo trae la lista de antes de resolver: se descarta y la próxima llega por tiempo real.
    listRequestRef.current++
    const resolvedId = selected.id
    const latest = itemsRef.current
    const resolvedIndex = latest.findIndex((item) => item.id === resolvedId)
    const remaining = latest.filter((item) => item.id !== resolvedId)
    // La siguiente toma el lugar de la resuelta: se revisa en fila sin volver a apuntar.
    const next = resolvedIndex < 0 ? undefined : remaining[Math.min(resolvedIndex, remaining.length - 1)]

    setItems((current) => current.filter((item) => item.id !== resolvedId))
    if (resolvedIndex >= 0) {
      setTotal((current) => Math.max(0, current - 1))
      onResolved()
    }
    // Si mientras tanto se eligió otra, se respeta.
    setSelectedId((current) => (current === null || current === resolvedId ? next?.id ?? null : current))
    if (next) requestAnimationFrame(() => itemRefs.current.get(next.id)?.focus())
  }

  const openChat = () => {
    const conversationId = selected?.opportunity.conversation_id
    if (!conversationId) return
    onOpenChat()
    router.push(`/chats?chat=${conversationId}`)
  }

  const handleKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    const target = event.target as HTMLElement
    // El diálogo del monto vive en un portal: sus teclas no son atajos de la cola.
    if (!event.currentTarget.contains(target)) return
    if (event.metaKey || event.ctrlKey || event.altKey || target.closest("input, textarea, [contenteditable=true]")) return

    const actions: Record<string, () => void> = {
      j: () => select(selectedIndex + 1),
      ArrowDown: () => select(selectedIndex + 1),
      k: () => select(selectedIndex - 1),
      ArrowUp: () => select(selectedIndex - 1),
      a: () => void decide("accept"),
      r: () => void decide("reject"),
      o: openChat,
    }
    const action = actions[event.key]
    if (!action) return
    event.preventDefault()
    action()
  }

  return (
    <div className="flex h-full min-h-0 flex-col" onKeyDown={handleKeyDown}>
      <SheetHeader className="border-b border-border px-6 py-4">
        <SheetTitle className="flex items-center gap-2">
          <Sparkles className="size-4 text-ai" aria-hidden="true" />
          {t("leadQualifier.queue.title")}
          {status === "ready" && total > 0 && (
            <span className="text-sm font-normal tabular-nums text-muted-foreground">{t("leadQualifier.queue.pending", { count: total })}</span>
          )}
        </SheetTitle>
        <SheetDescription>{t("leadQualifier.queue.description", { pipeline: pipelineName })}</SheetDescription>
        {canReview && items.length > 0 && (
          <p className="text-xs text-muted-foreground max-md:hidden">{t("leadQualifier.queue.shortcuts")}</p>
        )}
      </SheetHeader>

      {status === "loading" && <QueueSkeleton />}

      {status === "error" && (
        <div role="alert" className="space-y-3 px-6 py-12 text-center">
          <p className="text-sm text-destructive">{t("leadQualifier.queue.loadError")}</p>
          <Button variant="outline" size="sm" onClick={retry}>{t("pipeline.errors.retry")}</Button>
        </div>
      )}

      {status === "ready" && items.length === 0 && (
        <div className="flex flex-1 flex-col items-center justify-center gap-2 px-6 py-12 text-center">
          <Sparkles className="size-6 text-muted-foreground" aria-hidden="true" />
          <p className="text-base font-semibold text-foreground">{t("leadQualifier.queue.empty")}</p>
          <p className="max-w-sm text-pretty text-sm text-muted-foreground">{t("leadQualifier.queue.emptyDesc")}</p>
        </div>
      )}

      {status === "ready" && selected && (
        <div className="grid min-h-0 flex-1 grid-rows-[auto_1fr] md:grid-cols-[17rem_1fr] md:grid-rows-1">
          <div className="flex min-h-0 flex-col border-b border-border max-md:max-h-52 md:border-b-0 md:border-r">
            <ul aria-label={t("leadQualifier.queue.listLabel")} className="min-h-0 flex-1 overflow-y-auto py-1">
              {items.map((item) => (
                <li key={item.id}>
                  <QueueRow
                    item={item}
                    selected={item.id === selected.id}
                    onSelect={() => setSelectedId(item.id)}
                    buttonRef={(node) => {
                      if (node) itemRefs.current.set(item.id, node)
                      else itemRefs.current.delete(item.id)
                    }}
                  />
                </li>
              ))}
            </ul>
            {total > items.length && (
              <p className="border-t border-border px-4 py-2 text-xs text-muted-foreground">
                {t("leadQualifier.queue.more", { shown: items.length, total })}
              </p>
            )}
          </div>

          <QueueDetail
            item={selected}
            canReview={canReview}
            pendingDecision={pendingDecision}
            onDecide={(decision) => void decide(decision)}
            onOpenChat={openChat}
          />
        </div>
      )}
      {dialog}
    </div>
  )
}

function QueueRow({ item, selected, onSelect, buttonRef }: {
  item: ReviewQueueItem
  selected: boolean
  onSelect: () => void
  buttonRef: (node: HTMLButtonElement | null) => void
}) {
  const { t } = useTranslation()
  const contact = item.opportunity.contact

  return (
    <button
      ref={buttonRef}
      type="button"
      onClick={onSelect}
      aria-current={selected ? "true" : undefined}
      className={cn(
        "flex w-full items-center gap-3 px-4 py-2.5 text-left outline-none transition-colors hover:bg-muted/60 focus-visible:ring-[3px] focus-visible:ring-inset focus-visible:ring-ring/50",
        selected && "bg-muted",
      )}
    >
      <ContactAvatar contactId={contact?.id} name={contact?.name} imageUrl={contact?.avatar_url} className="size-8 shrink-0" fallbackClassName="text-xs" />
      <span className="min-w-0 flex-1">
        <span className="block truncate text-sm font-medium text-foreground">{contact?.name ?? t("leadQualifier.queue.unnamed")}</span>
        <span className="flex min-w-0 items-center gap-1 text-xs text-muted-foreground">
          <span className="truncate">{item.opportunity.pipeline_stage?.name ?? "—"}</span>
          <span aria-hidden="true" className="shrink-0 text-ai">→</span>
          <span className="truncate text-ai">{item.to_stage?.name}</span>
        </span>
      </span>
    </button>
  )
}

function QueueDetail({ item, canReview, pendingDecision, onDecide, onOpenChat }: {
  item: ReviewQueueItem
  canReview: boolean
  pendingDecision: ReviewDecision | null
  onDecide: (decision: ReviewDecision) => void
  onOpenChat: () => void
}) {
  const { t, language } = useTranslation()
  const contact = item.opportunity.contact
  const createdAgo = item.created_at
    ? formatDistanceToNow(new Date(item.created_at), { addSuffix: true, locale: language === "en" ? enUS : es })
    : null

  return (
    <section aria-live="polite" className="min-h-0 space-y-5 overflow-y-auto px-6 py-5">
      <div className="flex items-center gap-3">
        <ContactAvatar contactId={contact?.id} name={contact?.name} imageUrl={contact?.avatar_url} className="size-10 shrink-0" fallbackClassName="text-sm" />
        <div className="min-w-0">
          <h3 className="truncate text-lg font-semibold text-foreground">{contact?.name ?? t("leadQualifier.queue.unnamed")}</h3>
          <p className="truncate text-xs text-muted-foreground">{[item.opportunity.title, createdAgo].filter(Boolean).join(" · ")}</p>
        </div>
      </div>

      <SuggestionDetails suggestion={item} currentStageName={item.opportunity.pipeline_stage?.name} />

      <div className="flex flex-wrap items-center gap-2">
        {canReview ? (
          <>
            <Button disabled={pendingDecision !== null} onClick={() => onDecide("accept")}>
              {pendingDecision === "accept" ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <Check className="size-4" aria-hidden="true" />}
              {t("leadQualifier.suggestion.accept")}
              <Kbd>A</Kbd>
            </Button>
            <Button variant="outline" disabled={pendingDecision !== null} onClick={() => onDecide("reject")}>
              {pendingDecision === "reject" ? <Loader2 className="size-4 animate-spin" aria-hidden="true" /> : <X className="size-4" aria-hidden="true" />}
              {t("leadQualifier.suggestion.reject")}
              <Kbd>R</Kbd>
            </Button>
          </>
        ) : (
          <p className="text-xs text-muted-foreground">{t("leadQualifier.suggestion.readOnly")}</p>
        )}
        <Button variant="ghost" className="md:ml-auto" disabled={!item.opportunity.conversation_id} onClick={onOpenChat}>
          <MessageSquare className="size-4" aria-hidden="true" />
          {item.opportunity.conversation_id ? t("leadQualifier.queue.openChat") : t("leadQualifier.queue.noChat")}
          {item.opportunity.conversation_id && <Kbd>O</Kbd>}
        </Button>
      </div>
    </section>
  )
}

/** Atajo de teclado junto a la acción; en pantallas táctiles no aporta. */
function Kbd({ children }: { children: string }) {
  return (
    <kbd aria-hidden="true" className="ml-1 rounded border border-current/25 px-1 font-mono text-[10px] leading-4 opacity-70 max-md:hidden">
      {children}
    </kbd>
  )
}

function QueueSkeleton() {
  return (
    <div className="grid flex-1 md:grid-cols-[17rem_1fr]" aria-hidden="true">
      <div className="space-y-1 border-border p-2 md:border-r">
        {Array.from({ length: 6 }, (_, index) => (
          <div key={index} className="flex items-center gap-3 px-2 py-2">
            <Skeleton className="size-8 rounded-full" />
            <div className="flex-1 space-y-1.5">
              <Skeleton className="h-3.5 w-3/4" />
              <Skeleton className="h-3 w-1/2" />
            </div>
          </div>
        ))}
      </div>
      <div className="space-y-4 p-6 max-md:hidden">
        <Skeleton className="h-6 w-1/2" />
        <Skeleton className="h-4 w-3/4" />
        <Skeleton className="h-16 w-full" />
      </div>
    </div>
  )
}
