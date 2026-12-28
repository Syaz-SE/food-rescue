import React, { useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { Utensils, HeartHandshake, Truck } from "lucide-react";
import { PublicLayout, roleHome } from "../components/Layout";
import BrandLogo from "../components/BrandLogo";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { clearRegisterDraft, getRegisterDraft, saveRegisterDraft } from "../lib/registerDraft";

const ROLES = [
  { value: "restaurant", icon: Utensils },
  { value: "beneficiary", icon: HeartHandshake },
  { value: "volunteer", icon: Truck },
];

const EMPTY_FORM = {
  name: "",
  email: "",
  password: "",
  password_confirmation: "",
  role: "beneficiary",
  phone: "",
  terms_accepted: false,
};

export default function Register() {
  const { t } = useLang();
  const { register } = useAuth();
  const navigate = useNavigate();
  const [form, setForm] = useState(() => ({ ...EMPTY_FORM, ...(getRegisterDraft() || {}) }));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [policyVersion, setPolicyVersion] = useState(null);
  const [policyLoadError, setPolicyLoadError] = useState(false);
  const [policyAttempt, setPolicyAttempt] = useState(0);

  useEffect(() => {
    saveRegisterDraft(form);
  }, [form]);

  useEffect(() => {
    const request = new AbortController();
    setPolicyLoadError(false);
    api.get("/terms/current", { signal: request.signal })
      .then(({ data }) => { if (!request.signal.aborted) setPolicyVersion(data.version); })
      .catch(() => { if (!request.signal.aborted) setPolicyLoadError(true); });
    return () => request.abort();
  }, [policyAttempt]);

  const handle = async (e) => {
    e.preventDefault();
    setError("");
    if (form.password !== form.password_confirmation) {
      const msg = t("passwords_mismatch");
      setError(msg);
      toast.error(msg);
      return;
    }
    if (!form.terms_accepted || !policyVersion) {
      const msg = t("terms_required_error");
      setError(msg);
      toast.error(msg);
      return;
    }
    setBusy(true);
    try {
      const u = await register({ ...form, privacy_policy_accepted: form.terms_accepted, policy_version: policyVersion });
      clearRegisterDraft();
      if (!u) {
        const nextRoute = form.role === "beneficiary"
          ? "/beneficiary/registration"
          : form.role === "volunteer"
            ? "/volunteer/registration"
            : "/donor/registration";
        navigate(nextRoute, { replace: true });
        return;
      }
      toast.success(`${t("login_title")}، ${u.name}`);
      navigate(roleHome(u.role));
    } catch (err) {
      if (err.response?.data?.errors?.policy_version) {
        setForm((current) => ({ ...current, terms_accepted: false }));
        setPolicyVersion(null);
        setPolicyAttempt((attempt) => attempt + 1);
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

  return (
    <PublicLayout>
      <div className="max-w-lg mx-auto px-4 sm:px-6 py-10 sm:py-12">
        <div className="ikram-card p-6 sm:p-8">
          <div className="text-center mb-6 space-y-2">
            <BrandLogo variant="primary" theme="light" className="h-14 mx-auto" />
            <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep tracking-tight pt-2">
              {t("register_title")}
            </h1>
            <p className="text-sm text-ikram-earth">{t("register_sub")}</p>
          </div>

          <form onSubmit={handle} className="mt-6 space-y-5" data-testid="register-form">
            <div>
              <span className="text-sm font-medium text-ikram-deep mb-2 block">{t("role")}</span>
              <div className="grid grid-cols-3 gap-3">
                {ROLES.map((r) => {
                  const Icon = r.icon;
                  const active = form.role === r.value;
                  return (
                    <button
                      key={r.value}
                      type="button"
                      onClick={() => setForm({ ...form, role: r.value })}
                      className={`p-4 rounded-brand-lg border text-center transition-all ${
                        active
                          ? "border-ikram-olive bg-ikram-beige/80 ring-2 ring-ikram-olive/20"
                          : "border-ikram-sage/60 bg-ikram-ivory/60 hover:border-ikram-olive/60 hover:bg-ikram-beige/40"
                      }`}
                      data-testid={`role-${r.value}`}
                    >
                      <Icon size={22} strokeWidth={1.75} className={`mx-auto mb-2 ${active ? "text-ikram-olive" : "text-ikram-earth"}`} />
                      <div className={`text-xs sm:text-sm font-medium ikram-nav-font ${active ? "text-ikram-deep font-semibold" : "text-ikram-earth"}`}>
                        {t(r.value)}
                      </div>
                    </button>
                  );
                })}
              </div>
            </div>

            <Field label={t("name")}>
              <input
                required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })}
                className="ikram-input px-4 py-3 text-sm"
                data-testid="register-name"
              />
            </Field>
            <Field label={t("phone_required")}>
              <input
                type="tel" required dir="ltr" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })}
                placeholder="+9677..."
                className="ikram-input px-4 py-3 text-sm"
                data-testid="register-phone"
              />
            </Field>
            <Field label={t("email_optional")}>
              <input
                type="email" dir="ltr" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })}
                className="ikram-input px-4 py-3 text-sm"
                data-testid="register-email"
              />
            </Field>
            <Field label={t("password")}>
              <input
                type="password" required minLength={6} value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })}
                className="ikram-input px-4 py-3 text-sm"
                data-testid="register-password"
              />
            </Field>
            <Field label={t("confirm_password")}>
              <input
                type="password" required minLength={6} value={form.password_confirmation} onChange={(e) => setForm({ ...form, password_confirmation: e.target.value })}
                className="ikram-input px-4 py-3 text-sm"
                data-testid="register-password-confirmation"
              />
            </Field>

            <div className="rounded-brand border border-ikram-sage/55 bg-ikram-ivory/80 p-4">
              <label className="flex items-start gap-3 cursor-pointer select-none">
                <input
                  type="checkbox"
                  required
                  disabled={!policyVersion || busy}
                  checked={form.terms_accepted}
                  onInvalid={() => setError(t("terms_required_error"))}
                  onChange={(e) => setForm({ ...form, terms_accepted: e.target.checked })}
                  className="mt-1 h-4 w-4 rounded border-ikram-sage"
                  data-testid="register-terms-checkbox"
                />
                <span className="text-sm text-ikram-deep leading-relaxed">
                  {t("policies_agreement")} <span className="text-status-danger font-bold" aria-hidden="true">*</span>
                </span>
              </label>
              <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 ps-7 text-sm">
                <Link to="/terms#terms-document" state={{ fromRegister: true }} className="ikram-link underline"
                  data-testid="register-terms-link">{t("policies_terms_title")}</Link>
                <Link to="/terms#privacy-document" state={{ fromRegister: true }} className="ikram-link underline"
                  data-testid="register-privacy-link">{t("policies_privacy_title")}</Link>
              </div>
              {policyVersion && <p className="mt-2 ps-7 text-xs text-ikram-earth">{t("policy_version")} <bdi>{policyVersion}</bdi></p>}
              {policyLoadError && (
                <p role="alert" className="mt-2 ps-7 text-sm text-status-danger">
                  {t("policies_load_error")}{" "}
                  <button type="button" className="underline" onClick={() => setPolicyAttempt((attempt) => attempt + 1)}>
                    {t("donor_retry")}
                  </button>
                </p>
              )}
            </div>

            {error && (
              <p
                className="text-sm text-status-danger bg-status-danger-bg border border-red-200 rounded-brand px-4 py-3"
                role="alert"
                data-testid="register-error"
              >
                {error}
              </p>
            )}

            <button
              type="submit" disabled={busy || !policyVersion}
              className="ikram-btn-primary w-full py-3 text-sm sm:text-base"
              data-testid="register-submit"
            >
              {busy ? "..." : t("signup")}
            </button>
          </form>

          <p className="text-sm text-ikram-earth mt-6 text-center">
            {t("have_account")}{" "}
            <Link to="/login" className="ikram-link font-semibold" data-testid="link-login">
              {t("login")}
            </Link>
          </p>
        </div>
      </div>
    </PublicLayout>
  );
}

function Field({ label, children }) {
  return (
    <label className="block">
      <span className="text-sm font-medium text-ikram-deep mb-1.5 block">{label}</span>
      {children}
    </label>
  );
}
