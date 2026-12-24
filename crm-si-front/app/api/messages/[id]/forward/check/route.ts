import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

type RouteContext = { params: Promise<{ id: string }> };

/** Chats › Reenviar: proxy a POST /api/messages/{id}/forward/check del back. */
export async function POST(req: NextRequest, { params }: RouteContext) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 });

  const { id } = await params;
  const body = JSON.stringify(await req.json());
  try {
    const { data, status } = await proxyToLaravel(`/api/messages/${id}/forward/check`, authHeader, {
      method: "POST",
      body,
    });
    return proxyResponse(data, status);
  } catch {
    return NextResponse.json({ message: "Backend connection failed" }, { status: 503 });
  }
}
