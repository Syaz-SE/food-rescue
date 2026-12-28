import React, { useEffect, useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { ArrowRight, CheckCircle2, FileText, ShieldAlert } from "lucide-react";
import { toast } from "sonner";
import { DashboardLayout, PublicLayout, roleHome } from "../components/Layout";
import BrandLogo from "../components/BrandLogo";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

export default function Terms() {
  const { user, refresh } = useAuth();
  const { t, lang } = useLang();
  const location = useLocation();
  const navigate = useNavigate();

  const [meta, setMeta] = useState(null);
  const [metaFailed, setMetaFailed] = useState(false);
  const [metaAttempt, setMetaAttempt] = useState(0);
  const [history, setHistory] = useState([]);
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    const request = new AbortController();
    setMetaFailed(false);
    api.get("/terms/current", { signal: request.signal })
      .then(({ data }) => { if (!request.signal.aborted) setMeta(data); })
      .catch(() => { if (!request.signal.aborted) setMetaFailed(true); });
    return () => request.abort();
  }, [metaAttempt]);

  useEffect(() => {
    if (meta && location.hash) {
      document.getElementById(location.hash.slice(1))?.scrollIntoView();
    }
  }, [meta, location.hash]);

  useEffect(() => {
    if (user) {
      api
        .get("/terms/history")
        .then(({ data }) => setHistory(data))
        .catch(() => {});
    } else {
      setHistory([]);
    }
  }, [user]);

  const handleAccept = async (e) => {
    e.preventDefault();
    setError("");
    if (!accepted || !meta) {
      const msg = t("terms_required_error");
      setError(msg);
      toast.error(msg);
      return;
    }
    setBusy(true);
    try {
      const { data } = await api.post("/terms/accept", {
        terms_accepted: true,
        privacy_policy_accepted: true,
        policy_version: meta.version,
      });
      await refresh();
      toast.success(t("terms_accepted_success"));
      setHistory((prior) => [data.acceptance, ...prior.filter((item) => item.id !== data.acceptance.id)]);
      setAccepted(false);
      if (user) {
        navigate(roleHome(user.role));
      }
    } catch (err) {
      if (err.response?.data?.errors?.policy_version) {
        setAccepted(false);
        setMeta(null);
        setMetaAttempt((attempt) => attempt + 1);
        setError(t("policies_version_changed"));
        return;
      }
      const msg =
        formatApiError(
          err.response?.data?.detail ??
            err.response?.data?.errors ??
            err.response?.data?.message
        ) || err.message;
      setError(msg);
      toast.error(msg);
    } finally {
      setBusy(false);
    }
  };

  const fromRegister = Boolean(location.state?.fromRegister);
  const needsReacceptance = Boolean(user?.needs_terms_acceptance);
  const showAcceptBox = Boolean(user && (user.needs_terms_acceptance || user.has_outdated_terms));
  const latestExplicitAcceptance = history.find((item) => item.terms_accepted && item.privacy_policy_accepted);

  const content = (
    <div
      dir="rtl"
      lang="ar"
      className="max-w-4xl mx-auto px-4 sm:px-6 py-8 md:py-12"
      data-testid="terms-page"
    >
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        {!user ? (
          <Link
            to={fromRegister ? "/register" : "/"}
            className="ikram-btn-secondary px-4 py-2 text-sm"
            data-testid="terms-back-btn"
          >
            <ArrowRight size={16} strokeWidth={1.75} />
            {fromRegister ? t("back_to_register") : t("back")}
          </Link>
        ) : !needsReacceptance ? (
          <Link
            to={roleHome(user.role)}
            className="ikram-btn-secondary px-4 py-2 text-sm"
            data-testid="terms-back-dashboard"
          >
            <ArrowRight size={16} strokeWidth={1.75} />
            {t("back_to_dashboard")}
          </Link>
        ) : (
          <span />
        )}

        {!user && !fromRegister && (
          <Link
            to="/register"
            className="ikram-btn-primary px-4 py-2 text-sm"
            data-testid="terms-go-register"
          >
            {t("signup")}
          </Link>
        )}
      </div>

      {needsReacceptance && (
        <div
          className="mb-6 rounded-brand-lg border border-amber-300 bg-status-warning-bg p-4 sm:p-5 flex items-start gap-3 text-status-warning"
          role="alert"
          data-testid="terms-reaccept-banner"
        >
          <ShieldAlert className="shrink-0 mt-0.5 text-status-warning" size={20} strokeWidth={1.75} />
          <div className="text-sm leading-relaxed">
            <p className="font-semibold">{t("terms_update_required_banner")}</p>
            {meta?.summary && <p className="mt-1">{meta.summary}</p>}
          </div>
        </div>
      )}

      <header className="ikram-card p-6 sm:p-8 mb-6">
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div className="flex items-start gap-4 flex-1">
            <div className="w-12 h-12 rounded-brand bg-ikram-olive-soft text-ikram-olive border border-ikram-sage/45 flex items-center justify-center shrink-0">
              <FileText size={22} strokeWidth={1.75} />
            </div>
            <div className="flex-1">
              <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep leading-snug" data-testid="terms-title">
                {meta?.title ?? "سياسات وشروط استخدام منصة إكرام"}
              </h1>
              <div className="mt-3 flex flex-wrap items-center gap-3 text-xs sm:text-sm text-ikram-earth">
                {meta?.version && (
                  <span
                    className="ikram-badge inline-flex items-center px-3 py-1 rounded-full bg-ikram-olive-soft text-ikram-deep border border-ikram-sage font-medium"
                    data-testid="terms-current-version"
                  >
                    {t("policy_version")} <bdi>{meta.version}</bdi>
                  </span>
                )}
                {user && (
                  <span
                    className="ikram-badge inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-ikram-beige/70 text-ikram-deep border border-ikram-sage/60"
                    data-testid="terms-user-status"
                  >
                    {latestExplicitAcceptance ? (
                      <>
                        <CheckCircle2 size={14} strokeWidth={1.75} className="text-status-success" />
                        {t("accepted_version")} <bdi>{latestExplicitAcceptance.policy_version}</bdi> ·{" "}
                        {new Date(latestExplicitAcceptance.accepted_at).toLocaleDateString(
                          lang === "ar" ? "ar-EG" : "en-US"
                        )}
                      </>
                    ) : (
                      t("not_accepted_yet")
                    )}
                  </span>
                )}
              </div>
              {meta?.summary && !needsReacceptance && (
                <p className="mt-3 text-sm text-ikram-earth bg-ikram-ivory rounded-brand px-4 py-3 border border-ikram-sage/40">
                  {meta.summary}
                </p>
              )}
            </div>
          </div>
          <BrandLogo variant="compact" theme="light" className="h-9 hidden sm:block" />
        </div>
      </header>

      {meta ? (
        <div className="space-y-8" data-testid="terms-sections">
          <nav className="flex flex-wrap gap-4 text-sm font-medium ikram-nav-font">
            <a className="ikram-link underline" href="#terms-document">{t("policies_terms_title")}</a>
            <a className="ikram-link underline" href="#privacy-document">{t("policies_privacy_title")}</a>
          </nav>
          {["terms", "privacy"].map((type) => (
            <section key={type} id={type + "-document"} className="space-y-5 scroll-mt-6" dir="auto">
              <h2 className="text-xl font-bold font-heading text-ikram-deep">{t("policies_" + type + "_title")}</h2>
              {meta.documents[type].map((section, index) => (
                <div key={index} className="ikram-card p-6 sm:p-7">
                  <h3 className="mb-4 border-b border-ikram-sage/35 pb-3 text-lg font-bold font-heading text-ikram-deep">{section.title}</h3>
                  <ol className="list-inside list-decimal space-y-3 text-sm leading-8 text-ikram-deep/90 sm:text-base">
                    {section.clauses.map((clause, clauseIndex) => <li key={clauseIndex}>{clause}</li>)}
                  </ol>
                </div>
              ))}
            </section>
          ))}
        </div>
      ) : metaFailed ? (
        <p role="alert" className="text-sm text-status-danger">
          {t("policies_load_error")} <button type="button" className="underline" onClick={() => setMetaAttempt((attempt) => attempt + 1)}>{t("donor_retry")}</button>
        </p>
      ) : <p role="status" className="text-sm text-ikram-earth">{t("users_loading")}</p>}

      {showAcceptBox && (
        <form
          onSubmit={handleAccept}
          className="mt-8 ikram-card border-ikram-olive/50 p-6 sm:p-7 space-y-4"
          data-testid="terms-reaccept-box"
        >
          <h3 className="text-lg font-bold font-heading text-ikram-deep">
            {t("review_and_accept")} · <bdi>{meta?.version || user?.current_terms_version}</bdi>
          </h3>
          <label className="flex items-start gap-3 cursor-pointer select-none">
            <input
              type="checkbox"
              required
              disabled={!meta || busy}
              checked={accepted}
              onInvalid={() => setError(t("terms_required_error"))}
              onChange={(e) => setAccepted(e.target.checked)}
              className="mt-1 h-4 w-4 rounded border-ikram-sage"
              data-testid="terms-reaccept-checkbox"
            />
            <span className="text-sm sm:text-base text-ikram-deep font-medium leading-relaxed">
              {t("policies_agreement")} <span className="text-status-danger" aria-hidden="true">*</span>
            </span>
          </label>
          {error && (
            <p
              className="text-sm text-status-danger bg-status-danger-bg border border-red-200 rounded-brand px-4 py-3"
              role="alert"
              data-testid="terms-reaccept-error"
            >
              {error}
            </p>
          )}
          <button
            type="submit"
            disabled={busy || !meta}
            className="ikram-btn-primary w-full sm:w-auto px-6 py-3 text-sm"
            data-testid="terms-reaccept-submit"
          >
            {busy ? "..." : t("review_and_accept")}
          </button>
        </form>
      )}

      {user && history.length > 0 && (
        <section
          className="mt-6 ikram-card p-6"
          data-testid="terms-history"
        >
          <h3 className="text-base font-semibold font-heading text-ikram-deep mb-3">
            {t("policies_history")}
          </h3>
          <ul className="space-y-2 text-sm text-ikram-earth">
            {history.map((item) => (
              <li
                key={item.id}
                className="flex items-center justify-between py-2 border-b border-ikram-sage/30 last:border-b-0"
              >
                <span className="text-ikram-deep">{t("policy_version")} <bdi>{item.policy_version}</bdi>
                  {item.privacy_policy_accepted === null && <span className="block text-xs text-ikram-earth">{t("policies_legacy")}</span>}
                </span>
                <span className="text-ikram-earth text-xs">
                  {new Date(item.accepted_at).toLocaleString(
                    lang === "ar" ? "ar-EG" : "en-US"
                  )}
                </span>
              </li>
            ))}
          </ul>
        </section>
      )}

      {fromRegister && !user && (
        <div className="mt-8 flex justify-center">
          <Link
            to="/register"
            className="ikram-btn-primary px-6 py-3 text-sm"
            data-testid="terms-return-register-bottom"
          >
            <ArrowRight size={16} strokeWidth={1.75} />
            {t("back_to_register")}
          </Link>
        </div>
      )}
    </div>
  );

  return user ? (
    <DashboardLayout role={user.role}>{content}</DashboardLayout>
  ) : (
    <PublicLayout>{content}</PublicLayout>
  );
}
