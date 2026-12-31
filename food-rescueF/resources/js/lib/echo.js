import Echo from "laravel-echo";
import Pusher from "pusher-js";
import { API } from "./api";

if (typeof window !== "undefined" && !window.Pusher) {
  window.Pusher = Pusher;
}

export function getRealtimeConfig() {
  const key = (import.meta.env.VITE_REVERB_APP_KEY || "").trim();
  const scheme = (
    import.meta.env.VITE_REVERB_SCHEME ||
    (typeof window !== "undefined" && window.location.protocol === "https:" ? "https" : "http")
  ).toLowerCase();
  const host = (
    import.meta.env.VITE_REVERB_HOST ||
    (typeof window !== "undefined" ? window.location.hostname : "127.0.0.1")
  ).trim();
  const localBrowser = typeof window !== "undefined" && ["localhost", "127.0.0.1"].includes(window.location.hostname);
  const localNetwork = /^(192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.)/.test(host);
  const rawPort = import.meta.env.VITE_REVERB_PORT;
  const port = rawPort ? Number(rawPort) : scheme === "https" ? 443 : 8080;

  return {
    enabled: Boolean(key),
    key,
    host: localBrowser && localNetwork && scheme === "http" ? "127.0.0.1" : host,
    port,
    scheme,
    forceTLS: scheme === "https",
  };
}

/**
 * Create an authenticated Laravel Echo client connected to Laravel Reverb
 * using the user's Sanctum Bearer token for private channel authorization.
 * Never embeds or exposes private Reverb server secrets in client code.
 */
export function createEchoClient(token, { onStatusChange, onReconnect } = {}) {
  const config = getRealtimeConfig();
  if (!config.enabled || !token) {
    onStatusChange?.("fallback");
    return null;
  }

  let hasConnectedOnce = false;

  const echo = new Echo({
    broadcaster: "reverb",
    key: config.key,
    wsHost: config.host,
    wsPort: config.port,
    wssPort: config.port,
    forceTLS: config.forceTLS,
    enabledTransports: ["ws", "wss"],
    authEndpoint: `${API}/broadcasting/auth`,
    auth: {
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: "application/json",
      },
    },
  });

  const connection = echo.connector?.pusher?.connection;
  if (connection && typeof connection.bind === "function") {
    onStatusChange?.("connecting");

    connection.bind("connected", () => {
      const wasReconnect = hasConnectedOnce;
      hasConnectedOnce = true;
      onStatusChange?.("connected");
      if (wasReconnect) {
        onReconnect?.();
      }
    });

    connection.bind("connecting", () => {
      onStatusChange?.(hasConnectedOnce ? "reconnecting" : "connecting");
    });

    connection.bind("unavailable", () => {
      onStatusChange?.("reconnecting");
    });

    connection.bind("disconnected", () => {
      onStatusChange?.("disconnected");
    });

    connection.bind("failed", () => {
      onStatusChange?.("fallback");
    });
  }

  return echo;
}
