import Pusher, { type Channel } from "pusher-js";
import { workspaceHeaders } from "@/lib/api/auth-token";

let pusherInstance: Pusher | null = null;

export function getPusher(): Pusher {
  if (pusherInstance) return pusherInstance;

  const key = process.env.NEXT_PUBLIC_REVERB_APP_KEY ?? "";
  const host = process.env.NEXT_PUBLIC_REVERB_HOST ?? "localhost";
  const port = Number(process.env.NEXT_PUBLIC_REVERB_PORT ?? 8080);
  const scheme = process.env.NEXT_PUBLIC_REVERB_SCHEME ?? "http";
  const useTLS = scheme === "https";

  pusherInstance = new Pusher(key, {
    wsHost: host,
    wsPort: useTLS ? 443 : port,
    wssPort: useTLS ? 443 : port,
    forceTLS: useTLS,
    enabledTransports: ["ws", "wss"],
    disableStats: true,
    cluster: "",
    authorizer: (channel) => ({
      authorize: (socketId, callback) => {
        fetch("/api/broadcasting/auth", {
          method: "POST",
          headers: {
            "Content-Type": "application/x-www-form-urlencoded",
            ...workspaceHeaders(),
          },
          body: new URLSearchParams({ socket_id: socketId, channel_name: channel.name }),
        })
          .then((res) => {
            if (!res.ok) throw new Error(`Auth failed: ${res.status}`);
            return res.json();
          })
          .then((data) => callback(null, data))
          .catch((err) => callback(err, null));
      },
    }),
  });

  return pusherInstance;
}

export function disconnectPusher(): void {
  if (pusherInstance) {
    pusherInstance.disconnect();
    pusherInstance = null;
  }
  channelUsers.clear();
}

const channelUsers = new Map<string, number>();

/**
 * Canal compartido entre componentes: cada uno lo pide y lo suelta, y la
 * desuscripción llega recién con el último (si no, uno dejaría sordo al otro).
 */
export function acquireChannel(name: string): { channel: Channel; release: () => void } {
  const pusher = getPusher();
  const channel = pusher.subscribe(name);
  channelUsers.set(name, (channelUsers.get(name) ?? 0) + 1);
  let released = false;

  const release = () => {
    if (released) return;
    released = true;
    const remaining = (channelUsers.get(name) ?? 1) - 1;
    if (remaining > 0) {
      channelUsers.set(name, remaining);
      return;
    }
    channelUsers.delete(name);
    pusher.unsubscribe(name);
  };

  return { channel, release };
}
