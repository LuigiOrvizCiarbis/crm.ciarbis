import { NextRequest, NextResponse } from "next/server"
import { proxyToLaravel } from "@/lib/api/proxy-helper"

export const dynamic = "force-dynamic"

type RouteContext = { params: Promise<{ id: string }> }

async function forward(req: NextRequest, context: RouteContext, method: "GET" | "POST") {
  const authHeader = req.headers.get("authorization")
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 })
  const { id } = await context.params
  try {
    const { data, status } = await proxyToLaravel(`/api/pipelines/${id}/ai-qualifier/backfill`, authHeader, { method })
    return NextResponse.json(data, { status })
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 })
  }
}

export async function GET(req: NextRequest, context: RouteContext) { return forward(req, context, "GET") }
export async function POST(req: NextRequest, context: RouteContext) { return forward(req, context, "POST") }
