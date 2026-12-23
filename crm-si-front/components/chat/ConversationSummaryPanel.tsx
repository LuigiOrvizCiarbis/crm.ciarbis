"use client"

import { useCallback, useEffect, useState } from "react"
import { Copy, Loader2, RefreshCw, Sparkles } from "lucide-react"
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet"
import { Button } from "@/components/ui/button"
import { useTranslation } from "@/hooks/useTranslation"
import { useToast } from "@/components/Toast"
import { getConversationSummary, type ConversationSummary } from "@/lib/api/composer"

interface ConversationSummaryPanelProps {
  conversationId: number
  contactName: string
  open: boolean
  onOpenChange: (open: boolean) => void
}

/** "Quién es: …" → { title, body }. Lo que no siga el formato se muestra como párrafo. */
function sections(summary: string): { title: string | null; body: string }[] {
  return summary
    .split(/\n+/)
    .map((line) => line.trim())
    .filter(Boolean)
    .map((line) => {
      const match = line.match(/^[-•*\s]*([^:]{3,30}):\s*(.+)$/)
      return match ? { title: match[1].trim(), body: match[2].trim() } : { title: null, body: line }
    })
}

/**
 * Resumen de conversación (V5.23): quién es, qué busca, en qué quedó y
 * próximos pasos, con la IA del tenant. El back lo guarda por último mensaje:
 * abrirlo de nuevo sin mensajes nuevos no gasta otra llamada.
 */
export function ConversationSummaryPanel({ conversationId, contactName, open, onOpenChange }: ConversationSummaryPanelProps) {
  const { t, language } = useTranslation()
  const { addToast } = useToast()
  // Se monta al abrir (la cabecera lo renderiza sólo abierto y por chat): arranca cargando.
  const [summary, setSummary] = useState<ConversationSummary | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const request = useCallback(
    (refresh: boolean) =>
      getConversationSummary(conversationId, refresh)
        .then((data) => setSummary(data))
        .catch((err) => setError(err instanceof Error ? err.message : t("chats.summary.error")))
        .finally(() => setLoading(false)),
    [conversationId, t],
  )

  const load = (refresh: boolean) => {
    setLoading(true)
    setError(null)
    return request(refresh)
  }

  useEffect(() => {
    void request(false)
  }, [request])

  const copy = async () => {
    if (!summary) return
    try {
      await navigator.clipboard.writeText(summary.summary)
      addToast({ type: "success", title: t("chats.summary.copied") })
    } catch {
      addToast({ type: "error", title: t("chats.summary.copyError") })
    }
  }

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent side="right" className="w-full gap-0 sm:max-w-md" data-testid="conversation-summary">
        <SheetHeader className="border-b">
          <SheetTitle className="flex items-center gap-2">
            <Sparkles className="h-4 w-4 text-ai" aria-hidden="true" />
            {t("chats.summary.title")}
          </SheetTitle>
          <SheetDescription>{contactName}</SheetDescription>
        </SheetHeader>
        <div className="flex-1 overflow-y-auto p-4" aria-live="polite">
          {loading && (
            <div className="flex flex-col items-center justify-center gap-2 py-16 text-sm text-muted-foreground" role="status">
              <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
              {t("chats.summary.loading")}
            </div>
          )}
          {!loading && error && (
            <div className="rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm">
              <p>{error}</p>
              <Button variant="outline" size="sm" className="mt-3 gap-1.5" onClick={() => void load(false)}>
                <RefreshCw className="h-3.5 w-3.5" aria-hidden="true" />
                {t("chats.retry")}
              </Button>
            </div>
          )}
          {!loading && !error && summary && (
            <div className="space-y-4">
              {sections(summary.summary).map((section, index) => (
                <section key={index}>
                  {section.title && <h3 className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{section.title}</h3>}
                  <p className="text-sm leading-relaxed">{section.body}</p>
                </section>
              ))}
              <p className="border-t pt-3 text-[11px] text-muted-foreground">
                {t("chats.summary.meta", {
                  count: summary.message_count,
                  date: new Date(summary.generated_at).toLocaleString(language, { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" }),
                })}
              </p>
            </div>
          )}
        </div>
        {summary && !loading && (
          <div className="flex justify-end gap-2 border-t p-3">
            <Button variant="ghost" size="sm" className="gap-1.5" onClick={() => void copy()}>
              <Copy className="h-3.5 w-3.5" aria-hidden="true" />
              {t("chats.summary.copy")}
            </Button>
            <Button variant="outline" size="sm" className="gap-1.5" onClick={() => void load(true)}>
              <RefreshCw className="h-3.5 w-3.5" aria-hidden="true" />
              {t("chats.summary.refresh")}
            </Button>
          </div>
        )}
      </SheetContent>
    </Sheet>
  )
}
