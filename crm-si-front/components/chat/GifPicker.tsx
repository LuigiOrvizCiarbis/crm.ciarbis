"use client"

import { useEffect, useState } from "react"
import { Loader2, Search } from "lucide-react"
import { Input } from "@/components/ui/input"
import { useTranslation } from "@/hooks/useTranslation"
import { searchGifs, type GifResult } from "@/lib/api/composer"

interface GifPickerProps {
  onSelect: (gif: GifResult) => void | Promise<void>
}

/**
 * GIFs de GIPHY (V5.23). Sin búsqueda muestra los del momento. La búsqueda
 * pasa por el back, que guarda la key.
 */
export function GifPicker({ onSelect }: GifPickerProps) {
  const { t } = useTranslation()
  const [query, setQuery] = useState("")
  const [gifs, setGifs] = useState<GifResult[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [sendingId, setSendingId] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    const timer = window.setTimeout(async () => {
      try {
        const results = await searchGifs(query)
        if (!cancelled) {
          setGifs(results)
          setError(null)
        }
      } catch (err) {
        if (!cancelled) {
          setGifs([])
          setError(err instanceof Error ? err.message : t("chats.gifs.loadError"))
        }
      }
    }, query ? 350 : 0)
    return () => {
      cancelled = true
      window.clearTimeout(timer)
    }
  }, [query, t])

  const pick = async (gif: GifResult) => {
    if (sendingId) return
    setSendingId(gif.id)
    try {
      await onSelect(gif)
    } finally {
      setSendingId(null)
    }
  }

  return (
    <div className="flex flex-col gap-2" data-testid="gif-picker">
      <div className="relative">
        <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
        <Input
          autoFocus
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t("chats.gifs.search")}
          aria-label={t("chats.gifs.search")}
          className="h-9 pl-8"
        />
      </div>
      {gifs === null ? (
        <div className="flex h-56 items-center justify-center" role="status" aria-label={t("chats.loading")}>
          <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
        </div>
      ) : gifs.length === 0 ? (
        <p className="flex h-56 items-center justify-center px-6 text-center text-sm text-muted-foreground">
          {error ?? t("chats.gifs.noResults")}
        </p>
      ) : (
        <ul className="columns-3 gap-1.5 overflow-y-auto pr-1 max-h-72">
          {gifs.map((gif) => (
            <li key={gif.id} className="mb-1.5 break-inside-avoid">
              <button
                type="button"
                onClick={() => void pick(gif)}
                disabled={sendingId !== null}
                className="relative block w-full overflow-hidden rounded-md bg-muted focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:opacity-60"
                aria-label={gif.title || t("chats.gifs.send")}
                title={gif.title}
              >
                {/* eslint-disable-next-line @next/next/no-img-element -- preview animado de GIPHY */}
                <img src={gif.preview} alt="" loading="lazy" className="block w-full" style={{ aspectRatio: `${gif.width || 1} / ${gif.height || 1}` }} />
                {sendingId === gif.id && (
                  <span className="absolute inset-0 flex items-center justify-center bg-background/60">
                    <Loader2 className="h-5 w-5 animate-spin" />
                  </span>
                )}
              </button>
            </li>
          ))}
        </ul>
      )}
      <p className="text-right text-[10px] uppercase tracking-wide text-muted-foreground">Powered by GIPHY</p>
    </div>
  )
}
