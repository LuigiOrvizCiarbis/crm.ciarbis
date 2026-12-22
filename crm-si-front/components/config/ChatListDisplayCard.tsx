"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { Building2, Check, Loader2, Rows3, UserRound } from "lucide-react"

import { SettingsBlock, SettingsHeadingLevelProvider } from "@/components/config/SettingsBlock"
import { ContactAvatar } from "@/components/contact-avatar"
import { useToast } from "@/components/Toast"
import { Label } from "@/components/ui/label"
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group"
import { useIsOwner } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { getContactFields } from "@/lib/api/contact-fields"
import { updateSidebarPreference, updateTenantChatListExtraField } from "@/lib/api/sidebar"
import {
  CHAT_LIST_EXTRA_FIELD_TYPES,
  CHAT_LIST_EXTRA_HIDDEN_STANDARD_KEYS,
  CHAT_LIST_EXTRA_NONE,
  resolveChatListExtraField,
} from "@/lib/chats/list-extra-field"
import { useAuthStore, type UserPreferences } from "@/store/useAuthStore"

/** Valores sólo de la UI (no se guardan así). */
const NONE = "__none__"
const COMPANY = "__company__"

type FieldOption = { value: string; label: string; sample: string }
type SaveStatus = "idle" | "saving" | "saved"

/**
 * Guarda al toque y en fila: dos clics seguidos no pueden llegar al back en otro orden.
 * Aplica el cambio enseguida en el store y lo deshace si el back lo rechaza.
 */
function useQueuedSave(
  save: (value: string | null) => Promise<{ error?: string }>,
  apply: (value: string | null) => void,
) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [status, setStatus] = useState<SaveStatus>("idle")
  const queue = useRef<Promise<unknown>>(Promise.resolve())
  const last = useRef(0)

  const run = (next: string | null, previous: string | null) => {
    const choice = ++last.current
    apply(next)
    setStatus("saving")
    queue.current = queue.current.then(async () => {
      const result = await save(next)
      if (choice !== last.current) return
      if (result.error) {
        apply(previous)
        setStatus("idle")
        addToast({ type: "error", title: t("settings.chatList.saveError"), description: result.error })
        return
      }
      setStatus("saved")
    })
  }

  return { status, run }
}

function SaveStatusLine({ status }: { status: SaveStatus }) {
  const { t } = useTranslation()
  if (status === "saving") {
    return (
      <p role="status" className="flex items-center gap-1.5 text-sm text-muted-foreground">
        <Loader2 className="size-4 animate-spin" aria-hidden="true" />
        {t("settings.chatList.saving")}
      </p>
    )
  }
  if (status === "saved") {
    return (
      <p role="status" className="flex items-center gap-1.5 text-sm text-emerald-700 dark:text-emerald-400">
        <Check className="size-4" aria-hidden="true" />
        {t("settings.chatList.saved")}
      </p>
    )
  }
  return null
}

function OptionsGrid({
  id,
  label,
  options,
  value,
  onChange,
}: {
  id: string
  label: string
  options: FieldOption[]
  value: string
  onChange: (value: string) => void
}) {
  return (
    <RadioGroup value={value} onValueChange={onChange} aria-label={label} className="grid gap-2 sm:grid-cols-2">
      {options.map((option) => (
        <Label
          key={option.value}
          htmlFor={`${id}-${option.value}`}
          className="flex cursor-pointer items-center gap-2.5 rounded-md border border-border px-3 py-2 text-sm font-normal transition-colors hover:bg-muted/50 has-[[data-state=checked]]:border-primary has-[[data-state=checked]]:bg-primary/5"
        >
          <RadioGroupItem id={`${id}-${option.value}`} value={option.value} />
          <span className="min-w-0 truncate">{option.label}</span>
        </Label>
      ))}
    </RadioGroup>
  )
}

/**
 * Ajustes › Lista de chats: qué dato del contacto se ve junto al nombre (mail, teléfono,
 * un campo fijo del contacto o uno personalizado).
 *
 * - Cada usuario elige el suyo; pisa al de la empresa.
 * - El Owner puede fijar uno para toda la empresa ("Para toda la empresa", sólo lo ve él).
 *   Si no lo fija, no hay ninguno por defecto.
 */
export function ChatListDisplayCard() {
  const { t } = useTranslation()
  const isOwner = useIsOwner()
  const own = useAuthStore((state) => state.user?.preferences?.chat_list_extra_field ?? null)
  const company = useAuthStore((state) => state.user?.tenant?.chat_list_extra_field ?? null)
  const updateUser = useAuthStore((state) => state.updateUser)
  const [fieldOptions, setFieldOptions] = useState<FieldOption[] | null>(null)
  const [fieldsFailed, setFieldsFailed] = useState(false)

  useEffect(() => {
    let cancelled = false
    getContactFields()
      .then((response) => {
        if (cancelled) return
        // Campos fijos del contacto (los que sume Contactos aparecen solos) y después los personalizados.
        const standard = (response.standard ?? [])
          .filter((field) => !CHAT_LIST_EXTRA_HIDDEN_STANDARD_KEYS.has(field.key) && CHAT_LIST_EXTRA_FIELD_TYPES.has(field.type))
          .map((field) => ({ value: field.key, label: field.label, sample: field.label }))
        const custom = response.data
          .filter((field) => CHAT_LIST_EXTRA_FIELD_TYPES.has(field.type))
          .map((field) => ({ value: field.key, label: field.label, sample: field.label }))
        setFieldOptions([...standard, ...custom])
      })
      .catch(() => {
        if (!cancelled) {
          setFieldOptions([])
          setFieldsFailed(true)
        }
      })
    return () => {
      cancelled = true
    }
  }, [])

  const baseOptions: FieldOption[] = [
    { value: "email", label: t("settings.chatList.email"), sample: "laura@ferreterianorte.com" },
    { value: "phone", label: t("settings.chatList.phone"), sample: "+54 9 11 5555-0000" },
    ...(fieldOptions ?? []),
  ]
  const labelOf = (key: string | null) => baseOptions.find((option) => option.value === key)?.label ?? null
  const known = (key: string | null) => key === null || fieldOptions === null || baseOptions.some((option) => option.value === key)

  // ---- Propio del usuario
  const applyOwn = (next: string | null) => {
    const user = useAuthStore.getState().user
    if (!user) return
    const preferences = { ...(user.preferences ?? {}) } as UserPreferences
    if (next === null) delete preferences.chat_list_extra_field
    else preferences.chat_list_extra_field = next
    updateUser({ preferences })
  }
  const ownSave = useQueuedSave((next) => updateSidebarPreference({ chat_list_extra_field: next }), applyOwn)

  // Con dato de empresa: «Como la empresa» (sin elección propia) y «Ninguno» (_none) son distintos.
  // Sin dato de empresa: «Ninguno» es no elegir nada (si el Owner pone uno después, lo ve).
  const ownOptions: FieldOption[] = [
    ...(company
      ? [{ value: COMPANY, label: t("settings.chatList.asCompany", { field: labelOf(company) ?? company }), sample: "" }]
      : []),
    { value: NONE, label: t("settings.chatList.none"), sample: "" },
    ...baseOptions,
  ]
  const ownValue = own === null ? (company ? COMPANY : NONE) : own === CHAT_LIST_EXTRA_NONE ? NONE : own
  const ownMissing = own !== CHAT_LIST_EXTRA_NONE && !known(own)
  const chooseOwn = (next: string) => {
    const stored = next === COMPANY ? null : next === NONE ? (company ? CHAT_LIST_EXTRA_NONE : null) : next
    ownSave.run(stored, own)
  }

  const effective = resolveChatListExtraField(own, company)
  const preview = effective ? baseOptions.find((option) => option.value === effective) : undefined

  // ---- Por defecto de la empresa (sólo Owner)
  const applyCompany = (next: string | null) => {
    const user = useAuthStore.getState().user
    if (!user?.tenant) return
    updateUser({ tenant: { ...user.tenant, chat_list_extra_field: next } })
  }
  const companySave = useQueuedSave((next) => updateTenantChatListExtraField(next), applyCompany)
  const companyOptions: FieldOption[] = [{ value: NONE, label: t("settings.chatList.companyNone"), sample: "" }, ...baseOptions]
  const companyMissing = !known(company)
  const chooseCompany = (next: string) => companySave.run(next === NONE ? null : next, company)

  const loading = (
    <div role="status" className="flex items-center gap-2 text-sm text-muted-foreground">
      <Loader2 className="size-4 animate-spin" aria-hidden="true" />
      {t("settings.chatList.loading")}
    </div>
  )

  return (
    <SettingsBlock
      title={t("settings.pages.chatList.title")}
      description={t("settings.chatList.pageDescription")}
      icon={Rows3}
      measure="prose"
    >
      {/* Dos secciones (h2) dentro de la página: lo propio y, sólo para el Owner, lo de la empresa. */}
      <SettingsHeadingLevelProvider level="section">
        <div className="space-y-10">
          <SettingsBlock
            title={t("settings.chatList.title")}
            description={t("settings.chatList.description")}
            icon={UserRound}
            measure="prose"
          >
            <div className="space-y-5">
              {/* Vista previa de una fila de la lista con el dato que se ve hoy. */}
              <div className="flex items-center gap-2.5 rounded-lg border border-border bg-card px-3 py-2.5" aria-hidden="true">
                <ContactAvatar contactId={7} name="Laura Méndez" className="size-9 shrink-0" />
                <div className="min-w-0 flex-1">
                  <div className="flex min-w-0 items-center gap-1.5">
                    <span className="truncate text-sm font-bold">Laura Méndez</span>
                    {preview && <span className="min-w-0 truncate text-xs text-muted-foreground">· {preview.sample}</span>}
                  </div>
                  <p className="truncate text-xs text-muted-foreground">{t("settings.chatList.previewMessage")}</p>
                </div>
              </div>

              {fieldOptions === null ? (
                loading
              ) : (
                <OptionsGrid
                  id="chat-list-extra"
                  label={t("settings.chatList.title")}
                  options={ownOptions}
                  value={ownMissing ? (company ? COMPANY : NONE) : ownValue}
                  onChange={chooseOwn}
                />
              )}

              {fieldsFailed && <p className="text-sm text-muted-foreground">{t("settings.chatList.fieldsLoadError")}</p>}
              {ownMissing && <p className="text-sm text-amber-700 dark:text-amber-400">{t("settings.chatList.missing")}</p>}

              <p className="text-sm text-muted-foreground">
                {t("settings.chatList.hint")}{" "}
                <Link href="/configuracion/campos" className="font-medium text-primary underline-offset-2 hover:underline">
                  {t("settings.chatList.hintLink")}
                </Link>
              </p>

              <SaveStatusLine status={ownSave.status} />
            </div>
          </SettingsBlock>

          {isOwner && (
            <SettingsBlock
              title={t("settings.chatList.companyTitle")}
              description={t("settings.chatList.companyDescription")}
              icon={Building2}
              measure="prose"
            >
              <div className="space-y-5">
                {fieldOptions === null ? (
                  loading
                ) : (
                  <OptionsGrid
                    id="chat-list-extra-company"
                    label={t("settings.chatList.companyTitle")}
                    options={companyOptions}
                    value={companyMissing || company === null ? NONE : company}
                    onChange={chooseCompany}
                  />
                )}
                {companyMissing && <p className="text-sm text-amber-700 dark:text-amber-400">{t("settings.chatList.companyMissing")}</p>}
                <SaveStatusLine status={companySave.status} />
              </div>
            </SettingsBlock>
          )}
        </div>
      </SettingsHeadingLevelProvider>
    </SettingsBlock>
  )
}
