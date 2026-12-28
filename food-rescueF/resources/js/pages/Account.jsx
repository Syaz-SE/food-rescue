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
  approved: "bg-status-success-bg text-status-success border-emerald-200",
  active: "bg-status-success-bg text-status-success border-emerald-200",
  pending: "bg-status-warning-bg text-status-warning border-amber-200",
  incomplete: "bg-ikram-beige text-ikram-earth border-ikram-sage/70",
  rejected: "bg-status-danger-bg text-status-danger border-red-200",
  suspended: "bg-status-danger-bg text-status-danger border-red-200",
  legacy: "bg-ikram-olive-soft text-ikram-deep border-ikram-sage",
};

export default function Account() {
  const { user } = useAuth();
  const { t } = useLang();

  return (
    <DashboardLayout role={user.role}>
      <div className="max-w-3xl space-y-6" key={user.id}>
        <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep tracking-tight">{t("my_account")}</h1>
        <ProfileForm user={user} />
        <RoleProfileSummary user={user} />
        <PhoneChangeForm user={user} />
        {user.role === "restaurant" && (
          <section id="donor-organization" className="ikram-card p-5 sm:p-6">
            <Link to={donorRegistrationPath} className="ikram-link underline">{t("donor_view_registration")}</Link>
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
    <form onSubmit={submit} className="ikram-card p-5 sm:p-6 space-y-5" aria-labelledby="account-details">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="account-details" className="text-xl font-semibold font-heading text-ikram-deep">{t("account_details")}</h2>
        <div className="flex flex-wrap gap-2 text-xs font-medium">
          <span className={`ikram-badge px-3 py-1 rounded-full border ${statusBadgeColors[accountStatus] || "bg-ikram-beige text-ikram-deep border-ikram-sage"}`}>
            {t("donor_account_status")}: {t(`status_badge_${accountStatus}`)}
          </span>
          <span className={`ikram-badge px-3 py-1 rounded-full border ${statusBadgeColors[verificationStatus] || "bg-ikram-beige text-ikram-deep border-ikram-sage"}`}>
            {t("verification_status")}: {t(`status_badge_${verificationStatus}`)}
          </span>
        </div>
      </div>

      <dl className="grid gap-3 sm:grid-cols-3 text-sm rounded-brand bg-ikram-ivory border border-ikram-sage/35 p-4">
        <div>
          <dt className="text-ikram-earth">{t("role_label")}</dt>
          <dd className="font-medium text-ikram-deep">{t(user.role)}</dd>
        </div>
        <div>
          <dt className="text-ikram-earth">{t("users_phone_number")}</dt>
          <dd className="font-medium text-ikram-deep">
            <bdi dir="ltr">{user.phone || t("donor_not_provided")}</bdi>
          </dd>
        </div>
        {user.created_at && (
          <div>
            <dt className="text-ikram-earth">{t("joined")}</dt>
            <dd className="font-medium text-ikram-deep">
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
    <section className="ikram-card p-5 sm:p-6 space-y-4">
      <div>
        <h2 className="text-xl font-semibold font-heading text-ikram-deep">{t("verified_profile_info")}</h2>
        <p className="text-xs text-ikram-earth mt-1">{t("verified_fields_locked_note")}</p>
      </div>
      <dl className="grid gap-3 sm:grid-cols-2 text-sm rounded-brand bg-ikram-ivory border border-ikram-sage/35 p-4">
        {entries.map(([label, val]) => (
          <div key={label}>
            <dt className="text-ikram-earth">{label}</dt>
            <dd className="font-medium text-ikram-deep">{val || t("donor_not_provided")}</dd>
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
    <section className="ikram-card p-5 sm:p-6 space-y-4" aria-labelledby="change-phone-heading">
      <div>
        <h2 id="change-phone-heading" className="text-xl font-semibold font-heading text-ikram-deep">{t("change_phone_title")}</h2>
        <p className="text-sm text-ikram-earth mt-1">{t("change_phone_desc")}</p>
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
          <p className="text-sm text-status-success bg-status-success-bg border border-emerald-200 rounded-brand px-4 py-3">
            {t("phone_otp_check_notifications")} (<bdi>{otpSentTo}</bdi>)
          </p>
          <Field label={t("verification_code")} name="code" type="text" dir="ltr" required minLength={6} maxLength={6}
            placeholder="000000" value={code} onChange={(e) => setCode(e.target.value)} />
          <FormError message={error} />
          <div className="flex flex-wrap gap-3">
            <Submit busy={busy}>{t("verify_and_update_phone")}</Submit>
            <button type="button" onClick={() => { setOtpSentTo(null); setCode(""); setError(""); }}
              className="ikram-btn-secondary px-4 py-3 text-sm">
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
    <form onSubmit={submit} className="ikram-card p-5 sm:p-6 space-y-5" aria-labelledby="account-password">
      <h2 id="account-password" className="text-xl font-semibold font-heading text-ikram-deep">{t("change_password")}</h2>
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
      <span className="text-sm font-medium text-ikram-deep mb-1.5 block">{label}</span>
      <input className="ikram-input px-4 py-3 text-sm" {...props} />
    </label>
  );
}

function FormError({ message }) {
  return message && <p className="text-sm text-status-danger bg-status-danger-bg border border-red-200 rounded-brand px-4 py-3" role="alert">{message}</p>;
}

function Submit({ busy, children }) {
  return (
    <button type="submit" disabled={busy} aria-busy={busy} className="ikram-btn-primary px-5 py-3 text-sm">
      {children}
    </button>
  );
}
