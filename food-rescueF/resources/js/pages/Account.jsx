import React, { useState } from "react";
import { Link } from "react-router-dom";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { donorRegistrationPath } from "../components/DonorRegistrationDetails";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";

const emptyPasswords = { current_password: "", password: "", password_confirmation: "" };
const fieldErrors = {
  name: "account_invalid_name",
  email: "account_invalid_email",
  phone: "account_invalid_phone",
  current_password: "account_invalid_current_password",
  password: "account_invalid_new_password",
  account: "account_protected_fields",
};

export default function Account() {
  const { user } = useAuth();
  const { t } = useLang();

  return (
    <DashboardLayout role={user.role}>
      <div className="max-w-3xl space-y-6" key={user.id}>
        <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("my_account")}</h1>
        <ProfileForm user={user} />
        {user.role === "restaurant" && (
          <section id="donor-organization" className="rounded-2xl border border-gray-200 bg-white p-5 sm:p-6">
            <Link to={donorRegistrationPath} className="font-medium text-rose-700 underline">{t("donor_view_registration")}</Link>
          </section>
        )}
        <PasswordForm />
      </div>
    </DashboardLayout>
  );
}

function ProfileForm({ user }) {
  const { updateProfile } = useAuth();
  const { lang, t } = useLang();
  const [profile, setProfile] = useState(() => profileFields(user));
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const submit = async (event) => {
    event.preventDefault();
    setError("");
    setBusy(true);
    try {
      const updated = await updateProfile(profile);
      setProfile(profileFields(updated));
      toast.success(t("account_saved"));
    } catch (err) {
      setError(accountError(err, t));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form onSubmit={submit} className="rounded-2xl border border-gray-200 bg-white p-5 sm:p-6 space-y-5" aria-labelledby="account-details">
      <h2 id="account-details" className="text-xl font-semibold text-gray-900">{t("account_details")}</h2>
      <dl className="grid gap-3 sm:grid-cols-2 text-sm rounded-xl bg-gray-50 p-4">
        <div>
          <dt className="text-gray-500">{t("role_label")}</dt>
          <dd className="font-medium text-gray-900">{t(user.role)}</dd>
        </div>
        {user.created_at && (
          <div>
            <dt className="text-gray-500">{t("joined")}</dt>
            <dd className="font-medium text-gray-900">
              <time dateTime={user.created_at}>{new Date(user.created_at).toLocaleDateString(lang)}</time>
            </dd>
          </div>
        )}
      </dl>
      <fieldset disabled={busy} className="space-y-5">
        <Field label={t(user.role === "restaurant" ? "donor_name" : "name")} name="name" autoComplete="name" required maxLength={255}
          value={profile.name} onChange={(event) => setProfile({ ...profile, name: event.target.value })} />
        <Field label={t("email")} name="email" type="email" autoComplete="email" dir="ltr" required maxLength={255}
          value={user.role === "admin" ? user.email : profile.email} readOnly={user.role === "admin"}
          onChange={(event) => setProfile({ ...profile, email: event.target.value })} />
        <Field label={t("phone")} name="phone" type="tel" autoComplete="tel" dir="ltr" maxLength={50}
          value={profile.phone} onChange={(event) => setProfile({ ...profile, phone: event.target.value })} />
      </fieldset>
      <FormError message={error} />
      <Submit busy={busy}>{t("save")}</Submit>
    </form>
  );
}

function PasswordForm() {
  const { t } = useLang();
  const [passwords, setPasswords] = useState(emptyPasswords);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const updatePassword = (event) => {
    setPasswords({ ...passwords, [event.target.name]: event.target.value });
  };

  const submit = async (event) => {
    event.preventDefault();
    setError("");
    if (passwords.password !== passwords.password_confirmation) {
      setError(t("passwords_mismatch"));
      return;
    }
    setBusy(true);
    try {
      await api.put("/auth/password", passwords);
      setPasswords(emptyPasswords);
      toast.success(t("password_changed"));
    } catch (err) {
      setError(accountError(err, t));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form onSubmit={submit} className="rounded-2xl border border-gray-200 bg-white p-5 sm:p-6 space-y-5" aria-labelledby="account-password">
      <h2 id="account-password" className="text-xl font-semibold text-gray-900">{t("change_password")}</h2>
      <fieldset disabled={busy} className="space-y-5">
        <Field label={t("current_password")} name="current_password" type="password" autoComplete="current-password" required
          value={passwords.current_password} onChange={updatePassword} />
        <Field label={t("new_password")} name="password" type="password" autoComplete="new-password" minLength={6} required
          value={passwords.password} onChange={updatePassword} />
        <Field label={t("confirm_password")} name="password_confirmation" type="password" autoComplete="new-password" minLength={6} required
          value={passwords.password_confirmation} onChange={updatePassword} />
      </fieldset>
      <FormError message={error} />
      <Submit busy={busy}>{t("change_password")}</Submit>
    </form>
  );
}

function profileFields(user) {
  return {
    name: user.name,
    phone: user.phone ?? "",
    ...(user.role !== "admin" && { email: user.email }),
  };
}

function accountError(error, t) {
  const status = error.response?.status;
  if (status === 401 || status === 419) return t("account_session_expired");
  if (status === 403) return t("account_forbidden");

  const fields = Object.keys(error.response?.data?.errors ?? {});
  return fields.map((field) => t(fieldErrors[field] ?? "account_error")).join(" ") || t("account_error");
}

function Field({ label, ...props }) {
  return (
    <label className="block">
      <span className="text-sm font-medium text-gray-700 mb-1.5 block">{label}</span>
      <input className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none read-only:bg-gray-50" {...props} />
    </label>
  );
}

function FormError({ message }) {
  return message && <p className="text-sm text-rose-600 bg-rose-50 border border-rose-200 rounded-xl px-4 py-3" role="alert">{message}</p>;
}

function Submit({ busy, children }) {
  return (
    <button type="submit" disabled={busy} aria-busy={busy} className="px-5 py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors disabled:opacity-60">
      {children}
    </button>
  );
}
