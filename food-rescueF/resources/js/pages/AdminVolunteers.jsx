import React, { useEffect, useRef, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { DonorDocument, DonorStatus } from "../components/DonorRegistrationDetails";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

const endpoint = "/admin/volunteers";
const emptyFilters = { search: "", status: "", review_status: "", availability_status: "" };
const card = "ikram-card p-5";
const control = "ikram-input px-3 py-2 text-sm";
const button = "ikram-btn-secondary px-4 py-2 text-sm";
const primary = "ikram-btn-primary px-4 py-2 text-sm";
const link = "ikram-link underline";

export function AdminVolunteers() {
  const { t } = useLang();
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

  return (
    <DashboardLayout role="admin">
      <div className="space-y-5">
        <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep">{t("admin_volunteers")}</h1>
        <div className={card + " grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-5"}>
          <label className="space-y-1 text-sm font-medium">
            <span>{t("users_search")}</span>
            <input type="search" value={filters.search} placeholder={t("users_search_placeholder")}
              onChange={(e) => change("search", e.target.value)} className={control} />
          </label>
          <label className="space-y-1 text-sm font-medium">
            <span>{t("donor_account_status")}</span>
            <select value={filters.status} onChange={(e) => change("status", e.target.value)} className={control}>
              <option value="">{t("donor_all_statuses")}</option>
              <option value="active">{t("donor_active")}</option>
              <option value="inactive">{t("donor_inactive")}</option>
            </select>
          </label>
          <label className="space-y-1 text-sm font-medium">
            <span>{t("donor_review_status")}</span>
            <select value={filters.review_status} onChange={(e) => change("review_status", e.target.value)} className={control}>
              <option value="">{t("donor_all_statuses")}</option>
              {["incomplete", "pending", "approved", "rejected", "legacy"].map((s) => (
                <option key={s} value={s}>{t("donor_status_" + s)}</option>
              ))}
            </select>
          </label>
          <label className="space-y-1 text-sm font-medium">
            <span>{t("users_availability_status")}</span>
            <select value={filters.availability_status} onChange={(e) => change("availability_status", e.target.value)} className={control}>
              <option value="">{t("donor_all_statuses")}</option>
              <option value="available">{t("users_value_available")}</option>
              <option value="unavailable">{t("users_value_unavailable")}</option>
            </select>
          </label>
          <button type="button" className={button} onClick={() => { setFilters(emptyFilters); setPage(1); }}>{t("users_reset")}</button>
        </div>

        {!result ? (
          failed ? <p role="alert" className="text-status-danger">{t("users_load_error")} <button type="button" className={link} onClick={() => setAttempt((a) => a + 1)}>{t("donor_retry")}</button></p>
            : <p role="status" className="text-ikram-earth">{t("users_loading")}</p>
        ) : result.data.length === 0 ? (
          <p role="status" className="text-ikram-earth">{t("no_data")}</p>
        ) : (
          <div className="ikram-table-wrap">
            <table className="w-full text-sm" data-testid="volunteers-table">
              <thead className="ikram-table-head text-xs">
                <tr>
                  <th className="p-3 text-start">{t("users_full_name")}</th>
                  <th className="p-3 text-start">{t("users_phone_number")}</th>
                  <th className="p-3 text-start">{t("users_availability_status")}</th>
                  <th className="p-3 text-start">{t("active_assignments")}</th>
                  <th className="p-3 text-start">{t("completed_tasks")}</th>
                  <th className="p-3 text-start">{t("acceptance_rate")}</th>
                  <th className="p-3 text-start">{t("status")}</th>
                  <th className="p-3 text-start">{t("actions")}</th>
                </tr>
              </thead>
              <tbody>
                {result.data.map((v) => (
                  <tr key={v.id} className="border-t border-gray-100">
                    <th scope="row" className="p-3 text-start font-medium">{v.name}</th>
                    <td className="p-3 whitespace-nowrap"><bdi>{v.phone_number ?? "—"}</bdi></td>
                    <td className="p-3">{t("users_value_" + (v.availability_status || "available"))}</td>
                    <td className="p-3 tabular-nums">{v.active_assignments_count}</td>
                    <td className="p-3 tabular-nums">{v.completed_tasks}</td>
                    <td className="p-3 tabular-nums">{v.acceptance_rate}%</td>
                    <td className="p-3"><DonorStatus registration={v.registration} feedback={false} /></td>
                    <td className="p-3"><Link className={link} to={`${endpoint}/${v.id}`}>{t("users_view")}</Link></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {result?.last_page > 1 && (
          <nav aria-label={t("admin_volunteers")} className="flex items-center gap-3 text-sm">
            <button type="button" disabled={page <= 1} className={button} onClick={() => setPage(page - 1)}>{t("donor_previous")}</button>
            <span>{page} / {result.last_page}</span>
            <button type="button" disabled={page >= result.last_page} className={button} onClick={() => setPage(page + 1)}>{t("donor_next")}</button>
          </nav>
        )}
      </div>
    </DashboardLayout>
  );
}

export function AdminVolunteerDetails() {
  const { id } = useParams();
  const { t, lang } = useLang();
  const url = `${endpoint}/${id}`;
  const [record, setRecord] = useState(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const [decision, setDecision] = useState(null);

  useEffect(() => {
    const request = new AbortController();
    setFailed(false);
    api.get(url, { signal: request.signal })
      .then(({ data }) => { if (!request.signal.aborted) setRecord(data); })
      .catch(() => { if (!request.signal.aborted) setFailed(true); });
    return () => request.abort();
  }, [url, attempt]);

  const toggleActivation = async (active) => {
    let reason = null;
    if (!active) {
      const entered = window.prompt(t("donor_reason"));
      if (entered === null || !entered.trim()) return;
      reason = entered.trim();
    }
    try {
      const { data } = await api.patch(`${url}/activation`, { active, reason });
      setRecord(data);
      toast.success(t(active ? "users_activated" : "users_deactivated"));
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  return (
    <DashboardLayout role="admin">
      <div className="space-y-5">
        <Link className={link} to={endpoint}>{t("admin_volunteers")}</Link>
        {!record ? (
          failed ? <p role="alert" className="text-status-danger">{t("users_load_error")} <button type="button" className={link} onClick={() => setAttempt((a) => a + 1)}>{t("donor_retry")}</button></p>
            : <p role="status" className="text-ikram-earth">{t("users_loading")}</p>
        ) : (
          <>
            <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep">{record.name}</h1>

            <dl className="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <Stat label={t("active_assignments")} value={record.performance?.active_assignments_count ?? 0} />
              <Stat label={t("completed_tasks")} value={record.performance?.completed_tasks ?? 0} />
              <Stat label={t("acceptance_rate")} value={`${record.performance?.acceptance_rate ?? 100}%`} />
              <Stat label={t("avg_delivery_time")} value={record.performance?.avg_delivery_minutes != null ? `${record.performance.avg_delivery_minutes}m` : "—"} />
            </dl>

            <section className={card + " space-y-4"}>
              <DonorStatus registration={record.registration} />
              <dl className="grid gap-3 text-sm sm:grid-cols-2">
                {[
                  ["users_full_name", record.profile?.full_name ?? record.account_name],
                  ["beneficiary_national_id", record.profile?.national_id],
                  ["users_phone_number", record.phone_number],
                  ["email", record.account_email],
                  ["users_address", record.address],
                  ["users_vehicle_type", record.profile?.vehicle_type],
                  ["volunteer_vehicle_capacity", record.profile?.vehicle_capacity != null ? String(record.profile.vehicle_capacity) : null],
                  ["volunteer_driving_license_number", record.profile?.license_number],
                  ["users_has_refrigeration", record.profile?.has_refrigeration ? t("users_yes") : t("users_no")],
                  ["users_availability_status", t("users_value_" + (record.availability_status || "available"))],
                ].map(([label, val]) => (
                  <div key={label}>
                    <dt className="text-ikram-earth">{t(label)}</dt>
                    <dd className="font-medium text-ikram-deep" dir="auto">{val || t("donor_not_provided")}</dd>
                  </div>
                ))}
              </dl>

              <div className="flex flex-wrap gap-3">
                {record.can_review && (
                  <>
                    <button type="button" className={primary} onClick={() => setDecision("approve")}>{t("donor_action_approve")}</button>
                    <button type="button" className={button} onClick={() => setDecision("reject")}>{t("donor_action_reject")}</button>
                  </>
                )}
                {record.registration?.review_status === "approved" && (
                  <button type="button" className={button} onClick={() => toggleActivation(!record.registration.is_active)}>
                    {t(record.registration.is_active ? "donor_action_deactivate" : "donor_action_activate")}
                  </button>
                )}
              </div>
            </section>

            <section className={card + " space-y-4"}>
              <h2 className="font-bold font-heading text-ikram-deep">{t("donor_documents")}</h2>
              {Object.values(record.documents || {}).some(Boolean) ? (
                <div className="grid gap-3 sm:grid-cols-3">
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
              <h2 className="font-bold font-heading text-ikram-deep">{t("deliveries")}</h2>
              {record.recent_deliveries?.length > 0 ? (
                <div className="ikram-table-wrap overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="ikram-table-head">
                      <tr>
                        <th className="p-3 text-start">#</th>
                        <th className="p-3 text-start">{t("title")}</th>
                        <th className="p-3 text-start">{t("status")}</th>
                        <th className="p-3 text-start">{t("requested_on")}</th>
                      </tr>
                    </thead>
                    <tbody>
                      {record.recent_deliveries.map((d) => (
                        <tr key={d.id} className="border-t border-ikram-sage/30 hover:bg-ikram-ivory/60">
                          <td className="p-3 tabular-nums text-ikram-earth">{d.id}</td>
                          <td className="p-3 text-ikram-deep">{d.food_title ?? d.request?.food_title ?? "—"}</td>
                          <td className="p-3 text-ikram-deep">{d.status}</td>
                          <td className="p-3 text-ikram-earth">{d.created_at ? new Date(d.created_at).toLocaleDateString(lang) : "—"}</td>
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
      {decision && <VolunteerReviewDialog decision={decision} record={record} url={url}
        onClose={() => setDecision(null)} onChanged={(data) => { setRecord(data); setDecision(null); }} />}
    </DashboardLayout>
  );
}

function Stat({ label, value }) {
  return (
    <div className={card}>
      <dt className="text-xs text-ikram-earth">{label}</dt>
      <dd className="mt-1 text-2xl font-bold font-heading text-ikram-deep tabular-nums">{value}</dd>
    </div>
  );
}

function VolunteerReviewDialog({ decision, record, url, onClose, onChanged }) {
  const { t } = useLang();
  const dialog = useRef(null);
  const [reason, setReason] = useState("");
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
      const { data } = await api.patch(`${url}/review`, {
        decision,
        reason: reason.trim() || null,
        version: record.registration.version,
      });
      toast.success(t("donor_action_success"));
      onChanged(data);
    } catch (failure) {
      setError(formatApiError(failure.response?.data?.errors ?? failure.response?.data?.message) || t("donor_action_failed"));
    } finally {
      setSaving(false);
    }
  };

  return (
    <dialog ref={dialog} className="w-[calc(100%-2rem)] max-w-md rounded-brand-lg bg-ikram-surface border border-ikram-sage/55 p-5 backdrop:bg-ikram-deep/45"
      onCancel={(e) => { e.preventDefault(); if (!saving) onClose(); }}>
      <form onSubmit={submit} className="space-y-4">
        <h2 className="text-lg font-bold font-heading text-ikram-deep">{t("donor_confirm_" + decision)}</h2>
        <p className="text-ikram-deep">{record.name}</p>
        {decision === "reject" && (
          <label className="block space-y-1 text-sm font-medium text-ikram-deep">
            <span>{t("donor_reason")}</span>
            <textarea required maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} rows={4} className={control} />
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
