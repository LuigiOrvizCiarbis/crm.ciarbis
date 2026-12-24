"use client"

import { useState, type ComponentType } from "react"
import { MoreHorizontal, NotebookPen, Smile, Sticker as StickerIcon, StickyNote } from "lucide-react"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { useTranslation } from "@/hooks/useTranslation"
import type { Note } from "@/lib/api/notes"
import type { GifResult, LibrarySticker } from "@/lib/api/composer"
import { EmojiPicker } from "./EmojiPicker"
import { StickerPicker } from "./StickerPicker"
import { GifPicker } from "./GifPicker"

export interface ComposerMoreItem {
  key: string
  label: string
  Icon: ComponentType<{ className?: string }>
  onClick: () => void
  disabled?: boolean
  title?: string
}

interface ComposerExtrasBarProps {
  noteMode: boolean
  onToggleNote: () => void
  canNote: boolean
  /** Notas internas del chat, la más nueva primero. */
  notes: Note[]
  onSendSticker?: (sticker: LibrarySticker) => Promise<void>
  onSendGif?: (gif: GifResult) => Promise<void>
  /** Stickers y GIF salen al cliente: se apagan con la ventana cerrada o en modo nota. */
  mediaDisabled: boolean
  onEmojiSelect: (emoji: string) => void
  emojiDisabled: boolean
  moreItems: ComposerMoreItem[]
}

const chip =
  "inline-flex h-7 shrink-0 items-center gap-1 rounded-full px-2.5 text-xs font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-40"

/**
 * Fila del composer (V5.23): + Nota | Sticker | GIF | Emoji, y "Más" con lo
 * que se usa poco (plantillas de WhatsApp Business, formularios, catálogo,
 * contactos). Sticker y GIF solo aparecen en los canales que los admiten.
 */
export function ComposerExtrasBar({
  noteMode,
  onToggleNote,
  canNote,
  notes,
  onSendSticker,
  onSendGif,
  mediaDisabled,
  onEmojiSelect,
  emojiDisabled,
  moreItems,
}: ComposerExtrasBarProps) {
  const { t } = useTranslation()
  const [stickersOpen, setStickersOpen] = useState(false)
  const [gifsOpen, setGifsOpen] = useState(false)
  const [emojiOpen, setEmojiOpen] = useState(false)
  const latest = notes[0]

  return (
    <div className="flex min-w-0 items-center gap-0.5 overflow-x-auto pb-1.5 [scrollbar-width:none]" data-testid="composer-extras">
      {canNote && (
        <button
          type="button"
          className={`${chip} ${noteMode ? "bg-amber-100 text-amber-900 hover:bg-amber-200 hover:text-amber-950 dark:bg-amber-500/20 dark:text-amber-200" : ""}`}
          onClick={onToggleNote}
          aria-pressed={noteMode}
          title={t("chats.note.hint")}
        >
          <NotebookPen className="h-3.5 w-3.5" aria-hidden="true" />
          {noteMode ? t("chats.note.active") : t("chats.note.add")}
        </button>
      )}

      {onSendSticker && (
        <Popover open={stickersOpen} onOpenChange={setStickersOpen}>
          <PopoverTrigger asChild>
            <button type="button" className={chip} disabled={mediaDisabled} title={t("chats.stickers.title")}>
              <StickerIcon className="h-3.5 w-3.5" aria-hidden="true" />
              {t("chats.stickers.button")}
            </button>
          </PopoverTrigger>
          <PopoverContent align="start" side="top" className="w-[min(22rem,calc(100vw-1rem))] p-3">
            <StickerPicker
              onSelect={async (sticker) => {
                await onSendSticker(sticker)
                setStickersOpen(false)
              }}
            />
          </PopoverContent>
        </Popover>
      )}

      {onSendGif && (
        <Popover open={gifsOpen} onOpenChange={setGifsOpen}>
          <PopoverTrigger asChild>
            <button type="button" className={chip} disabled={mediaDisabled} title={t("chats.gifs.title")}>
              <span className="rounded border border-current px-0.5 text-[9px] font-bold leading-none">GIF</span>
              {t("chats.gifs.button")}
            </button>
          </PopoverTrigger>
          <PopoverContent align="start" side="top" className="w-[min(22rem,calc(100vw-1rem))] p-3">
            <GifPicker
              onSelect={async (gif) => {
                await onSendGif(gif)
                setGifsOpen(false)
              }}
            />
          </PopoverContent>
        </Popover>
      )}

      <Popover open={emojiOpen} onOpenChange={setEmojiOpen}>
        <PopoverTrigger asChild>
          <button type="button" className={chip} disabled={emojiDisabled} aria-label={t("chats.openEmojiPicker")} title={t("chats.openEmojiPicker")}>
            <Smile className="h-3.5 w-3.5" aria-hidden="true" />
            {t("chats.emoji.button")}
          </button>
        </PopoverTrigger>
        <PopoverContent align="start" side="top" className="w-[min(22rem,calc(100vw-1rem))] p-1">
          <EmojiPicker
            onSelect={(emoji) => {
              onEmojiSelect(emoji)
              setEmojiOpen(false)
            }}
          />
        </PopoverContent>
      </Popover>

      {moreItems.length > 0 && (
        <DropdownMenu modal={false}>
          <DropdownMenuTrigger asChild>
            <button type="button" className={chip} aria-label={t("chats.composerMore")} title={t("chats.composerMore")}>
              <MoreHorizontal className="h-3.5 w-3.5" aria-hidden="true" />
              {t("chats.composerMoreShort")}
            </button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="start" side="top" className="w-60">
            <DropdownMenuLabel className="text-xs text-muted-foreground">{t("chats.composerMore")}</DropdownMenuLabel>
            {moreItems.map((item) => (
              <DropdownMenuItem key={item.key} disabled={item.disabled} onSelect={item.onClick} title={item.title}>
                <item.Icon className="mr-2 h-4 w-4" />
                {item.label}
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      )}

      {latest && (
        <Popover>
          <PopoverTrigger asChild>
            <button
              type="button"
              className="ml-auto inline-flex h-7 min-w-0 max-w-[16rem] items-center gap-1 rounded-full bg-amber-50 px-2.5 text-xs text-amber-900 ring-1 ring-amber-200 hover:bg-amber-100 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/30"
              title={t("chats.note.pinnedHint")}
              data-testid="composer-pinned-note"
            >
              <StickyNote className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
              <span className="truncate">{latest.body}</span>
              {notes.length > 1 && <span className="shrink-0 font-semibold">+{notes.length - 1}</span>}
            </button>
          </PopoverTrigger>
          <PopoverContent align="end" side="top" className="w-80 p-0">
            <p className="border-b px-3 py-2 text-xs font-medium text-muted-foreground">{t("chats.note.listTitle", { count: notes.length })}</p>
            <ul className="max-h-72 space-y-2 overflow-y-auto p-3">
              {notes.map((note) => (
                <li key={note.id} className="rounded-md bg-amber-50 p-2 text-sm text-amber-950 dark:bg-amber-500/10 dark:text-amber-100">
                  <p className="whitespace-pre-wrap break-words">{note.body}</p>
                  <p className="mt-1 text-[11px] text-amber-800/80 dark:text-amber-200/70">
                    {note.author ?? "—"} · {new Date(note.createdAt).toLocaleString(undefined, { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" })}
                  </p>
                </li>
              ))}
            </ul>
          </PopoverContent>
        </Popover>
      )}
    </div>
  )
}
