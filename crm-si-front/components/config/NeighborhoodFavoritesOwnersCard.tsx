"use client"

import { useEffect, useState } from "react"
import { Star } from "lucide-react"

import { Switch } from "@/components/ui/switch"
import { useToast } from "@/components/Toast"
import { useTranslation } from "@/hooks/useTranslation"
import { getFavoriteOwners, setFavoriteOwner, type FavoriteOwnerUser } from "@/lib/api/localities"

/**
 * Ajustes › Campos: quién tiene barrios favoritos propios. Por defecto todos
 * ven los favoritos del equipo (los arma el owner desde el selector de barrio)
 * y pueden sumar los suyos encima. Con "Favoritos propios" el vendedor deja de
 * heredar los del equipo y arma su lista (ej.: uno trabaja solo el sur).
 */
export function NeighborhoodFavoritesOwnersCard() {
  const { t } = useTranslation()
  const { addToast } = useToast()
  const [users, setUsers] = useState<FavoriteOwnerUser[] | null>(null)
  const [error, setError] = useState(false)
  const [saving, setSaving] = useState<number | null>(null)

  useEffect(() => {
    let alive = true
    getFavoriteOwners()
      .then((list) => { if (alive) setUsers(list) })
      .catch(() => { if (alive) setError(true) })
    return () => { alive = false }
  }, [])

  const toggle = async (user: FavoriteOwnerUser, enabled: boolean) => {
    setSaving(user.id)
    setUsers((list) => list?.map((u) => (u.id === user.id ? { ...u, own_favorites: enabled } : u)) ?? null)
    try {
      await setFavoriteOwner(user.id, enabled)
    } catch {
      setUsers((list) => list?.map((u) => (u.id === user.id ? { ...u, own_favorites: !enabled } : u)) ?? null)
      addToast({ type: "error", title: t("fields.zone.owners.saveError") })
    } finally {
      setSaving(null)
    }
  }

  return (
    <section className="space-y-3 pt-2" aria-labelledby="zone-favorites-owners-title">
      <div className="flex items-start gap-2">
        <Star className="mt-0.5 size-4 shrink-0 text-amber-500" aria-hidden />
        <div className="min-w-0">
          <h3 id="zone-favorites-owners-title" className="text-sm font-semibold">{t("fields.zone.owners.title")}</h3>
          <p className="text-xs text-muted-foreground">{t("fields.zone.owners.subtitle")}</p>
        </div>
      </div>

      {error ? (
        <p className="text-sm text-destructive">{t("fields.zone.owners.loadError")}</p>
      ) : users === null ? (
        <div className="h-16 animate-pulse rounded-md bg-muted" aria-hidden />
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {users.map((user) => (
            <li key={user.id} className="flex items-center gap-3 px-3 py-2">
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{user.name}</p>
                <p className="truncate text-xs text-muted-foreground">
                  {user.manages_default ? t("fields.zone.owners.managesDefault") : user.email}
                </p>
              </div>
              {user.manages_default ? null : (
                <label className="flex shrink-0 items-center gap-2 text-xs text-muted-foreground">
                  {t("fields.zone.owners.ownFavorites")}
                  <Switch
                    checked={user.own_favorites}
                    disabled={saving === user.id}
                    onCheckedChange={(checked) => toggle(user, checked)}
                    aria-label={t("fields.zone.owners.ownFavoritesFor", { name: user.name })}
                  />
                </label>
              )}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
