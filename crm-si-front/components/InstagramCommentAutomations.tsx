"use client"

import { useCallback, useEffect, useMemo, useState, type ReactNode } from "react"
import { ArrowRight, Instagram, Loader2, Pause, Pencil, Play, Plus, Trash2, Zap } from "lucide-react"
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from "@/components/ui/alert-dialog"
import { Badge } from "@/components/ui/badge"
import { Button, buttonVariants } from "@/components/ui/button"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { Input } from "@/components/ui/input"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Textarea } from "@/components/ui/textarea"
import { ChannelType } from "@/data/enums"
import type { Channel } from "@/data/types"
import { getChannels } from "@/lib/api/channels"
import { activateAutomation, createAutomation, deleteAutomation, getAutomations, pauseAutomation, updateAutomation, type AutomationRule } from "@/lib/api/automations"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"

const TRIGGER = "instagram.comment_keyword"
const ACTION = "instagram_private_reply"

interface InstagramCommentAutomationsProps {
  /** Encabezado de la página: recibe "Nueva regla" para ponerlo en el header global (desde tablet). */
  header?: (newRuleAction: ReactNode) => ReactNode
}

export function InstagramCommentAutomations({ header }: InstagramCommentAutomationsProps = {}) {
  const { addToast } = useToast()
  const { t } = useTranslation()
  const [channels, setChannels] = useState<Channel[]>([])
  const [rules, setRules] = useState<AutomationRule[]>([])
  const [open, setOpen] = useState(false)
  const [editing, setEditing] = useState<AutomationRule | null>(null)
  const [deleting, setDeleting] = useState<AutomationRule | null>(null)
  const [confirmDeleteOpen, setConfirmDeleteOpen] = useState(false)
  const [saving, setSaving] = useState(false)
  const [loading, setLoading] = useState(true)
  const [channelId, setChannelId] = useState("")
  const [name, setName] = useState(() => t("instagramComments.automations.dialog.defaultName"))
  const [keywords, setKeywords] = useState("")
  const [message, setMessage] = useState("")

  const instagramChannels = useMemo(() => channels.filter((channel) => Number(channel.type) === ChannelType.INSTAGRAM && channel.status === "active"), [channels])
  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [loadedChannels, loadedRules] = await Promise.all([getChannels(), getAutomations()])
      setChannels(loadedChannels)
      setRules(loadedRules.filter((rule) => rule.trigger_type === TRIGGER))
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : t("instagramComments.automations.toast.loadError") })
    } finally { setLoading(false) }
  }, [addToast, t])

  useEffect(() => { void load() }, [load])

  const resetForm = () => { setEditing(null); setName(t("instagramComments.automations.dialog.defaultName")); setChannelId(instagramChannels[0] ? String(instagramChannels[0].id) : ""); setKeywords(""); setMessage("") }
  const edit = (rule: AutomationRule) => {
    setEditing(rule); setName(rule.name); setChannelId(String(rule.trigger_config.channel_id ?? "")); setKeywords(((rule.trigger_config.keywords as string[]) ?? []).join(", ")); setMessage(String(rule.actions[0]?.config.message ?? "")); setOpen(true)
  }
  const save = async () => {
    const parsedKeywords = keywords.split(",").map((item) => item.trim()).filter(Boolean)
    if (!channelId || !name.trim() || parsedKeywords.length === 0 || !message.trim()) { addToast({ type: "error", title: t("instagramComments.automations.toast.validation") }); return }
    setSaving(true)
    const payload = { name: name.trim(), trigger_type: TRIGGER, trigger_config: { channel_id: Number(channelId), keywords: parsedKeywords }, conditions: null, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC", actions: [{ type: ACTION as "instagram_private_reply", config: { channel_id: Number(channelId), message: message.trim() } }] }
    try {
      if (editing) {
        const updated = await updateAutomation(editing.id, payload)
        // Editar no cambia el estado: sólo revalidamos la regla si ya estaba activa.
        // Una regla pausada o borrador debe seguir sin disparar mensajes.
        if (editing.status === "active") {
          await pauseAutomation(updated.id)
          await activateAutomation(updated.id)
        }
      }
      else { const created = await createAutomation(payload); await activateAutomation(created.id) }
      addToast({ type: "success", title: editing ? t("instagramComments.automations.toast.updated") : t("instagramComments.automations.toast.activated") }); setOpen(false); resetForm(); await load()
    } catch (error) { addToast({ type: "error", title: error instanceof Error ? error.message : t("instagramComments.automations.toast.saveError") }) } finally { setSaving(false) }
  }
  const toggle = async (rule: AutomationRule) => {
    try { if (rule.status === "active") await pauseAutomation(rule.id); else await activateAutomation(rule.id); await load(); addToast({ type: "success", title: rule.status === "active" ? t("instagramComments.automations.toast.rulePaused") : t("instagramComments.automations.toast.ruleActivated") }) }
    catch (error) { addToast({ type: "error", title: error instanceof Error ? error.message : t("instagramComments.automations.toast.toggleError") }) }
  }
  const remove = async (rule: AutomationRule) => {
    try {
      // El backend rechaza borrar reglas activas: se pausa primero para que nunca quede disparando a medio borrar.
      if (rule.status === "active") await pauseAutomation(rule.id)
      await deleteAutomation(rule.id)
      addToast({ type: "success", title: t("instagramComments.automations.toast.deleted") })
    } catch (error) {
      addToast({ type: "error", title: error instanceof Error ? error.message : t("instagramComments.automations.toast.deleteError") })
    } finally { await load() }
  }

  const openNewRule = () => { resetForm(); setOpen(true) }

  return <>{header?.(
    <Button size="sm" className="h-8" onClick={openNewRule} disabled={instagramChannels.length === 0}><Plus className="h-4 w-4" />{t("instagramComments.automations.newRule")}</Button>,
  )}<Card className="mb-4 overflow-hidden border-primary/20">
    <CardHeader className="flex flex-row items-start justify-between gap-4 bg-primary/[0.035]">
      <div><div className="mb-1 flex items-center gap-2"><Zap className="h-4 w-4 text-primary" /><CardTitle className="text-base">{t("instagramComments.automations.title")}</CardTitle></div><p className="text-sm text-muted-foreground">{t("instagramComments.automations.description")}</p></div>
      {/* Con encabezado de página, desde tablet "Nueva regla" está en el header global. */}
      <Button size="sm" className={header ? "md:hidden" : undefined} onClick={openNewRule} disabled={instagramChannels.length === 0}><Plus className="mr-1 h-4 w-4" />{t("instagramComments.automations.newRule")}</Button>
    </CardHeader>
    <CardContent className="pt-4">
      {loading ? <div className="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 className="h-4 w-4 animate-spin" />{t("instagramComments.automations.loadingRules")}</div> : rules.length === 0 ? <div className="flex items-center gap-3 rounded-md border border-dashed p-4 text-sm text-muted-foreground"><Instagram className="h-5 w-5" /><span>{t("instagramComments.automations.empty")}</span></div> : <div className="space-y-2">{rules.map((rule) => { const channel = channels.find((item) => item.id === Number(rule.trigger_config.channel_id)); return <div key={rule.id} className="flex flex-col gap-3 rounded-md border p-3 sm:flex-row sm:items-center sm:justify-between"><div className="min-w-0"><div className="flex flex-wrap items-center gap-2"><span className="font-medium">{rule.name}</span><Badge variant={rule.status === "active" ? "default" : "secondary"}>{rule.status === "active" ? t("instagramComments.automations.status.active") : rule.status === "paused" ? t("instagramComments.automations.status.paused") : t("instagramComments.automations.status.draft")}</Badge></div><div className="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground"><span>{channel?.name ?? t("instagramComments.automations.channelFallback")}</span><ArrowRight className="h-3 w-3" /><span>{((rule.trigger_config.keywords as string[]) ?? []).join(", ")}</span></div><p className="mt-1 line-clamp-1 text-sm text-muted-foreground">“{String(rule.actions[0]?.config.message ?? "") }”</p></div><div className="flex shrink-0 gap-1"><Button variant="outline" size="sm" onClick={() => edit(rule)}><Pencil className="mr-1 h-3.5 w-3.5" />{t("instagramComments.automations.edit")}</Button><Button variant="ghost" size="sm" onClick={() => void toggle(rule)}>{rule.status === "active" ? <><Pause className="mr-1 h-3.5 w-3.5" />{t("instagramComments.automations.pause")}</> : <><Play className="mr-1 h-3.5 w-3.5" />{t("instagramComments.automations.activate")}</>}</Button><Button variant="ghost" size="sm" className="text-muted-foreground hover:bg-destructive/10 hover:text-destructive" aria-label={t("instagramComments.automations.delete")} title={t("instagramComments.automations.delete")} onClick={() => { setDeleting(rule); setConfirmDeleteOpen(true) }}><Trash2 className="h-3.5 w-3.5" /></Button></div></div> })}</div>}
      {instagramChannels.length === 0 && <p className="mt-3 text-xs text-muted-foreground">{t("instagramComments.automations.connectInstagram")}</p>}
    </CardContent>
    <Dialog open={open} onOpenChange={setOpen}><DialogContent><DialogHeader><DialogTitle>{editing ? t("instagramComments.automations.dialog.editTitle") : t("instagramComments.automations.dialog.newTitle")}</DialogTitle><DialogDescription>{t("instagramComments.automations.dialog.description")}</DialogDescription></DialogHeader><div className="space-y-4"><label className="block space-y-1.5 text-sm font-medium">{t("instagramComments.automations.dialog.name")}<Input value={name} onChange={(event) => setName(event.target.value)} placeholder={t("instagramComments.automations.dialog.namePlaceholder")} /></label><label className="block space-y-1.5 text-sm font-medium">{t("instagramComments.automations.dialog.channel")}<Select value={channelId} onValueChange={setChannelId}><SelectTrigger><SelectValue placeholder={t("instagramComments.automations.dialog.channelPlaceholder")} /></SelectTrigger><SelectContent>{instagramChannels.map((channel) => <SelectItem key={channel.id} value={String(channel.id)}>{channel.name}</SelectItem>)}</SelectContent></Select></label><label className="block space-y-1.5 text-sm font-medium">{t("instagramComments.automations.dialog.keywords")}<span className="font-normal text-muted-foreground">{t("instagramComments.automations.dialog.keywordsHint")}</span><Input value={keywords} onChange={(event) => setKeywords(event.target.value)} placeholder={t("instagramComments.automations.dialog.keywordsPlaceholder")} /></label><label className="block space-y-1.5 text-sm font-medium">{t("instagramComments.automations.dialog.message")}<Textarea className="resize-none" value={message} onChange={(event) => setMessage(event.target.value)} maxLength={1000} rows={4} placeholder={t("instagramComments.automations.dialog.messagePlaceholder")} /><span className="text-xs font-normal text-muted-foreground">{message.length}/1000</span></label><p className="rounded-md bg-muted/60 p-3 text-xs text-muted-foreground">{t("instagramComments.automations.dialog.metaHint")}</p></div><DialogFooter><Button variant="outline" onClick={() => setOpen(false)}>{t("instagramComments.automations.dialog.cancel")}</Button><Button onClick={() => void save()} disabled={saving}>{saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}{editing ? t("instagramComments.automations.dialog.saveChanges") : t("instagramComments.automations.dialog.createAndActivate")}</Button></DialogFooter></DialogContent></Dialog>
    <AlertDialog open={confirmDeleteOpen} onOpenChange={setConfirmDeleteOpen}><AlertDialogContent><AlertDialogHeader><AlertDialogTitle>{t("instagramComments.automations.deleteDialog.title")}</AlertDialogTitle><AlertDialogDescription>{t("instagramComments.automations.deleteDialog.description", { name: deleting?.name ?? "" })}</AlertDialogDescription></AlertDialogHeader><AlertDialogFooter><AlertDialogCancel>{t("instagramComments.automations.deleteDialog.cancel")}</AlertDialogCancel><AlertDialogAction className={buttonVariants({ variant: "destructive" })} onClick={() => { if (deleting) void remove(deleting) }}>{t("instagramComments.automations.deleteDialog.confirm")}</AlertDialogAction></AlertDialogFooter></AlertDialogContent></AlertDialog>
  </Card></>
}
