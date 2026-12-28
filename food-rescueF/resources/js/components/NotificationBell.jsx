import React, { useEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import {
  Bell,
  CheckCheck,
  ShieldCheck,
  Package,
  Truck,
  Inbox,
  KeyRound,
  AlertTriangle,
  FileText,
  RefreshCw,
  Wifi,
  WifiOff,
} from "lucide-react";
import { useNotifications } from "../context/NotificationContext";
import { useLang } from "../context/LangContext";

export function categoryIcon(category) {
  switch (category) {
    case "account":
      return <ShieldCheck size={16} strokeWidth={1.75} className="text-ikram-olive" />;
    case "donation":
      return <Package size={16} strokeWidth={1.75} className="text-ikram-olive" />;
    case "delivery":
      return <Truck size={16} strokeWidth={1.75} className="text-ikram-olive" />;
    case "request":
      return <Inbox size={16} strokeWidth={1.75} className="text-ikram-olive" />;
    case "otp":
      return <KeyRound size={16} strokeWidth={1.75} className="text-status-warning" />;
    case "admin":
      return <AlertTriangle size={16} strokeWidth={1.75} className="text-status-warning" />;
    case "policy":
      return <FileText size={16} strokeWidth={1.75} className="text-ikram-earth" />;
    default:
      return <Bell size={16} strokeWidth={1.75} className="text-ikram-olive" />;
  }
}

export function formatNotificationTime(isoString, lang) {
  if (!isoString) return "";
  const date = new Date(isoString);
  if (Number.isNaN(date.getTime())) return "";
  const diffSec = Math.floor((Date.now() - date.getTime()) / 1000);
  if (diffSec < 60) {
    return lang === "ar" ? "الآن" : "Just now";
  }
  const diffMin = Math.floor(diffSec / 60);
  if (diffMin < 60) {
    return lang === "ar" ? `منذ ${diffMin} د` : `${diffMin}m ago`;
  }
  const diffHr = Math.floor(diffMin / 60);
  if (diffHr < 24) {
    return lang === "ar" ? `منذ ${diffHr} س` : `${diffHr}h ago`;
  }
  return date.toLocaleString(lang === "ar" ? "ar-EG" : "en-US", {
    dateStyle: "medium",
    timeStyle: "short",
  });
}

export function notificationText(n, lang) {
  const title =
    lang === "ar"
      ? n.title_ar || n.data?.title_ar || n.title_en || n.data?.title_en || ""
      : n.title_en || n.data?.title_en || n.title_ar || n.data?.title_ar || "";
  const message =
    lang === "ar"
      ? n.message_ar || n.data?.message_ar || n.message_en || n.data?.message_en || ""
      : n.message_en || n.data?.message_en || n.message_ar || n.data?.message_ar || "";

  return { title, message };
}

export default function NotificationBell() {
  const { lang, t } = useLang();
  const navigate = useNavigate();
  const {
    notifications,
    unreadCount,
    loading,
    error,
    connectionStatus,
    hasNewArrival,
    refresh,
    markRead,
    markAllRead,
    clearNewArrival,
  } = useNotifications();

  const [open, setOpen] = useState(false);
  const containerRef = useRef(null);

  useEffect(() => {
    if (!open) return;
    const handleOutside = (e) => {
      if (containerRef.current && !containerRef.current.contains(e.target)) {
        setOpen(false);
      }
    };
    const handleKey = (e) => {
      if (e.key === "Escape") setOpen(false);
    };
    document.addEventListener("mousedown", handleOutside);
    document.addEventListener("keydown", handleKey);
    return () => {
      document.removeEventListener("mousedown", handleOutside);
      document.removeEventListener("keydown", handleKey);
    };
  }, [open]);

  const toggleOpen = () => {
    const next = !open;
    setOpen(next);
    if (next) {
      clearNewArrival();
      refresh({ silent: notifications.length > 0 });
    }
  };

  const handleOpenNotification = async (item) => {
    if (!item.read_at) {
      await markRead(item.id);
    }
    setOpen(false);
    const targetUrl = item.action_url || item.data?.action_url;
    if (targetUrl) {
      navigate(targetUrl);
    }
  };

  return (
    <div className="relative" ref={containerRef}>
      <button
        type="button"
        onClick={toggleOpen}
        className="relative inline-flex items-center justify-center p-2 rounded-brand text-ikram-deep hover:text-ikram-olive hover:bg-ikram-beige/60 transition-colors"
        data-testid="nav-notifications"
        aria-label={t("notifications")}
        aria-expanded={open}
        aria-haspopup="menu"
      >
        <Bell size={18} strokeWidth={1.75} />
        {hasNewArrival && (
          <span
            className="absolute top-1 end-1 w-2 h-2 rounded-full bg-ikram-olive animate-ping"
            data-testid="notifications-pulse"
          />
        )}
        {unreadCount > 0 && (
          <span
            className="absolute -top-0.5 -end-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-ikram-olive text-ikram-ivory text-[10px] font-bold flex items-center justify-center"
            data-testid="notifications-badge"
          >
            {unreadCount > 99 ? "99+" : unreadCount}
          </span>
        )}
      </button>

      {open && (
        <div
          className="absolute end-0 mt-2 w-80 sm:w-96 max-w-[calc(100vw-1.5rem)] bg-ikram-surface rounded-brand-lg border border-ikram-sage/60 shadow-brand-lg overflow-hidden z-50"
          data-testid="notifications-dropdown"
          role="dialog"
          aria-label={t("notifications")}
        >
          <div className="flex items-center justify-between gap-2 px-3.5 py-3 bg-ikram-ivory/75 border-b border-ikram-sage/35">
            <div className="flex items-center gap-2 min-w-0">
              <span className="text-sm font-bold text-ikram-deep font-heading truncate">
                {t("notifications")}
              </span>
              {connectionStatus === "connected" ? (
                <span
                  className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium bg-status-success-bg text-status-success border border-emerald-200"
                  title={t("notif_live_connected")}
                  data-testid="notif-connection-live"
                >
                  <Wifi size={10} strokeWidth={2} />
                  {t("notif_live")}
                </span>
              ) : connectionStatus === "reconnecting" ? (
                <span
                  className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium bg-status-warning-bg text-status-warning border border-amber-200"
                  data-testid="notif-connection-reconnecting"
                >
                  <WifiOff size={10} strokeWidth={2} />
                  {t("notif_reconnecting")}
                </span>
              ) : null}
            </div>
            {unreadCount > 0 && (
              <button
                type="button"
                onClick={markAllRead}
                className="inline-flex items-center gap-1 text-xs text-ikram-olive hover:underline font-medium shrink-0"
                data-testid="notifications-mark-all"
              >
                <CheckCheck size={14} strokeWidth={1.75} />
                <span>{t("mark_all_read")}</span>
              </button>
            )}
          </div>

          <div className="max-h-80 overflow-y-auto divide-y divide-ikram-sage/25">
            {loading && notifications.length === 0 ? (
              <div className="py-8 text-center text-xs text-ikram-earth" data-testid="notifications-loading">
                {t("notif_loading")}
              </div>
            ) : error && notifications.length === 0 ? (
              <div className="py-8 px-4 text-center space-y-2" data-testid="notifications-error">
                <p className="text-xs text-status-danger">{t("notif_load_error")}</p>
                <button
                  type="button"
                  onClick={() => refresh()}
                  className="inline-flex items-center gap-1 text-xs font-medium text-ikram-olive hover:underline"
                >
                  <RefreshCw size={12} strokeWidth={1.75} />
                  <span>{t("donor_retry")}</span>
                </button>
              </div>
            ) : notifications.length === 0 ? (
              <div className="py-8 px-4 text-center space-y-1" data-testid="notifications-empty">
                <Bell size={22} strokeWidth={1.5} className="mx-auto text-ikram-sage" />
                <p className="text-xs text-ikram-earth">{t("no_notifications")}</p>
              </div>
            ) : (
              notifications.slice(0, 12).map((n) => {
                const { title, message } = notificationText(n, lang);
                const unread = !n.read_at;
                return (
                  <button
                    type="button"
                    key={n.id}
                    onClick={() => handleOpenNotification(n)}
                    className={`w-full text-start px-3.5 py-3 hover:bg-ikram-beige/45 transition-colors flex items-start gap-2.5 ${
                      unread ? "bg-ikram-olive-soft/75" : ""
                    }`}
                    data-testid={`notification-${n.id}`}
                  >
                    <span className="mt-0.5 w-7 h-7 rounded-brand-sm bg-ikram-ivory border border-ikram-sage/45 flex items-center justify-center shrink-0">
                      {categoryIcon(n.category)}
                    </span>
                    <div className="min-w-0 flex-1 space-y-0.5">
                      <div className="flex items-start justify-between gap-2">
                        {title && (
                          <p className={`text-xs leading-snug ${unread ? "font-bold text-ikram-deep" : "font-semibold text-ikram-deep/90"}`}>
                            {title}
                          </p>
                        )}
                        {unread && (
                          <span
                            className="w-2 h-2 rounded-full bg-ikram-olive shrink-0 mt-1"
                            aria-label={t("notif_unread_badge")}
                          />
                        )}
                      </div>
                      {message && (
                        <p className="text-xs text-ikram-earth leading-relaxed line-clamp-2">
                          {message}
                        </p>
                      )}
                      {n.data?.food_id && n.data?.status && (
                        <p className="text-[11px] text-ikram-earth/90">
                          {t("food_state_" + n.data.status)} · {t("donation_remaining_quantity")}{" "}
                          {n.data.remaining_quantity ?? "—"}
                          {n.data.unit && " " + t("donation_unit_" + n.data.unit)}
                        </p>
                      )}
                      <span className="text-[11px] text-ikram-earth/75 block pt-0.5">
                        {formatNotificationTime(n.created_at, lang)}
                      </span>
                    </div>
                  </button>
                );
              })
            )}
          </div>

          <div className="px-3.5 py-2.5 bg-ikram-ivory/75 border-t border-ikram-sage/35 flex items-center justify-between">
            <Link
              to="/notifications"
              onClick={() => setOpen(false)}
              className="text-xs font-semibold text-ikram-olive hover:underline"
              data-testid="notifications-view-all"
            >
              {t("notif_view_all")}
            </Link>
            <button
              type="button"
              onClick={() => refresh()}
              className="text-[11px] text-ikram-earth hover:text-ikram-deep inline-flex items-center gap-1"
              aria-label={t("notif_refresh")}
            >
              <RefreshCw size={12} strokeWidth={1.75} />
              <span>{t("notif_refresh")}</span>
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
