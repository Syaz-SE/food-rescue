import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";
import { toast } from "sonner";
import { useAuth } from "./AuthContext";
import { useLang } from "./LangContext";
import { api } from "../lib/api";
import { createEchoClient } from "../lib/echo";

const NotificationContext = createContext(null);
const SYNC_CHANNEL_NAME = "ikram_notifications_sync";
const MAX_DROPDOWN_ITEMS = 25;

export function normalizeNotification(raw) {
  if (!raw || typeof raw !== "object") return null;
  const nested = raw.data && typeof raw.data === "object" ? raw.data : raw;
  const id = raw.id || nested.id;
  if (!id) return null;

  return {
    id: String(id),
    type: nested.type || raw.type || "notification",
    category: nested.category || raw.category || "general",
    title_ar: raw.title_ar || nested.title_ar || null,
    title_en: raw.title_en || nested.title_en || null,
    message_ar: raw.message_ar || nested.message_ar || null,
    message_en: raw.message_en || nested.message_en || null,
    action_url: raw.action_url || nested.action_url || null,
    data: nested,
    read_at: raw.read_at ?? null,
    created_at: raw.created_at || nested.created_at || new Date().toISOString(),
  };
}

export function NotificationProvider({ children, echoFactory = createEchoClient }) {
  const { user } = useAuth();
  return <AccountNotifications key={user?.id ?? "guest"} userId={user?.id} echoFactory={echoFactory}>
    {children}
  </AccountNotifications>;
}

function AccountNotifications({ userId, children, echoFactory }) {
  const { lang } = useLang();
  const [notifications, setNotifications] = useState([]);
  const [unreadCount, setUnreadCount] = useState(0);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(false);
  const [connectionStatus, setConnectionStatus] = useState("fallback");
  const [hasNewArrival, setHasNewArrival] = useState(false);
  const [lastReceived, setLastReceived] = useState(null);

  const langRef = useRef(lang);
  langRef.current = lang;

  const lastChange = useRef(0);
  const [syncVersion, setSyncVersion] = useState(0);
  const seenIdsRef = useRef(new Set());
  const activeFetchRef = useRef(null);
  const syncChannelRef = useRef(null);

  const broadcastTabSync = useCallback((payload) => {
    try {
      syncChannelRef.current?.postMessage(payload);
    } catch {}
  }, []);

  const refresh = useCallback(async ({ silent = false } = {}) => {
    if (!userId) return;
    activeFetchRef.current?.abort();
    const controller = new AbortController();
    activeFetchRef.current = controller;
    const version = lastChange.current;

    if (!silent) {
      setLoading(true);
      setError(false);
    }

    try {
      const { data } = await api.get("/notifications", {
        params: { per_page: 20 },
        signal: controller.signal,
      });
      if (controller.signal.aborted) return;

      if (version !== lastChange.current) {
        return refresh({ silent: true });
      }
      const list = (data.notifications || []).map(normalizeNotification).filter(Boolean);
      const nextSeen = new Set(seenIdsRef.current);
      list.forEach((item) => nextSeen.add(item.id));
      seenIdsRef.current = nextSeen;

      setNotifications(list);
      setSyncVersion((v) => v + 1);
      setUnreadCount(Number(data.unread_count ?? 0));
      setError(false);
    } catch (err) {
      if (controller.signal.aborted) return;
      if (!silent) setError(true);
    } finally {
      if (!controller.signal.aborted) {
        setLoading(false);
      }
    }
  }, [userId]);

  const receiveRealtimeNotification = useCallback(
    (rawPayload, { fromSync = false } = {}) => {
      const item = normalizeNotification(rawPayload);
      if (!item) return;

      // Strict deduplication: ignore if this notification ID was already received.
      if (seenIdsRef.current.has(item.id)) {
        return;
      }
      seenIdsRef.current.add(item.id);
      lastChange.current++;

      setNotifications((prev) => {
        if (prev.some((n) => n.id === item.id)) return prev;
        return [item, ...prev].slice(0, MAX_DROPDOWN_ITEMS);
      });
      setUnreadCount((count) => count + 1);
      setHasNewArrival(true);
      setLastReceived(item);

      if (!fromSync) {
        const currentLang = langRef.current;
        const title =
          currentLang === "ar"
            ? item.title_ar || item.title_en
            : item.title_en || item.title_ar;
        const message =
          currentLang === "ar"
            ? item.message_ar || item.message_en
            : item.message_en || item.message_ar;

        if (title || message) {
          toast(title || message, {
            description: title && message && title !== message ? message : undefined,
            duration: 5000,
          });
        }

        broadcastTabSync({ type: "new", userId, notification: item });
      }
    },
    [broadcastTabSync, userId]
  );

  const markRead = useCallback(
    async (id) => {
      if (!id || !userId) return;
      const target = notifications.find((n) => n.id === id);
      const wasUnread = target ? !target.read_at : true;

      try {
        const { data } = await api.patch(`/notifications/${id}/read`);
        lastChange.current++;
        const readAt = data?.read_at || new Date().toISOString();
        setNotifications((prev) =>
          prev.map((n) => (n.id === id ? { ...n, read_at: n.read_at || readAt } : n))
        );
        if (typeof data?.unread_count === "number") {
          setUnreadCount(data.unread_count);
        } else if (wasUnread) {
          setUnreadCount((c) => Math.max(0, c - 1));
        }
        broadcastTabSync({
          type: "read",
          userId,
          id,
          readAt,
          unreadCount: typeof data?.unread_count === "number" ? data.unread_count : null,
        });
        return true;
      } catch {
        setError(true);
        return false;
      }
    },
    [broadcastTabSync, notifications, userId]
  );

  const markAllRead = useCallback(async () => {
    if (!userId) return;
    try {
      await api.post("/notifications/read-all");
      lastChange.current++;
      const nowIso = new Date().toISOString();
      setNotifications((prev) => prev.map((n) => ({ ...n, read_at: n.read_at || nowIso })));
      setUnreadCount(0);
      setHasNewArrival(false);
      broadcastTabSync({ type: "read_all", userId, readAt: nowIso });
      return true;
    } catch {
      setError(true);
      return false;
    }
  }, [broadcastTabSync, userId]);

  const clearNewArrival = useCallback(() => {
    setHasNewArrival(false);
  }, []);

  // Multi-tab BroadcastChannel synchronization
  useEffect(() => {
    if (!userId || typeof window === "undefined" || typeof window.BroadcastChannel !== "function") {
      return;
    }
    const channel = new window.BroadcastChannel(`${SYNC_CHANNEL_NAME}:${userId}`);
    syncChannelRef.current = channel;

    channel.onmessage = (event) => {
      const msg = event.data;
      if (!msg || msg.userId !== userId) return;

      if (msg.type === "new" && msg.notification) {
        receiveRealtimeNotification(msg.notification, { fromSync: true });
      } else if (msg.type === "read" && msg.id) {
        setNotifications((prev) =>
          prev.map((n) => (n.id === msg.id ? { ...n, read_at: n.read_at || msg.readAt } : n))
        );
        if (typeof msg.unreadCount === "number") {
          setUnreadCount(msg.unreadCount);
        } else {
          refresh({ silent: true });
        }
      } else if (msg.type === "read_all") {
        setNotifications((prev) => prev.map((n) => ({ ...n, read_at: n.read_at || msg.readAt })));
        setUnreadCount(0);
        setHasNewArrival(false);
      }
    };

    return () => {
      channel.close();
      syncChannelRef.current = null;
    };
  }, [userId, receiveRealtimeNotification, refresh]);

  // Initial load, private Laravel Echo subscription, reconnect sync, and fallback polling
  useEffect(() => {
    if (!userId) {
      activeFetchRef.current?.abort();
      seenIdsRef.current = new Set();
      setNotifications([]);
      setUnreadCount(0);
      setHasNewArrival(false);
      setLastReceived(null);
      setConnectionStatus("fallback");
      setError(false);
      return;
    }

    let active = true;
    refresh();

    const token = typeof window !== "undefined" ? localStorage.getItem("token") : null;
    const channelName = `App.Models.User.${userId}`;
    let echo = null;

    if (token && typeof echoFactory === "function") {
      try {
        echo = echoFactory(token, {
          onStatusChange: (status) => active && setConnectionStatus(status === "connected" ? "connecting" : status),
          onReconnect: () => active && refresh({ silent: true }),
        });

        if (echo && typeof echo.private === "function") {
          const channel = echo.private(channelName);
          channel.notification((payload) => {
            if (!active || localStorage.getItem("token") !== token) return;
            receiveRealtimeNotification(payload);
            // Recheck the token immediately. A delayed event must not end a newer valid session.
            const type = normalizeNotification(payload)?.type;
            if (type === "donor_deactivated" || type === "account_suspended") {
              refresh({ silent: true });
            }
          });
          channel.subscribed?.(() => {
            if (!active) return;
            setConnectionStatus("connected");
            refresh({ silent: true });
          });
          channel.error?.(() => active && setConnectionStatus("fallback"));
        }
      } catch {
        setConnectionStatus("fallback");
      }
    }

    const handleOnlineOrVisible = () => {
      if (typeof document === "undefined" || !document.hidden) {
        refresh({ silent: true });
      }
    };

    window.addEventListener("online", handleOnlineOrVisible);
    document.addEventListener("visibilitychange", handleOnlineOrVisible);

    // Lightweight safety fallback sync if WebSocket is unavailable in local dev
    const fallbackTimer = window.setInterval(() => {
      if (typeof document === "undefined" || !document.hidden) {
        refresh({ silent: true });
      }
    }, 45000);

    return () => {
      active = false;
      toast.dismiss?.();
      activeFetchRef.current?.abort();
      window.removeEventListener("online", handleOnlineOrVisible);
      document.removeEventListener("visibilitychange", handleOnlineOrVisible);
      window.clearInterval(fallbackTimer);
      if (echo) {
        try {
          echo.leave(channelName);
          echo.disconnect();
        } catch {}
      }
    };
  }, [userId, echoFactory, refresh, receiveRealtimeNotification]);

  return (
    <NotificationContext.Provider
      value={{
        notifications,
        syncVersion,
        unreadCount,
        loading,
        error,
        connectionStatus,
        hasNewArrival,
        lastReceived,
        refresh,
        markRead,
        markAllRead,
        clearNewArrival,
        receiveRealtimeNotification,
      }}
    >
      {children}
    </NotificationContext.Provider>
  );
}

export function useNotifications() {
  const ctx = useContext(NotificationContext);
  if (!ctx) {
    throw new Error("useNotifications must be used within a NotificationProvider");
  }
  return ctx;
}
