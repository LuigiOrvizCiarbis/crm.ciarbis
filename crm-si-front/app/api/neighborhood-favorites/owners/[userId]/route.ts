import { NextRequest, NextResponse } from "next/server"
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper"

export async function PUT(req: NextRequest, { params }: { params: Promise<{ userId: string }> }) {
  const authHeader = req.headers.get("authorization")
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 })

  const { userId } = await params
  const body = await req.json().catch(() => ({}))

  try {
    const { data, status } = await proxyToLaravel(
      `/api/neighborhood-favorites/owners/${encodeURIComponent(userId)}`,
      authHeader,
      { method: "PUT", body: JSON.stringify(body) },
    )
    return proxyResponse(data, status)
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 })
  }
}
