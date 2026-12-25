"use client"

import { useState } from "react"
import { Loader2 } from "lucide-react"

import { Button } from "@/components/ui/button"
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group"
import { useToast } from "@/components/Toast"
import { useBulkProgress } from "@/hooks/useBulkProgress"
import { useTranslation } from "@/hooks/useTranslation"
import { bulkUpdateContactType, CONTACT_TYPES, isContactType, type ContactType } from "@/lib/api/contacts"
import { useContactTypeLabel } from "./ContactType"

interface BulkTypeDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  selectedIds: number[]
  onSuccess: (failedIds: number[]) => void
}

export function BulkTypeDialog({ open, onOpenChange, selectedIds, onSuccess }: BulkTypeDialogProps) {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const typeLabel = useContactTypeLabel()
  const [type, setType] = useState<ContactType | null>(null)
  const [customerSince, setCustomerSince] = useState("")
  const [submitting, setSubmitting] = useState(false)
  const progress = useBulkProgress()

  const handleApply = async () => {
    if (!type || selectedIds.length === 0 || submitting) return
    setSubmitting(true)
    try {
      const result = await bulkUpdateContactType(
        {
          ids: selectedIds,
          contact_type: type,
          // Sin fecha no se manda: a quien ya era cliente se le conserva la que tenía.
          ...(type === "customer" && customerSince ? { customer_since: customerSince } : {}),
        },
        progress.onProgress,
      )
      if (result.failed > 0) {
        addToast({
          type: "info",
          title: t("contactsPage.bulk.fields.result.partial", { updated: result.updated, failed: result.failed }),
          description: result.failures.slice(0, 3).map((failure) => failure.reason).join(" "),
        })
      } else {
        addToast({ type: "success", title: t("contactsPage.bulk.fields.result.success", { updated: result.updated }) })
      }
      onOpenChange(false)
      onSuccess(result.failures.map((failure) => failure.id))
    } catch (error) {
      addToast({
        type: "error",
        title: t("contactsPage.bulk.type.error"),
        description: error instanceof Error ? error.message : "",
      })
    } finally {
      setSubmitting(false)
      progress.reset()
    }
  }

  return (
    <Dialog open={open} onOpenChange={(next) => !submitting && onOpenChange(next)}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{t("contactsPage.bulk.type.title")}</DialogTitle>
          <DialogDescription>{t("contactsPage.bulk.fields.subtitle", { count: selectedIds.length })}</DialogDescription>
        </DialogHeader>

        <RadioGroup
          value={type ?? ""}
          onValueChange={(value) => isContactType(value) && setType(value)}
          aria-label={t("contactType.label")}
          className="gap-2"
        >
          {CONTACT_TYPES.map((option) => (
            <Label key={option} htmlFor={`bulk-type-${option}`} className="flex cursor-pointer items-center gap-3 rounded-lg border bg-card p-3 font-normal">
              <RadioGroupItem id={`bulk-type-${option}`} value={option} disabled={submitting} />
              <span className="font-medium">{typeLabel(option)}</span>
            </Label>
          ))}
        </RadioGroup>

        {type === "customer" && (
          <div className="space-y-1.5">
            <Label htmlFor="bulk-type-customer-since">{t("contactType.customerSinceOptional")}</Label>
            <Input
              id="bulk-type-customer-since"
              type="date"
              value={customerSince}
              disabled={submitting}
              onChange={(event) => setCustomerSince(event.target.value)}
            />
            <p className="text-xs text-muted-foreground">{t("contactType.customerSinceHint")}</p>
          </div>
        )}

        {progress.label && <p className="text-xs text-muted-foreground">{t("contactsPage.bulk.keepOpen")}</p>}

        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={submitting}>{t("contactsPage.bulk.dialog.cancel")}</Button>
          <Button onClick={() => void handleApply()} disabled={submitting || !type}>
            {submitting ? <Loader2 className="mr-2 size-4 animate-spin" /> : null}
            <span aria-live="polite" className="tabular-nums">{progress.label ?? t("contactsPage.bulk.fields.apply")}</span>
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
