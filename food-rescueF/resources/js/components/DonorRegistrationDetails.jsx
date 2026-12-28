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
        <span className="ikram-badge rounded-full bg-ikram-beige px-3 py-1 text-ikram-deep">
          {t("donor_review_status")} · {t(`donor_status_${status}`)}
        </span>
        <span className={`ikram-badge rounded-full px-3 py-1 ${active ? "bg-status-success-bg text-status-success" : "bg-status-warning-bg text-status-warning"}`}>
          {t("donor_account_status")} · {t(active ? "donor_active" : "donor_inactive")}
        </span>
      </div>
      {feedback && reason && <p className="whitespace-pre-wrap break-words text-sm text-ikram-deep"><strong>{t("donor_feedback")} </strong>{reason}</p>}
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
          <h3 className="mb-2 font-semibold text-ikram-deep">{t(heading)}</h3>
          <dl className="grid gap-3 text-sm sm:grid-cols-2">
            {fields.map((field) => (
              <div className="min-w-0" key={field}>
                <dt className="text-ikram-earth">{t(`donor_${field}`)}</dt>
                <dd className="break-words text-ikram-deep" dir="auto">
                  {field === "business_activity" && organization[field] ? t(`donor_activity_${organization[field]}`) : (organization[field] ?? t("donor_not_provided"))}
                </dd>
              </div>
            ))}
          </dl>
        </section>
      ))}
      <section>
        <h3 className="mb-2 font-semibold text-ikram-deep">{t("donor_documents")}</h3>
        <div className="grid gap-3 sm:grid-cols-2">
          {documentNames.map((name) => (
            <div key={name} className="min-w-0 space-y-2 rounded-brand border border-ikram-sage/50 bg-ikram-ivory/60 p-3 text-sm">
              <p className="font-medium text-ikram-deep">{t(`donor_${name}`)}</p>
              {organization.documents[name]
                ? <DonorDocument endpoint={endpoint} name={name} version={version} />
                : <p className="text-ikram-earth">{t("donor_not_provided")}</p>}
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
          <button type="button" disabled={busy} aria-label={`${t("donor_preview")} ${label}`} className="ikram-link underline" onClick={() => preview ? setPreview(null) : fetchDocument(true)}>
            {t(preview ? "donor_close_preview" : "donor_preview")}
          </button>
        )}
        <button type="button" disabled={busy} aria-label={`${t("donor_download")} ${label}`} className="ikram-link underline" onClick={() => fetchDocument(false)}>
          {t(busy ? "donor_downloading" : "donor_download")}
        </button>
      </div>
      {preview?.extension === "pdf" && (
        <div className="space-y-2">
          <iframe title={label} src={preview.url} className="h-64 w-full rounded-brand-sm border border-ikram-sage/50" />
          <a href={preview.url} target="_blank" rel="noopener noreferrer" className="ikram-link text-sm underline">{t("donor_open_document")}</a>
        </div>
      )}
      {preview && preview.extension !== "pdf" && (
        <img src={preview.url} alt={label} className="max-h-64 max-w-full rounded-lg object-contain" />
      )}
    </div>
  );
}
