import React, { useEffect, useRef, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { DonorRegistrationDetails, DonorStatus } from "../components/DonorRegistrationDetails";
import AdminDonorActivity from "../components/AdminDonorActivity";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";

const endpoint = "/admin/donors";
const panel = "ikram-card space-y-4 p-4 sm:p-6";
const outline = "ikram-btn-secondary px-4 py-2 text-sm";
const primary = "ikram-btn-primary px-4 py-2 text-sm";
const donorTypes = ["restaurant", "bakery", "food_store", "other"];

export function AdminDonorList() {
  const { lang, t } = useLang();
  const [review, setReview] = useState("");
  const [account, setAccount] = useState("");
  const [search, setSearch] = useState("");
  const [type, setType] = useState("");
  const [page, setPage] = useState(1);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState(null);
  const [failed, setFailed] = useState(false);
  const [target, setTarget] = useState(null);

  useEffect(() => {
    const request = new AbortController();
    setResult(null);
    setFailed(false);
    const timer = window.setTimeout(() => {
      api.get(endpoint, {
        params: { search, donor_type: type, review_status: review, account_status: account, page },
        signal: request.signal,
      }).then(({ data }) => {
        if (request.signal.aborted) return;
        if (page > data.last_page) setPage(data.last_page);
        else setResult(data);
      }).catch(() => {
        if (!request.signal.aborted) setFailed(true);
      });
    }, 200);
    return () => { request.abort(); window.clearTimeout(timer); };
  }, [search, type, review, account, page, attempt]);

  return (
    <DashboardLayout role="admin">
      <h1 className="mb-5 text-2xl sm:text-3xl font-bold font-heading text-ikram-deep">{t("admin_donors")}</h1>
      <div className={panel}>
        <div className="flex flex-wrap items-end gap-4">
          <label className="space-y-1 text-sm font-medium">
            <span className="block">{t("users_search")}</span>
            <input type="search" value={search} maxLength={255} placeholder={t("donor_search_activity")}
              className={outline + " w-full"} onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
          </label>
          <label className="space-y-1 text-sm font-medium">
            <span className="block">{t("donor_business_activity")}</span>
            <select name="donor_type" value={type} className={outline} onChange={(event) => { setType(event.target.value); setPage(1); }}>
              <option value="">{t("donor_all_types")}</option>
              {donorTypes.map((value) => <option key={value} value={value}>{t("donor_activity_" + value)}</option>)}
            </select>
          </label>
          <label className="space-y-1 text-sm font-medium">
            <span className="block">{t("donor_review_status")}</span>
            <select name="review_status" value={review} className={outline} onChange={(event) => { setReview(event.target.value); setPage(1); }}>
              <option value="">{t("donor_all_statuses")}</option>
              {["pending", "approved", "rejected", "incomplete"].map((status) => <option value={status} key={status}>{t(`donor_status_${status}`)}</option>)}
            </select>
          </label>
          <label className="space-y-1 text-sm font-medium">
            <span className="block">{t("donor_account_status")}</span>
            <select name="account_status" value={account} className={outline} onChange={(event) => { setAccount(event.target.value); setPage(1); }}>
              <option value="">{t("donor_all_statuses")}</option>
              <option value="active">{t("donor_active")}</option>
              <option value="inactive">{t("donor_inactive")}</option>
            </select>
          </label>
          <button type="button" className={outline} onClick={() => { setSearch(""); setType(""); setReview(""); setAccount(""); setPage(1); }}>
            {t("users_reset")}
          </button>
        </div>
        {!result && <LoadingDonors failed={failed} retry={() => setAttempt((count) => count + 1)} />}
        {result?.data.length === 0 && <p className="text-gray-600">{t("no_data")}</p>}
        {result?.data.length > 0 && (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="ikram-table-head text-xs">
                <tr>
                  {["donor_organization_name", "donor_business_activity", "donor_responsible_person", "donor_responsible_phone", "donor_organization_address", "status", "donor_account_created", "donor_information_updated", "actions"].map((heading) => <th key={heading} scope="col" className="p-3 text-start">{t(heading)}</th>)}
                </tr>
              </thead>
              <tbody className="divide-y divide-ikram-sage/30">
                {result.data.map((donor) => {
                  const action = getActivationAction(donor);
                  return (
                  <tr key={donor.id} className="hover:bg-ikram-ivory/60">
                    <td className="p-3 font-medium"><Link to={`${endpoint}/${donor.id}`} className="ikram-link underline">{donor.organization_name || donor.account_name}</Link></td>
                    <td className="p-3">{donor.business_activity ? t(`donor_activity_${donor.business_activity}`) : t("donor_not_provided")}</td>
                    <td className="p-3">{donor.responsible_name ?? t("donor_not_provided")}</td>
                    <td className="p-3 whitespace-nowrap" dir="ltr">{donor.phone ?? t("donor_not_provided")}</td>
                    <td className="min-w-32 p-3" dir="auto">{donor.address ?? t("donor_not_provided")}</td>
                    <td className="p-3"><DonorStatus registration={donor.registration} feedback={false} /></td>
                    <td className="p-3 whitespace-nowrap">{formatDate(donor.created_at, lang, t)}</td>
                    <td className="p-3 whitespace-nowrap">{formatDate(donor.information_updated_at, lang, t)}</td>
                    <td className="p-3">
                      {action ? <button type="button" className={outline + " whitespace-nowrap"} onClick={() => setTarget({ donor, action })}>
                        {t("donor_action_" + action)}
                      </button> : !donor.is_deleted && <span className="text-xs text-gray-600">{t("donor_activation_requires_approval")}</span>}
                    </td>
                  </tr>
                  );
                })}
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
      {target && <ReviewDialog action={target.action} version={target.donor.registration.version}
        endpointForDonor={endpoint + "/" + target.donor.id} donorName={target.donor.organization_name || target.donor.account_name}
        onCancel={() => setTarget(null)} onChanged={() => { setTarget(null); setAttempt((count) => count + 1); }} />}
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
    api.get(endpointForDonor, { params: { include_donations: 0 }, signal: request.signal }).then(({ data }) => {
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
        <Link to={endpoint} className="ikram-link text-sm underline">{t("admin_donors")}</Link>
        {!donor && <LoadingDonors failed={failed} retry={refresh} />}
        {donor && (
          <>
            <h1 className="break-words text-2xl sm:text-3xl font-bold font-heading text-ikram-deep">{donor.organization_name || donor.account_name}</h1>
            <section className={panel}>
              <h2 className="text-lg font-semibold">{t("donor_account_information")}</h2>
              <DonorStatus registration={donor.registration} />
              <dl className="grid gap-3 text-sm sm:grid-cols-2">
                {[
                  ["donor_organization_name", donor.organization?.organization_name],
                  ["donor_business_activity", donor.business_activity ? t("donor_activity_" + donor.business_activity) : null],
                  ["donor_registration_number", donor.organization?.registration_number],
                  ["donor_responsible_person", donor.responsible_name],
                  ["donor_responsible_phone", donor.phone],
                  ["email", donor.organization?.responsible_email ?? donor.account_email],
                  ["donor_organization_address", donor.address],
                  ["donor_account_created", formatDate(donor.created_at, lang, t)],
                  ["donor_account_updated", formatDate(donor.account_updated_at, lang, t)],
                  ["donor_information_updated", formatDate(donor.information_updated_at, lang, t)],
                ].map(([label, value]) => (
                  <div key={label}><dt className="text-ikram-earth">{t(label)}</dt><dd className="break-words text-ikram-deep" dir="auto">{value ?? t("donor_not_provided")}</dd></div>
                ))}
              </dl>
              {actions.length > 0 && (
                <div className="space-y-2">
                  <h3 className="font-semibold text-ikram-deep">{t("donor_admin_actions")}</h3>
                  <div className="flex flex-wrap gap-2">
                    {actions.map((operation) => <button key={operation} type="button" className={operation === "approve" || operation === "activate" ? primary : outline} onClick={() => setAction(operation)}>{t(`donor_action_${operation}`)}</button>)}
                  </div>
                </div>
              )}
              {!getActivationAction(donor) && !donor.is_deleted &&
                <p className="text-sm text-ikram-earth">{t("donor_activation_requires_approval")}</p>}
            </section>
            <section className={panel} aria-label={t("donor_organization_title")}>
              <h2 className="text-lg font-bold font-heading text-ikram-deep">{t("donor_organization_title")}</h2>
              {donor.organization ? (
                <DonorRegistrationDetails key={donor.registration.version} organization={donor.organization}
                  endpoint={endpointForDonor} version={donor.registration.version} showAccountFields={false} />
              ) : <p className="text-ikram-earth">{t("donor_incomplete_notice")}</p>}
            </section>
            <AdminDonorActivity donorUrl={endpointForDonor} statistics={donor.donation_statistics} deliveredByUnit={donor.delivered_by_unit} refresh={attempt} />
          </>
        )}
      </div>
      {action && donor && (
        <ReviewDialog action={action} version={donor.registration.version} endpointForDonor={endpointForDonor}
          donorName={donor.organization_name || donor.account_name}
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
  const activation = getActivationAction(donor);
  return activation ? [activation] : [];
}

function getActivationAction(donor) {
  if (donor.is_deleted || donor.registration.review_status !== "approved") return null;
  return donor.registration.is_active ? "deactivate" : "activate";
}

function ReviewDialog({ action, version, endpointForDonor, donorName, onCancel, onChanged }) {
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
    <dialog ref={dialog} aria-labelledby="donor-review-dialog-title" className="w-[min(92vw,32rem)] rounded-brand-lg bg-ikram-surface border border-ikram-sage/55 p-6 backdrop:bg-ikram-deep/45" onCancel={(event) => { event.preventDefault(); if (!busy) onCancel(); }}>
      <form onSubmit={confirm} className="space-y-4">
        <h2 id="donor-review-dialog-title" className="text-lg font-bold font-heading text-ikram-deep">{t(`donor_confirm_${action}`)}</h2>
        <p className="text-sm font-medium text-ikram-deep" dir="auto">{donorName}</p>
        {action === "deactivate" && <p className="text-sm text-ikram-earth">{t("donor_deactivation_effect")}</p>}
        {requiresReason && (
          <label className="block space-y-1 text-sm">
            <span className="font-medium text-ikram-deep">{t("donor_reason")}</span>
            <textarea value={reason} disabled={busy} onChange={(event) => setReason(event.target.value)} required maxLength={1000} rows={4} className="ikram-input p-3 text-sm" />
          </label>
        )}
        {error && <p role="alert" className="text-sm text-status-danger">{t(error)}</p>}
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
    ? <p role="alert" className="text-status-danger">{t("donor_load_failed")} <button type="button" onClick={retry} className="underline">{t("donor_retry")}</button></p>
    : <p role="status" className="text-ikram-earth">{t("donor_loading")}</p>;
}

function formatDate(value, language, t) {
  return value ? new Date(value).toLocaleString(language) : t("donor_not_provided");
}
