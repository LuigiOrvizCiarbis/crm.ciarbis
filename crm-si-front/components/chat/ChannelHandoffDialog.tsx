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
import { Label } from "@/components/ui/label"
import { Switch } from "@/components/ui/switch"
import type { Channel } from "@/data/types"
import type { ChannelHandoffSettings } from "@/lib/api/channels"
import { useTranslation } from "@/hooks/useTranslation"

interface ChannelHandoffDialogProps {
  channel: Channel | null
  onOpenChange: (open: boolean) => void
  onSave: (channelId: number, settings: ChannelHandoffSettings) => Promise<void>
}

/**
 * Derivaciones a humano de un canal de WhatsApp: si se avisa por WhatsApp al
 * número del canal (sólo números en la app WhatsApp Business). Quién recibe la
 * derivación no se configura acá: el responsable del chat y el del canal.
 */
export function ChannelHandoffDialog({ channel, onOpenChange, onSave }: ChannelHandoffDialogProps) {
  const { t } = useTranslation()

  return (
    <Dialog open={channel !== null} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{t("chats.handoffSettings.title")}</DialogTitle>
          <DialogDescription>
            {t("chats.handoffSettings.description", { name: channel?.name ?? "" })}
          </DialogDescription>
        </DialogHeader>
        {/* key: el formulario arranca de cero con los valores de cada canal. */}
        {channel && (
          <HandoffSettingsForm key={channel.id} channel={channel} onClose={() => onOpenChange(false)} onSave={onSave} />
        )}
      </DialogContent>
    </Dialog>
  )
}

function HandoffSettingsForm({
  channel,
  onClose,
  onSave,
}: {
  channel: Channel
  onClose: () => void
  onSave: ChannelHandoffDialogProps["onSave"]
}) {
  const { t } = useTranslation()
  const [alertEnabled, setAlertEnabled] = useState(channel.handoff_whatsapp_alert_enabled ?? true)
  const [saving, setSaving] = useState(false)

  // null = todavía no se pudo consultar a Meta: el envío lo verifica antes de
  // mandar la alerta, así que sólo se bloquea cuando Meta ya dijo que no.
  const onBusinessApp = channel.whatsapp_config?.is_on_biz_app !== false

  const save = async () => {
    if (saving) return
    setSaving(true)
    try {
      await onSave(channel.id, { handoff_whatsapp_alert_enabled: alertEnabled })
      onClose()
    } catch {
      // El error ya lo informa quien guarda; el diálogo queda abierto.
    } finally {
      setSaving(false)
    }
  }

  return (
    <>
      <div className="space-y-5">
        <p className="text-sm text-muted-foreground">
          {t("chats.handoffSettings.recipients", { name: channel.responsible?.name ?? "—" })}
        </p>

        <div className="flex items-start justify-between gap-4">
          <div className="space-y-1">
            <Label htmlFor="handoff-whatsapp-alert">{t("chats.handoffSettings.whatsappAlert")}</Label>
            <p className="text-xs text-muted-foreground">
              {onBusinessApp
                ? t("chats.handoffSettings.whatsappAlertHint")
                : t("chats.handoffSettings.whatsappAlertUnavailable")}
            </p>
          </div>
          <Switch
            id="handoff-whatsapp-alert"
            checked={onBusinessApp && alertEnabled}
            onCheckedChange={setAlertEnabled}
            disabled={!onBusinessApp}
          />
        </div>
      </div>

      <DialogFooter>
        <Button variant="outline" onClick={onClose} disabled={saving}>
          {t("chats.cancel")}
        </Button>
        <Button onClick={() => void save()} disabled={saving}>
          {saving && <Loader2 className="mr-1.5 size-4 animate-spin" />}
          {t("chats.save")}
        </Button>
      </DialogFooter>
    </>
  )
}
