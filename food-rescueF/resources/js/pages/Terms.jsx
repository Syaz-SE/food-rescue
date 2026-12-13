import React, { useEffect, useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { ArrowRight, CheckCircle2, FileText, ShieldAlert } from "lucide-react";
import { toast } from "sonner";
import { DashboardLayout, PublicLayout, roleHome } from "../components/Layout";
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
      style={{ fontFamily: "Tajawal, Outfit, sans-serif" }}
      data-testid="terms-page"
    >
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        {!user ? (
          <Link
            to={fromRegister ? "/register" : "/"}
            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-gray-200 bg-white text-gray-700 hover:text-rose-600 hover:border-rose-300 text-sm font-medium transition-colors"
            data-testid="terms-back-btn"
          >
            <ArrowRight size={16} />
            {fromRegister ? t("back_to_register") : t("back")}
          </Link>
        ) : !needsReacceptance ? (
          <Link
            to={roleHome(user.role)}
            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-gray-200 bg-white text-gray-700 hover:text-rose-600 hover:border-rose-300 text-sm font-medium transition-colors"
            data-testid="terms-back-dashboard"
          >
            <ArrowRight size={16} />
            {t("back_to_dashboard")}
          </Link>
        ) : (
          <span />
        )}

        {!user && !fromRegister && (
          <Link
            to="/register"
            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-sm font-medium transition-colors"
            data-testid="terms-go-register"
          >
            {t("signup")}
          </Link>
        )}
      </div>

      {needsReacceptance && (
        <div
          className="mb-6 rounded-2xl border border-rose-200 bg-rose-50 p-4 sm:p-5 flex items-start gap-3 text-rose-800"
          role="alert"
          data-testid="terms-reaccept-banner"
        >
          <ShieldAlert className="shrink-0 mt-0.5 text-rose-600" size={20} />
          <div className="text-sm leading-relaxed">
            <p className="font-semibold">{t("terms_update_required_banner")}</p>
            {meta?.summary && <p className="mt-1 text-rose-700">{meta.summary}</p>}
          </div>
        </div>
      )}

      <header className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 sm:p-8 mb-6">
        <div className="flex items-start gap-4">
          <div className="w-12 h-12 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
            <FileText size={24} />
          </div>
          <div className="flex-1">
            <h1 className="text-2xl sm:text-3xl font-bold text-gray-900 leading-snug" data-testid="terms-title">
              {meta?.title ?? t("terms_and_conditions")}
            </h1>
            <div className="mt-3 flex flex-wrap items-center gap-3 text-xs sm:text-sm text-gray-500">
              {meta?.version && (
                <span
                  className="inline-flex items-center px-3 py-1 rounded-full bg-rose-50 text-rose-700 border border-rose-200 font-medium"
                  data-testid="terms-current-version"
                >
                  {t("policy_version")} <bdi>{meta.version}</bdi>
                </span>
              )}
              {user && (
                <span
                  className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-gray-50 text-gray-700 border border-gray-200"
                  data-testid="terms-user-status"
                >
                  {latestExplicitAcceptance ? (
                    <>
                      <CheckCircle2 size={14} className="text-emerald-600" />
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
              <p className="mt-3 text-sm text-gray-600 bg-gray-50 rounded-xl px-4 py-3 border border-gray-100">
                {meta.summary}
              </p>
            )}
          </div>
        </div>
      </header>

      {meta ? (
        <div className="space-y-8" data-testid="terms-sections">
          <nav className="flex flex-wrap gap-4 text-sm font-medium text-rose-700">
            <a className="underline" href="#terms-document">{t("policies_terms_title")}</a>
            <a className="underline" href="#privacy-document">{t("policies_privacy_title")}</a>
          </nav>
          {["terms", "privacy"].map((type) => (
            <section key={type} id={type + "-document"} className="space-y-5 scroll-mt-6" dir="auto">
              <h2 className="text-xl font-bold text-gray-900">{t("policies_" + type + "_title")}</h2>
              {meta.documents[type].map((section, index) => (
                <div key={index} className="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm sm:p-7">
                  <h3 className="mb-4 border-b border-gray-100 pb-3 text-lg font-bold text-gray-900">{section.title}</h3>
                  <ol className="list-inside list-decimal space-y-3 text-sm leading-8 text-gray-700 sm:text-base">
                    {section.clauses.map((clause, clauseIndex) => <li key={clauseIndex}>{clause}</li>)}
                  </ol>
                </div>
              ))}
            </section>
          ))}
        </div>
      ) : metaFailed ? (
        <p role="alert" className="text-sm text-rose-700">
          {t("policies_load_error")} <button type="button" className="underline" onClick={() => setMetaAttempt((attempt) => attempt + 1)}>{t("donor_retry")}</button>
        </p>
      ) : <p role="status" className="text-sm text-gray-600">{t("users_loading")}</p>}

      {showAcceptBox && (
        <form
          onSubmit={handleAccept}
          className="mt-8 bg-white rounded-2xl border border-rose-200 shadow-sm p-6 sm:p-7 space-y-4"
          data-testid="terms-reaccept-box"
        >
          <h3 className="text-lg font-bold text-gray-900">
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
              className="mt-1 h-4 w-4 rounded border-gray-300 text-rose-500 focus:ring-rose-400"
              data-testid="terms-reaccept-checkbox"
            />
            <span className="text-sm sm:text-base text-gray-800 font-medium leading-relaxed">
              {t("policies_agreement")} <span className="text-rose-500" aria-hidden="true">*</span>
            </span>
          </label>
          {error && (
            <p
              className="text-sm text-rose-600 bg-rose-50 border border-rose-200 rounded-xl px-4 py-3"
              role="alert"
              data-testid="terms-reaccept-error"
            >
              {error}
            </p>
          )}
          <button
            type="submit"
            disabled={busy || !meta}
            className="w-full sm:w-auto px-6 py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors disabled:opacity-60"
            data-testid="terms-reaccept-submit"
          >
            {busy ? "..." : t("review_and_accept")}
          </button>
        </form>
      )}

      {user && history.length > 0 && (
        <section
          className="mt-6 bg-white rounded-2xl border border-gray-100 shadow-sm p-6"
          data-testid="terms-history"
        >
          <h3 className="text-base font-semibold text-gray-900 mb-3">
            {t("policies_history")}
          </h3>
          <ul className="space-y-2 text-sm text-gray-600">
            {history.map((item) => (
              <li
                key={item.id}
                className="flex items-center justify-between py-2 border-b border-gray-100 last:border-b-0"
              >
                <span>{t("policy_version")} <bdi>{item.policy_version}</bdi>
                  {item.privacy_policy_accepted === null && <span className="block text-xs">{t("policies_legacy")}</span>}
                </span>
                <span className="text-gray-400">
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
            className="inline-flex items-center gap-2 px-6 py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors"
            data-testid="terms-return-register-bottom"
          >
            <ArrowRight size={16} />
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
