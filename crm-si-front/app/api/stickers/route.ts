import { NextRequest, NextResponse } from "next/server";
import { proxyResponse, proxyToLaravel } from "@/lib/api/proxy-helper";

/** Biblioteca de stickers del workspace: listar (con ?q=) y subir un .webp. */
export async function GET(req: NextRequest) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const query = req.nextUrl.searchParams.toString();
  const { data, status } = await proxyToLaravel(`/api/stickers${query ? `?${query}` : ""}`, authHeader, {
    method: "GET",
    observability: { feature: "chats", action: "stickers_index" },
  });

  return proxyResponse(data, status);
}

export async function POST(req: NextRequest) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) {
    return NextResponse.json({ message: "No authorization token provided" }, { status: 401 });
  }

  const { data, status } = await proxyToLaravel("/api/stickers", authHeader, {
    method: "POST",
    body: await req.formData(),
    rawBody: true,
    observability: { feature: "chats", action: "stickers_upload" },
  });

  return proxyResponse(data, status);
}
