"use client"

import Picker, { Categories, EmojiStyle, SuggestionMode, Theme, type EmojiClickData } from "emoji-picker-react/cdn"
import { useTheme } from "next-themes"
import { useMemo } from "react"
import { useTranslation } from "@/hooks/useTranslation"

/**
 * Datos de emojis en el idioma de la app, servidos desde nuestro propio origen
 * (chunk aparte, sin CDN): la búsqueda entiende "corazón", "risa", "pulgar".
 * A nivel de módulo: un loader nuevo en cada render recargaría los datos.
 */
const loadSpanish = () => import("emoji-picker-react/data/emojis-es").then((module) => module.default)
const loadEnglish = () => import("emoji-picker-react/data/emojis-en").then((module) => module.default)

interface EmojiPickerProps {
  onSelect: (emoji: string) => void
  /** En la hoja móvil la grilla necesita más aire para que el toque sea cómodo. */
  size?: "compact" | "touch"
}

/**
 * Selector completo de emojis (V5.23): búsqueda con lupa, recientes,
 * categorías y tonos de piel. Se usa dentro de un popover en escritorio y de
 * una hoja inferior en móvil, así que no trae contenedor propio.
 */
export function EmojiPicker({ onSelect, size = "compact" }: EmojiPickerProps) {
  const { t, language } = useTranslation()
  const { resolvedTheme } = useTheme()
  const isTouch = size === "touch"

  const categories = useMemo(
    () => [
      { category: Categories.SUGGESTED, name: t("chats.emoji.recent") },
      { category: Categories.SMILEYS_PEOPLE, name: t("chats.emoji.smileys") },
      { category: Categories.ANIMALS_NATURE, name: t("chats.emoji.animals") },
      { category: Categories.FOOD_DRINK, name: t("chats.emoji.food") },
      { category: Categories.ACTIVITIES, name: t("chats.emoji.activities") },
      { category: Categories.TRAVEL_PLACES, name: t("chats.emoji.travel") },
      { category: Categories.OBJECTS, name: t("chats.emoji.objects") },
      { category: Categories.SYMBOLS, name: t("chats.emoji.symbols") },
      { category: Categories.FLAGS, name: t("chats.emoji.flags") },
    ],
    [t],
  )

  const labels = useMemo(
    () => ({
      searchPlaceholder: t("chats.emoji.search"),
      searchLabel: t("chats.emoji.search"),
      searchClear: t("chats.emoji.clear"),
      searchResultsNone: t("chats.emoji.none"),
      searchResultsOne: t("chats.emoji.one"),
      searchResultsMany: t("chats.emoji.many"),
      searchResults: t("chats.emoji.results"),
      categoryNavigation: t("chats.emojiPickerTitle"),
      loading: t("chats.loading"),
      loadingError: t("chats.emoji.loadError"),
      retryLoading: t("chats.retry"),
    }),
    [t],
  )

  return (
    <div data-testid="emoji-picker" className="w-full">
      <Picker
        onEmojiClick={(data: EmojiClickData) => onSelect(data.emoji)}
        emojiData={language?.startsWith("en") ? loadEnglish : loadSpanish}
        emojiStyle={EmojiStyle.NATIVE}
        theme={resolvedTheme === "dark" ? Theme.DARK : Theme.LIGHT}
        suggestedEmojisMode={SuggestionMode.RECENT}
        categories={categories}
        labels={labels}
        previewConfig={{ showPreview: false }}
        autoFocusSearch={!isTouch}
        lazyLoadEmojis
        width="100%"
        height={isTouch ? 380 : 360}
        className="!border-0 !bg-transparent"
      />
    </div>
  )
}
