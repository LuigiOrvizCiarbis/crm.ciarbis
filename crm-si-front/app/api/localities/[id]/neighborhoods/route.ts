import { NextRequest, NextResponse } from "next/server"
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper"

export async function GET(req: NextRequest, { params }: { params: Promise<{ id: string }> }) {
  const authHeader = req.headers.get("authorization")
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 })

  const { id } = await params
  const q = req.nextUrl.searchParams.get("q")
  const query = q ? `?q=${encodeURIComponent(q)}` : ""

  try {
    const { data, status } = await proxyToLaravel(
      `/api/localities/${encodeURIComponent(id)}/neighborhoods${query}`,
      authHeader,
    )
    return proxyResponse(data, status)
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 })
  }
}

export async function POST(req: NextRequest, { params }: { params: Promise<{ id: string }> }) {
  const authHeader = req.headers.get("authorization")
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 })

  const { id } = await params
  const body = await req.json().catch(() => ({}))

  try {
    const { data, status } = await proxyToLaravel(`/api/localities/${encodeURIComponent(id)}/neighborhoods`, authHeader, {
      method: "POST",
      body: JSON.stringify(body),
    })
    return proxyResponse(data, status)
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 })
  }
}
