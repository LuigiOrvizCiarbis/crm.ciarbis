import { NextRequest, NextResponse } from "next/server";
import { proxyToLaravel } from "@/lib/api/proxy-helper";

export const dynamic = "force-dynamic";

type RouteContext = { params: Promise<{ id: string }> };

export async function POST(request: NextRequest, { params }: RouteContext) {
  const authHeader = request.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ error: "Authorization header required" }, { status: 401 });
  }

  const { id } = await params;
  const body = await request.text();

  try {
    const { data, status } = await proxyToLaravel(
      `/api/ai-config/prompt-optimization/${encodeURIComponent(id)}/apply`,
      authHeader,
      { method: "POST", body, headers: { "Content-Type": "application/json" }, cache: "no-store" },
    );
    return NextResponse.json(data, { status });
  } catch {
    return NextResponse.json({ error: "Backend connection failed" }, { status: 503 });
  }
}
