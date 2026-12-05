import { NextRequest, NextResponse } from "next/server";
import { proxyToLaravel } from "@/lib/api/proxy-helper";

export const dynamic = "force-dynamic";

export async function GET(request: NextRequest) {
  const authHeader = request.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ error: "Authorization header required" }, { status: 401 });
  }

  try {
    // Cuenta las respuestas con señales en Langfuse: puede tardar unos segundos sin caché.
    const { data, status } = await proxyToLaravel("/api/ai-config/prompt-optimization", authHeader, {
      cache: "no-store",
      timeoutMs: 30000,
    });
    return NextResponse.json(data, { status });
  } catch {
    return NextResponse.json({ error: "Backend connection failed" }, { status: 503 });
  }
}

export async function POST(request: NextRequest) {
  const authHeader = request.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ error: "Authorization header required" }, { status: 401 });
  }

  try {
    const { data, status } = await proxyToLaravel("/api/ai-config/prompt-optimization", authHeader, {
      method: "POST",
      cache: "no-store",
      timeoutMs: 30000,
    });
    return NextResponse.json(data, { status });
  } catch {
    return NextResponse.json({ error: "Backend connection failed" }, { status: 503 });
  }
}
