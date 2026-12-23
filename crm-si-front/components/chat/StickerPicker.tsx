"use client"

import { useCallback, useEffect, useRef, useState } from "react"
import { Check, Loader2, Pencil, Search, Trash2, Upload, X } from "lucide-react"
import { Input } from "@/components/ui/input"
import { Button } from "@/components/ui/button"
import { useTranslation } from "@/hooks/useTranslation"
import { useToast } from "@/components/Toast"
import { deleteSticker, getStickers, renameSticker, uploadSticker, type LibrarySticker } from "@/lib/api/composer"

interface StickerPickerProps {
  onSelect: (sticker: LibrarySticker) => void | Promise<void>
}

/**
 * Biblioteca de stickers (V5.23): los que llegan o se mandan quedan acá, como
 * en WhatsApp. Se buscan por nombre y se renombran con el lápiz.
 */
export function StickerPicker({ onSelect }: StickerPickerProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [query, setQuery] = useState("")
  const [stickers, setStickers] = useState<LibrarySticker[] | null>(null)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [draftName, setDraftName] = useState("")
  const [sendingId, setSendingId] = useState<number | null>(null)
  const [uploading, setUploading] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)

  const load = useCallback(
    async (search: string) => {
      try {
        setStickers(await getStickers(search))
      } catch (error) {
        setStickers([])
        addToast({ type: "error", title: error instanceof Error ? error.message : t("chats.stickers.loadError") })
      }
    },
    [addToast, t],
  )

  useEffect(() => {
    const timer = window.setTimeout(() => void load(query), query ? 250 : 0)
    return () => window.clearTimeout(timer)
  }, [load, query])

  const saveName = async (sticker: LibrarySticker) => {
    try {
      const updated = await renameSticker(sticker.id, draftName.trim())
      setStickers((current) => current?.map((item) => (item.id === updated.id ? updated : item)) ?? null)
      setEditingId(null)
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : t("chats.stickers.renameError") })
    }
  }

  const remove = async (sticker: LibrarySticker) => {
    try {
      await deleteSticker(sticker.id)
      setStickers((current) => current?.filter((item) => item.id !== sticker.id) ?? null)
      setEditingId(null)
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : t("chats.stickers.deleteError") })
    }
  }

  const upload = async (file: File | undefined) => {
    if (!file) return
    setUploading(true)
    try {
      const created = await uploadSticker(file, file.name.replace(/\.webp$/i, ""))
      setStickers((current) => [created, ...(current ?? []).filter((item) => item.id !== created.id)])
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : t("chats.stickers.uploadError") })
    } finally {
      setUploading(false)
      if (fileRef.current) fileRef.current.value = ""
    }
  }

  const pick = async (sticker: LibrarySticker) => {
    if (sendingId) return
    setSendingId(sticker.id)
    try {
      await onSelect(sticker)
    } finally {
      setSendingId(null)
    }
  }

  return (
    <div className="flex flex-col gap-2" data-testid="sticker-picker">
      <div className="flex items-center gap-2">
        <div className="relative flex-1">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
          <Input
            autoFocus
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder={t("chats.stickers.search")}
            aria-label={t("chats.stickers.search")}
            className="h-9 pl-8"
          />
        </div>
        <input ref={fileRef} type="file" accept="image/webp,.webp" className="hidden" onChange={(event) => void upload(event.target.files?.[0])} />
        <Button
          type="button"
          variant="outline"
          size="sm"
          className="h-9 shrink-0 gap-1.5 px-2.5"
          onClick={() => fileRef.current?.click()}
          disabled={uploading}
          title={t("chats.stickers.uploadHint")}
        >
          {uploading ? <Loader2 className="h-4 w-4 animate-spin" /> : <Upload className="h-4 w-4" />}
          <span className="text-xs">{t("chats.stickers.upload")}</span>
        </Button>
      </div>

      {stickers === null ? (
        <div className="flex h-48 items-center justify-center" role="status" aria-label={t("chats.loading")}>
          <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
        </div>
      ) : stickers.length === 0 ? (
        <p className="flex h-48 items-center justify-center px-6 text-center text-sm text-muted-foreground">
          {query ? t("chats.stickers.noResults") : t("chats.stickers.empty")}
        </p>
      ) : (
        <ul className="grid max-h-72 grid-cols-4 gap-1.5 overflow-y-auto pr-1">
          {stickers.map((sticker) => (
            <li key={sticker.id} className="group relative flex flex-col items-center">
              <button
                type="button"
                onClick={() => void pick(sticker)}
                disabled={sendingId !== null}
                className="flex h-[4.5rem] w-full items-center justify-center rounded-lg transition-colors hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:opacity-60"
                aria-label={sticker.name ? t("chats.stickers.sendNamed", { name: sticker.name }) : t("chats.stickers.send")}
                title={sticker.name ?? t("chats.stickers.unnamed")}
              >
                {sendingId === sticker.id ? (
                  <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
                ) : (
                  // eslint-disable-next-line @next/next/no-img-element -- archivo del storage del back, tamaño chico fijo
                  <img src={sticker.url} alt="" className="max-h-16 max-w-16 object-contain" loading="lazy" />
                )}
              </button>
              {editingId === sticker.id ? (
                <form
                  className="mt-0.5 flex w-full flex-col items-stretch gap-0.5"
                  onSubmit={(event) => {
                    event.preventDefault()
                    void saveName(sticker)
                  }}
                >
                  <Input
                    autoFocus
                    value={draftName}
                    maxLength={80}
                    onChange={(event) => setDraftName(event.target.value)}
                    onKeyDown={(event) => {
                      if (event.key === "Escape") {
                        event.stopPropagation()
                        setEditingId(null)
                      }
                    }}
                    className="h-7 w-full px-1.5 text-xs"
                    aria-label={t("chats.stickers.name")}
                  />
                  <div className="flex justify-center gap-0.5">
                    <button type="submit" className="rounded p-1 hover:bg-accent" aria-label={t("chats.save")} title={t("chats.save")}>
                      <Check className="h-3.5 w-3.5" />
                    </button>
                    <button type="button" className="rounded p-1 hover:bg-accent" onClick={() => void remove(sticker)} aria-label={t("chats.stickers.delete")} title={t("chats.stickers.delete")}>
                      <Trash2 className="h-3.5 w-3.5 text-destructive" />
                    </button>
                    <button type="button" className="rounded p-1 hover:bg-accent" onClick={() => setEditingId(null)} aria-label={t("chats.cancel")} title={t("chats.cancel")}>
                      <X className="h-3.5 w-3.5" />
                    </button>
                  </div>
                </form>
              ) : (
                <button
                  type="button"
                  className="mt-0.5 flex max-w-full items-center gap-0.5 truncate rounded px-1 text-[11px] text-muted-foreground hover:bg-accent hover:text-foreground"
                  onClick={() => {
                    setEditingId(sticker.id)
                    setDraftName(sticker.name ?? "")
                  }}
                  aria-label={t("chats.stickers.rename")}
                  title={t("chats.stickers.rename")}
                >
                  <span className="truncate">{sticker.name || t("chats.stickers.unnamed")}</span>
                  <Pencil className="h-2.5 w-2.5 shrink-0 opacity-0 group-hover:opacity-100" aria-hidden="true" />
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
