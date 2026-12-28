import React, { useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { PublicLayout, roleHome } from "../components/Layout";
import BrandLogo from "../components/BrandLogo";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { formatApiError } from "../lib/api";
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
      toast.success(`${t("login_title")}، ${u.name}`);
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
      <div className="max-w-md mx-auto px-4 sm:px-6 py-12 sm:py-16">
        <div className="ikram-card p-6 sm:p-8">
          <div className="text-center mb-6 space-y-2">
            <BrandLogo variant="primary" theme="light" className="h-14 mx-auto" />
            <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep tracking-tight pt-2">
              {t("login_title")}
            </h1>
            <p className="text-sm text-ikram-earth">{t("login_sub")}</p>
          </div>

          {showConfirmation && (
            <p role="status" className="mt-4 rounded-brand bg-status-success-bg border border-emerald-200 text-status-success text-sm p-4">
              {t("donor_pending_notice")}
            </p>
          )}
          {registration && (
            <section role="status" className="mt-4 space-y-3 rounded-brand bg-status-warning-bg border border-amber-200 p-4 text-sm text-ikram-deep">
              <DonorStatus registration={registration} />
              <p>{t(registration.review_status === "approved" ? "donor_deactivated_notice" : registrationKind + "_" + registration.review_status + "_notice")}</p>
              {registration.can_submit && (
                <Link to={"/" + registrationKind + "/registration"} className="ikram-link underline">
                  {t(registrationKind + "_resume_application")}
                </Link>
              )}
            </section>
          )}
          {suspendedMessage && (
            <section role="alert" className="mt-4 rounded-brand bg-status-danger-bg border border-red-200 p-4 text-sm text-status-danger">
              {suspendedMessage}
            </section>
          )}

          <form onSubmit={handle} className="mt-6 space-y-4" data-testid="login-form">
            <Field label={t("login_identifier")}>
              <input
                type="text"
                dir="ltr"
                autoComplete="username"
                required
                placeholder={t("login_identifier_placeholder")}
                value={form.identifier}
                onChange={(e) => { setRegistration(null); setSuspendedMessage(""); setForm({ ...form, identifier: e.target.value }); }}
                className="ikram-input px-4 py-3 text-sm"
                data-testid="login-email"
              />
            </Field>
            <Field label={t("password")}>
              <input
                type="password"
                required
                value={form.password}
                onChange={(e) => { setRegistration(null); setForm({ ...form, password: e.target.value }); }}
                className="ikram-input px-4 py-3 text-sm"
                data-testid="login-password"
              />
            </Field>
            <button
              type="submit"
              disabled={busy}
              className="ikram-btn-primary w-full py-3 text-sm sm:text-base"
              data-testid="login-submit"
            >
              {busy ? "..." : t("login")}
            </button>
            <div className="text-center">
              <Link to="/forgot-password" className="ikram-link text-sm font-medium underline" data-testid="link-forgot-password">
                {t("forgot_password")}
              </Link>
            </div>
          </form>

          <p className="text-sm text-ikram-earth mt-6 text-center">
            {t("no_account")}{" "}
            <Link to="/register" className="ikram-link font-semibold" data-testid="link-register">
              {t("signup")}
            </Link>
          </p>

          <div className="mt-5 pt-4 border-t border-ikram-sage/35 space-y-1.5 text-center text-sm">
            {!registration?.can_submit && (
              <Link to="/donor/registration" className="ikram-link block underline">
                {t("donor_resume_application")}
              </Link>
            )}
            {!(registrationKind === "beneficiary" && registration?.can_submit) && (
              <Link to="/beneficiary/registration" className="ikram-link block underline">
                {t("beneficiary_resume_application")}
              </Link>
            )}
            {!(registrationKind === "volunteer" && registration?.can_submit) && (
              <Link to="/volunteer/registration" className="ikram-link block underline">
                {t("volunteer_resume_application")}
              </Link>
            )}
          </div>
        </div>

        <div className="mt-6 text-xs text-ikram-earth bg-ikram-beige/65 rounded-brand p-4 border border-ikram-sage/45">
          <div className="font-semibold text-ikram-deep mb-1">Demo accounts</div>
          <div dir="ltr" className="break-words leading-relaxed">
            +967700000002 / restaurant@rescue.com · +967700000003 / beneficiary@rescue.com · +967700000004 / volunteer@rescue.com — password: <code className="font-semibold text-ikram-deep">password123</code>
          </div>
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
