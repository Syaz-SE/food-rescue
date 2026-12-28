import React, { useEffect, useRef, useState } from "react";
import { Link, NavLink, useNavigate } from "react-router-dom";
import {
  Globe,
  LogOut,
  Utensils,
  LayoutDashboard,
  Package,
  Inbox,
  Truck,
  Search,
  UserCircle2,
  Users,
  Activity,
  FileText,
  Bell,
  MessageSquare,
  Menu,
  X,
} from "lucide-react";
import BrandLogo from "./BrandLogo";
import { BrandFooter } from "./IkramUI";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";

export function Topbar({ onToggleMobileNav, mobileNavOpen = false, showMobileMenuBtn = false }) {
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
    api
      .get("/notifications", { signal: request.signal })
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
    const timer = isAdmin
      ? window.setInterval(() => {
          if (!document.hidden) loadNotifications();
        }, 30000)
      : null;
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
      setNotifications((prev) =>
        prev.map((x) => ({ ...x, read_at: x.read_at || new Date().toISOString() }))
      );
      setUnreadCount(0);
    } catch {}
  };

  return (
    <header className="sticky top-0 z-40 bg-ikram-surface/95 backdrop-blur-md border-b border-ikram-sage/45 shadow-brand-sm">
      <div className="max-w-7xl mx-auto px-3 sm:px-6 h-16 flex items-center justify-between gap-2 sm:gap-4">
        {/* Right in RTL (Start): Compact IKRAM Logo + optional mobile menu toggle */}
        <div className="flex items-center gap-1.5 sm:gap-2 shrink-0">
          {showMobileMenuBtn && (
            <button
              type="button"
              onClick={onToggleMobileNav}
              aria-label={t("nav_menu")}
              aria-expanded={mobileNavOpen}
              className="lg:hidden inline-flex items-center justify-center p-2 rounded-brand text-ikram-deep hover:bg-ikram-beige/70 transition-colors"
              data-testid="mobile-nav-toggle"
            >
              {mobileNavOpen ? <X size={20} strokeWidth={1.75} /> : <Menu size={20} strokeWidth={1.75} />}
            </button>
          )}
          <Link
            to="/"
            className="flex items-center gap-2 py-1 shrink-0 focus-visible:rounded-brand"
            data-testid="nav-home"
            aria-label={t("app_name")}
          >
            <BrandLogo variant="compact" theme="light" className="h-7 sm:h-10 w-auto" />
          </Link>
        </div>

        {/* Center: Primary Navigation Links */}
        <nav
          aria-label="Primary"
          className="hidden lg:flex items-center gap-1 ikram-nav-font text-sm font-medium shrink-0"
        >
          {user ? (
            <Link
              to={roleHome(user.role)}
              className="inline-flex items-center gap-2 px-3.5 py-2 rounded-brand whitespace-nowrap text-ikram-deep hover:text-ikram-olive hover:bg-ikram-beige/60 transition-colors"
              data-testid="nav-dashboard"
            >
              <LayoutDashboard size={16} strokeWidth={1.75} />
              <span>{t("dashboard")}</span>
            </Link>
          ) : (
            <a
              href="/#how-it-works"
              className="inline-flex items-center gap-2 px-3.5 py-2 rounded-brand whitespace-nowrap text-ikram-deep hover:text-ikram-olive hover:bg-ikram-beige/60 transition-colors"
            >
              {t("nav_how_it_works")}
            </a>
          )}
          <Link
            to="/terms"
            className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-brand whitespace-nowrap text-ikram-deep hover:text-ikram-olive hover:bg-ikram-beige/60 transition-colors"
            data-testid="nav-terms"
            aria-label={t("terms_and_conditions")}
          >
            <FileText size={16} strokeWidth={1.75} />
            <span>{t("terms_and_conditions")}</span>
          </Link>
        </nav>

        {/* Left in RTL (End): Language Switcher, Auth Controls / Primary Olive CTA */}
        <div className="flex items-center gap-1 sm:gap-2 shrink-0">
          <button
            type="button"
            onClick={toggle}
            className="inline-flex items-center gap-1 px-2 sm:px-3 py-2 rounded-brand whitespace-nowrap text-ikram-earth hover:text-ikram-deep hover:bg-ikram-beige/60 transition-colors text-xs sm:text-sm font-medium ikram-nav-font"
            data-testid="lang-switcher"
            aria-label="Toggle language"
          >
            <Globe size={15} strokeWidth={1.75} />
            <span>{lang === "en" ? "عربي" : "EN"}</span>
          </button>

          {user ? (
            <>
              <div className="relative">
                <button
                  type="button"
                  onClick={() => {
                    const next = !notifOpen;
                    setNotifOpen(next);
                    if (next) loadNotifications();
                  }}
                  className="relative inline-flex items-center justify-center p-2 rounded-brand text-ikram-deep hover:text-ikram-olive hover:bg-ikram-beige/60 transition-colors"
                  data-testid="nav-notifications"
                  aria-label={t("notifications")}
                >
                  <Bell size={18} strokeWidth={1.75} />
                  {unreadCount > 0 && (
                    <span
                      className="absolute -top-0.5 -end-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-ikram-olive text-ikram-ivory text-[10px] font-bold flex items-center justify-center"
                      data-testid="notifications-badge"
                    >
                      {unreadCount}
                    </span>
                  )}
                </button>
                {notifOpen && (
                  <div
                    className="absolute end-0 mt-2 w-80 bg-ikram-surface rounded-brand-lg border border-ikram-sage/60 shadow-brand-lg p-3 z-50"
                    data-testid="notifications-dropdown"
                  >
                    <div className="flex items-center justify-between px-2 pb-2 border-b border-ikram-sage/35">
                      <span className="text-sm font-semibold text-ikram-deep font-heading">
                        {t("notifications")}
                      </span>
                      {unreadCount > 0 && (
                        <button
                          type="button"
                          onClick={markAllRead}
                          className="text-xs text-ikram-olive hover:underline font-medium"
                          data-testid="notifications-mark-all"
                        >
                          {t("mark_all_read")}
                        </button>
                      )}
                    </div>
                    <div className="max-h-72 overflow-y-auto divide-y divide-ikram-sage/25">
                      {notifications.length === 0 ? (
                        <p className="text-xs text-ikram-earth text-center py-6">
                          {t("no_notifications")}
                        </p>
                      ) : (
                        notifications.map((n) => (
                          <button
                            type="button"
                            key={n.id}
                            onClick={() => openNotification(n)}
                            className={`w-full text-start px-2.5 py-2.5 rounded-brand-sm hover:bg-ikram-beige/45 transition-colors ${
                              !n.read_at ? "bg-ikram-olive-soft" : ""
                            }`}
                            data-testid={`notification-${n.id}`}
                          >
                            <p className="text-xs text-ikram-deep leading-relaxed">
                              {lang === "ar"
                                ? n.data?.message_ar
                                : n.data?.message_en || n.data?.message_ar}
                            </p>
                            {n.data?.food_id && n.data?.status && (
                              <p className="mt-1 text-xs text-ikram-earth">
                                {t("food_state_" + n.data.status)} · {t("donation_remaining_quantity")}{" "}
                                {n.data.remaining_quantity ?? "—"}
                                {n.data.unit && " " + t("donation_unit_" + n.data.unit)}
                              </p>
                            )}
                            <span className="text-[11px] text-ikram-earth/75 mt-1 block">
                              {new Date(n.created_at).toLocaleDateString(
                                lang === "ar" ? "ar-EG" : "en-US"
                              )}
                            </span>
                          </button>
                        ))
                      )}
                    </div>
                  </div>
                )}
              </div>

              <Link
                to="/account"
                className="inline-flex items-center gap-2 px-2 sm:px-3 py-2 rounded-brand text-sm text-ikram-deep hover:text-ikram-olive hover:bg-ikram-beige/60 transition-colors"
                aria-label={t("my_account")}
                data-testid="nav-account"
              >
                <UserCircle2 size={18} strokeWidth={1.75} />
                <span className="hidden sm:inline max-w-36 truncate font-medium" data-testid="nav-user-name">
                  {user.name}
                </span>
              </Link>
              <button
                type="button"
                onClick={handleLogout}
                className="inline-flex items-center gap-1.5 px-2.5 sm:px-3 py-2 rounded-brand text-ikram-earth hover:text-ikram-deep hover:bg-ikram-beige/60 text-sm transition-colors"
                data-testid="nav-logout"
                aria-label={t("logout")}
              >
                <LogOut size={16} strokeWidth={1.75} />
                <span className="hidden sm:inline">{t("logout")}</span>
              </button>
            </>
          ) : (
            <>
              <Link
                to="/login"
                className="px-2 sm:px-3.5 py-2 rounded-brand whitespace-nowrap text-ikram-deep hover:text-ikram-olive hover:bg-ikram-beige/60 text-xs sm:text-sm font-medium ikram-nav-font transition-colors"
                data-testid="nav-login"
              >
                {t("login")}
              </Link>
              <Link
                to="/register"
                className="ikram-btn-primary ikram-nav-font whitespace-nowrap px-2.5 sm:px-5 py-2 text-xs sm:text-sm"
                data-testid="nav-signup"
              >
                <span className="hidden sm:inline">{t("share_surplus_cta")}</span>
                <span className="sm:hidden">{t("signup")}</span>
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

export function Sidebar({ items, mobileOpen = false, onCloseMobile }) {
  const { t } = useLang();

  const navLinks = (
    <nav className="p-4 space-y-1 ikram-nav-font" aria-label="Dashboard navigation">
      {items.map((it) => (
        <NavLink
          key={it.to}
          to={it.to}
          end={it.end}
          onClick={onCloseMobile}
          className={({ isActive }) =>
            `flex items-center gap-3 px-4 py-3 rounded-brand text-sm font-medium transition-colors ${
              isActive
                ? "bg-ikram-olive-soft text-ikram-deep font-semibold border border-ikram-sage/55"
                : "text-ikram-earth hover:bg-ikram-beige/55 hover:text-ikram-deep"
            }`
          }
          data-testid={`side-${it.key}`}
        >
          <span className="shrink-0">{it.icon}</span>
          <span className="truncate">{it.label}</span>
        </NavLink>
      ))}
    </nav>
  );

  return (
    <>
      {/* Desktop sidebar */}
      <aside className="w-64 shrink-0 bg-ikram-surface border-e border-ikram-sage/40 min-h-[calc(100vh-4rem)] hidden lg:flex lg:flex-col lg:justify-between">
        {navLinks}
        <div className="p-4 border-t border-ikram-sage/30 flex items-center gap-2.5 text-xs text-ikram-earth">
          <BrandLogo variant="icon" theme="light" className="h-7 w-7" />
          <span className="leading-snug">{t("tagline")}</span>
        </div>
      </aside>

      {/* Mobile slide-down drawer */}
      {mobileOpen && (
        <div className="lg:hidden fixed inset-x-0 top-16 bottom-0 z-30 bg-ikram-deep/35 backdrop-blur-[1px]" onClick={onCloseMobile}>
          <aside
            className="w-72 max-w-[85vw] h-full bg-ikram-surface border-e border-ikram-sage/50 shadow-brand-lg overflow-y-auto flex flex-col justify-between"
            onClick={(e) => e.stopPropagation()}
          >
            {navLinks}
            <div className="p-4 border-t border-ikram-sage/30 flex items-center gap-2.5 text-xs text-ikram-earth">
              <BrandLogo variant="icon" theme="light" className="h-7 w-7" />
              <span className="leading-snug">{t("tagline")}</span>
            </div>
          </aside>
        </div>
      )}
    </>
  );
}

export function DashboardLayout({ children, role, donorOperations = false }) {
  const { t } = useLang();
  const { user } = useAuth();
  const [mobileNavOpen, setMobileNavOpen] = useState(false);

  const termsItem = {
    to: "/terms",
    icon: <FileText size={18} strokeWidth={1.75} />,
    label: t("terms_and_conditions"),
    key: "terms",
  };
  const items =
    role === "admin"
      ? [
          { to: "/admin", end: true, icon: <LayoutDashboard size={18} strokeWidth={1.75} />, label: t("admin_overview"), key: "ov" },
          { to: "/admin/users", icon: <Users size={18} strokeWidth={1.75} />, label: t("admin_users"), key: "u" },
          { to: "/admin/donors", icon: <Utensils size={18} strokeWidth={1.75} />, label: t("admin_donors"), key: "donors" },
          { to: "/admin/beneficiaries", icon: <Users size={18} strokeWidth={1.75} />, label: t("admin_beneficiaries"), key: "beneficiaries" },
          { to: "/admin/volunteers", icon: <Truck size={18} strokeWidth={1.75} />, label: t("admin_volunteers"), key: "volunteers" },
          { to: "/admin/foods", icon: <Package size={18} strokeWidth={1.75} />, label: t("admin_foods"), key: "f" },
          { to: "/admin/requests", icon: <Inbox size={18} strokeWidth={1.75} />, label: t("admin_requests"), key: "r" },
          { to: "/admin/matching", icon: <Activity size={18} strokeWidth={1.75} />, label: t("admin_matching"), key: "matching" },
          { to: "/admin/deliveries", icon: <Truck size={18} strokeWidth={1.75} />, label: t("admin_deliveries"), key: "d" },
          { to: "/admin/analytics", icon: <Activity size={18} strokeWidth={1.75} />, label: t("admin_analytics"), key: "a" },
          { to: "/admin/feedback", icon: <MessageSquare size={18} strokeWidth={1.75} />, label: t("admin_feedback"), key: "fb" },
          termsItem,
        ]
      : role === "restaurant"
      ? [
          { to: "/restaurant", end: true, icon: <LayoutDashboard size={18} strokeWidth={1.75} />, label: t("dashboard"), key: "dash" },
          { to: "/restaurant/registration", icon: <FileText size={18} strokeWidth={1.75} />, label: t("donor_view_registration"), key: "registration" },
          ...(donorOperations
            ? [
                { to: "/restaurant/listings", icon: <Package size={18} strokeWidth={1.75} />, label: t("my_listings"), key: "listings" },
                { to: "/restaurant/requests", icon: <Inbox size={18} strokeWidth={1.75} />, label: t("requests_inbox"), key: "requests" },
              ]
            : []),
          termsItem,
        ]
      : role === "volunteer"
      ? [
          { to: "/volunteer", end: true, icon: <Truck size={18} strokeWidth={1.75} />, label: t("available_deliveries"), key: "avail" },
          { to: "/volunteer/mine", icon: <Package size={18} strokeWidth={1.75} />, label: t("deliveries"), key: "mine" },
          termsItem,
        ]
      : [
          { to: "/browse", end: true, icon: <Search size={18} strokeWidth={1.75} />, label: t("browse"), key: "browse" },
          { to: "/my-requests", icon: <Inbox size={18} strokeWidth={1.75} />, label: t("my_requests"), key: "mine" },
          termsItem,
        ];

  return (
    <div className="min-h-screen bg-ikram-ivory text-ikram-deep flex flex-col">
      <Topbar
        showMobileMenuBtn
        mobileNavOpen={mobileNavOpen}
        onToggleMobileNav={() => setMobileNavOpen((open) => !open)}
      />
      <div className="max-w-7xl w-full mx-auto flex flex-1">
        <Sidebar
          items={items}
          mobileOpen={mobileNavOpen}
          onCloseMobile={() => setMobileNavOpen(false)}
        />
        <main className="min-w-0 flex-1 p-4 sm:p-6 md:p-8">
          {user?.has_outdated_terms && !user?.needs_terms_acceptance && (
            <div
              className="mb-6 rounded-brand-lg border border-amber-300 bg-status-warning-bg px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-sm text-status-warning"
              data-testid="terms-notice-banner"
            >
              <span>{t("terms_update_notice_banner")}</span>
              <Link
                to="/terms"
                className="font-semibold text-ikram-olive hover:underline"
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

export function PublicLayout({ children, showFooter = true }) {
  return (
    <div className="min-h-screen bg-ikram-ivory text-ikram-deep flex flex-col">
      <Topbar />
      <main className="flex-1">{children}</main>
      {showFooter && <BrandFooter />}
    </div>
  );
}
