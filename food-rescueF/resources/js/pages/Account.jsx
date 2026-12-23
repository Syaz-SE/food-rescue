import React, { useState } from "react";
import { Link } from "react-router-dom";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { donorRegistrationPath } from "../components/DonorRegistrationDetails";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

const emptyPasswords = { current_password: "", password: "", password_confirmation: "" };
const fieldErrors = {
  name: "account_invalid_name",
  email: "account_invalid_email",
  phone: "account_invalid_phone",
  address: "account_error",
  current_password: "account_invalid_current_password",
  password: "account_invalid_new_password",
  account: "account_protected_fields",
};

const statusBadgeColors = {
  approved: "bg-emerald-50 text-emerald-700 border-emerald-200",
  active: "bg-emerald-50 text-emerald-700 border-emerald-200",
  pending: "bg-amber-50 text-amber-800 border-amber-200",
  incomplete: "bg-gray-100 text-gray-700 border-gray-200",
  rejected: "bg-rose-50 text-rose-700 border-rose-200",
  suspended: "bg-rose-50 text-rose-700 border-rose-200",
  legacy: "bg-blue-50 text-blue-700 border-blue-200",
};

export default function Account() {
  const { user } = useAuth();
  const { t } = useLang();

  return (
    <DashboardLayout role={user.role}>
      <div className="max-w-3xl space-y-6" key={user.id}>
        <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("my_account")}</h1>
        <ProfileForm user={user} />
        <RoleProfileSummary user={user} />
        <PhoneChangeForm user={user} />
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
      const updated = await updateProfile({
        name: profile.name,
        address: profile.address,
        ...(user.role !== "admin" ? { email: profile.email?.trim() ? profile.email.trim() : null } : {}),
      });
      setProfile(profileFields(updated));
      toast.success(t("account_saved"));
    } catch (err) {
      setError(accountError(err, t));
    } finally {
      setBusy(false);
    }
  };

  const verificationStatus = user.verification_status ?? "active";
  const accountStatus = user.account_status ?? "active";

  return (
    <form onSubmit={submit} className="rounded-2xl border border-gray-200 bg-white p-5 sm:p-6 space-y-5" aria-labelledby="account-details">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="account-details" className="text-xl font-semibold text-gray-900">{t("account_details")}</h2>
        <div className="flex flex-wrap gap-2 text-xs font-medium">
          <span className={`px-3 py-1 rounded-full border ${statusBadgeColors[accountStatus] || "bg-gray-100 text-gray-700 border-gray-200"}`}>
            {t("donor_account_status")}: {t(`status_badge_${accountStatus}`)}
          </span>
          <span className={`px-3 py-1 rounded-full border ${statusBadgeColors[verificationStatus] || "bg-gray-100 text-gray-700 border-gray-200"}`}>
            {t("verification_status")}: {t(`status_badge_${verificationStatus}`)}
          </span>
        </div>
      </div>

      <dl className="grid gap-3 sm:grid-cols-3 text-sm rounded-xl bg-gray-50 p-4">
        <div>
          <dt className="text-gray-500">{t("role_label")}</dt>
          <dd className="font-medium text-gray-900">{t(user.role)}</dd>
        </div>
        <div>
          <dt className="text-gray-500">{t("users_phone_number")}</dt>
          <dd className="font-medium text-gray-900" dir="ltr">{user.phone || t("donor_not_provided")}</dd>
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
        <Field label={t("email_optional")} name="email" type="email" autoComplete="email" dir="ltr" maxLength={255}
          value={user.role === "admin" ? (user.email ?? "") : profile.email} readOnly={user.role === "admin"}
          onChange={(event) => setProfile({ ...profile, email: event.target.value })} />
        <Field label={t("users_address")} name="address" maxLength={500}
          value={profile.address} onChange={(event) => setProfile({ ...profile, address: event.target.value })} />
      </fieldset>
      <FormError message={error} />
      <Submit busy={busy}>{t("save")}</Submit>
    </form>
  );
}

function RoleProfileSummary({ user }) {
  const { t } = useLang();
  const profile = user.profile;
  if (!profile) return null;

  const entries = [];
  if (user.role === "restaurant") {
    const orgType = profile.donor_type ?? profile.business_activity;
    entries.push([t("donor_organization_name"), profile.org_name ?? profile.organization_name]);
    entries.push([t("donor_business_activity"), orgType ? t(`donor_activity_${orgType}`) : null]);
    entries.push([t("donor_registration_number"), profile.commercial_lic ?? profile.registration_number]);
    entries.push([t("donor_organization_address"), profile.address ?? profile.organization_address]);
    entries.push([t("donor_responsible_name"), profile.contact_person ?? profile.responsible_name]);
  } else if (user.role === "beneficiary") {
    entries.push([t("users_beneficiary_type"), profile.beneficiary_type ? t(`beneficiary_type_${profile.beneficiary_type}`) : null]);
    if (profile.org_name) entries.push([t("users_org_name"), profile.org_name]);
    if (profile.license_number) entries.push([t("users_license_number"), profile.license_number]);
    if (profile.family_members_count) entries.push([t("users_family_members_count"), String(profile.family_members_count)]);
    if (profile.priority_level) entries.push([t("users_priority_level"), t(`users_value_${profile.priority_level}`)]);
    if (profile.daily_limit !== null && profile.daily_limit !== undefined) entries.push([t("users_daily_limit"), String(profile.daily_limit)]);
  } else if (user.role === "volunteer") {
    entries.push([t("users_vehicle_type"), profile.vehicle_type]);
    entries.push([t("users_has_refrigeration"), profile.has_refrigeration ? t("users_yes") : t("users_no")]);
    entries.push([t("users_availability_status"), profile.availability_status ? t(`users_value_${profile.availability_status}`) : null]);
    if (profile.license_number) entries.push([t("volunteer_driving_license_number"), profile.license_number]);
  }

  return (
    <section className="rounded-2xl border border-gray-200 bg-white p-5 sm:p-6 space-y-4">
      <div>
        <h2 className="text-xl font-semibold text-gray-900">{t("verified_profile_info")}</h2>
        <p className="text-xs text-gray-500 mt-1">{t("verified_fields_locked_note")}</p>
      </div>
      <dl className="grid gap-3 sm:grid-cols-2 text-sm rounded-xl bg-gray-50 p-4">
        {entries.map(([label, val]) => (
          <div key={label}>
            <dt className="text-gray-500">{label}</dt>
            <dd className="font-medium text-gray-900">{val || t("donor_not_provided")}</dd>
          </div>
        ))}
      </dl>
    </section>
  );
}

function PhoneChangeForm({ user }) {
  const { setUser } = useAuth();
  const { t } = useLang();
  const [newPhone, setNewPhone] = useState("");
  const [code, setCode] = useState("");
  const [otpSentTo, setOtpSentTo] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const requestOtp = async (event) => {
    event.preventDefault();
    setError("");
    setBusy(true);
    try {
      const { data } = await api.post("/auth/phone/request-otp", { new_phone: newPhone });
      setOtpSentTo(data.new_phone);
      toast.success(t("phone_otp_sent"));
    } catch (err) {
      setError(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("account_error"));
    } finally {
      setBusy(false);
    }
  };

  const verifyOtp = async (event) => {
    event.preventDefault();
    setError("");
    setBusy(true);
    try {
      const { data } = await api.post("/auth/phone/verify-otp", { new_phone: otpSentTo, code });
      setUser(data);
      setOtpSentTo(null);
      setNewPhone("");
      setCode("");
      toast.success(t("phone_changed_success"));
    } catch (err) {
      setError(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("account_error"));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="rounded-2xl border border-gray-200 bg-white p-5 sm:p-6 space-y-4" aria-labelledby="change-phone-heading">
      <div>
        <h2 id="change-phone-heading" className="text-xl font-semibold text-gray-900">{t("change_phone_title")}</h2>
        <p className="text-sm text-gray-500 mt-1">{t("change_phone_desc")}</p>
      </div>
      {!otpSentTo ? (
        <form onSubmit={requestOtp} className="space-y-4" data-testid="phone-otp-request-form">
          <Field label={t("new_phone_number")} name="new_phone" type="tel" dir="ltr" required placeholder="+9677..."
            value={newPhone} onChange={(e) => setNewPhone(e.target.value)} />
          <FormError message={error} />
          <Submit busy={busy}>{t("send_verification_code")}</Submit>
        </form>
      ) : (
        <form onSubmit={verifyOtp} className="space-y-4" data-testid="phone-otp-verify-form">
          <p className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-xl px-4 py-3">
            {t("phone_otp_check_notifications")} (<bdi>{otpSentTo}</bdi>)
          </p>
          <Field label={t("verification_code")} name="code" type="text" dir="ltr" required minLength={6} maxLength={6}
            placeholder="000000" value={code} onChange={(e) => setCode(e.target.value)} />
          <FormError message={error} />
          <div className="flex flex-wrap gap-3">
            <Submit busy={busy}>{t("verify_and_update_phone")}</Submit>
            <button type="button" onClick={() => { setOtpSentTo(null); setCode(""); setError(""); }}
              className="px-4 py-3 rounded-xl border border-gray-200 text-sm text-gray-700 hover:bg-gray-50">
              {t("cancel")}
            </button>
          </div>
        </form>
      )}
    </section>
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
    name: user.name ?? "",
    address: user.address ?? "",
    ...(user.role !== "admin" && { email: user.email ?? "" }),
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
