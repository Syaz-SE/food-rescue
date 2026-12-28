import React, { useEffect, useRef, useState } from "react";
import { Link } from "react-router-dom";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { DonorRegistrationDetails } from "../components/DonorRegistrationDetails";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

const emptyFilters = { search: "", role: "", status: "" };
const statistics = ["total", "donors", "beneficiaries", "volunteers", "active", "inactive"];
const roles = ["restaurant", "individual_beneficiary", "institutional_beneficiary", "beneficiary", "volunteer", "admin"];
const roleColors = {
  restaurant: "bg-status-warning-bg text-status-warning",
  beneficiary: "bg-ikram-olive-soft text-ikram-deep",
  volunteer: "bg-ikram-beige text-ikram-earth",
  admin: "bg-ikram-deep text-ikram-ivory",
};
const inputClass = "ikram-input px-3 py-2.5 text-sm";
const outline = "ikram-btn-secondary px-4 py-2 text-sm";
const primary = "ikram-btn-primary px-4 py-2 text-sm";
const actionClass = "ikram-link whitespace-nowrap text-sm";
const profileFields = {
  restaurant: [
    { key: "phone_number", label: "donor_responsible_phone", type: "tel", required: true, maxLength: 16 },
    { key: "email", label: "donor_responsible_email", type: "email", maxLength: 255 },
    { key: "pickup_notes", label: "donor_pickup_notes", multiline: true, maxLength: 1000 },
  ],
  beneficiary: [
    { key: "beneficiary_type", options: ["individual", "association", "organization"] },
    { key: "org_name", maxLength: 255 },
    { key: "family_members_count", type: "number", min: 1, max: 65535 },
    { key: "priority_level", options: ["low", "normal", "medium", "high"] },
    { key: "daily_limit", type: "number", min: 0, max: 2147483647 },
    { key: "license_number", maxLength: 64 },
    { key: "contact_person", maxLength: 255 },
    { key: "phone_number", type: "tel", maxLength: 50 },
    { key: "address", multiline: true, maxLength: 500 },
    { key: "is_verified", boolean: true },
  ],
  volunteer: [
    { key: "vehicle_type", maxLength: 64 },
    { key: "has_refrigeration", boolean: true },
    { key: "license_number", maxLength: 64 },
    { key: "phone_number", type: "tel", maxLength: 50 },
    { key: "availability_status", options: ["available", "unavailable"] },
  ],
};
const commonFields = [
  { key: "full_name", required: true, maxLength: 255 },
  { key: "email", label: "email", type: "email", maxLength: 255 },
  { key: "phone_number", type: "tel", required: true, maxLength: 50 },
];

export default function AdminUsers() {
  const { t, lang } = useLang();
  const [filters, setFilters] = useState(emptyFilters);
  const [page, setPage] = useState(1);
  const [result, setResult] = useState(null);
  const [counts, setCounts] = useState(null);
  const [error, setError] = useState(false);
  const [refresh, setRefresh] = useState(0);
  const [action, setAction] = useState(null);
  const reload = () => setRefresh((current) => current + 1);

  useEffect(() => {
    const controller = new AbortController();
    setResult(null);
    setError(false);
    const timer = window.setTimeout(async () => {
      try {
        const { data } = await api.get("/admin/users/manage", { params: { ...filters, page }, signal: controller.signal });
        if (controller.signal.aborted) return;
        setCounts(data.statistics);
        if (page > data.last_page) setPage(data.last_page);
        else setResult(data);
      } catch {
        if (!controller.signal.aborted) setError(true);
      }
    }, 250);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
  }, [filters, page, refresh]);

  useEffect(() => {
    window.addEventListener("focus", reload);
    return () => window.removeEventListener("focus", reload);
  }, []);

  const filter = (key, value) => {
    setFilters((current) => ({ ...current, [key]: value }));
    setPage(1);
  };

  return (
    <DashboardLayout role="admin">
      <div className="space-y-5">
        <h1 className="text-2xl sm:text-3xl font-bold font-heading tracking-tight text-ikram-deep">{t("users_management")}</h1>
        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6" aria-label={t("users_management")}>
          {statistics.map((key) => (
            <div key={key} className="ikram-card p-4">
              <dt className="text-sm text-ikram-earth">{t("users_stat_" + key)}</dt>
              <dd className="mt-1 text-2xl font-bold font-heading tabular-nums text-ikram-deep">{counts?.[key]?.toLocaleString(lang) ?? "—"}</dd>
            </div>
          ))}
        </dl>

        <div className="ikram-card grid items-end gap-3 p-4 sm:grid-cols-2 xl:grid-cols-[2fr_1fr_1fr_auto]">
          <label className="text-sm font-medium">
            {t("users_search")}
            <input className={inputClass} type="search" maxLength={255} value={filters.search}
              placeholder={t("users_search_placeholder")} onChange={(event) => filter("search", event.target.value)} />
          </label>
          <label className="text-sm font-medium">
            {t("users_type")}
            <select className={inputClass} value={filters.role} onChange={(event) => filter("role", event.target.value)}>
              <option value="">{t("users_all_roles")}</option>
              {roles.map((role) => <option key={role} value={role}>{t("users_role_" + role)}</option>)}
            </select>
          </label>
          <label className="text-sm font-medium">
            {t("donor_account_status")}
            <select className={inputClass} value={filters.status} onChange={(event) => filter("status", event.target.value)}>
              <option value="">{t("donor_all_statuses")}</option>
              <option value="active">{t("donor_active")}</option>
              <option value="pending">{t("donor_status_pending")}</option>
              <option value="rejected">{t("donor_status_rejected")}</option>
              <option value="suspended">{t("status_badge_suspended")}</option>
              <option value="incomplete">{t("donor_status_incomplete")}</option>
              <option value="inactive">{t("donor_inactive")}</option>
            </select>
          </label>
          <button type="button" className={outline} onClick={() => { setFilters(emptyFilters); setPage(1); }}>{t("users_reset")}</button>
        </div>

        {error ? (
          <p role="alert" className="text-status-danger">{t("users_load_error")} <button type="button" onClick={reload} className="underline">{t("donor_retry")}</button></p>
        ) : !result ? (
          <p role="status" className="text-ikram-earth">{t("users_loading")}</p>
        ) : result.data.length === 0 ? (
          <p role="status" className="rounded-brand-lg border border-dashed border-ikram-sage bg-ikram-surface p-8 text-center text-ikram-earth">{t("no_users")}</p>
        ) : (
          <>
            <div className="ikram-table-wrap">
              <table className="w-full text-sm" data-testid="users-table">
                <thead className="ikram-table-head text-xs">
                  <tr>{["users_id", "users_full_name", "email", "users_phone_number", "users_type", "donor_account_status", "joined", "actions"].map((key) =>
                    <th key={key} scope="col" className="whitespace-nowrap p-3 text-start font-medium">{t(key)}</th>
                  )}</tr>
                </thead>
                <tbody>
                  {result.data.map((user) => (
                    <tr key={user.id} className="border-t border-ikram-sage/30 hover:bg-ikram-ivory/60" data-testid={"user-row-" + user.id}>
                      <td className="p-3 tabular-nums">{user.id}</td>
                      <th scope="row" className="min-w-36 p-3 text-start font-medium">{user.full_name}</th>
                      <td className="p-3"><bdi>{user.email}</bdi></td>
                      <td className="whitespace-nowrap p-3"><bdi>{user.phone_number ?? "—"}</bdi></td>
                      <td className="p-3"><TypeBadge value={user.user_type} /></td>
                      <td className="p-3"><AccountBadge value={user.detailed_status ?? user.account_status} /></td>
                      <td className="whitespace-nowrap p-3">{dateLabel(user.created_at, lang)}</td>
                      <td className="p-3">
                        <div className="flex flex-wrap gap-x-3 gap-y-2">
                          <button className={actionClass} type="button" onClick={() => setAction({ mode: "details", user })}>{t("users_view")}</button>
                          {user.can_edit && <button className={actionClass} type="button" onClick={() => setAction({ mode: "edit", user })}>{t("edit")}</button>}
                          {user.can_change_status && (
                            <button className={actionClass} type="button" onClick={() => setAction({ mode: "activation", user })}>
                              {t(user.account_status === "active" ? "users_deactivate" : "users_activate")}
                            </button>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {result.last_page > 1 && (
              <nav aria-label={t("users_management")} className="flex items-center gap-3 text-sm">
                <button type="button" className={outline} disabled={page <= 1} onClick={() => setPage(page - 1)}>{t("donor_previous")}</button>
                <span>{page.toLocaleString(lang)} / {result.last_page.toLocaleString(lang)}</span>
                <button type="button" className={outline} disabled={page >= result.last_page} onClick={() => setPage(page + 1)}>{t("donor_next")}</button>
              </nav>
            )}
          </>
        )}
      </div>
      {action && (
        <UserDialog key={action.user.id + action.mode} action={action} onClose={() => setAction(null)}
          onEdit={(user) => setAction({ mode: "edit", user })} onChanged={(user) => {
            reload();
            setAction(user ? { mode: "details", user } : null);
          }} />
      )}
    </DashboardLayout>
  );
}

function TypeBadge({ value }) {
  const { t } = useLang();
  return <span className={"inline-block whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium " + roleColors[value]}>{t("users_role_" + value)}</span>;
}

function AccountBadge({ value }) {
  const { t } = useLang();
  const styles = {
    active: "bg-status-success-bg text-status-success",
    pending: "bg-status-warning-bg text-status-warning",
    rejected: "bg-status-danger-bg text-status-danger",
    suspended: "bg-status-danger-bg text-status-danger",
    incomplete: "bg-ikram-beige text-ikram-earth",
    inactive: "bg-ikram-beige text-ikram-earth",
  };
  const labels = {
    active: "donor_active",
    pending: "donor_status_pending",
    rejected: "donor_status_rejected",
    suspended: "status_badge_suspended",
    incomplete: "donor_status_incomplete",
    inactive: "donor_inactive",
  };
  return (
    <span className={"inline-block whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium " + (styles[value] || styles.inactive)}>
      {t(labels[value] || "donor_inactive")}
    </span>
  );
}

function UserDialog({ action, onClose, onEdit, onChanged }) {
  const { t } = useLang();
  const { mode, user } = action;
  const ref = useRef(null);
  const [record, setRecord] = useState(user.profile === undefined ? null : user);
  const [loadError, setLoadError] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [reason, setReason] = useState("");
  const activate = user.account_status !== "active";
  const donor = user.user_type === "restaurant";
  const statusLabel = activate ? "users_activate" : "users_deactivate";

  useEffect(() => {
    const element = ref.current;
    element.showModal();
    return () => element.close();
  }, []);

  useEffect(() => {
    if (mode === "activation" || user.profile !== undefined) return;
    const controller = new AbortController();
    setLoadError(false);
    api.get("/admin/users/" + user.id, { signal: controller.signal })
      .then(({ data }) => { if (!controller.signal.aborted) setRecord(data); })
      .catch(() => { if (!controller.signal.aborted) setLoadError(true); });
    return () => controller.abort();
  }, [user, mode, attempt]);

  const save = async (payload) => {
    setBusy(true);
    setError(null);
    try {
      if (mode === "activation") {
        const endpoint = donor ? "/admin/donors/" : "/admin/users/";
        const body = donor
          ? { active: activate, version: user.registration.version, reason: reason.trim() || null }
          : { active: activate, ...(reason.trim() ? { reason: reason.trim() } : {}) };
        await api.patch(endpoint + user.id + "/activation", body);
        toast.success(t(activate ? "users_activated" : "users_deactivated"));
        onChanged();
      } else {
        const { data } = await api.patch("/admin/users/" + user.id, payload);
        toast.success(t("users_saved"));
        onChanged(data);
      }
    } catch (failure) {
      setError(failure.response?.data ?? {});
    } finally {
      setBusy(false);
    }
  };

  return (
    <dialog ref={ref} aria-labelledby="user-dialog-title" className="max-h-[90dvh] w-[calc(100%-2rem)] max-w-2xl overflow-y-auto rounded-brand-lg bg-ikram-surface border border-ikram-sage/55 p-5 backdrop:bg-ikram-deep/45 sm:p-6"
      onCancel={(event) => { event.preventDefault(); if (!busy) onClose(); }}>
      <h2 id="user-dialog-title" className="mb-4 text-xl font-bold font-heading text-ikram-deep">{t(mode === "activation" ? statusLabel : mode === "edit" ? "users_edit" : "users_view")}</h2>
      {mode === "activation" ? (
        <form className="space-y-4" onSubmit={(event) => { event.preventDefault(); if (!busy) save(); }}>
          <p className="font-medium text-ikram-deep" dir="auto">{user.full_name}</p>
          <p className="text-sm text-ikram-earth">{t(activate ? "users_activate_confirm" : "users_deactivate_confirm")}</p>
          {!activate && (
            <label className="block space-y-1 text-sm font-medium">
              {t("donor_reason")}<textarea className={inputClass} required={donor} maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} />
            </label>
          )}
          {error && <SaveError error={error} />}
          <DialogActions busy={busy} onClose={onClose} label="confirm" />
        </form>
      ) : loadError ? (
        <div className="space-y-3">
          <p role="alert">{t("users_load_error")} <button type="button" className={actionClass} onClick={() => setAttempt(attempt + 1)}>{t("donor_retry")}</button></p>
          <button type="button" className={outline} onClick={onClose}>{t("cancel")}</button>
        </div>
      ) : !record ? (
        <div className="space-y-3"><p role="status">{t("users_loading")}</p><button type="button" className={outline} onClick={onClose}>{t("cancel")}</button></div>
      ) : mode === "edit" ? (
        <EditUser record={record} onSave={save} onClose={onClose} busy={busy} error={error} />
      ) : (
        <div className="space-y-5">
          <UserDetails record={record} />
          <div className="flex flex-wrap gap-3">
            {record.can_edit && <button className={primary} type="button" onClick={() => onEdit(record)}>{t("edit")}</button>}
            <button className={outline} type="button" onClick={onClose}>{t("cancel")}</button>
          </div>
        </div>
      )}
    </dialog>
  );
}

function UserDetails({ record }) {
  const { t, lang } = useLang();
  const { profile, registration } = record;
  const roleFields = record.user_type === "volunteer" ? [...profileFields.volunteer, { key: "rating_avg" }] : profileFields[record.user_type] ?? [];
  return (
    <>
      <dl className="grid gap-3 text-sm sm:grid-cols-2">
        <Detail label="users_id" value={record.id} />
        <Detail label="users_full_name" value={record.full_name} />
        <Detail label="email" value={record.email} />
        <Detail label="users_phone_number" value={record.phone_number} />
        <Detail label="users_type" value={<TypeBadge value={record.user_type} />} />
        <Detail label="donor_account_status" value={<AccountBadge value={record.detailed_status ?? record.account_status} />} />
        <Detail label="joined" value={dateLabel(record.created_at, lang)} />
        <Detail label="users_updated" value={dateLabel(record.updated_at, lang)} />
      </dl>
      <PolicyAcceptance acceptance={record.policy_acceptance} />
      {record.user_type === "restaurant" && registration ? (
        <section className="space-y-4 border-t border-ikram-sage/35 pt-4">
          <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
            <p className="text-ikram-deep">{t("donor_review_status")} <strong>{t("donor_status_" + registration.review_status)}</strong></p>
            <Link className={actionClass} to={"/admin/donors/" + record.id}>{t("admin_donors")}</Link>
          </div>
          {profile && <DonorRegistrationDetails organization={profile} endpoint={"/admin/donors/" + record.id} version={registration.version} />}
        </section>
      ) : profile && roleFields.some(({ key }) => profile[key] != null && profile[key] !== "") ? (
        <section className="space-y-3 border-t border-ikram-sage/35 pt-4">
          <h3 className="font-semibold text-ikram-deep">{t("users_profile")}</h3>
          <dl className="grid gap-3 text-sm sm:grid-cols-2">
            {roleFields.filter(({ key }) => profile[key] != null && profile[key] !== "").map(({ key, boolean, options }) => (
              <Detail key={key} label={"users_" + key} value={boolean ? t(profile[key] ? "users_yes" : "users_no") :
                options ? t("users_value_" + profile[key]) : profile[key]} />
            ))}
          </dl>
        </section>
      ) : roleFields.length > 0 && <p className="text-sm text-ikram-earth">{t("users_no_profile")}</p>}
      {record.user_type === "beneficiary" &&
        <Link className={actionClass} to={"/admin/beneficiaries/" + record.id}>{t("admin_beneficiaries")}</Link>}
      {record.user_type === "volunteer" &&
        <Link className={actionClass} to={"/admin/volunteers/" + record.id}>{t("admin_volunteers")}</Link>}
    </>
  );
}

function PolicyAcceptance({ acceptance }) {
  const { t, lang } = useLang();
  const status = (value) => t(value === null ? "policies_legacy_unknown" : value ? "policies_accepted" : "not_accepted_yet");
  return (
    <section className="space-y-3 border-t border-ikram-sage/35 pt-4" data-testid="user-policy-acceptance">
      <h3 className="font-semibold text-ikram-deep">{t("policies_acceptance")}</h3>
      {acceptance ? (
        <dl className="grid gap-3 text-sm sm:grid-cols-2">
          <Detail label="policies_terms_status" value={status(acceptance.terms_accepted)} />
          <Detail label="policies_privacy_status" value={status(acceptance.privacy_policy_accepted)} />
          <Detail label="policies_accepted_at" value={acceptance.accepted_at && new Date(acceptance.accepted_at).toLocaleString(
            lang === "ar" ? "ar-SA" : "en-US", { calendar: "gregory", timeZone: "UTC", timeZoneName: "short" }
          )} />
          <Detail label="policy_version" value={acceptance.policy_version} />
        </dl>
      ) : <p className="text-sm text-ikram-earth">{t("not_accepted_yet")}</p>}
    </section>
  );
}

function Detail({ label, value }) {
  const { t } = useLang();
  return <div><dt className="text-ikram-earth">{t(label)}</dt><dd className="break-words text-ikram-deep" dir="auto">{value ?? "—"}</dd></div>;
}

function EditUser({ record, onSave, onClose, busy, error }) {
  const { t } = useLang();
  const common = commonFields.filter(({ key }) => key !== "email" || record.user_type !== "admin");
  const roleFields = (profileFields[record.user_type] ?? []).filter(({ key }) => record.profile_editable?.includes(key));
  const [values, setValues] = useState({});
  const change = (key, value) => setValues((current) => ({ ...current, [key]: value }));
  const submit = (event) => {
    event.preventDefault();
    if (busy) return;
    const payload = {};
    const profile = {};
    for (const field of common) {
      if (Object.hasOwn(values, field.key)) payload[field.key] = values[field.key] || null;
    }
    for (const field of roleFields) {
      const key = "profile." + field.key;
      if (!Object.hasOwn(values, key)) continue;
      const value = values[key];
      profile[field.key] = value === "" ? null : field.boolean ? value === "true" : field.type === "number" ? Number(value) : value;
    }
    if (Object.keys(profile).length) payload.profile = profile;
    onSave(payload);
  };
  return (
    <form onSubmit={submit} className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2">
        {common.map((field) => <EditField key={field.key} field={field} value={values[field.key] ?? record[field.key] ?? ""} onChange={(value) => change(field.key, value)} />)}
      </div>
      {roleFields.length > 0 && (
        <fieldset className="grid gap-3 border-t border-ikram-sage/35 pt-2 sm:grid-cols-2">
          <legend className="px-1 font-semibold text-ikram-deep">{t("users_profile")}</legend>
          {roleFields.map((field) => {
            const key = "profile." + field.key;
            return <EditField key={key} field={field} value={values[key] ?? String(record.profile?.[field.key] ?? "")} onChange={(value) => change(key, value)} />;
          })}
        </fieldset>
      )}
      {error && <SaveError error={error} />}
      <DialogActions busy={busy} onClose={onClose} label="users_save" />
    </form>
  );
}

function EditField({ field, value, onChange }) {
  const { t } = useLang();
  const { key, label, options, boolean, multiline, ...attrs } = field;
  const props = { ...attrs, className: inputClass, value, onChange: (event) => onChange(event.target.value) };
  return (
    <label className="block space-y-1 text-sm font-medium">
      <span>{t(label ?? "users_" + key)}</span>
      {boolean || options ? (
        <select {...props}>
          <option value="">{t("donor_not_provided")}</option>
          {boolean ? <><option value="true">{t("users_yes")}</option><option value="false">{t("users_no")}</option></> :
            options.map((item) => <option key={item} value={item}>{t("users_value_" + item)}</option>)}
        </select>
      ) : multiline ? <textarea {...props} rows={2} /> : <input {...props} />}
    </label>
  );
}

function SaveError({ error }) {
  const { t } = useLang();
  return (
    <div role="alert" className="text-sm text-status-danger">
      <p>{t("users_save_error")}</p>
      {(error.errors || error.detail) && <p>{formatApiError(error.errors ?? error.detail)}</p>}
    </div>
  );
}

function DialogActions({ busy, onClose, label }) {
  const { t } = useLang();
  return (
    <div className="flex flex-wrap gap-3">
      <button type="submit" className={primary} disabled={busy}>{t(busy ? "users_loading" : label)}</button>
      <button type="button" className={outline} disabled={busy} onClick={onClose}>{t("cancel")}</button>
    </div>
  );
}

function dateLabel(value, lang) {
  return value ? new Date(value).toLocaleDateString(lang === "ar" ? "ar-SA" : "en-US", { calendar: "gregory" }) : "—";
}
