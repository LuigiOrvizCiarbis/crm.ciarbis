"use client"

import { useEffect, useMemo, useState } from "react"
import { Check, ChevronDown, ChevronRight, Loader2, MapPin, Pencil, Plus, Sparkles } from "lucide-react"

import { Button } from "@/components/ui/button"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { cn } from "@/lib/utils"
import type { ContactField } from "@/lib/api/contact-fields"
import {
  applySuggestedField,
  getSuggestedFields,
  SuggestedFieldAlreadyAddedError,
  type SuggestedField,
  type SuggestedIndustry,
} from "@/lib/api/suggested-fields"

interface SuggestedFieldsSectionProps {
  /** Campos de contacto actuales del tenant (para marcar los ya agregados). */
  fields: ContactField[]
  canManage: boolean
  /** Recarga los campos del tenant después de sumar uno. */
  onAdded: () => Promise<void> | void
  /** Abre el diálogo de edición de un campo ya agregado. */
  onEdit: (field: ContactField) => void
}

/**
 * Ajustes › Campos › Sugeridos: plantillas de campos por rubro. Los rubros y
 * sus campos vienen del back (tabla suggested_contact_fields); sumar un rubro
 * no requiere tocar este componente.
 */
export function SuggestedFieldsSection({ fields, canManage, onAdded, onEdit }: SuggestedFieldsSectionProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [industries, setIndustries] = useState<SuggestedIndustry[] | null>(null)
  const [error, setError] = useState(false)
  const [collapsed, setCollapsed] = useState<Record<string, boolean>>({})
  const [adding, setAdding] = useState<number | null>(null)

  useEffect(() => {
    let alive = true
    getSuggestedFields()
      .then((data) => { if (alive) setIndustries(data) })
      .catch(() => { if (alive) setError(true) })
    return () => { alive = false }
  }, [])

  // "Agregado" se calcula con los campos actuales: si el owner lo borra,
  // vuelve a aparecer el botón sin recargar los sugeridos.
  const addedField = useMemo(() => {
    return (suggestion: SuggestedField): ContactField | undefined => {
      const re = new RegExp(`^${suggestion.key.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}_\\d+$`)
      return fields.find((f) => f.key === suggestion.key) ?? fields.find((f) => re.test(f.key))
    }
  }, [fields])

  const add = async (suggestion: SuggestedField) => {
    setAdding(suggestion.id)
    try {
      await applySuggestedField(suggestion.id)
      await onAdded()
      addToast({ type: "success", title: t("fields.suggested.addedTitle", { label: suggestion.label }) })
    } catch (err) {
      if (err instanceof SuggestedFieldAlreadyAddedError) {
        await onAdded()
        addToast({ type: "info", title: t("fields.suggested.alreadyAdded") })
      } else {
        addToast({ type: "error", title: t("fields.suggested.error") })
      }
    } finally {
      setAdding(null)
    }
  }

  return (
    <section className="space-y-3 pt-2" aria-labelledby="suggested-fields-title">
      <div className="flex items-start gap-2">
        <Sparkles className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />
        <div className="min-w-0">
          <h3 id="suggested-fields-title" className="text-sm font-semibold">{t("fields.suggested.title")}</h3>
          <p className="text-xs text-muted-foreground">{t("fields.suggested.subtitle")}</p>
        </div>
      </div>

      {error ? (
        <p className="text-sm text-destructive">{t("fields.suggested.loadError")}</p>
      ) : industries === null ? (
        <div className="h-16 animate-pulse rounded-md bg-muted" aria-hidden />
      ) : industries.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t("fields.suggested.empty")}</p>
      ) : (
        <div className="space-y-2">
          {industries.map((industry) => {
            const isCollapsed = collapsed[industry.key] ?? false
            return (
              <div key={industry.key} className="rounded-lg border border-border">
                <button
                  type="button"
                  className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm font-medium hover:bg-muted/50"
                  aria-expanded={!isCollapsed}
                  onClick={() => setCollapsed((c) => ({ ...c, [industry.key]: !isCollapsed }))}
                >
                  {isCollapsed ? <ChevronRight className="size-4" /> : <ChevronDown className="size-4" />}
                  <span className="flex-1">{industry.label}</span>
                  <span className="text-xs font-normal text-muted-foreground">
                    {t("fields.suggested.fieldsCount", { count: String(industry.fields.length) })}
                  </span>
                </button>
                {isCollapsed ? null : (
                  <ul className="divide-y divide-border border-t border-border">
                    {industry.fields.map((suggestion) => {
                      const existing = addedField(suggestion)
                      const choices = suggestion.options?.choices ?? []
                      const isZone = suggestion.options?.picker === "zone"
                      return (
                        <li key={suggestion.id} className="flex items-start gap-3 px-3 py-2.5">
                          <div className="min-w-0 flex-1 space-y-1">
                            <p className="text-sm font-medium">{suggestion.label}</p>
                            {isZone ? (
                              <p className="flex items-center gap-1 text-xs text-muted-foreground">
                                <MapPin className="size-3" aria-hidden />
                                {suggestion.description ?? t("fields.suggested.zoneHint")}
                              </p>
                            ) : choices.length > 0 ? (
                              <div className="flex flex-wrap gap-1">
                                {choices.map((choice) => (
                                  <span key={choice} className="rounded-full border border-border bg-muted/40 px-2 py-0.5 text-xs text-muted-foreground">
                                    {choice}
                                  </span>
                                ))}
                              </div>
                            ) : null}
                          </div>
                          <div className="flex shrink-0 items-center gap-1">
                            {existing ? (
                              <>
                                <span className="inline-flex items-center gap-1 rounded-full bg-emerald-500/10 px-2 py-1 text-xs font-medium text-emerald-700 dark:text-emerald-400">
                                  <Check className="size-3" aria-hidden />
                                  {t("fields.suggested.added")}
                                </span>
                                {canManage ? (
                                  <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                    aria-label={`${t("fields.edit")} ${existing.label}`}
                                    onClick={() => onEdit(existing)}
                                  >
                                    <Pencil className="size-4" />
                                  </Button>
                                ) : null}
                              </>
                            ) : canManage ? (
                              <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={adding !== null}
                                onClick={() => add(suggestion)}
                                className={cn(adding === suggestion.id && "pointer-events-none")}
                              >
                                {adding === suggestion.id
                                  ? <Loader2 className="mr-1 size-4 animate-spin" />
                                  : <Plus className="mr-1 size-4" />}
                                {t("fields.suggested.add")}
                              </Button>
                            ) : null}
                          </div>
                        </li>
                      )
                    })}
                  </ul>
                )}
              </div>
            )
          })}
        </div>
      )}
    </section>
  )
}
