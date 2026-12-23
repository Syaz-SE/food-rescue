import React, { useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { PublicLayout } from "../components/Layout";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { formatApiError } from "../lib/api";
import { roleHome } from "../components/Layout";
import { DonorStatus } from "../components/DonorRegistrationDetails";

export default function Login() {
  const { t } = useLang();
  const { login } = useAuth();
  const { state } = useLocation();
  const [showConfirmation, setShowConfirmation] = useState(Boolean(state?.submitted));
  const [registration, setRegistration] = useState(null);
  const [suspendedMessage, setSuspendedMessage] = useState("");
  const navigate = useNavigate();
  const [form, setForm] = useState({ identifier: "", password: "" });
  const [busy, setBusy] = useState(false);
  const registrationKind = registration?.role === "beneficiary"
    ? "beneficiary"
    : registration?.role === "volunteer"
      ? "volunteer"
      : "donor";

  const handle = async (e) => {
    e.preventDefault();
    setBusy(true);
    setShowConfirmation(false);
    setRegistration(null);
    setSuspendedMessage("");
    try {
      const u = await login(form.identifier, form.password);
      toast.success(`Welcome, ${u.name}`);
      navigate(roleHome(u.role));
    } catch (err) {
      if (err.response?.status === 403 && err.response.data.registration) {
        setRegistration(err.response.data.registration);
        return;
      }
      if (err.response?.status === 403 && err.response.data.account_status === "suspended") {
        setSuspendedMessage(err.response.data.detail || t("account_suspended_notice"));
        return;
      }
      toast.error(
        formatApiError(
          err.response?.data?.detail ??
            err.response?.data?.errors ??
            err.response?.data?.message
        ) || err.message
      );
    } finally {
      setBusy(false);
    }
  };

  return (
    <PublicLayout>
      <div className="max-w-md mx-auto px-6 py-16">
        <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("login_title")}</h1>
        <p className="text-gray-500 mt-2">{t("login_sub")}</p>
        {showConfirmation && <p role="status" className="mt-4 rounded-xl bg-emerald-50 p-4">{t("donor_pending_notice")}</p>}
        {registration && (
          <section role="status" className="mt-4 space-y-3 rounded-xl bg-amber-50 p-4">
            <DonorStatus registration={registration} />
            <p>{t(registration.review_status === "approved" ? "donor_deactivated_notice" : registrationKind + "_" + registration.review_status + "_notice")}</p>
            {registration.can_submit && <Link to={"/" + registrationKind + "/registration"} className="font-medium text-rose-700 underline">{t(registrationKind + "_resume_application")}</Link>}
          </section>
        )}
        {suspendedMessage && (
          <section role="alert" className="mt-4 rounded-xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-800">
            {suspendedMessage}
          </section>
        )}
        <form onSubmit={handle} className="mt-8 space-y-4" data-testid="login-form">
          <Field label={t("login_identifier")}>
            <input
              type="text"
              dir="ltr"
              autoComplete="username"
              required
              placeholder={t("login_identifier_placeholder")}
              value={form.identifier}
              onChange={(e) => { setRegistration(null); setSuspendedMessage(""); setForm({ ...form, identifier: e.target.value }); }}
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none transition-all"
              data-testid="login-email"
            />
          </Field>
          <Field label={t("password")}>
            <input
              type="password"
              required
              value={form.password}
              onChange={(e) => { setRegistration(null); setForm({ ...form, password: e.target.value }); }}
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none transition-all"
              data-testid="login-password"
            />
          </Field>
          <button
            type="submit"
            disabled={busy}
            className="w-full py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors disabled:opacity-60"
            data-testid="login-submit"
          >
            {busy ? "..." : t("login")}
          </button>
        </form>
        <p className="text-sm text-gray-500 mt-6 text-center">
          {t("no_account")}{" "}
          <Link to="/register" className="text-rose-600 hover:underline font-medium" data-testid="link-register">
            {t("signup")}
          </Link>
        </p>
        {!registration?.can_submit && <Link to="/donor/registration" className="mt-4 block text-center text-sm font-medium text-rose-700 underline">{t("donor_resume_application")}</Link>}
        {!(registrationKind === "beneficiary" && registration?.can_submit) && <Link to="/beneficiary/registration" className="mt-2 block text-center text-sm font-medium text-rose-700 underline">{t("beneficiary_resume_application")}</Link>}
        {!(registrationKind === "volunteer" && registration?.can_submit) && <Link to="/volunteer/registration" className="mt-2 block text-center text-sm font-medium text-rose-700 underline">{t("volunteer_resume_application")}</Link>}
        <div className="mt-8 text-xs text-gray-400 bg-gray-50 rounded-xl p-4 border border-gray-100">
          <div className="font-medium text-gray-500 mb-1">Demo accounts</div>
          +967700000002 / restaurant@rescue.com · +967700000003 / beneficiary@rescue.com · +967700000004 / volunteer@rescue.com — password: <code>password123</code>
        </div>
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
