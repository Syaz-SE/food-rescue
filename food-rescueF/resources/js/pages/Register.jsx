import React, { useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { Utensils, HeartHandshake, Truck } from "lucide-react";
import { PublicLayout, roleHome } from "../components/Layout";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { formatApiError } from "../lib/api";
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

  useEffect(() => {
    saveRegisterDraft(form);
  }, [form]);

  const handle = async (e) => {
    e.preventDefault();
    setError("");
    if (form.password !== form.password_confirmation) {
      const msg = t("passwords_mismatch");
      setError(msg);
      toast.error(msg);
      return;
    }
    if (!form.terms_accepted) {
      const msg = t("terms_required_error");
      setError(msg);
      toast.error(msg);
      return;
    }
    setBusy(true);
    try {
      const u = await register(form);
      clearRegisterDraft();
      if (!u) {
        navigate("/donor/registration", { replace: true });
        return;
      }
      toast.success(`Welcome, ${u.name}`);
      navigate(roleHome(u.role));
    } catch (err) {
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
          <Field label={t("email")}>
            <input
              type="email" required value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })}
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
          <Field label={t("phone")}>
            <input
              value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })}
              className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
              data-testid="register-phone"
            />
          </Field>

          <div
            dir="rtl"
            lang="ar"
            className="rounded-xl border border-gray-200 bg-gray-50/70 p-4"
            style={{ fontFamily: "Tajawal, Outfit, sans-serif" }}
          >
            <label className="flex items-start gap-3 cursor-pointer select-none">
              <input
                type="checkbox"
                checked={form.terms_accepted}
                onChange={(e) => setForm({ ...form, terms_accepted: e.target.checked })}
                className="mt-1 h-4 w-4 rounded border-gray-300 text-rose-500 focus:ring-rose-400"
                data-testid="register-terms-checkbox"
              />
              <span className="text-sm text-gray-800 leading-relaxed">
                أوافق على{" "}
                <Link
                  to="/terms"
                  state={{ fromRegister: true }}
                  className="text-rose-600 hover:underline font-semibold"
                  data-testid="register-terms-link"
                >
                  سياسات وشروط استخدام منصة إكرام
                </Link>
                . <span className="text-rose-500 font-bold">*</span>
              </span>
            </label>
            <p className="mt-1.5 text-xs text-gray-500 ps-7">
              {t("terms_mandatory_hint")}
            </p>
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
            type="submit" disabled={busy}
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
