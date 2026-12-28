import React from "react";
import { Link } from "react-router-dom";
import { Inbox } from "lucide-react";
import BrandLogo from "./BrandLogo";
import { useLang } from "../context/LangContext";

export const IKRAM_CARD = "ikram-card p-5 sm:p-6";
export const IKRAM_INPUT = "ikram-input px-3.5 py-2.5 text-sm";
export const IKRAM_BTN_PRIMARY = "ikram-btn-primary px-5 py-2.5 text-sm";
export const IKRAM_BTN_SECONDARY = "ikram-btn-secondary px-4 py-2 text-sm";
export const IKRAM_LINK = "ikram-link";

export function PageHeader({ title, subtitle, actions }) {
  return (
    <div className="flex flex-wrap items-end justify-between gap-4 mb-6">
      <div>
        <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep tracking-tight">
          {title}
        </h1>
        {subtitle && (
          <p className="text-sm sm:text-base text-ikram-earth mt-1">{subtitle}</p>
        )}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2.5">{actions}</div>}
    </div>
  );
}

export function EmptyState({ text }) {
  return (
    <div className="py-16 px-6 text-center bg-ikram-surface border border-dashed border-ikram-sage rounded-brand-lg">
      <div className="w-12 h-12 rounded-brand bg-ikram-beige/70 text-ikram-olive flex items-center justify-center mx-auto mb-3">
        <Inbox size={22} strokeWidth={1.75} />
      </div>
      <p className="text-sm text-ikram-earth">{text}</p>
    </div>
  );
}

export function LoadingState({ label }) {
  const { t } = useLang();
  return (
    <div className="py-16 text-center text-ikram-earth text-sm" role="status">
      <div className="inline-flex items-center gap-3 px-4 py-2.5 rounded-brand bg-ikram-surface border border-ikram-sage/40">
        <BrandLogo variant="icon" theme="light" className="h-6 w-6 animate-pulse" />
        <span>{label || t("users_loading")}</span>
      </div>
    </div>
  );
}

export function BrandFooter() {
  const { t } = useLang();

  return (
    <footer className="border-t border-ikram-sage/40 bg-ikram-beige/45 mt-auto">
      <div className="max-w-7xl mx-auto px-4 sm:px-6 py-8 flex flex-col sm:flex-row items-center justify-between gap-5">
        <div className="flex flex-col sm:flex-row items-center gap-3 sm:gap-4 text-center sm:text-start">
          <Link to="/" aria-label={t("app_name")}>
            <BrandLogo variant="compact" theme="light" className="h-8 w-auto" />
          </Link>
          <span className="hidden sm:inline-block h-5 w-px bg-ikram-sage/60" aria-hidden="true" />
          <p className="text-sm font-medium text-ikram-earth">{t("tagline")}</p>
        </div>

        <div className="flex flex-wrap items-center justify-center gap-x-5 gap-y-2 text-xs sm:text-sm text-ikram-earth">
          <Link
            to="/terms"
            className="ikram-nav-font text-ikram-deep hover:text-ikram-olive transition-colors"
            data-testid="footer-terms"
          >
            {t("terms_and_conditions")}
          </Link>
          <span className="text-ikram-sage" aria-hidden="true">·</span>
          <span>
            © {new Date().getFullYear()} {t("footer_rights")}
          </span>
        </div>
      </div>
    </footer>
  );
}
