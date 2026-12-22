"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { Check, Loader2, Rows3 } from "lucide-react"

import { SettingsBlock } from "@/components/config/SettingsBlock"
import { ContactAvatar } from "@/components/contact-avatar"
import { useToast } from "@/components/Toast"
import { Label } from "@/components/ui/label"
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group"
import { useTranslation } from "@/hooks/useTranslation"
import { getContactFields, type ContactField } from "@/lib/api/contact-fields"
import { updateSidebarPreference } from "@/lib/api/sidebar"
import { CHAT_LIST_EXTRA_FIELD_TYPES } from "@/lib/chats/list-extra-field"
import { useAuthStore, type UserPreferences } from "@/store/useAuthStore"

const NONE = "__none__"

/**
 * Ajustes › Lista de chats: qué dato del contacto se ve junto al nombre
 * (mail, teléfono o un campo personalizado como apellido, empresa o puesto).
 * Es preferencia de cada usuario: no cambia lo que ven los demás.
 */
export function ChatListDisplayCard() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const current = useAuthStore((state) => state.user?.preferences?.chat_list_extra_field ?? null)
  const [fields, setFields] = useState<ContactField[] | null>(null)
  const [fieldsFailed, setFieldsFailed] = useState(false)
  const [status, setStatus] = useState<"idle" | "saving" | "saved">("idle")
  const updateUser = useAuthStore((state) => state.updateUser)
  const applyLocally = (next: string | null) => {
    const user = useAuthStore.getState().user
    if (!user) return
    const preferences = { ...(user.preferences ?? {}) } as UserPreferences
    if (next === null) delete preferences.chat_list_extra_field
    else preferences.chat_list_extra_field = next
    updateUser({ preferences })
  }

  useEffect(() => {
    let cancelled = false
    getContactFields()
      .then((response) => {
        if (!cancelled) setFields(response.data.filter((field) => CHAT_LIST_EXTRA_FIELD_TYPES.has(field.type)))
      })
      .catch(() => {
        if (!cancelled) {
          setFields([])
          setFieldsFailed(true)
        }
      })
    return () => {
      cancelled = true
    }
  }, [])

  const options: { value: string; label: string; sample: string }[] = [
    { value: NONE, label: t("settings.chatList.none"), sample: "" },
    { value: "email", label: t("settings.chatList.email"), sample: "laura@ferreterianorte.com" },
    { value: "phone", label: t("settings.chatList.phone"), sample: "+54 9 11 5555-0000" },
    ...(fields ?? []).map((field) => ({ value: field.key, label: field.label, sample: field.label })),
  ]
  const value = current ?? NONE
  // Un campo que ya no existe (o de otro workspace) no se muestra en la lista: se ofrece volver a «Ninguno».
  const missing = current !== null && fields !== null && !options.some((option) => option.value === current)
  const selected = options.find((option) => option.value === value)

  // Se guarda al toque (sin el debounce del ancho del menú): si la persona sale enseguida de la página, no se pierde.
  // Los guardados van en fila: dos clics seguidos no pueden llegar al back en otro orden.
  const saveQueue = useRef<Promise<unknown>>(Promise.resolve())
  const lastChoice = useRef(0)
  const choose = (next: string) => {
    const previous = current
    const chosen = next === NONE ? null : next
    const choice = ++lastChoice.current
    applyLocally(chosen)
    setStatus("saving")
    saveQueue.current = saveQueue.current.then(async () => {
      const result = await updateSidebarPreference({ chat_list_extra_field: chosen })
      if (choice !== lastChoice.current) return
      if (result.error) {
        applyLocally(previous)
        setStatus("idle")
        addToast({ type: "error", title: t("settings.chatList.saveError"), description: result.error })
        return
      }
      setStatus("saved")
    })
  }

  return (
    <SettingsBlock
      title={t("settings.chatList.title")}
      description={t("settings.chatList.description")}
      icon={Rows3}
      measure="prose"
    >
      <div className="space-y-5">
        {/* Vista previa de una fila de la lista. */}
        <div className="flex items-center gap-2.5 rounded-lg border border-border bg-card px-3 py-2.5" aria-hidden="true">
          <ContactAvatar contactId={7} name="Laura Méndez" className="size-9 shrink-0" />
          <div className="min-w-0 flex-1">
            <div className="flex min-w-0 items-center gap-1.5">
              <span className="truncate text-sm font-bold">Laura Méndez</span>
              {selected && selected.value !== NONE && (
                <span className="min-w-0 truncate text-xs text-muted-foreground">· {selected.sample}</span>
              )}
            </div>
            <p className="truncate text-xs text-muted-foreground">{t("settings.chatList.previewMessage")}</p>
          </div>
        </div>

        {fields === null ? (
          <div role="status" className="flex items-center gap-2 text-sm text-muted-foreground">
            <Loader2 className="size-4 animate-spin" aria-hidden="true" />
            {t("settings.chatList.loading")}
          </div>
        ) : (
          <RadioGroup value={missing ? NONE : value} onValueChange={choose} aria-label={t("settings.chatList.title")} className="grid gap-2 sm:grid-cols-2">
            {options.map((option) => (
              <Label
                key={option.value}
                htmlFor={`chat-list-extra-${option.value}`}
                className="flex cursor-pointer items-center gap-2.5 rounded-md border border-border px-3 py-2 text-sm font-normal transition-colors hover:bg-muted/50 has-[[data-state=checked]]:border-primary has-[[data-state=checked]]:bg-primary/5"
              >
                <RadioGroupItem id={`chat-list-extra-${option.value}`} value={option.value} />
                <span className="min-w-0 truncate">{option.label}</span>
              </Label>
            ))}
          </RadioGroup>
        )}

        {fieldsFailed && <p className="text-sm text-muted-foreground">{t("settings.chatList.fieldsLoadError")}</p>}
        {missing && <p className="text-sm text-amber-700 dark:text-amber-400">{t("settings.chatList.missing")}</p>}

        <p className="text-sm text-muted-foreground">
          {t("settings.chatList.hint")}{" "}
          <Link href="/configuracion/campos" className="font-medium text-primary underline-offset-2 hover:underline">
            {t("settings.chatList.hintLink")}
          </Link>
        </p>

        {status === "saving" && (
          <p role="status" className="flex items-center gap-1.5 text-sm text-muted-foreground">
            <Loader2 className="size-4 animate-spin" aria-hidden="true" />
            {t("settings.chatList.saving")}
          </p>
        )}
        {status === "saved" && (
          <p role="status" className="flex items-center gap-1.5 text-sm text-emerald-700 dark:text-emerald-400">
            <Check className="size-4" aria-hidden="true" />
            {t("settings.chatList.saved")}
          </p>
        )}
      </div>
    </SettingsBlock>
  )
}
