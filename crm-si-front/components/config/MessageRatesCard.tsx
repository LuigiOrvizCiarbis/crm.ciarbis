"use client"

import { useEffect, useState, type FormEvent } from "react"
import { Coins, Loader2, Plus, Trash2 } from "lucide-react"
import { SettingsBlock } from "@/components/config/SettingsBlock"
import { useToast } from "@/components/Toast"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { useTranslation } from "@/hooks/useTranslation"
import { getMessageRates, updateMessageRates, type MessageRateRow } from "@/lib/api/message-costs"

const CATEGORIES = ["marketing", "utility", "authentication"] as const
type Category = (typeof CATEGORIES)[number]

type FormRow = { key: number; country: string } & Record<Category, string>

const OTHER = "*"

let nextKey = 1
const toForm = (rates: MessageRateRow[]): FormRow[] =>
  rates.map((rate) => ({
    key: nextKey++,
    country: rate.country,
    marketing: String(rate.marketing),
    utility: String(rate.utility),
    authentication: String(rate.authentication),
  }))

/** "0,0618" o "0.0618" → número; vacío o inválido → NaN. */
const parsePrice = (raw: string) => (raw.trim() === "" ? Number.NaN : Number(raw.trim().replace(",", ".")))

/**
 * Tarifas en US$ por país y categoría con las que Métricas › Mensajes y costos estima lo que Meta
 * no informó. La fila "Resto de los países" es obligatoria y no se borra.
 */
export function MessageRatesCard() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [rows, setRows] = useState<FormRow[]>([])
  const [customized, setCustomized] = useState(false)
  const [loading, setLoading] = useState(true)
  const [loadFailed, setLoadFailed] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)
  const [saving, setSaving] = useState(false)
  const [dirty, setDirty] = useState(false)

  useEffect(() => {
    let cancelled = false
    setLoading(true)
    setLoadFailed(false)
    getMessageRates()
      .then((data) => {
        if (cancelled) return
        setRows(toForm(data.rates))
        setCustomized(data.customized)
        setDirty(false)
      })
      .catch(() => { if (!cancelled) setLoadFailed(true) })
      .finally(() => { if (!cancelled) setLoading(false) })
    return () => { cancelled = true }
  }, [reloadKey])

  const update = (key: number, patch: Partial<FormRow>) => {
    setRows((current) => current.map((row) => (row.key === key ? { ...row, ...patch } : row)))
    setDirty(true)
  }

  const countries = rows.map((row) => row.country)
  const invalidCountry = (row: FormRow) =>
    row.country !== OTHER && (!/^[A-Z]{2}$/.test(row.country) || countries.filter((country) => country === row.country).length > 1)
  const invalidPrice = (raw: string) => {
    const value = parsePrice(raw)
    return Number.isNaN(value) || value < 0 || value > 10
  }
  const hasErrors = rows.some((row) => invalidCountry(row) || CATEGORIES.some((category) => invalidPrice(row[category])))

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (hasErrors) return
    setSaving(true)
    try {
      const data = await updateMessageRates(rows.map((row) => ({
        country: row.country,
        marketing: parsePrice(row.marketing),
        utility: parsePrice(row.utility),
        authentication: parsePrice(row.authentication),
      })))
      setRows(toForm(data.rates))
      setCustomized(data.customized)
      setDirty(false)
      addToast({ type: "success", title: t("settings.messageRates.saved") })
    } catch (error) {
      addToast({ type: "error", title: t("settings.messageRates.saveError"), description: error instanceof Error ? error.message : undefined })
    } finally {
      setSaving(false)
    }
  }

  // "Resto de los países" siempre al final.
  const ordered = [...rows.filter((row) => row.country !== OTHER), ...rows.filter((row) => row.country === OTHER)]

  return (
    <SettingsBlock title={t("settings.messageRates.title")} description={t("settings.messageRates.description")} icon={Coins}>
      {loading ? (
        <div className="space-y-2">
          {Array.from({ length: 5 }, (_, index) => <Skeleton key={index} className="h-9 w-full" />)}
        </div>
      ) : loadFailed ? (
        <div role="alert" className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
          {t("settings.messageRates.loadError")}
          <Button variant="outline" size="sm" onClick={() => setReloadKey((key) => key + 1)}>{t("settings.goals.retry")}</Button>
        </div>
      ) : (
        <form onSubmit={submit} className="space-y-4">
          {!customized && <p className="text-xs text-muted-foreground">{t("settings.messageRates.usingDefaults")}</p>}
          <div className="overflow-x-auto">
            <table className="w-full min-w-[32rem] text-sm">
              <thead>
                <tr className="text-left text-xs text-muted-foreground">
                  <th scope="col" className="pb-2 pr-3 font-medium">{t("settings.messageRates.country")}</th>
                  {CATEGORIES.map((category) => (
                    <th key={category} scope="col" className="pb-2 pr-3 font-medium">{t(`settings.messageRates.categories.${category}`)}</th>
                  ))}
                  <th scope="col" className="pb-2"><span className="sr-only">{t("settings.messageRates.actions")}</span></th>
                </tr>
              </thead>
              <tbody>
                {ordered.map((row) => {
                  const isOther = row.country === OTHER
                  return (
                    <tr key={row.key}>
                      <td className="py-1 pr-3">
                        {isOther ? (
                          <span className="text-sm">{t("settings.messageRates.otherCountries")}</span>
                        ) : (
                          <Input
                            value={row.country}
                            onChange={(event) => update(row.key, { country: event.target.value.toUpperCase().slice(0, 2) })}
                            placeholder="AR"
                            aria-label={t("settings.messageRates.country")}
                            aria-invalid={invalidCountry(row) || undefined}
                            className="h-8 w-20 uppercase"
                          />
                        )}
                      </td>
                      {CATEGORIES.map((category) => (
                        <td key={category} className="py-1 pr-3">
                          <div className="flex items-center gap-1">
                            <span className="text-xs text-muted-foreground" aria-hidden="true">US$</span>
                            <Input
                              inputMode="decimal"
                              value={row[category]}
                              onChange={(event) => update(row.key, { [category]: event.target.value } as Partial<FormRow>)}
                              aria-label={`${t(`settings.messageRates.categories.${category}`)} · ${isOther ? t("settings.messageRates.otherCountries") : row.country}`}
                              aria-invalid={invalidPrice(row[category]) || undefined}
                              className="h-8 w-24 tabular-nums"
                            />
                          </div>
                        </td>
                      ))}
                      <td className="py-1 text-right">
                        {!isOther && (
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-8"
                            onClick={() => { setRows((current) => current.filter((item) => item.key !== row.key)); setDirty(true) }}
                            aria-label={t("settings.messageRates.remove", { country: row.country || "—" })}
                          >
                            <Trash2 className="size-4" aria-hidden="true" />
                          </Button>
                        )}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
          <p className="text-xs text-muted-foreground">{t("settings.messageRates.hint")}</p>
          <div className="flex flex-wrap items-center gap-2">
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                setRows((current) => [...current, { key: nextKey++, country: "", marketing: "0", utility: "0", authentication: "0" }])
                setDirty(true)
              }}
            >
              <Plus className="mr-1.5 size-4" aria-hidden="true" />
              {t("settings.messageRates.add")}
            </Button>
            <Button type="submit" size="sm" disabled={!dirty || saving || hasErrors} className="ml-auto">
              {saving && <Loader2 className="mr-1.5 size-4 animate-spin" aria-hidden="true" />}
              {t("settings.messageRates.save")}
            </Button>
          </div>
        </form>
      )}
    </SettingsBlock>
  )
}
