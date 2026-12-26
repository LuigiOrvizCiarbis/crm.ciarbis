"use client"

import { useEffect, useId, useRef, useState, type ChangeEvent } from "react"
import { ArrowLeft, Ban, Check, ImagePlus, Loader2, Palette, RotateCcw } from "lucide-react"
import { PlatformIcon } from "@/components/chat/PlatformIcon"

import { ChatBackgroundLayers } from "@/components/chat/ChatPanelBackground"
import { useToast } from "@/components/Toast"
import { Button } from "@/components/ui/button"
import { Checkbox } from "@/components/ui/checkbox"
import { Input } from "@/components/ui/input"
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover"
import type { Channel } from "@/data/types"
import { useTranslation } from "@/hooks/useTranslation"
import {
  resetChatAppearance,
  saveChatAppearance,
  uploadChatBackground,
  type AppearanceScope,
} from "@/lib/api/chat-appearance"
import { getChannels } from "@/lib/api/channels"
import {
  APPEARANCE_VIEWS,
  BACKGROUND_IMAGE_TYPES,
  BACKGROUND_PRESETS,
  BACKGROUND_SWATCHES,
  BUBBLE_SWATCHES,
  draftToPayload,
  EMPTY_APPEARANCE,
  HEX_COLOR,
  MAX_BACKGROUND_IMAGE_BYTES,
  APPEARANCE_TEMPLATES,
  type AppearanceDraft,
  type AppearanceLayer,
  type BackgroundChoice,
  type ChatAppearance,
} from "@/lib/chat-appearance"
import { cn } from "@/lib/utils"
import { useChatAppearanceStore } from "@/store/useChatAppearanceStore"

type Step = "edit" | "save" | "reset"

const TILE_CLASS =
  "relative aspect-square overflow-hidden rounded-lg border border-border bg-background outline-none transition-shadow focus-visible:ring-[3px] focus-visible:ring-ring/50"

function SelectedMark() {
  return (
    <span className="absolute right-1 top-1 grid size-4 place-items-center rounded-full bg-primary text-primary-foreground shadow-sm">
      <Check className="size-3" aria-hidden="true" />
    </span>
  )
}

interface ColorRowProps {
  label: string
  value: string | null
  swatches: string[]
  onChange: (value: string | null) => void
}

/** Muestras + "Por defecto" + color libre (selector nativo y código hex). */
function ColorRow({ label, value, swatches, onChange }: ColorRowProps) {
  const { t } = useTranslation()
  // Lo que se está tipeando; null = mostrar el color actual.
  const [hexDraft, setHexDraft] = useState<string | null>(null)
  const hexId = useId()

  const commitHex = (raw: string) => {
    const next = raw.startsWith("#") ? raw : `#${raw}`
    if (HEX_COLOR.test(next)) onChange(next.toLowerCase())
  }

  return (
    <fieldset className="space-y-2">
      <legend className="text-xs font-medium text-foreground">{label}</legend>
      <div className="flex flex-wrap items-center gap-1.5">
        <button
          type="button"
          onClick={() => onChange(null)}
          aria-pressed={value === null}
          className={cn(
            "h-7 rounded-full border border-border px-2.5 text-[11px] font-medium text-muted-foreground outline-none transition-colors hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50",
            value === null && "border-primary bg-primary/10 text-foreground",
          )}
        >
          {t("chats.appearance.default")}
        </button>
        {swatches.map((swatch) => (
          <button
            key={swatch}
            type="button"
            onClick={() => onChange(swatch)}
            aria-pressed={value === swatch}
            aria-label={swatch}
            title={swatch}
            className={cn(
              "size-7 rounded-full border border-black/10 outline-none ring-offset-2 ring-offset-popover transition-transform hover:scale-110 focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:border-white/15",
              value === swatch && "ring-2 ring-primary",
            )}
            style={{ backgroundColor: swatch }}
          />
        ))}
        <label
          className="relative size-7 cursor-pointer overflow-hidden rounded-full border border-border bg-[conic-gradient(from_0deg,#ef4444,#f59e0b,#22c55e,#06b6d4,#6366f1,#d946ef,#ef4444)] focus-within:ring-[3px] focus-within:ring-ring/50"
          title={t("chats.appearance.custom")}
        >
          <span className="sr-only">{t("chats.appearance.custom")}</span>
          <input
            type="color"
            value={value ?? "#888888"}
            onChange={(event) => onChange(event.target.value.toLowerCase())}
            className="absolute inset-0 size-full cursor-pointer opacity-0"
          />
        </label>
      </div>
      <div className="flex items-center gap-2">
        <label htmlFor={hexId} className="text-[11px] text-muted-foreground">
          {t("chats.appearance.hexLabel")}
        </label>
        <Input
          id={hexId}
          value={hexDraft ?? value ?? ""}
          placeholder="#rrggbb"
          maxLength={7}
          spellCheck={false}
          onChange={(event) => {
            setHexDraft(event.target.value)
            commitHex(event.target.value.trim())
          }}
          onBlur={() => setHexDraft(null)}
          className="h-7 w-24 px-2 font-mono text-xs"
        />
      </div>
    </fieldset>
  )
}

function sameBackground(a: BackgroundChoice | null, b: BackgroundChoice | null): boolean {
  return JSON.stringify(a) === JSON.stringify(b)
}

/**
 * "Apariencia" en la cabecera del chat: colores de los globos y fondo del hilo, con
 * vista previa en vivo. Al guardar se elige dónde aplicarlo (este chat, categorías,
 * canales o todos) y, si es Owner/Admin, si es para sí o para toda la empresa.
 */
export function ChatAppearanceButton({ className }: { className?: string }) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const context = useChatAppearanceStore((s) => s.context)
  // Lo elegido (null = por defecto) y lo que se ve, con la Plantilla WP debajo.
  const effective = useChatAppearanceStore((s) => s.chatOwn)
  const shown = useChatAppearanceStore((s) => s.chat)
  const theme = useChatAppearanceStore((s) => s.theme)
  const draft = useChatAppearanceStore((s) => s.draft)
  const canManageTenant = useChatAppearanceStore((s) => s.canManageTenant)
  const setDraft = useChatAppearanceStore((s) => s.setDraft)
  const setRules = useChatAppearanceStore((s) => s.setRules)
  const load = useChatAppearanceStore((s) => s.load)

  const [open, setOpen] = useState(false)
  const [step, setStep] = useState<Step>("edit")
  const [layer, setLayer] = useState<AppearanceLayer>("user")
  const [selected, setSelected] = useState<Set<string>>(() => new Set(["chat"]))
  const [channels, setChannels] = useState<Channel[] | null>(null)
  const [uploading, setUploading] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  const fileInputRef = useRef<HTMLInputElement>(null)

  // La edición vive en el store (vista previa): se descarta al desmontar (cambio de chat).
  useEffect(() => () => setDraft(null), [setDraft])

  useEffect(() => {
    if (!open || step === "edit" || channels !== null) return
    let cancelled = false
    getChannels()
      .then((list) => {
        if (!cancelled) setChannels(list)
      })
      .catch(() => {
        if (!cancelled) setChannels([])
      })
    return () => {
      cancelled = true
    }
  }, [open, step, channels])

  const handleOpenChange = (next: boolean) => {
    setOpen(next)
    if (next) {
      void load()
      setStep("edit")
      setLayer("user")
      setSelected(new Set([context.conversationId != null ? "chat" : "general"]))
    } else {
      setDraft(null)
    }
  }

  const update = (patch: AppearanceDraft) => setDraft({ ...(draft ?? {}), ...patch })
  const hasChanges = !!draft && Object.keys(draft).length > 0

  const handleFile = async (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0]
    event.target.value = ""
    if (!file) return
    if (!BACKGROUND_IMAGE_TYPES.includes(file.type)) {
      addToast({ type: "error", title: t("chats.appearance.uploadInvalidType") })
      return
    }
    if (file.size > MAX_BACKGROUND_IMAGE_BYTES) {
      addToast({ type: "error", title: t("chats.appearance.uploadTooLarge") })
      return
    }
    setUploading(true)
    try {
      const { path, url } = await uploadChatBackground(file)
      update({ background: { kind: "image", path, url } })
    } catch (error) {
      addToast({
        type: "error",
        title: t("chats.appearance.uploadError"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setUploading(false)
    }
  }

  const toggle = (key: string, checked: boolean) => {
    setSelected((prev) => {
      const next = new Set(prev)
      if (checked) next.add(key)
      else next.delete(key)
      return next
    })
  }

  const selectedScopes = (): AppearanceScope[] =>
    [...selected].map((key) => {
      if (key === "chat") return { type: "chat", value: context.conversationId }
      if (key === "general") return { type: "general", value: null }
      const [type, value] = key.split(":")
      return { type: type as AppearanceScope["type"], value }
    })

  const submit = async () => {
    if (selected.size === 0) {
      addToast({ type: "warning", title: t("chats.appearance.pickScope") })
      return
    }
    setSubmitting(true)
    try {
      const rules =
        step === "reset"
          ? await resetChatAppearance(layer, selectedScopes(), theme)
          : await saveChatAppearance(layer, selectedScopes(), draftToPayload(draft ?? {}), theme)
      setDraft(null)
      setRules(rules)
      setOpen(false)
      addToast({ type: "success", title: t(step === "reset" ? "chats.appearance.resetDone" : "chats.appearance.saved") })
    } catch (error) {
      addToast({
        type: "error",
        title: t("chats.appearance.saveError"),
        description: error instanceof Error ? error.message : undefined,
      })
    } finally {
      setSubmitting(false)
    }
  }

  const backgroundPreview = (background: BackgroundChoice | null): ChatAppearance => ({
    ...EMPTY_APPEARANCE,
    background_color: shown.background_color,
    background,
  })

  // Un clic: la plantilla (WhatsApp o Telegram) del tema en pantalla, en vivo; se guarda como cualquier cambio.
  const isTemplate = (template: ChatAppearance) =>
    shown.incoming_bubble === template.incoming_bubble &&
    shown.outgoing_bubble === template.outgoing_bubble &&
    shown.background_color === template.background_color &&
    sameBackground(shown.background, template.background)

  const scopeCheckbox = (key: string, label: string, hint?: string) => (
    <label key={key} className="flex cursor-pointer items-start gap-2.5 rounded-md px-1.5 py-1.5 text-sm hover:bg-accent/60">
      <Checkbox className="mt-0.5" checked={selected.has(key)} onCheckedChange={(checked) => toggle(key, checked === true)} />
      <span className="min-w-0">
        <span className="block truncate">{label}</span>
        {hint && <span className="block text-[11px] text-muted-foreground">{hint}</span>}
      </span>
    </label>
  )

  return (
    <Popover open={open} onOpenChange={handleOpenChange}>
      <PopoverTrigger asChild>
        <Button
          variant="ghost"
          size="sm"
          className={cn(
            "h-10 w-10 shrink-0 rounded-full p-0 text-muted-foreground @2xl:h-8 @2xl:w-8 @2xl:rounded-md @2xl:text-foreground",
            open && "bg-accent text-foreground",
            className,
          )}
          title={t("chats.appearance.button")}
          aria-label={t("chats.appearance.button")}
        >
          <Palette className="h-[18px] w-[18px] @2xl:h-4 @2xl:w-4" aria-hidden="true" />
        </Button>
      </PopoverTrigger>
      <PopoverContent
        align="end"
        collisionPadding={12}
        className="flex max-h-[min(80vh,40rem)] w-[min(22rem,calc(100vw-1.5rem))] flex-col p-0"
      >
        {step === "edit" ? (
          <>
            <div className="border-b border-border px-4 py-3">
              <h2 className="text-sm font-semibold">{t("chats.appearance.title")}</h2>
              <p className="mt-0.5 text-[11px] text-muted-foreground">
                {t(theme === "dark" ? "chats.appearance.themeDark" : "chats.appearance.themeLight")} {t("chats.appearance.hint")}
              </p>
            </div>
            <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-3">
              <div>
                <p className="mb-1.5 text-xs font-medium text-foreground">{t("chats.appearance.templates")}</p>
                <div className="grid grid-cols-2 gap-2">
                  {APPEARANCE_TEMPLATES.map(({ id, labelKey, values }) => {
                    const template = values[theme]
                    const active = isTemplate(template)
                    return (
                      <button
                        key={id}
                        type="button"
                        onClick={() => update({ ...template })}
                        aria-pressed={active}
                        className={cn(
                          "flex flex-col gap-1.5 rounded-lg border border-border p-1.5 text-left outline-none transition-colors hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50",
                          active && "border-primary bg-primary/5",
                        )}
                      >
                        <span
                          aria-hidden="true"
                          className="relative isolate flex h-9 w-full flex-col justify-center gap-1 overflow-hidden rounded-md border border-black/10 px-1.5 dark:border-white/15"
                        >
                          <ChatBackgroundLayers appearance={template} className="-z-10" />
                          <span className="h-2 w-8 rounded-sm" style={{ backgroundColor: template.incoming_bubble ?? undefined }} />
                          <span className="ml-auto h-2 w-8 rounded-sm" style={{ backgroundColor: template.outgoing_bubble ?? undefined }} />
                        </span>
                        <span className="flex items-center gap-1.5 px-0.5 text-xs font-medium text-foreground">
                          <PlatformIcon type={id} className={cn("size-3.5 shrink-0", id === "whatsapp" ? "text-green-600 dark:text-green-400" : "text-sky-500 dark:text-sky-400")} aria-hidden="true" />
                          <span className="min-w-0 flex-1 truncate">{t(labelKey)}</span>
                          {active && <Check className="size-3.5 shrink-0 text-primary" aria-hidden="true" />}
                        </span>
                      </button>
                    )
                  })}
                </div>
              </div>
              <ColorRow
                label={t("chats.appearance.incoming")}
                value={effective.incoming_bubble}
                swatches={BUBBLE_SWATCHES}
                onChange={(value) => update({ incoming_bubble: value })}
              />
              <ColorRow
                label={t("chats.appearance.outgoing")}
                value={effective.outgoing_bubble}
                swatches={BUBBLE_SWATCHES}
                onChange={(value) => update({ outgoing_bubble: value })}
              />
              <ColorRow
                label={t("chats.appearance.backgroundColor")}
                value={effective.background_color}
                swatches={BACKGROUND_SWATCHES}
                onChange={(value) => update({ background_color: value })}
              />
              <fieldset className="space-y-2">
                <legend className="text-xs font-medium text-foreground">{t("chats.appearance.backgroundImage")}</legend>
                <div className="grid grid-cols-4 gap-2">
                  <button
                    type="button"
                    className={cn(TILE_CLASS, "grid place-items-center text-[10px] font-medium text-muted-foreground")}
                    onClick={() => update({ background: null })}
                    aria-pressed={effective.background === null}
                    title={t("chats.appearance.default")}
                  >
                    {t("chats.appearance.default")}
                    {effective.background === null && <SelectedMark />}
                  </button>
                  <button
                    type="button"
                    className={cn(TILE_CLASS, "grid place-items-center")}
                    onClick={() => update({ background: { kind: "none" } })}
                    aria-pressed={effective.background?.kind === "none"}
                    title={t("chats.appearance.none")}
                  >
                    <ChatBackgroundLayers appearance={backgroundPreview({ kind: "none" })} />
                    <span className="relative flex flex-col items-center gap-0.5 rounded bg-card/85 px-1 text-[10px] font-medium text-muted-foreground">
                      <Ban className="size-3.5" aria-hidden="true" />
                      {t("chats.appearance.none")}
                    </span>
                    {effective.background?.kind === "none" && <SelectedMark />}
                  </button>
                  {BACKGROUND_PRESETS.map((preset) => {
                    const choice: BackgroundChoice = { kind: "preset", preset }
                    const active = sameBackground(effective.background, choice)
                    return (
                      <button
                        key={preset}
                        type="button"
                        className={cn(TILE_CLASS, active && "border-primary")}
                        onClick={() => update({ background: choice })}
                        aria-pressed={active}
                        title={t(`chats.appearance.presets.${preset}`)}
                        aria-label={t(`chats.appearance.presets.${preset}`)}
                      >
                        <ChatBackgroundLayers appearance={backgroundPreview(choice)} className="[&>div]:!opacity-25" />
                        {active && <SelectedMark />}
                      </button>
                    )
                  })}
                  {effective.background?.kind === "image" && (
                    <div className={cn(TILE_CLASS, "border-primary")} title={t("chats.appearance.uploaded")}>
                      <ChatBackgroundLayers appearance={backgroundPreview(effective.background)} />
                      <SelectedMark />
                    </div>
                  )}
                  <button
                    type="button"
                    className={cn(TILE_CLASS, "grid place-items-center border-dashed text-[10px] font-medium text-muted-foreground hover:bg-accent")}
                    onClick={() => fileInputRef.current?.click()}
                    disabled={uploading}
                    title={t("chats.appearance.uploadHint")}
                  >
                    <span className="flex flex-col items-center gap-0.5">
                      {uploading ? (
                        <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                      ) : (
                        <ImagePlus className="size-4" aria-hidden="true" />
                      )}
                      {uploading ? t("chats.appearance.uploading") : t("chats.appearance.upload")}
                    </span>
                  </button>
                  <input
                    ref={fileInputRef}
                    type="file"
                    accept={BACKGROUND_IMAGE_TYPES.join(",")}
                    className="hidden"
                    onChange={(event) => void handleFile(event)}
                  />
                </div>
              </fieldset>
            </div>
            <div className="flex items-center gap-2 border-t border-border px-4 py-3">
              <Button variant="ghost" size="sm" className="mr-auto gap-1.5 px-2 text-muted-foreground" onClick={() => setStep("reset")}>
                <RotateCcw className="size-3.5" aria-hidden="true" />
                {t("chats.appearance.reset")}
              </Button>
              <Button variant="outline" size="sm" onClick={() => handleOpenChange(false)}>
                {t("chats.appearance.cancel")}
              </Button>
              <Button size="sm" onClick={() => setStep("save")} disabled={!hasChanges || uploading}>
                {t("chats.appearance.save")}
              </Button>
            </div>
          </>
        ) : (
          <>
            <div className="flex items-start gap-2 border-b border-border px-3 py-3">
              <Button
                variant="ghost"
                size="sm"
                className="h-7 w-7 shrink-0 p-0"
                onClick={() => setStep("edit")}
                aria-label={t("chats.appearance.back")}
              >
                <ArrowLeft className="size-4" aria-hidden="true" />
              </Button>
              <div className="min-w-0">
                <h2 className="text-sm font-semibold">
                  {t(step === "reset" ? "chats.appearance.resetTitle" : "chats.appearance.scopeTitle")}
                </h2>
                <p className="mt-0.5 text-[11px] text-muted-foreground">{t("chats.appearance.scopeHint")}</p>
              </div>
            </div>
            <div className="min-h-0 flex-1 space-y-3 overflow-y-auto px-3 py-3">
              {canManageTenant && (
                <div className="space-y-1.5">
                  <div role="radiogroup" className="grid grid-cols-2 gap-1 rounded-lg bg-muted p-1">
                    {(["user", "tenant"] as const).map((option) => (
                      <button
                        key={option}
                        type="button"
                        role="radio"
                        aria-checked={layer === option}
                        onClick={() => setLayer(option)}
                        className={cn(
                          "rounded-md px-2 py-1.5 text-xs font-medium text-muted-foreground outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50",
                          layer === option && "bg-background text-foreground shadow-xs",
                        )}
                      >
                        {t(option === "user" ? "chats.appearance.forMe" : "chats.appearance.forCompany")}
                      </button>
                    ))}
                  </div>
                  {layer === "tenant" && <p className="px-1 text-[11px] text-muted-foreground">{t("chats.appearance.companyHint")}</p>}
                </div>
              )}

              <div>
                {context.conversationId != null && scopeCheckbox("chat", t("chats.appearance.thisChat"))}
                {scopeCheckbox("general", t("chats.appearance.general"), t("chats.appearance.generalHint"))}
              </div>

              <div>
                <p className="px-1.5 pb-1 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">
                  {t("chats.appearance.categories")}
                </p>
                <div className="grid grid-cols-2">
                  {APPEARANCE_VIEWS.map((view) => scopeCheckbox(`view:${view}`, t(`chats.views.${view}`)))}
                </div>
              </div>

              <div>
                <p className="px-1.5 pb-1 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">
                  {t("chats.appearance.channels")}
                </p>
                {channels === null ? (
                  <p className="flex items-center gap-2 px-1.5 py-1 text-xs text-muted-foreground">
                    <Loader2 className="size-3.5 animate-spin" aria-hidden="true" />
                    {t("chats.appearance.channelsLoading")}
                  </p>
                ) : channels.length === 0 ? (
                  <p className="px-1.5 py-1 text-xs text-muted-foreground">{t("chats.appearance.channelsEmpty")}</p>
                ) : (
                  channels.map((channel) =>
                    scopeCheckbox(
                      `channel:${channel.id}`,
                      channel.name,
                      channel.id === context.channelId ? t("chats.appearance.currentChannel") : undefined,
                    ),
                  )
                )}
              </div>
            </div>
            <div className="flex items-center justify-end gap-2 border-t border-border px-3 py-3">
              <Button variant="outline" size="sm" onClick={() => setStep("edit")} disabled={submitting}>
                {t("chats.appearance.back")}
              </Button>
              <Button
                size="sm"
                variant={step === "reset" ? "destructive" : "default"}
                onClick={() => void submit()}
                disabled={submitting || selected.size === 0}
                className="gap-1.5"
              >
                {submitting && <Loader2 className="size-3.5 animate-spin" aria-hidden="true" />}
                {t(step === "reset" ? "chats.appearance.reset" : "chats.appearance.save")}
              </Button>
            </div>
          </>
        )}
      </PopoverContent>
    </Popover>
  )
}
