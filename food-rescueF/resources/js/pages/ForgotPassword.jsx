import React, { useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { PublicLayout } from "../components/Layout";
import BrandLogo from "../components/BrandLogo";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

export default function ForgotPassword() {
  const { t } = useLang();
  const navigate = useNavigate();
  const [step, setStep] = useState("request");
  const [identifier, setIdentifier] = useState("");
  const [code, setCode] = useState("");
  const [password, setPassword] = useState("");
  const [passwordConfirmation, setPasswordConfirmation] = useState("");
  const [busy, setBusy] = useState(false);

  const requestOtp = async (e) => {
    e.preventDefault();
    setBusy(true);
    try {
      await api.post("/auth/password/request-otp", { identifier: identifier.trim() });
      toast.success(t("reset_otp_sent"));
      setStep("reset");
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || err.message);
    } finally {
      setBusy(false);
    }
  };

  const resetPassword = async (e) => {
    e.preventDefault();
    if (password !== passwordConfirmation) {
      toast.error(t("passwords_mismatch"));
      return;
    }
    setBusy(true);
    try {
      await api.post("/auth/password/reset", {
        identifier: identifier.trim(),
        code: code.trim(),
        password,
        password_confirmation: passwordConfirmation,
      });
      toast.success(t("password_reset_success"));
      navigate("/login");
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || err.message);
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
              {t("forgot_password_title")}
            </h1>
            <p className="text-sm text-ikram-earth">{t("forgot_password_sub")}</p>
          </div>

          {step === "request" ? (
            <form onSubmit={requestOtp} className="mt-6 space-y-4" data-testid="forgot-request-form">
              <label className="block">
                <span className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("login_identifier")}</span>
                <input
                  type="text"
                  dir="ltr"
                  required
                  placeholder={t("login_identifier_placeholder")}
                  value={identifier}
                  onChange={(e) => setIdentifier(e.target.value)}
                  className="ikram-input px-4 py-3 text-sm"
                  data-testid="forgot-identifier"
                />
              </label>
              <button
                type="submit"
                disabled={busy}
                className="ikram-btn-primary w-full py-3 text-sm sm:text-base"
                data-testid="forgot-send-otp"
              >
                {busy ? "..." : t("send_reset_otp")}
              </button>
            </form>
          ) : (
            <form onSubmit={resetPassword} className="mt-6 space-y-4" data-testid="forgot-reset-form">
              <label className="block">
                <span className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("login_identifier")}</span>
                <input
                  type="text"
                  dir="ltr"
                  required
                  value={identifier}
                  onChange={(e) => setIdentifier(e.target.value)}
                  className="ikram-input px-4 py-3 text-sm bg-ikram-beige/50"
                />
              </label>
              <label className="block">
                <span className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("reset_code_label")}</span>
                <input
                  type="text"
                  dir="ltr"
                  inputMode="numeric"
                  maxLength={6}
                  required
                  placeholder="000000"
                  value={code}
                  onChange={(e) => setCode(e.target.value.replace(/[^0-9]/g, ""))}
                  className="ikram-input px-4 py-3 text-center font-mono tracking-widest text-lg"
                  data-testid="forgot-code"
                />
              </label>
              <label className="block">
                <span className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("new_password")}</span>
                <input
                  type="password"
                  minLength={6}
                  required
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  className="ikram-input px-4 py-3 text-sm"
                  data-testid="forgot-new-password"
                />
              </label>
              <label className="block">
                <span className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("confirm_password")}</span>
                <input
                  type="password"
                  minLength={6}
                  required
                  value={passwordConfirmation}
                  onChange={(e) => setPasswordConfirmation(e.target.value)}
                  className="ikram-input px-4 py-3 text-sm"
                  data-testid="forgot-confirm-password"
                />
              </label>
              <button
                type="submit"
                disabled={busy}
                className="ikram-btn-primary w-full py-3 text-sm sm:text-base"
                data-testid="forgot-submit-reset"
              >
                {busy ? "..." : t("reset_password_submit")}
              </button>
            </form>
          )}

          <p className="text-sm text-ikram-earth mt-6 text-center">
            <Link to="/login" className="ikram-link font-semibold underline">
              {t("back_to_login")}
            </Link>
          </p>
        </div>
      </div>
    </PublicLayout>
  );
}
