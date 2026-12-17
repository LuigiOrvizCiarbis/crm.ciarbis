import { NextRequest, NextResponse } from "next/server"
import { proxyToLaravel } from "@/lib/api/proxy-helper"

type RouteContext = { params: Promise<{ id: string; action: string }> }

const ACTIONS = new Set(["accept", "reject"])

export async function POST(req: NextRequest, context: RouteContext) {
  const authHeader = req.headers.get("authorization")
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 })
  const { id, action } = await context.params
  if (!ACTIONS.has(action) || !/^\d+$/.test(id)) return NextResponse.json({ message: "Not found" }, { status: 404 })
  // Aceptar puede llevar el monto de la venta; rechazar llega sin cuerpo.
  const body = await req.text()
  try {
    const { data, status } = await proxyToLaravel(`/api/lead-qualifications/${id}/${action}`, authHeader, { method: "POST", ...(body ? { body } : {}) })
    return NextResponse.json(data, { status })
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 })
  }
}
