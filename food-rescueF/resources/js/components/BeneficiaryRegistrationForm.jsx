import React, { useRef, useState } from "react";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { DocumentField } from "./DonorOrganizationForm";
import { DonorStatus } from "./DonorRegistrationDetails";

const inputClass = "w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm focus:border-rose-400 focus:ring-2 focus:ring-rose-200 outline-none";

const individualFields = [
  { name: "full_name", label: "users_full_name", maxLength: 255 },
  { name: "national_id", label: "beneficiary_national_id", inputMode: "numeric", pattern: "[0-9٠-٩۰-۹]{6,20}", maxLength: 20 },
  { name: "family_members_count", label: "users_family_members_count", type: "number", min: 1, max: 65535 },
  { name: "phone_number", label: "users_phone_number", type: "tel", inputMode: "tel", maxLength: 32 },
  { name: "address", label: "beneficiary_home_address", maxLength: 500, multiline: true },
];

const orgInfoFields = [
  { name: "org_name", label: "users_org_name", maxLength: 255 },
  { name: "license_number", label: "users_license_number", maxLength: 64 },
  { name: "address", label: "beneficiary_org_address", maxLength: 500, multiline: true },
  { name: "people_served", label: "beneficiary_people_served", type: "number", min: 1, max: 2147483647, optional: true },
];

const responsiblePersonFields = [
  { name: "contact_person", label: "users_contact_person", maxLength: 255 },
  { name: "national_id", label: "beneficiary_national_id", inputMode: "numeric", pattern: "[0-9٠-٩۰-۹]{6,20}", maxLength: 20 },
  { name: "phone_number", label: "users_phone_number", type: "tel", inputMode: "tel", maxLength: 32 },
  { name: "email", label: "beneficiary_contact_email", type: "email", maxLength: 255, optional: true },
];

const identityDocuments = ["identity_front", "identity_back"];
const officialDocuments = ["registration_document", "official_letter"];

export default function BeneficiaryRegistrationForm({ application, onSubmitted }) {
  const { t } = useLang();
  const { registration, profile, documents = {} } = application.data;
  const lockedType = registration.beneficiary_type;
  const [type, setType] = useState(lockedType ?? "");
  const [files, setFiles] = useState({});
  const [errors, setErrors] = useState({});
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);
  const [progress, setProgress] = useState(null);
  const submitting = useRef(false);

  const association = ["association", "organization"].includes(type);
  const documentNames = association ? [...officialDocuments, ...identityDocuments] : identityDocuments;

  const submit = async (event) => {
    event.preventDefault();
    if (!type || submitting.current) return;

    const body = new FormData(event.currentTarget);
    body.set("beneficiary_type", type);
    body.set("account_email", application.credentials.email);
    body.set("password", application.credentials.password);
    body.set("version", registration.version);
    for (const name of documentNames) {
      if (!files[name]) body.delete(name);
    }

    submitting.current = true;
    setErrors({});
    setError("");
    setSaving(true);
    setProgress(null);

    try {
      const { data } = await api.post("/beneficiary/registration", body, {
        onUploadProgress: ({ loaded, total }) => { if (total) setProgress(Math.round((loaded / total) * 100)); },
      });
      onSubmitted(data.registration);
    } catch (failure) {
      const { data, status } = failure.response ?? {};
      setErrors(data?.errors ?? {});
      setError(status === 409 ? t("donor_stale") : status === 413 ? t("donor_upload_too_large") :
        data?.errors?.profile ? formatApiError(data.errors.profile) : t("donor_save_failed"));
    } finally {
      submitting.current = false;
      setSaving(false);
    }
  };

  const renderFields = (fieldList) => fieldList.map((field) => {
    const { name, label, optional, multiline, ...attrs } = field;
    const errorId = "beneficiary-" + name + "-error";
    const props = {
      ...attrs, name, required: !optional, className: inputClass, defaultValue: profile?.[name] ?? "",
      "aria-invalid": Boolean(errors[name]), "aria-describedby": errors[name] ? errorId : undefined,
    };
    return (
      <label key={name} className="block min-w-0 space-y-1 text-sm font-medium">
        <span>{t(label)} {!optional && <span aria-hidden="true" className="text-rose-600">*</span>}</span>
        {multiline ? <textarea {...props} rows={2} /> : <input {...props} />}
        {errors[name] && <span id={errorId} className="block text-rose-700">{formatApiError(errors[name])}</span>}
      </label>
    );
  });

  const renderDocs = (docKeys, identity) => docKeys.map((name) => (
    <DocumentField
      key={name}
      name={name}
      identity={identity}
      file={files[name]}
      onChange={(key, value) => setFiles((current) => ({ ...current, [key]: value }))}
      uploaded={Boolean(documents[name])}
      allowDownload={false}
      invalid={Boolean(errors[name])}
    />
  ));

  return (
    <form className="space-y-5 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6"
      onSubmit={submit} aria-busy={saving} data-testid="beneficiary-registration-form">
      {registration.review_status === "rejected" && <DonorStatus registration={registration} />}
      <label className="block space-y-1 text-sm font-medium">
        <span>{t("users_beneficiary_type")} <span aria-hidden="true" className="text-rose-600">*</span></span>
        <select name="beneficiary_type" required className={inputClass} value={type} disabled={Boolean(lockedType) || saving}
          onChange={(event) => { setType(event.target.value); setFiles({}); setErrors({}); setError(""); }}>
          <option value="">{t("beneficiary_choose_type")}</option>
          <option value="individual">{t("beneficiary_type_individual")}</option>
          <option value="association">{t("beneficiary_type_association")}</option>
          <option value="organization">{t("beneficiary_type_organization")}</option>
        </select>
        {errors.beneficiary_type && <span className="text-rose-700">{formatApiError(errors.beneficiary_type)}</span>}
      </label>

      {type && (
        <React.Fragment key={type}>
          {association ? (
            <>
              <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
                <legend className="mb-3 font-medium text-gray-900">{t("beneficiary_org_section")}</legend>
                {renderFields(orgInfoFields)}
              </fieldset>
              <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
                <legend className="mb-3 font-medium text-gray-900">{t("beneficiary_official_docs_section")}</legend>
                {renderDocs(officialDocuments, false)}
              </fieldset>
              <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
                <legend className="mb-3 font-medium text-gray-900">{t("beneficiary_responsible_section")}</legend>
                {renderFields(responsiblePersonFields)}
              </fieldset>
              <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
                <legend className="mb-3 font-medium text-gray-900">{t("beneficiary_responsible_identity_section")}</legend>
                {renderDocs(identityDocuments, true)}
              </fieldset>
            </>
          ) : (
            <>
              <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
                <legend className="mb-3 font-medium text-gray-900">{t("beneficiary_personal_info")}</legend>
                {renderFields(individualFields)}
              </fieldset>
              <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
                <legend className="mb-3 font-medium text-gray-900">{t("donor_identity_images")}</legend>
                {renderDocs(identityDocuments, true)}
              </fieldset>
            </>
          )}
        </React.Fragment>
      )}
      {error && <p role="alert" className="text-sm text-rose-700">{error}</p>}
      {saving && progress !== null && (
        <progress value={progress} max={100} aria-label={t("donor_upload_progress")} className="block w-full accent-rose-500" />
      )}
      <button type="submit" disabled={saving} className="rounded-xl bg-rose-500 px-5 py-2.5 text-sm font-medium text-white hover:bg-rose-600 disabled:opacity-60">
        {t(saving ? "donor_saving" : "donor_submit_registration")}
      </button>
    </form>
  );
}
