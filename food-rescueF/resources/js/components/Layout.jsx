import React, { useEffect, useRef, useState } from "react";
import { Link, NavLink, useNavigate } from "react-router-dom";
import { Globe, LogOut, Utensils, LayoutDashboard, Package, Inbox, Truck, Search, UserCircle2, Users, Activity, FileText, Bell, MessageSquare } from "lucide-react";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";

export function Topbar() {
  const { user, logout } = useAuth();
  const { lang, toggle, t } = useLang();
  const navigate = useNavigate();
  const [notifOpen, setNotifOpen] = useState(false);
  const [notifications, setNotifications] = useState([]);
  const [unreadCount, setUnreadCount] = useState(0);
  const notificationRequest = useRef(null);
  const userId = user?.id;
  const isAdmin = user?.role === "admin";

  const loadNotifications = () => {
    if (!userId) return;
    notificationRequest.current?.abort();
    const request = new AbortController();
    notificationRequest.current = request;
    api.get("/notifications", { signal: request.signal })
      .then(({ data }) => {
        if (request.signal.aborted) return;
        setNotifications(data.notifications || []);
        setUnreadCount(data.unread_count || 0);
      })
      .catch(() => {});
  };

  useEffect(() => {
    if (!userId) {
      setNotifications([]);
      setUnreadCount(0);
      return;
    }
    loadNotifications();
    const timer = isAdmin ? window.setInterval(() => { if (!document.hidden) loadNotifications(); }, 30000) : null;
    return () => {
      notificationRequest.current?.abort();
      if (timer !== null) window.clearInterval(timer);
    };
  }, [userId, isAdmin]);

  const handleLogout = async () => {
    notificationRequest.current?.abort();
    await logout();
    navigate("/");
  };

  const openNotification = async (n) => {
    if (!n.read_at) {
      try {
        await api.patch(`/notifications/${n.id}/read`);
        notificationRequest.current?.abort();
        setNotifications((prev) =>
          prev.map((x) => (x.id === n.id ? { ...x, read_at: new Date().toISOString() } : x))
        );
        setUnreadCount((c) => Math.max(0, c - 1));
      } catch {}
    }
    setNotifOpen(false);
    if (n.data?.action_url) {
      navigate(n.data.action_url);
    }
  };

  const markAllRead = async () => {
    try {
      await api.post("/notifications/read-all");
      notificationRequest.current?.abort();
      setNotifications((prev) => prev.map((x) => ({ ...x, read_at: x.read_at || new Date().toISOString() })));
      setUnreadCount(0);
    } catch {}
  };

  return (
    <header className="sticky top-0 z-40 bg-white/80 backdrop-blur-md border-b border-gray-200">
      <div className="max-w-7xl mx-auto px-3 sm:px-6 h-16 flex items-center justify-between gap-2 sm:gap-4">
        <Link to="/" className="flex items-center gap-2" data-testid="nav-home">
          <div className="w-9 h-9 rounded-xl bg-rose-500 flex items-center justify-center text-white">
            <Utensils size={18} />
          </div>
          <span className="font-semibold text-lg text-gray-900" style={{ fontFamily: "Outfit, sans-serif" }}>
            {t("app_name")}
          </span>
        </Link>
        <div className="flex items-center gap-1 sm:gap-2">
          <Link
            to="/terms"
            className="inline-flex items-center gap-1.5 px-2.5 sm:px-3 py-2 rounded-xl text-gray-600 hover:text-rose-600 hover:bg-rose-50 transition-colors text-sm font-medium"
            data-testid="nav-terms"
            aria-label={t("terms_and_conditions")}
          >
            <FileText size={16} />
            <span className="hidden sm:inline">{t("terms_and_conditions")}</span>
          </Link>
          <button
            onClick={toggle}
            className="inline-flex items-center gap-2 px-3 py-2 rounded-xl text-gray-600 hover:text-rose-600 hover:bg-rose-50 transition-colors text-sm font-medium"
            data-testid="lang-switcher"
            aria-label="Toggle language"
          >
            <Globe size={16} />
            {lang === "en" ? "عربي" : "EN"}
          </button>

          {user ? (
            <>
              <div className="relative">
                <button
                  onClick={() => {
                    const next = !notifOpen;
                    setNotifOpen(next);
                    if (next) loadNotifications();
                  }}
                  className="relative inline-flex items-center justify-center p-2 rounded-xl text-gray-600 hover:text-rose-600 hover:bg-rose-50 transition-colors"
                  data-testid="nav-notifications"
                  aria-label={t("notifications")}
                >
                  <Bell size={18} />
                  {unreadCount > 0 && (
                    <span
                      className="absolute -top-0.5 -end-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center"
                      data-testid="notifications-badge"
                    >
                      {unreadCount}
                    </span>
                  )}
                </button>
                {notifOpen && (
                  <div
                    className="absolute end-0 mt-2 w-80 bg-white rounded-2xl border border-gray-200 shadow-lg p-3 z-50"
                    data-testid="notifications-dropdown"
                  >
                    <div className="flex items-center justify-between px-2 pb-2 border-b border-gray-100">
                      <span className="text-sm font-semibold text-gray-900">{t("notifications")}</span>
                      {unreadCount > 0 && (
                        <button
                          onClick={markAllRead}
                          className="text-xs text-rose-600 hover:underline"
                          data-testid="notifications-mark-all"
                        >
                          {t("mark_all_read")}
                        </button>
                      )}
                    </div>
                    <div className="max-h-72 overflow-y-auto divide-y divide-gray-100">
                      {notifications.length === 0 ? (
                        <p className="text-xs text-gray-400 text-center py-6">{t("no_notifications")}</p>
                      ) : (
                        notifications.map((n) => (
                          <button
                            key={n.id}
                            onClick={() => openNotification(n)}
                            className={`w-full text-start px-2 py-2.5 rounded-lg hover:bg-gray-50 transition-colors ${
                              !n.read_at ? "bg-rose-50/50" : ""
                            }`}
                            data-testid={`notification-${n.id}`}
                          >
                            <p className="text-xs text-gray-800 leading-relaxed">
                              {lang === "ar" ? n.data?.message_ar : n.data?.message_en || n.data?.message_ar}
                            </p>
                            {n.data?.food_id && n.data?.status && <p className="mt-1 text-xs text-gray-600">
                              {t("food_state_" + n.data.status)} · {t("donation_remaining_quantity")} {n.data.remaining_quantity ?? "—"}
                              {n.data.unit && " " + t("donation_unit_" + n.data.unit)}
                            </p>}
                            <span className="text-[11px] text-gray-400 mt-1 block">
                              {new Date(n.created_at).toLocaleDateString(lang === "ar" ? "ar-EG" : "en-US")}
                            </span>
                          </button>
                        ))
                      )}
                    </div>
                  </div>
                )}
              </div>
              <Link
                to={roleHome(user.role)}
                className="hidden md:inline-flex items-center gap-2 px-3 py-2 text-sm rounded-xl text-gray-700 hover:text-rose-600 hover:bg-rose-50"
                data-testid="nav-dashboard"
              >
                <LayoutDashboard size={16} /> {t("dashboard")}
              </Link>
              <Link
                to="/account"
                className="inline-flex items-center gap-2 px-2 sm:px-3 py-2 rounded-xl text-sm text-gray-600 hover:text-rose-600 hover:bg-rose-50"
                aria-label={t("my_account")}
                data-testid="nav-account"
              >
                <UserCircle2 size={18} />
                <span className="hidden md:inline max-w-40 truncate" data-testid="nav-user-name">{user.name}</span>
              </Link>
              <button
                onClick={handleLogout}
                className="inline-flex items-center gap-2 px-3 py-2 rounded-xl text-gray-600 hover:text-rose-600 hover:bg-rose-50 text-sm"
                data-testid="nav-logout"
                aria-label={t("logout")}
              >
                <LogOut size={16} /> <span className="hidden sm:inline">{t("logout")}</span>
              </button>
            </>
          ) : (
            <>
              <Link to="/login" className="px-4 py-2 rounded-xl text-gray-700 hover:text-rose-600 hover:bg-rose-50 text-sm font-medium" data-testid="nav-login">
                {t("login")}
              </Link>
              <Link to="/register" className="px-4 py-2 rounded-xl bg-rose-500 text-white hover:bg-rose-600 text-sm font-medium" data-testid="nav-signup">
                {t("get_started")}
              </Link>
            </>
          )}
        </div>
      </div>
    </header>
  );
}

export function roleHome(role) {
  if (role === "admin") return "/admin";
  if (role === "restaurant") return "/restaurant";
  if (role === "volunteer") return "/volunteer";
  return "/browse";
}

export function Sidebar({ items }) {
  return (
    <aside className="w-64 shrink-0 bg-white border-e border-gray-200 min-h-[calc(100vh-4rem)] hidden lg:block">
      <nav className="p-4 space-y-1">
        {items.map((it) => (
          <NavLink
            key={it.to}
            to={it.to}
            end={it.end}
            className={({ isActive }) =>
              `flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium transition-colors ${
                isActive ? "bg-rose-50 text-rose-600" : "text-gray-600 hover:bg-gray-50 hover:text-gray-900"
              }`
            }
            data-testid={`side-${it.key}`}
          >
            {it.icon}
            {it.label}
          </NavLink>
        ))}
      </nav>
    </aside>
  );
}

export function DashboardLayout({ children, role, donorOperations = false }) {
  const { t } = useLang();
  const { user } = useAuth();
  const termsItem = { to: "/terms", icon: <FileText size={18} />, label: t("terms_and_conditions"), key: "terms" };
  const items =
    role === "admin"
      ? [
          { to: "/admin", end: true, icon: <LayoutDashboard size={18} />, label: t("admin_overview"), key: "ov" },
          { to: "/admin/users", icon: <Users size={18} />, label: t("admin_users"), key: "u" },
          { to: "/admin/donors", icon: <Utensils size={18} />, label: t("admin_donors"), key: "donors" },
          { to: "/admin/beneficiaries", icon: <Users size={18} />, label: t("admin_beneficiaries"), key: "beneficiaries" },
          { to: "/admin/volunteers", icon: <Truck size={18} />, label: t("admin_volunteers"), key: "volunteers" },
          { to: "/admin/foods", icon: <Package size={18} />, label: t("admin_foods"), key: "f" },
          { to: "/admin/requests", icon: <Inbox size={18} />, label: t("admin_requests"), key: "r" },
          { to: "/admin/matching", icon: <Activity size={18} />, label: t("admin_matching"), key: "matching" },
          { to: "/admin/deliveries", icon: <Truck size={18} />, label: t("admin_deliveries"), key: "d" },
          { to: "/admin/analytics", icon: <Activity size={18} />, label: t("admin_analytics"), key: "a" },
          { to: "/admin/feedback", icon: <MessageSquare size={18} />, label: t("admin_feedback"), key: "fb" },
          termsItem,
        ]
      : role === "restaurant"
      ? [
          { to: "/restaurant", end: true, icon: <LayoutDashboard size={18} />, label: t("dashboard"), key: "dash" },
          { to: "/restaurant/registration", icon: <FileText size={18} />, label: t("donor_view_registration"), key: "registration" },
          ...(donorOperations ? [
            { to: "/restaurant/listings", icon: <Package size={18} />, label: t("my_listings"), key: "listings" },
            { to: "/restaurant/requests", icon: <Inbox size={18} />, label: t("requests_inbox"), key: "requests" },
          ] : []),
          termsItem,
        ]
      : role === "volunteer"
      ? [
          { to: "/volunteer", end: true, icon: <Truck size={18} />, label: t("available_deliveries"), key: "avail" },
          { to: "/volunteer/mine", icon: <Package size={18} />, label: t("deliveries"), key: "mine" },
          termsItem,
        ]
      : [
          { to: "/browse", end: true, icon: <Search size={18} />, label: t("browse"), key: "browse" },
          { to: "/my-requests", icon: <Inbox size={18} />, label: t("my_requests"), key: "mine" },
          termsItem,
        ];
  return (
    <div className="min-h-screen bg-gray-50">
      <Topbar />
      <div className="max-w-7xl mx-auto flex">
        <Sidebar items={items} />
        <main className="min-w-0 flex-1 p-6 md:p-8">
          {user?.has_outdated_terms && !user?.needs_terms_acceptance && (
            <div
              className="mb-6 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-sm text-amber-900"
              data-testid="terms-notice-banner"
            >
              <span>{t("terms_update_notice_banner")}</span>
              <Link
                to="/terms"
                className="font-semibold text-rose-600 hover:underline"
                data-testid="terms-notice-link"
              >
                {t("review_terms")}
              </Link>
            </div>
          )}
          {children}
        </main>
      </div>
    </div>
  );
}

export function PublicLayout({ children }) {
  return (
    <div className="min-h-screen bg-white">
      <Topbar />
      <main>{children}</main>
    </div>
  );
}
