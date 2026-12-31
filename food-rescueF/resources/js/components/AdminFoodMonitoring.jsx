import React, { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { toast } from "sonner";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { StatusBadge } from "./Status";

const empty = { search: "", category_id: "", status: "", expiration: "", beneficiary_type: "", type: "", from: "", to: "" };
const field = "ikram-input px-3 py-2 text-sm";
const button = "ikram-btn-secondary px-4 py-2 text-sm";
const link = "ikram-link underline";
const panel = "ikram-card p-4 sm:p-5";

export default function AdminFoodMonitoring({ donations }) {
  const { lang, t } = useLang();
  const [params, setParams] = useSearchParams();
  const [filters, setFilters] = useState(empty);
  const [page, setPage] = useState(1);
  const [tick, setTick] = useState(0);
  const [result, setResult] = useState(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [detail, setDetail] = useState(null);
  const [detailError, setDetailError] = useState("");
  const [cancelScope, setCancelScope] = useState("all");
  const [cancelReason, setCancelReason] = useState("");
  const [cancelling, setCancelling] = useState(false);
  const [cancelRequests, setCancelRequests] = useState([]);
  const endpoint = donations ? "/admin/foods" : "/admin/requests";
  const selected = params.get(donations ? "food" : "request");
  const invalid = filters.from && filters.to && filters.from > filters.to;

  useEffect(() => {
    const timer = window.setInterval(() => { if (!document.hidden) setTick((v) => v + 1); }, 30000);
    return () => window.clearInterval(timer);
  }, []);

  useEffect(() => {
    if (invalid) return;
    const request = new AbortController();
    setLoading(true);
    setError("");
    const timer = window.setTimeout(() => {
      api.get(endpoint + "/monitor", { params: { ...filters, page }, signal: request.signal })
        .then(({ data }) => { if (!request.signal.aborted) setResult(data); })
        .catch((err) => { if (!request.signal.aborted) setError(formatApiError(err.response?.data?.errors ?? t("donor_load_failed"))); })
        .finally(() => { if (!request.signal.aborted) setLoading(false); });
    }, 180);
    return () => { request.abort(); window.clearTimeout(timer); };
  }, [endpoint, filters, page, tick, invalid, t]);

  useEffect(() => {
    if (!donations) return;
    const req = new AbortController();
    api.get("/admin/cancellation-requests", { params: { status: "pending" }, signal: req.signal })
      .then(({ data }) => { if (!req.signal.aborted) setCancelRequests(data.data || []); })
      .catch(() => {});
    return () => req.abort();
  }, [donations, tick]);

  const handleReviewCancellationRequest = async (id, decision) => {
    let reason = "";
    if (decision === "reject") {
      reason = window.prompt(t("donor_reason")) || "";
      if (!reason.trim()) return;
    }
    try {
      await api.patch(`/admin/cancellation-requests/${id}/review`, {
        decision,
        ...(reason.trim() ? { reason: reason.trim() } : {}),
      });
      toast.success(t("benefit_updated"));
      setTick((v) => v + 1);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  useEffect(() => {
    if (!selected) return;
    const request = new AbortController();
    setDetailError("");
    api.get(endpoint + "/" + encodeURIComponent(selected), { signal: request.signal })
      .then(({ data }) => { if (!request.signal.aborted) setDetail(data); })
      .catch(() => { if (!request.signal.aborted) setDetailError(t("donor_load_failed")); });
    return () => request.abort();
  }, [endpoint, selected, tick, t]);

  const change = (key, value) => {
    setFilters((current) => ({ ...current, [key]: value }));
    setPage(1);
  };
  const category = (data) => data ? data[lang === "ar" ? "category_name_ar" : "category_name"] : "—";
  const unit = (code) => code ? t("donation_unit_" + code) : "—";
  const date = (value) => value ? new Date(value).toLocaleString(lang, { timeZone: "UTC", timeZoneName: "short" }) : "—";
  const statusText = (status) => t((donations ? "food_state_" : "request_state_") + status);
  const listColumns = donations ? [
    "donation_id", "title", "donation_category", "restaurant", "donation_original_quantity", "donation_remaining_quantity",
    "donation_reserved_quantity", "donation_collected_quantity", "donation_received_quantity", "donation_cancelled_quantity", "donation_meal_equivalent",
    "donation_unit", "donation_prep_datetime", "donation_expiry_datetime",
    "expiration_condition", "status", "donor_donation_date", "donation_pickup_address",
  ] : [
    "benefit_request_id", "beneficiary_name", "users_beneficiary_type", "users_priority_level", "title", "donation_category",
    "requested_meals", "donor_donation_date", "status", "dual_confirmation", "request_type", "rejection_reason",
  ];

  const foodCells = (food) => [
    food.id, food.title, category(food.category), food.donor_name, food.original_quantity ?? food.quantity,
    food.remaining_quantity, food.reserved_quantity, food.collected_quantity ?? 0, food.received_quantity, food.cancelled_quantity,
    food.meal_equivalent != null ? `${food.meal_equivalent} (${t("donation_unit_meal")})` : "—",
    unit(food.unit), date(food.prep_datetime),
    date(food.expiry_datetime), <Expiration food={food} />, <StatusBadge donation status={food.status} />, date(food.created_at), food.location,
  ];
  const requestCells = (row) => [
    row.id, row.beneficiary_organization || row.beneficiary_name, t("beneficiary_type_" + row.beneficiary_type),
    t("users_value_" + (row.beneficiary_need_level || "normal")),
    "#" + row.food_id + " · " + row.food_title, category(row.category), row.requested_meals ?? row.requested_quantity, date(row.created_at),
    <StatusBadge status={row.status} />, t("dual_status_" + (row.dual_confirmation_status || "pending")), t(row.type), row.rejection_reason,
  ];
  const requestStatuses = [
    ...(result?.statuses ?? []),
    "assigned_for_delivery", "collected_from_donor", "in_delivery", "delivered_to_beneficiary",
  ];
  const formOptions = [
    ["category_id", "donation_category", (result?.categories ?? []).map((row) => [row.category_id, category(row)])],
    ["status", "status", (donations ? (result?.statuses ?? []) : requestStatuses).map((value) => [value, statusText(value)])],
    ...(donations
      ? [["expiration", "expiration_condition", (result?.expiration_conditions ?? []).map((value) => [value, t("expiration_" + value)])]]
      : [
          ["beneficiary_type", "users_beneficiary_type", (result?.beneficiary_types ?? []).map((value) => [value, t("beneficiary_type_" + value)])],
          ["type", "request_type", [["pickup", t("pickup")], ["delivery", t("delivery")]]],
        ]),
  ];

  const handleAdminRequestDecision = async (reqId, action) => {
    let payload = {};
    if (action === "reject") {
      const reason = window.prompt(t("rejection_reason"));
      if (!reason || !reason.trim()) return;
      payload = { reason: reason.trim() };
    }
    try {
      const { data } = await api.patch(`/admin/requests/${reqId}/${action}`, payload);
      setDetail((prev) => ({ ...prev, ...(data.request ?? data) }));
      setTick((v) => v + 1);
      toast.success(data.next_candidate ? t("next_candidate_loaded") : t("benefit_updated"));
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  const handleAdminCancel = async (e) => {
    e.preventDefault();
    if (!detail || !cancelReason.trim()) return;
    setCancelling(true);
    try {
      const { data } = await api.post(`/admin/foods/${detail.id}/cancel`, {
        scope: cancelScope,
        reason: cancelReason.trim(),
      });
      setDetail((prev) => ({ ...prev, ...data.food }));
      setCancelReason("");
      setTick((v) => v + 1);
      toast.success(t("donation_cancelled_success"));
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    } finally {
      setCancelling(false);
    }
  };
  const detailOpen = detail && String(detail.id) === selected;
  return (
    <div className="space-y-5">
      {donations && cancelRequests.length > 0 && (
        <section className={panel + " border-amber-300 bg-status-warning-bg space-y-3"} data-testid="admin-cancellation-requests">
          <h2 className="font-bold font-heading text-ikram-deep">{t("pending_cancellation_requests")} ({cancelRequests.length})</h2>
          <div className="space-y-2">
            {cancelRequests.map((cr) => (
              <div key={cr.id} className="rounded-brand border border-amber-200 bg-ikram-surface p-3.5 flex flex-wrap items-center justify-between gap-3">
                <div className="text-sm">
                  <div className="font-semibold text-ikram-deep">#{cr.food_id} · {cr.food_title} ({cr.donor_name})</div>
                  <div className="text-xs text-ikram-earth mt-0.5">{t("cancellation_reason")}: {cr.reason}</div>
                </div>
                <div className="flex flex-wrap gap-2">
                  <button type="button" onClick={() => handleReviewCancellationRequest(cr.id, "approve_available_only")}
                    className="rounded-brand-sm border border-amber-300 bg-status-warning-bg px-3 py-1.5 text-xs font-medium text-status-warning hover:bg-amber-100/70">
                    {t("cancel_scope_available_only")}
                  </button>
                  <button type="button" onClick={() => handleReviewCancellationRequest(cr.id, "approve_all")}
                    className="ikram-btn-danger px-3 py-1.5 text-xs">
                    {t("cancel_scope_all")}
                  </button>
                  <button type="button" onClick={() => handleReviewCancellationRequest(cr.id, "reject")}
                    className={button}>
                    {t("reject")}
                  </button>
                </div>
              </div>
            ))}
          </div>
        </section>
      )}
      {selected && (
        <section className={panel + " space-y-3"} aria-labelledby="monitor-detail-title">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 id="monitor-detail-title" className="font-semibold">{t("users_view")} · #{selected}</h2>
            <button type="button" className={button} onClick={() => { setParams({}); setDetail(null); setDetailError(""); }}>{t("cancel")}</button>
          </div>
          {detailError ? <p role="alert">{detailError}</p> : !detailOpen ? <p role="status">{t("donor_loading")}</p> :
            <>
              <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                {listColumns.map((key, index) => <Entry key={key} label={t(key)} value={(donations ? foodCells(detail) : requestCells(detail))[index]} />)}
                {donations ? <>
                  <Entry label={t("description")} value={detail.description} />
                  {detail.cancellation_reason && <Entry label={t("cancellation_reason")} value={detail.cancellation_reason} />}
                </> : <>
                  <Entry label={t("users_phone_number")} value={detail.beneficiary_phone} />
                  <Entry label={t("quantity")} value={detail.requested_quantity && detail.requested_quantity + " " + unit(detail.unit)} />
                  <Entry label={t("donation_received_quantity")} value={detail.received_quantity} />
                  <Entry label={t("delivery_address")} value={detail.delivery_address} />
                  <Entry label={t("notes")} value={detail.notes} />
                  <Entry label={t("volunteer")} value={detail.volunteer_name} />
                  <Entry label={t("deliveries")} value={detail.delivery_id && <span>#{detail.delivery_id} · <StatusBadge status={detail.delivery_status} /> · {date(detail.delivery_updated_at)}</span>} />
                  <Entry label={t("restaurant")} value={detail.donation?.donor_name} />
                  <Entry label={t("donation_pickup_address")} value={detail.donation?.location} />
                  <Link className={link} to={"/admin/foods?food=" + detail.food_id}>{t("admin_foods")} · #{detail.food_id}</Link>
                  <Link className={link} to="/admin/matching">{t("admin_matching")}</Link>
                </>}
              </dl>
              {!donations && detail.status === "pending" && (
                <div className="flex flex-wrap gap-2 border-t border-ikram-sage/35 pt-3">
                  <button type="button" onClick={() => handleAdminRequestDecision(detail.id, "accept")}
                    className="ikram-btn-primary px-4 py-2 text-sm">
                    {t("accept")}
                  </button>
                  <button type="button" onClick={() => handleAdminRequestDecision(detail.id, "reject")}
                    className={button}>
                    {t("reject_and_next")}
                  </button>
                </div>
              )}
              {donations && !["cancelled", "completed"].includes(detail.status) && (
                <form onSubmit={handleAdminCancel} className="space-y-3 border-t border-ikram-sage/35 pt-3">
                  <h3 className="font-semibold text-sm text-ikram-deep">{t("admin_cancel_donation")}</h3>
                  <div className="grid gap-3 sm:grid-cols-3">
                    <select className={field} value={cancelScope} onChange={(e) => setCancelScope(e.target.value)}>
                      <option value="all">{t("cancel_scope_all")}</option>
                      <option value="available_only">{t("cancel_scope_available_only")}</option>
                    </select>
                    <input required maxLength={1000} placeholder={t("cancellation_reason")} className={field + " sm:col-span-2"}
                      value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} />
                  </div>
                  <button type="submit" disabled={cancelling} className="ikram-btn-danger px-4 py-2 text-sm">
                    {t("admin_cancel_donation")}
                  </button>
                </form>
              )}
              {donations && detail.expiration_changes?.length > 0 && <div className="space-y-2 border-t border-gray-100 pt-3 text-sm">
                <h3 className="font-medium">{t("expiration_history")}</h3>
                {detail.expiration_changes.map((change) => <p key={change.id}>{date(change.previous_expiry)} → {date(change.new_expiry)} · {date(change.created_at)}</p>)}
              </div>}
              {!donations && detail.status_history?.length > 0 && (
                <div className="space-y-2 border-t border-ikram-sage/35 pt-3 text-sm" data-testid="request-audit-history">
                  <h3 className="font-semibold text-ikram-deep">{t("request_audit_history")}</h3>
                  <ul className="space-y-1.5">
                    {detail.status_history.map((item) => (
                      <li key={item.id} className="rounded-brand bg-ikram-ivory border border-ikram-sage/35 px-3 py-2 text-xs text-ikram-deep flex flex-wrap items-center justify-between gap-2">
                        <div>
                          <span className="font-semibold">{item.event_type}</span>
                          <span className="mx-1.5 text-ikram-earth">·</span>
                          <span>{item.from_status ? `${item.from_status} → ` : ""}{item.to_status}</span>
                          <span className="mx-1.5 text-ikram-earth">·</span>
                          <span className="text-ikram-earth">{item.actor_name || item.actor_role}</span>
                          {item.notes && <p className="text-ikram-earth mt-0.5">{item.notes}</p>}
                        </div>
                        <span className="text-ikram-earth tabular-nums">{date(item.created_at)}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </>}
        </section>
      )}
      {!donations && result && (
        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-7">
          {Object.entries(result.statistics).map(([name, value]) => (
            <div key={name} className={panel}><dt className="text-sm text-gray-600">{name === "total" ? t("benefit_total") : statusText(name)}</dt>
              <dd className="mt-1 text-xl font-semibold tabular-nums">{value}</dd></div>
          ))}
        </dl>
      )}
      <div className={panel + " grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-4"}>
        <label className="space-y-1 text-sm"><span>{t("users_search")}</span>
          <input type="search" className={field} maxLength={255} placeholder={t(donations ? "food_search" : "benefit_search")}
            value={filters.search} onChange={(e) => change("search", e.target.value)} />
        </label>
        {formOptions.map(([key, label, options]) => (
          <label key={key} className="space-y-1 text-sm"><span>{t(label)}</span>
            <select name={key} className={field} value={filters[key]} onChange={(e) => change(key, e.target.value)}>
              <option value="">{t("donor_all_statuses")}</option>
              {options.map(([value, text]) => <option key={value} value={value}>{text}</option>)}
            </select>
          </label>
        ))}
        {[["from", "donation_submitted_from"], ["to", "donation_submitted_to"]].map(([key, label]) => (
          <label key={key} className="space-y-1 text-sm"><span>{t(label)}</span>
            <input type="date" name={key} className={field} value={filters[key]} onChange={(e) => change(key, e.target.value)} />
          </label>
        ))}
        <button type="button" className={button} onClick={() => { setFilters(empty); setPage(1); }}>{t("users_reset")}</button>
      </div>
      {invalid ? <p role="alert" className="text-status-danger">{t("donation_invalid_range")}</p> : error ? <p role="alert" className="text-status-danger">
        {error} <button className={link} onClick={() => setTick((v) => v + 1)}>{t("donor_retry")}</button>
      </p> : !result ? <p role="status" className="text-ikram-earth">{t("donor_loading")}</p> : result.data.length === 0 ?
        <p role="status" className="text-ikram-earth">{loading ? t("donor_loading") : t("no_data")}</p> :
        <div className="ikram-table-wrap" aria-busy={loading}>
          <table className="w-full text-sm" data-testid={donations ? "foods-table" : "requests-table"}>
            <thead className="ikram-table-head text-xs"><tr>{[...listColumns, "actions"].map((key) => (
              <th key={key} scope="col" className="min-w-24 p-3 text-start">{t(key)}</th>
            ))}</tr></thead>
            <tbody>{result.data.map((row) => <tr key={row.id} className="border-t border-ikram-sage/30 hover:bg-ikram-ivory/60">
              {(donations ? foodCells(row) : requestCells(row)).map((value, index) => <td key={listColumns[index]} className="p-3" dir="auto">{value ?? "—"}</td>)}
              <td className="p-3"><button type="button" className={link} onClick={() => {
                setDetailError("");
                setParams({ [donations ? "food" : "request"]: row.id });
                window.scrollTo(0, 0);
              }}>{t("users_view")}</button></td>
            </tr>)}</tbody>
          </table>
        </div>}
      {!invalid && !error && result?.last_page > 1 && (
        <nav className="flex items-center gap-3 text-sm">
          <button type="button" disabled={page === 1 || loading} className={button} onClick={() => setPage(page - 1)}>{t("donor_previous")}</button>
          <span>{page} / {result.last_page}</span>
          <button type="button" disabled={page >= result.last_page || loading} className={button} onClick={() => setPage(page + 1)}>{t("donor_next")}</button>
        </nav>
      )}
    </div>
  );
}

function Entry({ label, value }) {
  return <div><dt className="text-gray-600">{label}</dt><dd className="break-words" dir="auto">{value ?? "—"}</dd></div>;
}

function Expiration({ food }) {
  const { t, lang } = useLang();
  const minutes = Math.max(0, Math.ceil((food.seconds_until_expiry ?? 0) / 60));
  const condition = food.expiration_condition;
  const duration = new Intl.NumberFormat(lang, { style: "unit", unit: "minute", unitDisplay: "short" });
  return <div className={condition === "expired" ? "text-status-danger" : condition === "near_expiration" ? "text-status-warning" : "text-ikram-deep"}>
    <span className="font-medium">{t("expiration_" + condition)}</span>
    {minutes > 0 && <div className="text-xs">{duration.format(minutes)}</div>}
  </div>;
}
