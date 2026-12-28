import React, { useEffect, useRef, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { DonorDocument, DonorStatus } from "../components/DonorRegistrationDetails";
import { BeneficiaryDailyLimits } from "../components/BeneficiaryDailyLimits";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

const endpoint = "/admin/beneficiaries";
const emptyFilters = { search: "", type: "", status: "", review_status: "" };
const card = "ikram-card p-5";
const control = "ikram-input px-3 py-2 text-sm";
const button = "ikram-btn-secondary px-4 py-2 text-sm";
const primary = "ikram-btn-primary px-4 py-2 text-sm";
const link = "ikram-link underline";

export function AdminBeneficiaries() {
  const { t, lang } = useLang();
  const [filters, setFilters] = useState(emptyFilters);
  const [page, setPage] = useState(1);
  const [result, setResult] = useState(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    const request = new AbortController();
    setResult(null);
    setFailed(false);
    const timer = window.setTimeout(() => {
      api.get(endpoint, { params: { ...filters, page }, signal: request.signal })
        .then(({ data }) => { if (!request.signal.aborted) setResult(data); })
        .catch(() => { if (!request.signal.aborted) setFailed(true); });
    }, 200);
    return () => { request.abort(); window.clearTimeout(timer); };
  }, [filters, page, attempt]);

  const change = (key, value) => {
    setFilters((current) => ({ ...current, [key]: value }));
    setPage(1);
  };
  const filterOptions = [
    { key: "type", title: "users_beneficiary_type", options: ["individual", "association", "organization"].map((type) => [type, "beneficiary_type_" + type]) },
    { key: "status", title: "donor_account_status", options: [["active", "donor_active"], ["inactive", "donor_inactive"]] },
    { key: "review_status", title: "donor_review_status", options: ["incomplete", "pending", "approved", "rejected", "legacy"].map((state) => [state, "donor_status_" + state]) },
  ];

  return (
    <DashboardLayout role="admin">
      <div className="space-y-5">
        <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep">{t("admin_beneficiaries")}</h1>
        <BeneficiaryDailyLimits />
        <div className={card + " grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-5"}>
          <label className="space-y-1 text-sm font-medium">
            <span>{t("users_search")}</span>
            <input type="search" name="search" value={filters.search} maxLength={255} placeholder={t("beneficiary_search")}
              onChange={(event) => change("search", event.target.value)} className={control} />
          </label>
          {filterOptions.map(({ key, title, options }) => (
            <label key={key} className="space-y-1 text-sm font-medium">
              <span>{t(title)}</span>
              <select name={key} value={filters[key]} onChange={(event) => change(key, event.target.value)} className={control}>
                <option value="">{t("donor_all_statuses")}</option>
                {options.map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
              </select>
            </label>
          ))}
          <button type="button" className={button} onClick={() => { setFilters(emptyFilters); setPage(1); }}>{t("users_reset")}</button>
        </div>

        {!result ? <LoadState failed={failed} onRetry={() => setAttempt((current) => current + 1)} /> :
          result.data.length === 0 ? <p role="status" className="text-gray-600">{t("no_data")}</p> : (
            <div className="ikram-table-wrap">
              <table className="w-full text-sm" data-testid="beneficiaries-table">
                <thead className="ikram-table-head text-xs">
                  <tr>{["beneficiary_name", "users_beneficiary_type", "users_phone_number", "users_address", "status", "beneficiary_registered_at", "actions"].map((key) => (
                    <th key={key} scope="col" className="whitespace-nowrap p-3 text-start font-medium">{t(key)}</th>
                  ))}</tr>
                </thead>
                <tbody>
                  {result.data.map((user) => (
                    <tr key={user.id} className="border-t border-ikram-sage/30 hover:bg-ikram-ivory/60">
                      <th scope="row" className="min-w-36 p-3 text-start">{user.name}</th>
                      <td className="p-3"><BeneficiaryType type={user.beneficiary_type} /></td>
                      <td className="whitespace-nowrap p-3"><bdi>{user.phone_number ?? "—"}</bdi></td>
                      <td className="min-w-32 p-3" dir="auto">{user.address ?? "—"}</td>
                      <td className="min-w-44 p-3"><DonorStatus registration={user.registration} feedback={false} /></td>
                      <td className="whitespace-nowrap p-3">{dateOf(user.registration.submitted_at ?? user.created_at, lang)}</td>
                      <td className="p-3"><Link className={link} to={endpoint + "/" + user.id}>{t("users_view")}</Link></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

        {result?.last_page > 1 && (
          <nav aria-label={t("admin_beneficiaries")} className="flex items-center gap-3 text-sm">
            <button type="button" disabled={page <= 1} className={button} onClick={() => setPage(page - 1)}>{t("donor_previous")}</button>
            <span>{page} / {result.last_page}</span>
            <button type="button" disabled={page >= result.last_page} className={button} onClick={() => setPage(page + 1)}>{t("donor_next")}</button>
          </nav>
        )}
      </div>
    </DashboardLayout>
  );
}

export function AdminBeneficiaryDetails() {
  const { id } = useParams();
  return <BeneficiaryDetails key={id} id={id} />;
}

function BeneficiaryDetails({ id }) {
  const { t, lang } = useLang();
  const url = endpoint + "/" + id;
  const [record, setRecord] = useState(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const [decision, setDecision] = useState(null);
  const [needLevel, setNeedLevel] = useState("normal");
  const [savingNeed, setSavingNeed] = useState(false);
  useEffect(() => {
    const request = new AbortController();
    setFailed(false);
    api.get(url, { signal: request.signal })
      .then(({ data }) => {
        if (!request.signal.aborted) {
          setRecord(data);
          setNeedLevel(data.profile?.priority_level ?? data.priority_level ?? "normal");
        }
      })
      .catch(() => { if (!request.signal.aborted) setFailed(true); });
    return () => request.abort();
  }, [url, attempt]);

  const updateNeedLevel = async (e) => {
    e.preventDefault();
    setSavingNeed(true);
    try {
      const { data } = await api.patch(url + "/need-level", { priority_level: needLevel });
      setRecord(data);
      toast.success(t("users_saved"));
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("users_save_error"));
    } finally {
      setSavingNeed(false);
    }
  };

  const profile = record?.profile;
  const association = ["association", "organization"].includes(record?.beneficiary_type);
  const details = association ? [
    ["users_org_name", profile?.org_name],
    ["users_license_number", profile?.license_number],
    ["users_contact_person", profile?.contact_person],
    ["beneficiary_contact_email", profile?.email],
    ["beneficiary_people_served", profile?.people_served],
  ] : [
    ["users_full_name", profile?.full_name ?? record?.account_name],
    ["users_family_members_count", profile?.family_members_count],
  ];

  return (
    <DashboardLayout role="admin">
      <div className="space-y-5">
        <Link className={link} to={endpoint}>{t("admin_beneficiaries")}</Link>
        {!record ? <LoadState failed={failed} onRetry={() => setAttempt((current) => current + 1)} /> : (
          <>
            <h1 className="break-words text-2xl sm:text-3xl font-bold font-heading text-ikram-deep" dir="auto">{record.name}</h1>
            <section className={card + " space-y-4"}>
              <BeneficiaryType type={record.beneficiary_type} />
              <DonorStatus registration={record.registration} />
              <dl className="grid gap-3 text-sm sm:grid-cols-2">
                {[...details,
                  ["beneficiary_national_id", profile?.national_id],
                  ["email", record.account_email],
                  ["users_phone_number", record.phone_number],
                  ["users_address", record.address],
                  ["donor_latitude", profile?.latitude],
                  ["donor_longitude", profile?.longitude],
                  ["users_priority_level", t("users_value_" + (profile?.priority_level ?? record.priority_level ?? "normal"))],
                  ["daily_consumed_today", String(record.daily_consumed_meals ?? 0)],
                  ["beneficiary_registered_at", dateOf(record.registration.submitted_at ?? record.created_at, lang)],
                  ["beneficiary_reviewed_at", dateOf(record.registration.reviewed_at, lang)],
                  ["users_is_verified", profile?.is_verified == null ? null : t(profile.is_verified ? "users_yes" : "users_no")],
                ].filter(([, value]) => value != null && value !== "").map(([label, value]) => (
                  <div key={label}><dt className="text-ikram-earth">{t(label)}</dt><dd className="break-words text-ikram-deep" dir="auto">{value}</dd></div>
                ))}
              </dl>
              {record.can_review && (
                <div className="flex flex-wrap gap-3">
                  <button type="button" className={primary} onClick={() => setDecision("approve")}>{t("donor_action_approve")}</button>
                  <button type="button" className={button} onClick={() => setDecision("reject")}>{t("donor_action_reject")}</button>
                </div>
              )}
            </section>
            <section className={card + " space-y-3"}>
              <h2 className="font-bold font-heading text-ikram-deep">{t("users_priority_level")}</h2>
              <form onSubmit={updateNeedLevel} className="flex flex-wrap items-end gap-3">
                <label className="space-y-1 text-sm font-medium text-ikram-deep min-w-48">
                  <span>{t("users_priority_level")}</span>
                  <select value={needLevel} onChange={(e) => setNeedLevel(e.target.value)} className={control}>
                    <option value="high">{t("users_value_high")}</option>
                    <option value="medium">{t("users_value_medium")}</option>
                    <option value="normal">{t("users_value_normal")}</option>
                    <option value="low">{t("users_value_low")}</option>
                  </select>
                </label>
                <button type="submit" disabled={savingNeed} className={primary}>{t("save")}</button>
              </form>
            </section>
            <BeneficiaryDailyLimits beneficiary={record} onChange={(data) => setRecord((current) => ({ ...current, daily_limits: data }))} />
            <section className={card + " space-y-4"}>
              <h2 className="font-bold font-heading text-ikram-deep">{t("donor_documents")}</h2>
              {Object.values(record.documents).some(Boolean) ? (
                <div className="grid gap-3 sm:grid-cols-2">
                  {Object.entries(record.documents).map(([name, available]) => (
                    <div key={name} className="min-w-0 space-y-2 rounded-brand border border-ikram-sage/50 bg-ikram-ivory/60 p-3">
                      <p className="text-sm font-medium text-ikram-deep">{t("donor_" + name)}</p>
                      {available ? <DonorDocument key={name + record.registration.version} endpoint={url} name={name} version={record.registration.version} />
                        : <p className="text-sm text-ikram-earth">{t("donor_not_provided")}</p>}
                    </div>
                  ))}
                </div>
              ) : <p className="text-sm text-ikram-earth">{t("donor_not_provided")}</p>}
            </section>
            <section className={card + " space-y-4"}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-bold font-heading text-ikram-deep">{t("beneficiary_request_history")}</h2>
                <span className="text-sm text-ikram-earth">{t("daily_consumed_today")}: <strong className="text-ikram-deep">{record.daily_consumed_meals ?? 0}</strong></span>
              </div>
              {record.requests_history?.length > 0 ? (
                <div className="ikram-table-wrap overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="ikram-table-head">
                      <tr>
                        <th className="p-3 text-start">{t("benefit_request_id")}</th>
                        <th className="p-3 text-start">{t("title")}</th>
                        <th className="p-3 text-start">{t("quantity")}</th>
                        <th className="p-3 text-start">{t("status")}</th>
                        <th className="p-3 text-start">{t("requested_on")}</th>
                      </tr>
                    </thead>
                    <tbody>
                      {record.requests_history.map((r) => (
                        <tr key={r.id} className="border-t border-ikram-sage/30 hover:bg-ikram-ivory/60">
                          <td className="p-3 tabular-nums text-ikram-earth">{r.id}</td>
                          <td className="p-3 text-ikram-deep">{r.food_title ?? r.food?.title ?? "—"}</td>
                          <td className="p-3 text-ikram-deep">{r.requested_quantity ?? "—"} {r.unit ? t("donation_unit_" + r.unit) : ""}</td>
                          <td className="p-3 text-ikram-deep">{t("request_state_" + r.status)}</td>
                          <td className="p-3 text-ikram-earth">{dateOf(r.created_at, lang)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : <p className="text-sm text-ikram-earth">{t("no_data")}</p>}
            </section>
          </>
        )}
      </div>
      {decision && <ReviewDialog decision={decision} record={record} url={url}
        onClose={() => setDecision(null)} onChanged={(data) => { setRecord(data); setDecision(null); }} />}
    </DashboardLayout>
  );
}

function ReviewDialog({ decision, record, url, onClose, onChanged }) {
  const { t } = useLang();
  const dialog = useRef(null);
  const [reason, setReason] = useState("");
  const [priorityLevel, setPriorityLevel] = useState(record.profile?.priority_level ?? "normal");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    const element = dialog.current;
    element.showModal();
    return () => element.close();
  }, []);

  const submit = async (event) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setError("");
    try {
      const payload = { decision, reason: reason.trim() || null, version: record.registration.version };
      if (decision === "approve") payload.priority_level = priorityLevel;
      const { data } = await api.patch(url + "/review", payload);
      toast.success(t("donor_action_success"));
      onChanged(data);
    } catch (failure) {
      const { response } = failure;
      setError(response?.status === 409 ? t("donor_stale") :
        response?.data?.errors ? formatApiError(response.data.errors) : t("donor_action_failed"));
    } finally {
      setSaving(false);
    }
  };

  return (
    <dialog ref={dialog} aria-labelledby="beneficiary-review-title" className="w-[calc(100%-2rem)] max-w-md rounded-brand-lg bg-ikram-surface border border-ikram-sage/55 p-5 backdrop:bg-ikram-deep/45"
      onCancel={(event) => { event.preventDefault(); if (!saving) onClose(); }}>
      <form onSubmit={submit} className="space-y-4">
        <h2 id="beneficiary-review-title" className="text-lg font-bold font-heading text-ikram-deep">{t("donor_confirm_" + decision)}</h2>
        <p className="text-ikram-deep" dir="auto">{record.name}</p>
        {decision === "approve" && (
          <label className="block space-y-1 text-sm font-medium">
            <span>{t("users_priority_level")}</span>
            <select value={priorityLevel} onChange={(e) => setPriorityLevel(e.target.value)} className={control}>
              <option value="high">{t("users_value_high")}</option>
              <option value="medium">{t("users_value_medium")}</option>
              <option value="normal">{t("users_value_normal")}</option>
              <option value="low">{t("users_value_low")}</option>
            </select>
          </label>
        )}
        {decision === "reject" && (
          <label className="block space-y-1 text-sm font-medium">
            <span>{t("donor_reason")}</span>
            <textarea required maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} rows={4} className={control} />
          </label>
        )}
        {error && <p role="alert" className="text-sm text-status-danger">{error}</p>}
        <div className="flex flex-wrap gap-3">
          <button type="submit" className={primary} disabled={saving}>{t("confirm")}</button>
          <button type="button" className={button} disabled={saving} onClick={onClose}>{t("cancel")}</button>
        </div>
      </form>
    </dialog>
  );
}

function BeneficiaryType({ type }) {
  const { t } = useLang();
  const color = ["association", "organization"].includes(type) ? "bg-ikram-beige text-ikram-deep border border-ikram-sage/60"
    : type === "individual" ? "bg-ikram-olive-soft text-ikram-olive border border-ikram-sage/50" : "bg-ikram-beige/60 text-ikram-earth";
  return (
    <span className={"ikram-badge inline-block whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium " + color}>
      {t(type ? "beneficiary_type_" + type : "donor_not_provided")}
    </span>
  );
}

function LoadState({ failed, onRetry }) {
  const { t } = useLang();
  return failed ? <p role="alert" className="text-status-danger">{t("users_load_error")} <button type="button" className={link} onClick={onRetry}>{t("donor_retry")}</button></p>
    : <p role="status" className="text-ikram-earth">{t("users_loading")}</p>;
}

function dateOf(value, lang) {
  return value ? new Date(value).toLocaleDateString(lang === "ar" ? "ar-SA" : "en-US", { calendar: "gregory" }) : null;
}
