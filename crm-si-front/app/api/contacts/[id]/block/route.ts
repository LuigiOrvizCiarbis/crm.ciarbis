import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

export const dynamic = "force-dynamic";

type RouteContext = { params: Promise<{ id: string }> };

async function forward(req: NextRequest, { params }: RouteContext, method: "POST" | "DELETE") {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 });

  const { id } = await params;

  try {
    const { data, status } = await proxyToLaravel(`/api/contacts/${id}/block`, authHeader, { method });
    return proxyResponse(data, status);
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 });
  }
}

export function POST(req: NextRequest, context: RouteContext) {
  return forward(req, context, "POST");
}

export function DELETE(req: NextRequest, context: RouteContext) {
  return forward(req, context, "DELETE");
}
