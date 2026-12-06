import React, { useEffect, useRef, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { DonorRegistrationDetails, DonorStatus } from "../components/DonorRegistrationDetails";
import { StatusBadge } from "../components/Status";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";

const endpoint = "/admin/donors";
const panel = "space-y-4 rounded-2xl border border-gray-200 bg-white p-4 sm:p-6";
const outline = "rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium hover:border-rose-300 disabled:opacity-60";
const primary = "rounded-xl bg-rose-500 px-4 py-2 text-sm font-medium text-white hover:bg-rose-600 disabled:opacity-60";

export function AdminDonorList() {
  const { lang, t } = useLang();
  const [review, setReview] = useState("");
  const [account, setAccount] = useState("");
  const [page, setPage] = useState(1);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    const request = new AbortController();
    setResult(null);
    setFailed(false);
    api.get(endpoint, {
      params: { review_status: review || undefined, account_status: account || undefined, page },
      signal: request.signal,
    }).then(({ data }) => {
      if (!request.signal.aborted) setResult(data);
    }).catch(() => {
      if (!request.signal.aborted) setFailed(true);
    });
    return () => request.abort();
  }, [review, account, page, attempt]);

  return (
    <DashboardLayout role="admin">
      <h1 className="mb-5 text-3xl font-bold text-gray-900">{t("admin_donors")}</h1>
      <div className={panel}>
        <div className="flex flex-wrap gap-4">
          <label className="space-y-1 text-sm font-medium">
            <span className="block">{t("donor_review_status")}</span>
            <select value={review} className={outline} onChange={(event) => { setReview(event.target.value); setPage(1); }}>
              <option value="">{t("donor_all_statuses")}</option>
              {["pending", "approved", "rejected", "incomplete"].map((status) => <option value={status} key={status}>{t(`donor_status_${status}`)}</option>)}
            </select>
          </label>
          <label className="space-y-1 text-sm font-medium">
            <span className="block">{t("donor_account_status")}</span>
            <select value={account} className={outline} onChange={(event) => { setAccount(event.target.value); setPage(1); }}>
              <option value="">{t("donor_all_statuses")}</option>
              <option value="active">{t("donor_active")}</option>
              <option value="inactive">{t("donor_inactive")}</option>
            </select>
          </label>
        </div>
        {!result && <LoadingDonors failed={failed} retry={() => setAttempt((count) => count + 1)} />}
        {result?.data.length === 0 && <p className="text-gray-600">{t("no_data")}</p>}
        {result?.data.length > 0 && (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-gray-50 text-gray-700">
                <tr>
                  {["donor_organization_name", "donor_business_activity", "donor_responsible_person", "donor_responsible_phone", "status", "donor_account_created"].map((heading) => <th key={heading} scope="col" className="p-3 text-start">{t(heading)}</th>)}
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {result.data.map((donor) => (
                  <tr key={donor.id}>
                    <td className="p-3 font-medium"><Link to={`${endpoint}/${donor.id}`} className="text-rose-700 underline">{donor.organization_name || donor.account_name}</Link></td>
                    <td className="p-3">{donor.business_activity ? t(`donor_activity_${donor.business_activity}`) : t("donor_not_provided")}</td>
                    <td className="p-3">{donor.responsible_name ?? t("donor_not_provided")}</td>
                    <td className="p-3 whitespace-nowrap" dir="ltr">{donor.phone ?? t("donor_not_provided")}</td>
                    <td className="p-3"><DonorStatus registration={donor.registration} feedback={false} /></td>
                    <td className="p-3 whitespace-nowrap">{formatDate(donor.created_at, lang, t)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {result?.last_page > 1 && (
          <div className="flex items-center gap-3 text-sm">
            <button type="button" disabled={page === 1} className={outline} onClick={() => setPage(page - 1)}>{t("donor_previous")}</button>
            <span>{page} / {result.last_page}</span>
            <button type="button" disabled={page === result.last_page} className={outline} onClick={() => setPage(page + 1)}>{t("donor_next")}</button>
          </div>
        )}
      </div>
    </DashboardLayout>
  );
}

export function AdminDonorDetails() {
  const { id } = useParams();
  return <DonorDetails key={id} endpointForDonor={`${endpoint}/${id}`} />;
}

function DonorDetails({ endpointForDonor }) {
  const { lang, t } = useLang();
  const [donor, setDonor] = useState(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const [action, setAction] = useState(null);
  const refresh = () => setAttempt((current) => current + 1);

  useEffect(() => {
    const request = new AbortController();
    setFailed(false);
    api.get(endpointForDonor, { signal: request.signal }).then(({ data }) => {
      if (!request.signal.aborted) setDonor(data);
    }).catch(() => {
      if (!request.signal.aborted) {
        setDonor(null);
        setFailed(true);
      }
    });
    return () => request.abort();
  }, [endpointForDonor, attempt]);

  const actions = getActions(donor);

  return (
    <DashboardLayout role="admin">
      <div className="space-y-5">
        <Link to={endpoint} className="text-sm font-medium text-rose-700 underline">{t("admin_donors")}</Link>
        {!donor && <LoadingDonors failed={failed} retry={refresh} />}
        {donor && (
          <>
            <h1 className="break-words text-3xl font-bold text-gray-900">{donor.organization_name || donor.account_name}</h1>
            <section className={panel}>
              <h2 className="text-lg font-semibold">{t("account_details")}</h2>
              <DonorStatus registration={donor.registration} />
              <dl className="grid gap-3 text-sm sm:grid-cols-2">
                <div><dt className="text-gray-500">{t("donor_account_created")}</dt><dd>{formatDate(donor.created_at, lang, t)}</dd></div>
                <div><dt className="text-gray-500">{t("donor_information_updated")}</dt><dd>{formatDate(donor.information_updated_at, lang, t)}</dd></div>
              </dl>
              {actions.length > 0 && (
                <div className="space-y-2">
                  <h3 className="font-medium">{t("donor_admin_actions")}</h3>
                  <div className="flex flex-wrap gap-2">
                    {actions.map((operation) => <button key={operation} type="button" className={operation === "approve" || operation === "activate" ? primary : outline} onClick={() => setAction(operation)}>{t(`donor_action_${operation}`)}</button>)}
                  </div>
                </div>
              )}
            </section>
            <section className={panel} aria-label={t("donor_organization_title")}>
              {donor.organization ? (
                <DonorRegistrationDetails key={donor.registration.version} organization={donor.organization}
                  endpoint={endpointForDonor} version={donor.registration.version} />
              ) : <p>{t("donor_incomplete_notice")}</p>}
            </section>
            <section className={panel}>
              <h2 className="text-lg font-semibold">{t("donor_donation_statistics")}</h2>
              <p className="text-gray-700">{t("stats_total")} <strong data-testid="admin-donor-donation-count">{donor.donation_count}</strong></p>
              <a href="#donation-history" className="text-sm font-medium text-rose-700 underline">{t("donor_donation_history")}</a>
            </section>
            <section id="donation-history" className={`${panel} scroll-mt-20`}>
              <h2 className="text-lg font-semibold">{t("donor_donation_history")}</h2>
              {donor.donations.length === 0 ? <p className="text-gray-600">{t("no_data")}</p> : (
                <ul className="divide-y divide-gray-200">
                  {donor.donations.map((food) => (
                    <li key={food.id} className="space-y-2 py-3" data-testid={`admin-donor-food-${food.id}`}>
                      <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="font-semibold">#{food.id} {food.title}</h3><StatusBadge status={food.status} /></div>
                      <p className="break-words text-sm text-gray-700">{food.description}</p>
                      <p className="text-sm text-gray-600">{t("quantity")} {food.quantity} · {t("donor_donation_date")} {formatDate(food.created_at, lang, t)}</p>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </>
        )}
      </div>
      {action && donor && (
        <ReviewDialog action={action} version={donor.registration.version} endpointForDonor={endpointForDonor}
          onCancel={() => setAction(null)} onChanged={(registration) => {
            setAction(null);
            if (registration) setDonor((current) => ({ ...current, registration }));
            refresh();
          }} />
      )}
    </DashboardLayout>
  );
}

function getActions(donor) {
  if (!donor?.organization || donor.is_deleted) return [];
  if (donor.registration.review_status === "pending") return ["approve", "reject"];
  if (donor.registration.review_status === "approved") return [donor.registration.is_active ? "deactivate" : "activate"];
  return [];
}

function ReviewDialog({ action, version, endpointForDonor, onCancel, onChanged }) {
  const { t } = useLang();
  const dialog = useRef(null);
  const pending = useRef(null);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const requiresReason = action === "reject" || action === "deactivate";
  const isReview = action === "approve" || action === "reject";

  useEffect(() => {
    const element = dialog.current;
    element.showModal();
    return () => {
      element.close();
      pending.current?.abort();
    };
  }, []);

  const confirm = async (event) => {
    event.preventDefault();
    if (pending.current) return;
    if (requiresReason && !reason.trim()) {
      setError("donor_reason_required");
      return;
    }

    const request = new AbortController();
    pending.current = request;
    setBusy(true);
    setError(null);
    try {
      const payload = isReview ? { decision: action } : { active: action === "activate" };
      const { data } = await api.patch(`${endpointForDonor}/${isReview ? "review" : "activation"}`, {
        ...payload, version, reason: reason.trim() || null,
      }, { signal: request.signal });
      toast.success(t("donor_action_success"));
      onChanged(data.registration);
    } catch (failure) {
      if (request.signal.aborted) return;
      if (failure.response?.status === 409) {
        toast.error(t("donor_stale"));
        onChanged();
      } else {
        const fieldErrors = failure.response?.data?.errors;
        setError(fieldErrors?.address || fieldErrors?.documents ? "donor_approval_requires_details" : "donor_action_failed");
      }
    } finally {
      pending.current = null;
      if (!request.signal.aborted) setBusy(false);
    }
  };

  return (
    <dialog ref={dialog} aria-labelledby="donor-review-dialog-title" className="w-[min(92vw,32rem)] rounded-2xl p-6 backdrop:bg-black/40" onCancel={(event) => { event.preventDefault(); if (!busy) onCancel(); }}>
      <form onSubmit={confirm} className="space-y-4">
        <h2 id="donor-review-dialog-title" className="text-lg font-semibold">{t(`donor_confirm_${action}`)}</h2>
        {requiresReason && (
          <label className="block space-y-1 text-sm">
            <span className="font-medium">{t("donor_reason")}</span>
            <textarea value={reason} disabled={busy} onChange={(event) => setReason(event.target.value)} required maxLength={1000} rows={4} className="block w-full rounded-xl border border-gray-200 p-3" />
          </label>
        )}
        {error && <p role="alert" className="text-sm text-rose-700">{t(error)}</p>}
        <div className="flex gap-2">
          <button type="submit" disabled={busy} className={primary}>{t("confirm")}</button>
          <button type="button" disabled={busy} onClick={onCancel} className={outline}>{t("cancel")}</button>
        </div>
      </form>
    </dialog>
  );
}

function LoadingDonors({ failed, retry }) {
  const { t } = useLang();
  return failed
    ? <p role="alert" className="text-rose-700">{t("donor_load_failed")} <button type="button" onClick={retry} className="underline">{t("donor_retry")}</button></p>
    : <p role="status" className="text-gray-600">{t("donor_loading")}</p>;
}

function formatDate(value, language, t) {
  return value ? new Date(value).toLocaleString(language) : t("donor_not_provided");
}
