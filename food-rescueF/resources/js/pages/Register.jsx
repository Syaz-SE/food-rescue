import React, { useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { Utensils, HeartHandshake, Truck } from "lucide-react";
import { PublicLayout, roleHome } from "../components/Layout";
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
      toast.success(`Welcome, ${u.name}`);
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
      <div className="max-w-lg mx-auto px-6 py-12">
        <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("register_title")}</h1>
        <p className="text-gray-500 mt-2">{t("register_sub")}</p>

        <form onSubmit={handle} className="mt-8 space-y-5" data-testid="register-form">
          <div>
            <span className="text-sm font-medium text-gray-700 mb-2 block">{t("role")}</span>
            <div className="grid grid-cols-3 gap-3">
              {ROLES.map((r) => {
                const Icon = r.icon;
                const active = form.role === r.value;
                return (
                  <button
                    key={r.value}
                    type="button"
                    onClick={() => setForm({ ...form, role: r.value })}
                    className={`p-4 rounded-2xl border text-center transition-all ${
                      active
                        ? "border-rose-400 bg-rose-50 ring-2 ring-rose-100"
                        : "border-gray-200 hover:border-rose-200 hover:bg-rose-50/40"
                    }`}
                    data-testid={`role-${r.value}`}
                  >
                    <Icon size={22} className={`mx-auto mb-2 ${active ? "text-rose-600" : "text-gray-500"}`} />
                    <div className={`text-sm font-medium ${active ? "text-rose-700" : "text-gray-700"}`}>{t(r.value)}</div>
                  </button>
                );
              })}
            </div>
          </div>

          <Field label={t("name")}>
            <input
              required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })}
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
              data-testid="register-name"
            />
          </Field>
          <Field label={t("phone_required")}>
            <input
              type="tel" required dir="ltr" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })}
              placeholder="+9677..."
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
              data-testid="register-phone"
            />
          </Field>
          <Field label={t("email_optional")}>
            <input
              type="email" dir="ltr" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })}
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
              data-testid="register-email"
            />
          </Field>
          <Field label={t("password")}>
            <input
              type="password" required minLength={6} value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })}
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
              data-testid="register-password"
            />
          </Field>
          <Field label={t("confirm_password")}>
            <input
              type="password" required minLength={6} value={form.password_confirmation} onChange={(e) => setForm({ ...form, password_confirmation: e.target.value })}
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
              data-testid="register-password-confirmation"
            />
          </Field>

          <div className="rounded-xl border border-gray-200 bg-gray-50/70 p-4">
            <label className="flex items-start gap-3 cursor-pointer select-none">
              <input
                type="checkbox"
                required
                disabled={!policyVersion || busy}
                checked={form.terms_accepted}
                onInvalid={() => setError(t("terms_required_error"))}
                onChange={(e) => setForm({ ...form, terms_accepted: e.target.checked })}
                className="mt-1 h-4 w-4 rounded border-gray-300 text-rose-500 focus:ring-rose-400"
                data-testid="register-terms-checkbox"
              />
              <span className="text-sm text-gray-800 leading-relaxed">
                {t("policies_agreement")} <span className="text-rose-500 font-bold" aria-hidden="true">*</span>
              </span>
            </label>
            <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 ps-7 text-sm">
              <Link to="/terms#terms-document" state={{ fromRegister: true }} className="font-medium text-rose-700 underline"
                data-testid="register-terms-link">{t("policies_terms_title")}</Link>
              <Link to="/terms#privacy-document" state={{ fromRegister: true }} className="font-medium text-rose-700 underline"
                data-testid="register-privacy-link">{t("policies_privacy_title")}</Link>
            </div>
            {policyVersion && <p className="mt-2 ps-7 text-xs text-gray-600">{t("policy_version")} <bdi>{policyVersion}</bdi></p>}
            {policyLoadError && <p role="alert" className="mt-2 ps-7 text-sm text-rose-700">
              {t("policies_load_error")} <button type="button" className="underline" onClick={() => setPolicyAttempt((attempt) => attempt + 1)}>{t("donor_retry")}</button>
            </p>}
          </div>

          {error && (
            <p
              className="text-sm text-rose-600 bg-rose-50 border border-rose-200 rounded-xl px-4 py-3"
              role="alert"
              data-testid="register-error"
            >
              {error}
            </p>
          )}

          <button
            type="submit" disabled={busy || !policyVersion}
            className="w-full py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors disabled:opacity-60"
            data-testid="register-submit"
          >
            {busy ? "..." : t("signup")}
          </button>
        </form>

        <p className="text-sm text-gray-500 mt-6 text-center">
          {t("have_account")}{" "}
          <Link to="/login" className="text-rose-600 hover:underline font-medium" data-testid="link-login">
            {t("login")}
          </Link>
        </p>
      </div>
    </PublicLayout>
  );
}

function Field({ label, children }) {
  return (
    <label className="block">
      <span className="text-sm font-medium text-gray-700 mb-1.5 block">{label}</span>
      {children}
    </label>
  );
}
