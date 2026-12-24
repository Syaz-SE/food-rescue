import React, { useEffect, useRef, useState } from "react";
import { StatusBadge } from "./Status";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";

const panel = "space-y-4 rounded-2xl border border-gray-200 bg-white p-4 sm:p-6";
const input = "w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm";
const button = "rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium hover:border-rose-300 disabled:opacity-50";
const initialFilters = { status: "", category_id: "", submitted_from: "", submitted_to: "", sort: "newest" };

export default function AdminDonorActivity({ donorUrl, statistics, deliveredByUnit = {}, refresh }) {
  const { lang, t } = useLang();
  const number = new Intl.NumberFormat(lang, { maximumFractionDigits: 3 });
  const [filters, setFilters] = useState(initialFilters);
  const [page, setPage] = useState(1);
  const [attempt, setAttempt] = useState(0);
  const [catalog, setCatalog] = useState(null);
  const [result, setResult] = useState(null);
  const [error, setError] = useState(false);
  const [selected, setSelected] = useState(null);
  const invalidRange = filters.submitted_from && filters.submitted_to && filters.submitted_from > filters.submitted_to;

  useEffect(() => {
    if (invalidRange) return;
    const request = new AbortController();
    setResult(null);
    setError(false);
    api.get(donorUrl + "/donations", { params: { ...filters, page }, signal: request.signal })
      .then(({ data }) => {
        if (request.signal.aborted) return;
        setCatalog({ categories: data.categories, statuses: data.statuses });
        if (page > data.last_page) setPage(data.last_page);
        else setResult(data);
      })
      .catch(() => { if (!request.signal.aborted) setError(true); });
    return () => request.abort();
  }, [donorUrl, filters, page, attempt, refresh, invalidRange]);

  const change = (key, value) => {
    setFilters((current) => ({ ...current, [key]: value }));
    setPage(1);
  };
  const formatQuantity = (value) => value != null ? number.format(value) : t("donor_not_provided");
  const categoryName = (category) => category
    ? (lang === "ar" ? category.category_name_ar : category.category_name) : t("donor_not_provided");
  const headers = ["donation_id", "title", "donation_category", "donation_original_quantity", "donation_remaining_quantity",
    "donation_unit", "donation_prep_datetime", "donation_expiry_datetime", "donation_pickup_address", "status", "donor_donation_date", "actions"];

  return (
    <section id="donation-history" className="space-y-4 scroll-mt-20" aria-labelledby="donor-activity-heading">
      <h2 id="donor-activity-heading" className="text-xl font-semibold">{t("donor_activity_history")}</h2>
      <div className={panel}>
        <h3 className="font-semibold">{t("donor_donation_statistics")}</h3>
        <dl className="grid grid-cols-2 gap-3 lg:grid-cols-5">
          {[
            ["total", "donor_donations_submitted"], ["active", "donor_donations_active"],
            ["available", "stats_available"], ["reserved", "stats_reserved"], ["completed", "stats_completed"],
          ].map(([key, label]) => (
            <div key={key} className="rounded-xl border border-gray-100 bg-gray-50 p-4">
              <dt className="text-sm text-gray-600">{t(label)}</dt>
              <dd className="text-xl font-semibold tabular-nums" data-testid={"admin-donor-donation-" + (key === "total" ? "count" : key)}>
                {number.format(statistics[key])}
              </dd>
            </div>
          ))}
        </dl>
        {statistics.quantities.length > 0 && (
          <div className="overflow-x-auto">
            <table className="w-full text-sm" aria-label={t("donor_quantity_totals")}>
              <thead className="bg-gray-50 text-gray-700">
                <tr>{["donation_unit", "donation_original_quantity", "donation_remaining_quantity", "donation_received_quantity"].map((label) => (
                  <th key={label} scope="col" className="p-3 text-start">{t(label)}</th>
                ))}</tr>
              </thead>
              <tbody>
                {statistics.quantities.map((row) => (
                  <tr key={row.unit} className="border-t border-gray-100" data-testid={"donor-total-unit-" + row.unit}>
                    <th scope="row" className="p-3 text-start font-medium">{t("donation_unit_" + row.unit)}</th>
                    <td className="p-3 tabular-nums">{formatQuantity(row.original_quantity)}</td>
                    <td className="p-3 tabular-nums">{formatQuantity(row.remaining_quantity)}</td>
                    <td className="p-3 tabular-nums">{formatQuantity(deliveredByUnit?.[row.unit] ?? 0)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {statistics.unmeasured > 0 && (
          <p className="text-sm text-gray-600">{t("donor_unmeasured_donations")} <strong>{number.format(statistics.unmeasured)}</strong></p>
        )}
      </div>

      <div className={panel}>
        <h3 className="font-semibold">{t("donor_donation_history")}</h3>
        <div className="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <Filter label={t("status")}>
            <select name="status" className={input} value={filters.status} onChange={(event) => change("status", event.target.value)}>
              <option value="">{t("donor_all_statuses")}</option>
              {catalog?.statuses.map((status) => <option key={status} value={status}>{t("food_state_" + status)}</option>)}
            </select>
          </Filter>
          <Filter label={t("donation_category")}>
            <select name="category_id" className={input} value={filters.category_id} onChange={(event) => change("category_id", event.target.value)}>
              <option value="">{t("donation_all_categories")}</option>
              {catalog?.categories.map((category) => <option key={category.category_id} value={category.category_id}>{categoryName(category)}</option>)}
            </select>
          </Filter>
          <Filter label={t("donation_submitted_from")}>
            <input name="submitted_from" className={input} type="date" value={filters.submitted_from}
              onChange={(event) => change("submitted_from", event.target.value)} />
          </Filter>
          <Filter label={t("donation_submitted_to")}>
            <input name="submitted_to" className={input} type="date" value={filters.submitted_to}
              onChange={(event) => change("submitted_to", event.target.value)} />
          </Filter>
          <Filter label={t("donation_sort")}>
            <select name="sort" className={input} value={filters.sort} onChange={(event) => change("sort", event.target.value)}>
              <option value="newest">{t("donation_newest")}</option>
              <option value="oldest">{t("donation_oldest")}</option>
            </select>
          </Filter>
          <button type="button" className={button} onClick={() => { setFilters(initialFilters); setPage(1); }}>{t("users_reset")}</button>
        </div>

        {invalidRange ? <p role="alert" className="text-sm text-rose-700">{t("donation_invalid_range")}</p> :
          error ? <p role="alert" className="text-sm text-rose-700">{t("donor_load_failed")} <button type="button" className="underline"
            onClick={() => setAttempt((current) => current + 1)}>{t("donor_retry")}</button></p> :
          !result ? <p role="status" className="text-sm text-gray-600">{t("donor_loading")}</p> :
          result.data.length === 0 ? <p role="status" className="text-sm text-gray-600">{t("no_data")}</p> : (
            <div className="overflow-x-auto rounded-xl border border-gray-100">
              <table className="w-full text-sm" data-testid="donor-history-table">
                <thead className="bg-gray-50 text-gray-700">
                  <tr>{headers.map((key) => <th key={key} scope="col" className="whitespace-nowrap p-3 text-start">{t(key)}</th>)}</tr>
                </thead>
                <tbody>
                  {result.data.map((food) => (
                    <tr key={food.id} className="border-t border-gray-100" data-testid={"admin-donor-food-" + food.id}>
                      <td className="p-3 tabular-nums">{food.id}</td>
                      <th scope="row" className="min-w-32 p-3 text-start font-medium" dir="auto">{food.title}</th>
                      <td className="min-w-32 p-3">{categoryName(food.category)}</td>
                      <td className="min-w-28 p-3" dir="auto">{food.original_quantity != null ? formatQuantity(food.original_quantity) : food.quantity}</td>
                      <td className="p-3">{formatQuantity(food.remaining_quantity)}</td>
                      <td className="p-3">{food.unit ? t("donation_unit_" + food.unit) : t("donor_not_provided")}</td>
                      <td className="whitespace-nowrap p-3">{donationDate(food.prep_datetime, lang, t)}</td>
                      <td className="whitespace-nowrap p-3">{donationDate(food.expiry_datetime, lang, t)}</td>
                      <td className="min-w-36 p-3" dir="auto">{food.location}</td>
                      <td className="p-3"><StatusBadge status={food.status} /></td>
                      <td className="whitespace-nowrap p-3">{donationDate(food.created_at, lang, t)}</td>
                      <td className="p-3"><button type="button" className="whitespace-nowrap font-medium text-rose-700 underline"
                        onClick={() => setSelected(food)}>{t("users_view")}</button></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        {!invalidRange && result?.last_page > 1 && (
          <nav aria-label={t("donor_donation_history")} className="flex items-center gap-3 text-sm">
            <button type="button" className={button} disabled={page <= 1} onClick={() => setPage(page - 1)}>{t("donor_previous")}</button>
            <span>{page} / {result.last_page}</span>
            <button type="button" className={button} disabled={page >= result.last_page} onClick={() => setPage(page + 1)}>{t("donor_next")}</button>
          </nav>
        )}
      </div>
      {selected && <DonationDetails food={selected} category={categoryName(selected.category)} onClose={() => setSelected(null)} />}
    </section>
  );
}

function Filter({ children, label }) {
  return <label className="space-y-1 text-sm font-medium"><span>{label}</span>{children}</label>;
}

function DonationDetails({ food, category, onClose }) {
  const { lang, t } = useLang();
  const dialog = useRef(null);
  useEffect(() => {
    const element = dialog.current;
    element.showModal();
    return () => element.close();
  }, []);
  const number = new Intl.NumberFormat(lang, { maximumFractionDigits: 3 });
  return (
    <dialog ref={dialog} aria-labelledby="donation-detail-title" onCancel={onClose}
      className="max-h-[90dvh] w-[calc(100%-2rem)] max-w-lg space-y-4 overflow-auto rounded-2xl p-6 backdrop:bg-black/40">
      <h3 id="donation-detail-title" className="break-words text-lg font-semibold" dir="auto">{food.title}</h3>
      <StatusBadge status={food.status} />
      <p className="break-words whitespace-pre-wrap text-sm text-gray-700" dir="auto">{food.description}</p>
      <dl className="grid gap-3 text-sm sm:grid-cols-2">
        {[
          ["donation_id", food.id],
          ["donation_category", category],
          ["donation_original_quantity", food.original_quantity == null ? food.quantity : number.format(food.original_quantity)],
          ["donation_remaining_quantity", food.remaining_quantity == null ? null : number.format(food.remaining_quantity)],
          ["donation_unit", food.unit ? t("donation_unit_" + food.unit) : null],
          ["donation_prep_datetime", donationDate(food.prep_datetime, lang, t)],
          ["donation_expiry_datetime", donationDate(food.expiry_datetime, lang, t)],
          ["donation_pickup_address", food.location],
          ["donation_storage_temp", food.storage_temp],
          ["donor_donation_date", donationDate(food.created_at, lang, t)],
        ].map(([key, value]) => (
          <div key={key}><dt className="text-gray-500">{t(key)}</dt><dd className="break-words" dir="auto">{value ?? t("donor_not_provided")}</dd></div>
        ))}
      </dl>
      <button type="button" className={button} onClick={onClose}>{t("cancel")}</button>
    </dialog>
  );
}

function donationDate(value, lang, t) {
  return value ? new Date(value).toLocaleString(lang, { timeZone: "UTC", timeZoneName: "short" }) : t("donor_not_provided");
}
