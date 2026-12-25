"use client"

import { useState } from "react"
import { Filter, Loader2, X } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { useToast } from "@/components/Toast"
import { usePermission } from "@/hooks/usePermission"
import { useTranslation } from "@/hooks/useTranslation"
import { CONTACT_TYPES, isContactType, updateContact, type Contact, type ContactType, type ContactUpdate } from "@/lib/api/contacts"
import { cn } from "@/lib/utils"

const TYPE_CLASS: Record<ContactType, string> = {
  lead: "border-sky-200 bg-sky-50 text-sky-700 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-300",
  customer: "border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-300",
  other: "border-border bg-muted text-muted-foreground",
}

export function useContactTypeLabel(): (type: ContactType) => string {
  const { t } = useTranslation()
  return (type) => t(`contactType.values.${type}`)
}

export function ContactTypeBadge({ type, className }: { type: ContactType; className?: string }) {
  const label = useContactTypeLabel()
  return (
    <Badge variant="outline" className={cn(TYPE_CLASS[type], className)}>
      {label(type)}
    </Badge>
  )
}

interface ContactTypeSelectProps {
  value: ContactType
  onChange: (type: ContactType) => void
  disabled?: boolean
  id?: string
  className?: string
}

export function ContactTypeSelect({ value, onChange, disabled, id, className }: ContactTypeSelectProps) {
  const { t } = useTranslation()
  const label = useContactTypeLabel()
  return (
    <Select value={value} onValueChange={(next) => isContactType(next) && onChange(next)} disabled={disabled}>
      <SelectTrigger id={id} className={className} aria-label={t("contactType.label")}>
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {CONTACT_TYPES.map((type) => (
          <SelectItem key={type} value={type}>{label(type)}</SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}

type ContactTypeFields = Pick<Contact, "contact_type" | "contact_type_set_by" | "customer_since">

interface ContactTypeEditorProps {
  contactId: number
  value: ContactTypeFields
  onSaved: (fields: ContactTypeFields) => void
}

/**
 * Tipo de contacto editable (y "Cliente desde" si es cliente). Guarda al
 * cambiar con PUT /api/contacts/{id}; sin `contacts.update` queda de lectura.
 */
export function ContactTypeEditor({ contactId, value, onSaved }: ContactTypeEditorProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const canUpdate = usePermission("contacts.update")
  const [saving, setSaving] = useState(false)
  const [sinceDraft, setSinceDraft] = useState(value.customer_since ?? "")
  const [syncedSince, setSyncedSince] = useState(value.customer_since)
  if (syncedSince !== value.customer_since) {
    setSyncedSince(value.customer_since)
    setSinceDraft(value.customer_since ?? "")
  }

  const save = async (updates: ContactUpdate) => {
    setSaving(true)
    try {
      const updated = await updateContact(contactId, updates)
      onSaved({
        contact_type: updated.contact_type,
        contact_type_set_by: updated.contact_type_set_by,
        customer_since: updated.customer_since,
      })
      addToast({ type: "success", title: t("contactType.saved") })
    } catch (error) {
      setSinceDraft(value.customer_since ?? "")
      addToast({ type: "error", title: t("contactType.saveError"), description: error instanceof Error ? error.message : "" })
    } finally {
      setSaving(false)
    }
  }

  const commitSince = () => {
    const next = sinceDraft || null
    if (next === value.customer_since) return
    void save({ contact_type: "customer", customer_since: next })
  }

  return (
    <div className="space-y-2 rounded-lg border bg-muted/20 p-3">
      <div className="flex items-center justify-between gap-2">
        <Label htmlFor={`contact-type-${contactId}`} className="text-xs font-normal text-muted-foreground">
          {t("contactType.label")}
        </Label>
        {saving && <Loader2 className="h-3.5 w-3.5 animate-spin text-muted-foreground" aria-hidden="true" />}
      </div>
      {canUpdate ? (
        <ContactTypeSelect
          id={`contact-type-${contactId}`}
          value={value.contact_type}
          disabled={saving}
          onChange={(type) => {
            if (type !== value.contact_type) void save({ contact_type: type })
          }}
          className="h-9 w-full"
        />
      ) : (
        <ContactTypeBadge type={value.contact_type} />
      )}
      {value.contact_type === "customer" && value.contact_type_set_by === "system" && (
        <p className="text-xs text-muted-foreground">{t("contactType.setBySystem")}</p>
      )}
      {value.contact_type === "customer" && (
        <div className="space-y-1.5 pt-1">
          <Label htmlFor={`customer-since-${contactId}`} className="text-xs font-normal text-muted-foreground">
            {t("contactType.customerSince")}
          </Label>
          {canUpdate ? (
            <Input
              id={`customer-since-${contactId}`}
              type="date"
              value={sinceDraft}
              disabled={saving}
              onChange={(event) => setSinceDraft(event.target.value)}
              onBlur={commitSince}
              className="h-9"
            />
          ) : (
            <p className="text-sm">{value.customer_since ?? "—"}</p>
          )}
          {!value.customer_since && <p className="text-xs text-muted-foreground">{t("contactType.customerSinceHint")}</p>}
        </div>
      )}
    </div>
  )
}

/** Agrega o quita un tipo de la selección, siempre en el orden de CONTACT_TYPES. */
export function toggleContactType(selected: ContactType[], type: ContactType): ContactType[] {
  return CONTACT_TYPES.filter((item) => (item === type ? !selected.includes(item) : selected.includes(item)))
}

interface ContactTypeFilterMenuProps {
  selected: ContactType[]
  onChange: (types: ContactType[]) => void
  align?: "start" | "center" | "end"
  triggerClassName?: string
}

/** Multi-selección de tipos; vacío = sin filtro. Mismo formato que el filtro de etiquetas. */
export function ContactTypeFilterMenu({ selected, onChange, align = "end", triggerClassName }: ContactTypeFilterMenuProps) {
  const { t } = useTranslation()
  const label = useContactTypeLabel()

  return (
    <div className="flex items-center gap-2">
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button variant="outline" size="sm" className={cn("gap-2 bg-transparent", triggerClassName)}>
            <Filter className="h-4 w-4" aria-hidden="true" />
            {t("contactType.label")}
            {selected.length > 0 && (
              <span className="rounded-full bg-primary px-1.5 py-0.5 text-[10px] font-semibold text-primary-foreground">
                {selected.length}
              </span>
            )}
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align={align} className="w-56">
          <DropdownMenuLabel>{t("contactType.filterTitle")}</DropdownMenuLabel>
          <DropdownMenuSeparator />
          {CONTACT_TYPES.map((type) => (
            <DropdownMenuCheckboxItem
              key={type}
              checked={selected.includes(type)}
              onCheckedChange={() => onChange(toggleContactType(selected, type))}
              onSelect={(event) => event.preventDefault()}
            >
              {label(type)}
            </DropdownMenuCheckboxItem>
          ))}
        </DropdownMenuContent>
      </DropdownMenu>
      {selected.length > 0 && (
        <Button
          type="button"
          variant="ghost"
          size="sm"
          className="h-8 px-2 text-muted-foreground"
          onClick={() => onChange([])}
          aria-label={t("contactType.clearFilter")}
        >
          <X className="h-4 w-4" aria-hidden="true" />
        </Button>
      )}
    </div>
  )
}
