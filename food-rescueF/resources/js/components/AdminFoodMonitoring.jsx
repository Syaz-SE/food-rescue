import React, { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { StatusBadge } from "./Status";

const empty = { search: "", category_id: "", status: "", expiration: "", beneficiary_type: "", from: "", to: "" };
const field = "w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm";
const button = "rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium hover:bg-gray-50 disabled:opacity-50";
const link = "font-medium text-rose-700 underline";
const panel = "rounded-2xl border border-gray-100 bg-white p-4 shadow-sm sm:p-5";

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
    "donation_id", "title", "donation_category", "restaurant", "donation_original_quantity", "donation_reserved_quantity",
    "donation_received_quantity", "donation_remaining_quantity", "donation_unit", "donation_prep_datetime", "donation_expiry_datetime",
    "expiration_condition", "status", "donor_donation_date", "donation_pickup_address",
  ] : [
    "benefit_request_id", "beneficiary_name", "users_beneficiary_type", "title", "donation_category",
    "requested_meals", "donor_donation_date", "status", "request_type", "rejection_reason",
  ];

  const foodCells = (food) => [
    food.id, food.title, category(food.category), food.donor_name, food.original_quantity ?? food.quantity,
    food.reserved_quantity, food.received_quantity, food.remaining_quantity, unit(food.unit), date(food.prep_datetime),
    date(food.expiry_datetime), <Expiration food={food} />, <StatusBadge donation status={food.status} />, date(food.created_at), food.location,
  ];
  const requestCells = (row) => [
    row.id, row.beneficiary_organization || row.beneficiary_name, t("beneficiary_type_" + row.beneficiary_type),
    "#" + row.food_id + " · " + row.food_title, category(row.category), row.requested_meals, date(row.created_at),
    <StatusBadge status={row.status} />, t(row.type), row.rejection_reason,
  ];
  const formOptions = [
    ["category_id", "donation_category", (result?.categories ?? []).map((row) => [row.category_id, category(row)])],
    ["status", "status", (result?.statuses ?? []).map((value) => [value, statusText(value)])],
    donations
      ? ["expiration", "expiration_condition", (result?.expiration_conditions ?? []).map((value) => [value, t("expiration_" + value)])]
      : ["beneficiary_type", "users_beneficiary_type", (result?.beneficiary_types ?? []).map((value) => [value, t("beneficiary_type_" + value)])],
  ];
  const detailOpen = detail && String(detail.id) === selected;
  return (
    <div className="space-y-5">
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
                {donations ? <Entry label={t("description")} value={detail.description} /> : <>
                  <Entry label={t("quantity")} value={detail.requested_quantity && detail.requested_quantity + " " + unit(detail.unit)} />
                  <Entry label={t("donation_received_quantity")} value={detail.received_quantity} />
                  <Entry label={t("delivery_address")} value={detail.delivery_address} />
                  <Entry label={t("notes")} value={detail.notes} />
                  <Entry label={t("volunteer")} value={detail.volunteer_name} />
                  <Entry label={t("deliveries")} value={detail.delivery_id && <span>#{detail.delivery_id} · <StatusBadge status={detail.delivery_status} /> · {date(detail.delivery_updated_at)}</span>} />
                  <Entry label={t("restaurant")} value={detail.donation.donor_name} />
                  <Entry label={t("donation_pickup_address")} value={detail.donation.location} />
                  <Link className={link} to={"/admin/foods?food=" + detail.food_id}>{t("admin_foods")} · #{detail.food_id}</Link>
                </>}
              </dl>
              {donations && detail.expiration_changes.length > 0 && <div className="space-y-2 border-t border-gray-100 pt-3 text-sm">
                <h3 className="font-medium">{t("expiration_history")}</h3>
                {detail.expiration_changes.map((change) => <p key={change.id}>{date(change.previous_expiry)} → {date(change.new_expiry)} · {date(change.created_at)}</p>)}
              </div>}
              {!donations && detail.status_history?.length > 0 && (
                <div className="space-y-2 border-t border-gray-100 pt-3 text-sm" data-testid="request-audit-history">
                  <h3 className="font-medium text-gray-900">{t("request_audit_history")}</h3>
                  <ul className="space-y-1.5">
                    {detail.status_history.map((item) => (
                      <li key={item.id} className="rounded-xl bg-gray-50 px-3 py-2 text-xs text-gray-700 flex flex-wrap items-center justify-between gap-2">
                        <div>
                          <span className="font-semibold text-gray-900">{item.event_type}</span>
                          <span className="mx-1.5 text-gray-400">·</span>
                          <span>{item.from_status ? `${item.from_status} → ` : ""}{item.to_status}</span>
                          <span className="mx-1.5 text-gray-400">·</span>
                          <span className="text-gray-600">{item.actor_name || item.actor_role}</span>
                          {item.notes && <p className="text-gray-500 mt-0.5">{item.notes}</p>}
                        </div>
                        <span className="text-gray-400 tabular-nums">{date(item.created_at)}</span>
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
      {invalid ? <p role="alert">{t("donation_invalid_range")}</p> : error ? <p role="alert" className="text-rose-700">
        {error} <button className={link} onClick={() => setTick((v) => v + 1)}>{t("donor_retry")}</button>
      </p> : !result ? <p role="status">{t("donor_loading")}</p> : result.data.length === 0 ?
        <p role="status">{loading ? t("donor_loading") : t("no_data")}</p> :
        <div className="overflow-x-auto rounded-xl border border-gray-100 bg-white" aria-busy={loading}>
          <table className="w-full text-sm" data-testid={donations ? "foods-table" : "requests-table"}>
            <thead className="bg-gray-50 text-gray-700"><tr>{[...listColumns, "actions"].map((key) => (
              <th key={key} scope="col" className="min-w-24 p-3 text-start">{t(key)}</th>
            ))}</tr></thead>
            <tbody>{result.data.map((row) => <tr key={row.id} className="border-t border-gray-100">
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
  return <div className={condition === "expired" ? "text-rose-700" : condition === "near_expiration" ? "text-amber-800" : "text-gray-700"}>
    <span className="font-medium">{t("expiration_" + condition)}</span>
    {minutes > 0 && <div className="text-xs">{duration.format(minutes)}</div>}
  </div>;
}
