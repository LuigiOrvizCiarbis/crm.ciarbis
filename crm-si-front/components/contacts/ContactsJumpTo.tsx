"use client"

import { useState, type FormEvent } from "react"
import { CornerDownRight, Loader2 } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import { useToast } from "@/components/Toast"
import { locateContact } from "@/lib/api/contacts"
import { cn } from "@/lib/utils"

const LETTERS = "ABCDEFGHIJKLMNOPQRSTUVWXYZ".split("")

export type JumpMode = "letter" | "date" | "page"

interface ContactsJumpToProps {
  /** Qué ofrece según el orden actual: letras (texto), fecha, o sólo página. */
  mode: JumpMode
  /** Nombre de la columna por la que está ordenada, para el título ("Nombre", "Últ. contacto"). */
  sortLabel: string | null
  /** Filtros, orden y tamaño de página del listado (mismo query string que GET /api/contacts). */
  criteria: string
  page: number
  pageCount: number
  onPageChange: (page: number) => void
  disabled?: boolean
}

/**
 * "Saltar a" (opción 2 de Luigi, 22/12): un solo control en la fila del
 * paginado que se adapta a la columna ordenada. Por texto muestra A–Z, por
 * fecha un selector de fecha, y siempre "Ir a página". El back calcula la
 * página con los filtros y el tamaño de página en uso.
 */
export function ContactsJumpTo({ mode, sortLabel, criteria, page, pageCount, onPageChange, disabled }: ContactsJumpToProps) {
  const { addToast } = useToast()
  const [open, setOpen] = useState(false)
  const [busy, setBusy] = useState<string | null>(null)
  const [pageInput, setPageInput] = useState("")
  const [date, setDate] = useState("")
  const pages = Math.max(1, pageCount)

  const goTo = (target: number) => {
    onPageChange(Math.min(pages, Math.max(1, target)))
    setOpen(false)
  }

  const locate = async (key: string, target: { letter: string } | { date: string }, label: string) => {
    setBusy(key)
    try {
      const result = await locateContact(criteria, target)
      goTo(result.page)
      if (!result.exact) {
        addToast({ type: "info", title: `No hay contactos con ${label}`, description: "Te llevé a donde estarían en este orden." })
      }
    } catch (error) {
      addToast({ type: "error", title: "No se pudo saltar", description: error instanceof Error ? error.message : undefined })
    } finally {
      setBusy(null)
    }
  }

  const submitPage = (event: FormEvent) => {
    event.preventDefault()
    const value = Number(pageInput)
    if (!Number.isInteger(value) || value < 1) return
    goTo(value)
    setPageInput("")
  }

  const submitDate = (event: FormEvent) => {
    event.preventDefault()
    if (!date) return
    const [y, m, d] = date.split("-")
    void locate("date", { date }, `fecha ${d}/${m}/${y}`)
  }

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger asChild>
        <Button variant="ghost" size="sm" className="gap-1.5 text-muted-foreground max-md:h-10" disabled={disabled || pages <= 1}>
          <CornerDownRight className="h-4 w-4" aria-hidden="true" />
          Saltar a
        </Button>
      </PopoverTrigger>
      <PopoverContent align="end" className="w-[19rem] space-y-3 p-3">
        {mode === "letter" && (
          <section aria-labelledby="jump-letters">
            <h3 id="jump-letters" className="mb-1.5 text-xs font-medium text-muted-foreground">
              Primer contacto con la letra{sortLabel ? ` (por ${sortLabel.toLocaleLowerCase()})` : ""}
            </h3>
            <div className="grid grid-cols-7 gap-1">
              {LETTERS.map((letter) => (
                <Button
                  key={letter}
                  variant="outline"
                  size="sm"
                  className={cn("h-8 px-0 text-xs font-medium tabular-nums max-md:h-10")}
                  disabled={busy !== null}
                  onClick={() => void locate(letter, { letter }, `la letra ${letter}`)}
                  aria-label={`Saltar a la ${letter}`}
                >
                  {busy === letter ? <Loader2 className="h-3.5 w-3.5 animate-spin" aria-hidden="true" /> : letter}
                </Button>
              ))}
            </div>
          </section>
        )}

        {mode === "date" && (
          <form onSubmit={submitDate} aria-labelledby="jump-date">
            <h3 id="jump-date" className="mb-1.5 text-xs font-medium text-muted-foreground">
              Primer contacto de la fecha{sortLabel ? ` (por ${sortLabel.toLocaleLowerCase()})` : ""}
            </h3>
            <div className="flex items-center gap-2">
              <Input type="date" value={date} onChange={(event) => setDate(event.target.value)} className="h-8 max-md:h-10" aria-label="Fecha" />
              <Button type="submit" size="sm" className="h-8 shrink-0 max-md:h-10" disabled={!date || busy !== null}>
                {busy === "date" ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : "Ir"}
              </Button>
            </div>
          </form>
        )}

        <form onSubmit={submitPage} className={cn(mode !== "page" && "border-t border-border pt-3")}>
          <label htmlFor="jump-page" className="mb-1.5 block text-xs font-medium text-muted-foreground">
            Ir a página (de {pages})
          </label>
          <div className="flex items-center gap-2">
            <Input
              id="jump-page"
              type="number"
              inputMode="numeric"
              min={1}
              max={pages}
              value={pageInput}
              onChange={(event) => setPageInput(event.target.value)}
              placeholder={String(page)}
              className="h-8 max-md:h-10"
            />
            <Button type="submit" size="sm" className="h-8 shrink-0 max-md:h-10" disabled={!pageInput}>Ir</Button>
          </div>
          <div className="mt-2 flex gap-2">
            <Button type="button" variant="ghost" size="sm" className="h-7 flex-1 text-xs" disabled={page <= 1} onClick={() => goTo(1)}>Primera</Button>
            <Button type="button" variant="ghost" size="sm" className="h-7 flex-1 text-xs" disabled={page >= pages} onClick={() => goTo(pages)}>Última</Button>
          </div>
        </form>
      </PopoverContent>
    </Popover>
  )
}
