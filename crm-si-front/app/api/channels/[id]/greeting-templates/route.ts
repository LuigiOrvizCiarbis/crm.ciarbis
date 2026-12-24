import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Owner/admin: manda a aprobar en Meta los saludos para retomar charlas fuera de las 24 h. */
export async function POST(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { id } = await params;
  const { data, status } = await proxyToLaravel(`/api/channels/${id}/greeting-templates`, authHeader, {
    method: "POST",
    body: JSON.stringify({}),
    observability: { feature: "chats", action: "request_greeting_templates", requestMeta: { channelId: id } },
  });

  return proxyResponse(data, status);
}
