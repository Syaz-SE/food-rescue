import React, { useCallback, useEffect, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import {
  Bell,
  Check,
  CheckCheck,
  ExternalLink,
  RefreshCw,
} from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { EmptyState, LoadingState, PageHeader } from "../components/IkramUI";
import { categoryIcon, formatNotificationTime, notificationText } from "../components/NotificationBell";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { normalizeNotification, useNotifications } from "../context/NotificationContext";
import { api } from "../lib/api";

const FILTERS = ["all", "unread", "read"];
const CATEGORIES = ["", "account", "request", "donation", "delivery", "otp", "policy", "admin"];

export default function Notifications() {
  const { user } = useAuth();
  const { lang, t } = useLang();
  const navigate = useNavigate();
  const {
    unreadCount,
    lastReceived,
    syncVersion,
    markRead,
    markAllRead,
    clearNewArrival,
  } = useNotifications();

  const [filter, setFilter] = useState("all");
  const [category, setCategory] = useState("");
  const [page, setPage] = useState(1);
  const [items, setItems] = useState([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(false);

  useEffect(() => {
    clearNewArrival();
  }, [clearNewArrival]);

  const pending = useRef(null);
  const loadPage = useCallback(async (silent = false) => {
    pending.current?.abort();
    const controller = new AbortController();
    pending.current = controller;
    if (!silent) setLoading(true);
    setError(false);
    try {
      const params = { filter, page, per_page: 15 };
      if (category) params.category = category;
      const { data } = await api.get("/notifications", { params, signal: controller.signal });
      if (controller.signal.aborted) return;
      const normalized = (data.notifications || []).map(normalizeNotification).filter(Boolean);
      setItems(normalized);
      setMeta({
        current_page: Number(data.current_page ?? 1),
        last_page: Number(data.last_page ?? 1),
        total: Number(data.total ?? normalized.length),
      });
    } catch {
      if (!controller.signal.aborted) setError(true);
    } finally {
      if (!controller.signal.aborted) setLoading(false);
    }
  }, [filter, category, page]);

  useEffect(() => {
    loadPage();
    return () => pending.current?.abort();
  }, [loadPage]);

  useEffect(() => {
    if (syncVersion > 1) loadPage(true);
  }, [syncVersion]);

  const inserted = useRef(null);
  // Insert real-time notifications live onto page 1 when viewing all or unread
  useEffect(() => {
    if (!lastReceived || inserted.current === lastReceived.id) return;
    inserted.current = lastReceived.id;
    if (page !== 1 || filter === "read") return;
    if (category && lastReceived.category !== category) return;
    setItems((prev) => {
      if (prev.some((n) => n.id === lastReceived.id)) return prev;
      return [lastReceived, ...prev].slice(0, 15);
    });
    setMeta((prev) => ({ ...prev, total: prev.total + 1 }));
  }, [lastReceived, page, filter, category]);

  const handleMarkRead = async (item) => {
    if (item.read_at) return;
    if (!await markRead(item.id)) return setError(true);
    const nowIso = new Date().toISOString();
    if (filter === "unread") {
      setItems((prev) => prev.filter((n) => n.id !== item.id));
    } else {
      setItems((prev) => prev.map((n) => (n.id === item.id ? { ...n, read_at: nowIso } : n)));
    }
  };

  const handleOpen = async (item) => {
    if (!item.read_at) {
      await handleMarkRead(item);
    }
    const targetUrl = item.action_url || item.data?.action_url;
    if (targetUrl) {
      navigate(targetUrl);
    }
  };

  const handleMarkAll = async () => {
    if (!await markAllRead()) return setError(true);
    const nowIso = new Date().toISOString();
    if (filter === "unread") {
      setItems([]);
      setMeta((prev) => ({ ...prev, total: 0, last_page: 1 }));
    } else {
      setItems((prev) => prev.map((n) => ({ ...n, read_at: n.read_at || nowIso })));
    }
  };

  const availableCategories = user?.role === "admin"
    ? CATEGORIES
    : CATEGORIES.filter((c) => c !== "admin");

  return (
    <DashboardLayout role={user?.role || "beneficiary"} donorOperations={user?.role === "restaurant"}>
      <div className="max-w-4xl space-y-6" data-testid="notifications-page">
        <PageHeader
          title={t("notifications")}
          subtitle={t("notif_history_sub")}
          actions={
            <div className="flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={() => loadPage()}
                className="ikram-btn-secondary px-3.5 py-2 text-xs sm:text-sm"
                data-testid="notif-page-refresh"
              >
                <RefreshCw size={15} strokeWidth={1.75} />
                <span>{t("notif_refresh")}</span>
              </button>
              {unreadCount > 0 && (
                <button
                  type="button"
                  onClick={handleMarkAll}
                  className="ikram-btn-primary px-4 py-2 text-xs sm:text-sm"
                  data-testid="notif-page-mark-all"
                >
                  <CheckCheck size={15} strokeWidth={1.75} />
                  <span>{t("mark_all_read")}</span>
                </button>
              )}
            </div>
          }
        />

        {/* Filters bar */}
        <div className="ikram-card p-4 flex flex-wrap items-center justify-between gap-3">
          <div className="flex flex-wrap items-center gap-1.5" role="tablist" aria-label={t("notif_filter_label")}>
            {FILTERS.map((key) => {
              const active = filter === key;
              return (
                <button
                  key={key}
                  type="button"
                  role="tab"
                  aria-selected={active}
                  onClick={() => {
                    setFilter(key);
                    setPage(1);
                  }}
                  className={`px-3.5 py-2 rounded-brand text-xs sm:text-sm font-medium ikram-nav-font transition-colors ${
                    active
                      ? "bg-ikram-olive text-ikram-ivory shadow-brand-sm"
                      : "bg-ikram-ivory text-ikram-deep hover:bg-ikram-beige/70 border border-ikram-sage/45"
                  }`}
                  data-testid={`notif-filter-${key}`}
                >
                  <span>{t(`notif_filter_${key}`)}</span>
                  {key === "unread" && unreadCount > 0 && (
                    <span className={`ms-1.5 px-1.5 py-0.5 rounded-full text-[11px] font-bold ${
                      active ? "bg-ikram-ivory/20 text-ikram-ivory" : "bg-ikram-olive-soft text-ikram-olive"
                    }`}>
                      {unreadCount}
                    </span>
                  )}
                </button>
              );
            })}
          </div>

          <label className="flex items-center gap-2 text-xs sm:text-sm text-ikram-earth">
            <span>{t("notif_category_label")}</span>
            <select
              value={category}
              onChange={(e) => {
                setCategory(e.target.value);
                setPage(1);
              }}
              className="ikram-input py-1.5 px-3 text-xs sm:text-sm w-auto"
              data-testid="notif-category-filter"
            >
              {availableCategories.map((c) => (
                <option key={c || "all"} value={c}>
                  {t(c ? `notif_cat_${c}` : "notif_cat_all")}
                </option>
              ))}
            </select>
          </label>
        </div>

        {/* Notification list */}
        {loading ? (
          <LoadingState label={t("notif_loading")} />
        ) : error ? (
          <div className="ikram-card p-6 text-center space-y-3" data-testid="notif-page-error">
            <p className="text-sm text-status-danger">{t("notif_load_error")}</p>
            <button type="button" onClick={() => loadPage()} className="ikram-btn-secondary px-4 py-2 text-sm">
              {t("donor_retry")}
            </button>
          </div>
        ) : items.length === 0 ? (
          <EmptyState
            icon={<Bell size={28} strokeWidth={1.75} />}
            title={t("no_notifications")}
            description={t("notif_empty_desc")}
          />
        ) : (
          <div className="space-y-3" data-testid="notif-history-list">
            {items.map((item) => {
              const { title, message } = notificationText(item, lang);
              const unread = !item.read_at;
              const targetUrl = item.action_url || item.data?.action_url;

              return (
                <article
                  key={item.id}
                  className={`ikram-card p-4 sm:p-5 transition-colors flex flex-col sm:flex-row sm:items-start justify-between gap-4 ${
                    unread ? "border-ikram-olive/60 bg-ikram-olive-soft/45" : ""
                  }`}
                  data-testid={`notif-item-${item.id}`}
                >
                  <div className="flex items-start gap-3 min-w-0 flex-1">
                    <div className="w-10 h-10 rounded-brand bg-ikram-ivory border border-ikram-sage/50 flex items-center justify-center shrink-0 mt-0.5">
                      {categoryIcon(item.category)}
                    </div>
                    <div className="min-w-0 flex-1 space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        {title && (
                          <h2 className="text-sm sm:text-base font-bold font-heading text-ikram-deep">
                            {title}
                          </h2>
                        )}
                        <span
                          className={`ikram-badge px-2.5 py-0.5 rounded-full text-[11px] font-medium border ${
                            unread
                              ? "bg-ikram-olive-soft text-ikram-olive border-ikram-sage"
                              : "bg-ikram-beige/60 text-ikram-earth border-ikram-sage/50"
                          }`}
                        >
                          {t(unread ? "notif_unread_badge" : "notif_read_badge")}
                        </span>
                      </div>
                      {message && (
                        <p className="text-sm text-ikram-earth leading-relaxed">{message}</p>
                      )}
                      <div className="flex flex-wrap items-center gap-3 pt-1 text-xs text-ikram-earth/80">
                        <time dateTime={item.created_at}>
                          {formatNotificationTime(item.created_at, lang)}
                        </time>
                        <span className="text-ikram-sage">·</span>
                        <span>{t(`notif_cat_${item.category || "general"}`)}</span>
                      </div>
                    </div>
                  </div>

                  <div className="flex flex-wrap items-center gap-2 shrink-0 sm:pt-0.5">
                    {unread && (
                      <button
                        type="button"
                        onClick={() => handleMarkRead(item)}
                        className="ikram-btn-secondary px-3 py-1.5 text-xs"
                        data-testid={`notif-mark-read-${item.id}`}
                      >
                        <Check size={14} strokeWidth={1.75} />
                        <span>{t("notif_mark_read")}</span>
                      </button>
                    )}
                    {targetUrl && (
                      <button
                        type="button"
                        onClick={() => handleOpen(item)}
                        className="ikram-btn-primary px-3.5 py-1.5 text-xs"
                        data-testid={`notif-open-${item.id}`}
                      >
                        <span>{t("notif_open_details")}</span>
                        <ExternalLink size={13} strokeWidth={1.75} />
                      </button>
                    )}
                  </div>
                </article>
              );
            })}
          </div>
        )}

        {/* Pagination */}
        {meta.last_page > 1 && (
          <nav
            className="flex items-center justify-between gap-3 pt-2"
            aria-label="Pagination"
            data-testid="notif-pagination"
          >
            <button
              type="button"
              className="ikram-btn-secondary px-4 py-2 text-xs sm:text-sm"
              disabled={page <= 1}
              onClick={() => setPage((p) => Math.max(1, p - 1))}
              data-testid="notif-prev-page"
            >
              {t("donor_previous")}
            </button>
            <span className="text-sm text-ikram-earth tabular-nums">
              {page.toLocaleString(lang)} / {meta.last_page.toLocaleString(lang)} ({meta.total.toLocaleString(lang)})
            </span>
            <button
              type="button"
              className="ikram-btn-secondary px-4 py-2 text-xs sm:text-sm"
              disabled={page >= meta.last_page}
              onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
              data-testid="notif-next-page"
            >
              {t("donor_next")}
            </button>
          </nav>
        )}
      </div>
    </DashboardLayout>
  );
}
