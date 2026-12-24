import { NextRequest, NextResponse } from "next/server";
import { proxyToLaravel } from "@/lib/api/proxy-helper";

/** Minutos de espera del cliente para que un chat pase a "Demorados". */
export async function PUT(req: NextRequest) {
  const authHeader = req.headers.get("authorization");
  if (!authHeader) return NextResponse.json({ message: "No auth" }, { status: 401 });

  try {
    const { data, status } = await proxyToLaravel("/api/chat-settings/delay", authHeader, {
      method: "PUT",
      body: JSON.stringify(await req.json()),
    });
    return NextResponse.json(data, { status });
  } catch {
    return NextResponse.json({ message: "No reachable backend" }, { status: 503 });
  }
}
