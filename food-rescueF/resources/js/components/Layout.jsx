import React, { useState } from "react";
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
import NotificationBell from "./NotificationBell";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";

export function Topbar({ onToggleMobileNav, mobileNavOpen = false, showMobileMenuBtn = false }) {
  const { user, logout } = useAuth();
  const { lang, toggle, t } = useLang();
  const navigate = useNavigate();

  const handleLogout = async () => {
    await logout();
    navigate("/");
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
              <NotificationBell />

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

  const notificationsItem = {
    to: "/notifications",
    icon: <Bell size={18} strokeWidth={1.75} />,
    label: t("notifications"),
    key: "notifications",
  };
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
          notificationsItem,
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
          notificationsItem,
          termsItem,
        ]
      : role === "volunteer"
      ? [
          { to: "/volunteer", end: true, icon: <Truck size={18} strokeWidth={1.75} />, label: t("available_deliveries"), key: "avail" },
          { to: "/volunteer/mine", icon: <Package size={18} strokeWidth={1.75} />, label: t("deliveries"), key: "mine" },
          { to: "/volunteer/history", icon: <Activity size={18} strokeWidth={1.75} />, label: t("delivery_history"), key: "history" },
          notificationsItem,
          termsItem,
        ]
      : [
          { to: "/browse", end: true, icon: <Search size={18} strokeWidth={1.75} />, label: t("browse"), key: "browse" },
          { to: "/my-requests", icon: <Inbox size={18} strokeWidth={1.75} />, label: t("my_requests"), key: "mine" },
          notificationsItem,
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
