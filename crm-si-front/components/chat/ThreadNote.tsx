"use client"

import { StickyNote } from "lucide-react"
import { useTranslation } from "@/hooks/useTranslation"
import type { Note } from "@/lib/api/notes"

/**
 * Nota interna dentro del hilo (V5.23): amarilla y centrada, para que no se
 * confunda con un mensaje. El cliente no la ve; sólo el equipo.
 */
export function ThreadNote({ note }: { note: Note }) {
  const { t, language } = useTranslation()
  const time = new Date(note.createdAt)

  return (
    <div className="flex justify-center px-2" data-testid="thread-note">
      <div className="w-full max-w-[min(32rem,90%)] rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-950 shadow-sm dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100">
        <p className="mb-0.5 flex items-center gap-1 text-[11px] font-semibold uppercase tracking-wide text-amber-700 dark:text-amber-300">
          <StickyNote className="h-3 w-3" aria-hidden="true" />
          {t("chats.note.internal")}
        </p>
        <p className="whitespace-pre-wrap break-words">{note.body}</p>
        <p className="mt-1 text-right text-[11px] text-amber-800/80 dark:text-amber-200/70">
          {note.author ?? "—"} · {isNaN(time.getTime()) ? "" : time.toLocaleTimeString(language, { hour: "2-digit", minute: "2-digit" })}
        </p>
      </div>
    </div>
  )
}
