import React, { useEffect, useRef, useState } from "react";
import { toast } from "sonner";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";

export const donorOrganizationUrl = "/donor/organization";
export const donorRegistrationPath = "/restaurant/registration";
const documentNames = ["registration_document", "identity_front", "identity_back"];
const extensions = { "application/pdf": "pdf", "image/jpeg": "jpg", "image/png": "png" };

export function DonorStatus({ registration, feedback = true }) {
  const { t } = useLang();
  const { review_status: status, is_active: active, reason } = registration;

  return (
    <div className="space-y-2" data-testid="donor-status" data-review-status={status} data-active={active}>
      <div className="flex flex-wrap gap-2 text-sm">
        <span className="rounded-full bg-gray-100 px-3 py-1 text-gray-800">
          {t("donor_review_status")} · {t(`donor_status_${status}`)}
        </span>
        <span className={`rounded-full px-3 py-1 ${active ? "bg-emerald-50 text-emerald-800" : "bg-amber-50 text-amber-900"}`}>
          {t("donor_account_status")} · {t(active ? "donor_active" : "donor_inactive")}
        </span>
      </div>
      {feedback && reason && <p className="whitespace-pre-wrap break-words text-sm text-gray-800"><strong>{t("donor_feedback")} </strong>{reason}</p>}
    </div>
  );
}

export function DonorRegistrationDetails({ organization, endpoint, version, showAccountFields = true }) {
  const { t } = useLang();
  const groups = [
    ["donor_organization_details", showAccountFields
      ? ["organization_name", "business_activity", "registration_number", "organization_address", "pickup_notes"] : ["pickup_notes"]],
    ["donor_responsible_person", showAccountFields ? ["responsible_name", "national_id", "responsible_phone", "responsible_email"] : ["national_id"]],
  ];
  if (organization.latitude != null || organization.longitude != null) {
    groups.splice(1, 0, ["donor_location", ["latitude", "longitude"]]);
  }

  return (
    <div className="space-y-6">
      {groups.map(([heading, fields]) => (
        <section key={heading}>
          <h3 className="mb-2 font-semibold text-gray-900">{t(heading)}</h3>
          <dl className="grid gap-3 text-sm sm:grid-cols-2">
            {fields.map((field) => (
              <div className="min-w-0" key={field}>
                <dt className="text-gray-500">{t(`donor_${field}`)}</dt>
                <dd className="break-words text-gray-900" dir="auto">
                  {field === "business_activity" && organization[field] ? t(`donor_activity_${organization[field]}`) : (organization[field] ?? t("donor_not_provided"))}
                </dd>
              </div>
            ))}
          </dl>
        </section>
      ))}
      <section>
        <h3 className="mb-2 font-semibold text-gray-900">{t("donor_documents")}</h3>
        <div className="grid gap-3 sm:grid-cols-2">
          {documentNames.map((name) => (
            <div key={name} className="min-w-0 space-y-2 rounded-xl border border-gray-200 p-3 text-sm">
              <p className="font-medium text-gray-900">{t(`donor_${name}`)}</p>
              {organization.documents[name]
                ? <DonorDocument endpoint={endpoint} name={name} version={version} />
                : <p className="text-gray-500">{t("donor_not_provided")}</p>}
            </div>
          ))}
        </div>
      </section>
    </div>
  );
}

export function DonorDocument({ endpoint = donorOrganizationUrl, name, version, allowPreview = true }) {
  const { t } = useLang();
  const label = t(`donor_${name}`);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState(null);
  const request = useRef(null);

  useEffect(() => () => request.current?.abort(), []);
  useEffect(() => () => {
    if (preview) URL.revokeObjectURL(preview.url);
  }, [preview]);

  const fetchDocument = async (showPreview) => {
    const controller = new AbortController();
    request.current = controller;
    setBusy(true);
    try {
      const { data } = await api.get(`${endpoint}/documents/${name}`, {
        params: { version }, responseType: "blob", signal: controller.signal,
      });
      const extension = extensions[data.type];
      if (!extension) throw new Error("Unsupported document response");
      const url = URL.createObjectURL(data);
      if (showPreview) {
        setPreview({ url, extension });
      } else {
        const link = document.createElement("a");
        link.href = url;
        link.download = `${name}.${extension}`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      }
    } catch (error) {
      if (!controller.signal.aborted) toast.error(t(error.response?.status === 409 ? "donor_stale" : "donor_download_failed"));
    } finally {
      if (!controller.signal.aborted) setBusy(false);
    }
  };

  return (
    <div className="space-y-2" aria-busy={busy}>
      <div className="flex flex-wrap items-center gap-3 text-sm">
        {allowPreview && (
          <button type="button" disabled={busy} aria-label={`${t("donor_preview")} ${label}`} className="text-rose-700 underline" onClick={() => preview ? setPreview(null) : fetchDocument(true)}>
            {t(preview ? "donor_close_preview" : "donor_preview")}
          </button>
        )}
        <button type="button" disabled={busy} aria-label={`${t("donor_download")} ${label}`} className="text-rose-700 underline" onClick={() => fetchDocument(false)}>
          {t(busy ? "donor_downloading" : "donor_download")}
        </button>
      </div>
      {preview?.extension === "pdf" && (
        <div className="space-y-2">
          <iframe title={label} src={preview.url} className="h-64 w-full rounded-lg border border-gray-200" />
          <a href={preview.url} target="_blank" rel="noopener noreferrer" className="text-sm text-rose-700 underline">{t("donor_open_document")}</a>
        </div>
      )}
      {preview && preview.extension !== "pdf" && (
        <img src={preview.url} alt={label} className="max-h-64 max-w-full rounded-lg object-contain" />
      )}
    </div>
  );
}
