import React, { useEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { useLang } from "../context/LangContext";
import { useAuth } from "../context/AuthContext";
import { api } from "../lib/api";
import { DonorDocument, DonorRegistrationDetails, DonorStatus, donorOrganizationUrl } from "./DonorRegistrationDetails";
import LocationPicker from "./LocationPicker";

const activityTypes = ["restaurant", "bakery", "food_store", "other"];
const applicationFields = {
  organization_name: "org_name",
  business_activity: "donor_type",
  registration_number: "commercial_lic",
  organization_address: "address",
  responsible_name: "contact_person",
  responsible_phone: "phone_number",
  responsible_email: "email",
};
const organizationFields = [
  { name: "organization_name", maxLength: 255 },
  { name: "business_activity", options: activityTypes },
  { name: "registration_number", maxLength: 64, pattern: String.raw`[\p{L}\p{N}][\p{L}\p{N} .\/\-]*` },
  { name: "organization_address", maxLength: 500, multiline: true, placeholderKey: "donor_organization_address_placeholder" },
  { name: "pickup_notes", maxLength: 1000, optional: true, multiline: true },
];
const responsibleFields = [
  { name: "responsible_name", maxLength: 255, pattern: String.raw`.*\p{L}.*` },
  { name: "national_id", maxLength: 20, inputMode: "numeric", dir: "ltr", pattern: "[0-9٠-٩۰-۹]{6,20}" },
  { name: "responsible_phone", type: "tel", maxLength: 32, dir: "ltr", pattern: String.raw`\+?([ \(\)\-]*[0-9٠-٩۰-۹]){7,15}[ \(\)\-]*` },
  { name: "responsible_email", type: "email", maxLength: 255, dir: "ltr", optional: true },
];
const fields = [...organizationFields, ...responsibleFields];
const steps = ["donor_organization_details", "donor_official_documents", "donor_responsible_person", "donor_identity_images", "donor_review_submission"];
const stepFields = [
  organizationFields.map(({ name }) => name), ["registration_document"],
  responsibleFields.map(({ name }) => name), ["identity_front", "identity_back"],
];
const identityTypes = ".jpg,.jpeg,.png";
const inputClass = "ikram-input px-3 py-2.5 text-sm";

export default function DonorOrganizationForm({ application, onSubmitted }) {
  const { t } = useLang();
  const { clearSession } = useAuth();
  const isApplication = Boolean(application);
  const navigate = useNavigate();
  const upload = useRef(null);
  const [loadAttempt, setLoadAttempt] = useState(0);
  const [loadState, setLoadState] = useState(isApplication ? "ready" : "loading");
  const [organization, setOrganization] = useState(application?.data.organization ?? null);
  const [registration, setRegistration] = useState(application?.data.registration ?? null);
  const [details, setDetails] = useState(() => formDetails(organization));
  const [coords, setCoords] = useState(() => ({
    latitude: organization?.latitude ?? "",
    longitude: organization?.longitude ?? "",
  }));
  const [files, setFiles] = useState({});
  const [step, setStep] = useState(0);
  const [errors, setErrors] = useState({});
  const [submitError, setSubmitError] = useState("");
  const [saving, setSaving] = useState(false);
  const [progress, setProgress] = useState(null);

  useEffect(() => {
    if (isApplication) return () => upload.current?.abort();
    const request = new AbortController();
    api.get(donorOrganizationUrl, { signal: request.signal }).then(({ data }) => {
      setOrganization(data.organization);
      setRegistration(data.registration);
      setDetails(formDetails(data.organization));
      setCoords({
        latitude: data.organization?.latitude ?? "",
        longitude: data.organization?.longitude ?? "",
      });
      setLoadState("ready");
    }).catch(() => {
      if (!request.signal.aborted) setLoadState("failed");
    });

    return () => {
      request.abort();
      upload.current?.abort();
    };
  }, [loadAttempt, isApplication]);

  const updateField = (name, value) => {
    setDetails((current) => ({ ...current, [name]: value }));
  };
  const updateFile = (name, file) => setFiles((current) => ({ ...current, [name]: file }));

  const submit = async (event) => {
    event.preventDefault();
    if (upload.current) return;
    if (!isApplication && step < steps.length - 1) {
      setStep(step + 1);
      return;
    }

    const request = new AbortController();
    upload.current = request;
    setSaving(true);
    setProgress(null);
    setErrors({});
    setSubmitError("");

    const body = new FormData();
    if (isApplication) {
      body.append("identifier", application.credentials.identifier || application.credentials.email);
      body.append("password", application.credentials.password);
    }
    Object.entries(details).forEach(([name, value]) => body.append(isApplication ? applicationFields[name] ?? name : name, value));
    if (coords.latitude !== "" && coords.longitude !== "") {
      body.append("latitude", String(coords.latitude));
      body.append("longitude", String(coords.longitude));
      body.append("location_confirmed", "1");
    }
    body.append("version", registration.version);
    Object.entries(files).forEach(([name, file]) => {
      if (file) body.append(name, file);
    });

    try {
      const { data } = await api.post(isApplication ? "/donor/registration" : donorOrganizationUrl, body, {
        signal: request.signal,
        onUploadProgress: ({ loaded, total }) => {
          if (total && !request.signal.aborted) setProgress(Math.min(100, Math.round(loaded * 100 / total)));
        },
      });
      if (isApplication) {
        onSubmitted(data.registration);
      } else if (data.registration.is_active) {
        toast.success(t("donor_saved"));
        navigate("/restaurant", { replace: true });
      } else {
        clearSession();
        navigate("/login", { replace: true, state: { submitted: true } });
      }
    } catch (error) {
      if (request.signal.aborted) return;
      const fieldErrors = error.response?.data?.errors ?? {};
      setErrors(fieldErrors);
      const invalidStep = stepFields.findIndex((names) => names.some((name) => fieldErrors[name]));
      if (invalidStep >= 0) setStep(invalidStep);
      const status = error.response?.status;
      setSubmitError(status === 413 ? "donor_upload_too_large" : status === 409 ? "donor_stale" : "donor_save_failed");
    } finally {
      upload.current = null;
      if (!request.signal.aborted) setSaving(false);
    }
  };

  const renderFields = (definition) => definition.map((field) => (
    <DetailField key={field.name} field={field} nameOnForm={isApplication ? applicationFields[field.name] : undefined}
      value={details[field.name]} onChange={updateField} invalid={!!errors[field.name]} />
  ));

  const renderDocument = (name, identity = false) => (
    <DocumentField name={name} identity={identity} file={files[name]}
      onChange={updateFile} uploaded={!!organization?.documents[name]} allowDownload={!isApplication} invalid={!!errors[name]} />
  );
  const showStep = (section) => isApplication || step === section;

  return (
    <section id="donor-organization" className="ikram-card min-w-0 space-y-5 p-5 sm:p-6">
      {!isApplication && <h2 className="text-xl font-semibold text-ikram-deep">{t("donor_organization_title")}</h2>}
      {loadState === "loading" && <p role="status" className="text-sm text-ikram-earth">{t("donor_loading")}</p>}
      {loadState === "failed" && (
        <div className="space-y-2">
          <p role="alert" className="text-sm text-status-danger">{t("donor_load_failed")}</p>
          <button type="button" className="ikram-link text-sm underline" onClick={() => {
            setLoadState("loading");
            setLoadAttempt((attempt) => attempt + 1);
          }}>{t("donor_retry")}</button>
        </div>
      )}
      {loadState === "ready" && (!isApplication || registration.review_status !== "incomplete") && <DonorStatus registration={registration} />}
      {loadState === "ready" && !registration.can_submit && organization && (
        <DonorRegistrationDetails organization={organization} endpoint={donorOrganizationUrl} />
      )}
      {loadState === "ready" && registration.can_submit && (
        <form onSubmit={submit} aria-busy={saving} className="space-y-5" data-testid="donor-organization-form">
          {!isApplication && <p className="text-sm text-ikram-earth" role="status">{t("donor_step")} {step + 1} / {steps.length} · {t(steps[step])}</p>}
          {registration.is_active && <p className="text-sm text-ikram-earth">{t("donor_update_review")}</p>}
          <fieldset disabled={saving || !showStep(0)} className={showStep(0) ? "grid min-w-0 gap-4 sm:grid-cols-2" : "hidden"}>
            <legend className="mb-3 font-semibold font-heading text-ikram-deep">{t("donor_organization_details")}</legend>
            {renderFields(organizationFields)}
            <div className="sm:col-span-2">
              <LocationPicker
                latitude={coords.latitude}
                longitude={coords.longitude}
                onChange={setCoords}
                disabled={saving || !showStep(0)}
              />
            </div>
          </fieldset>
          <fieldset disabled={saving || !showStep(2)} className={showStep(2) ? "grid min-w-0 gap-4 sm:grid-cols-2" : "hidden"}>
            <legend className="mb-3 font-semibold font-heading text-ikram-deep">{t("donor_responsible_person")}</legend>
            {renderFields(responsibleFields)}
          </fieldset>
          <fieldset disabled={saving || !showStep(1)} className={showStep(1) ? "min-w-0" : "hidden"}>
            <legend className="mb-3 font-semibold font-heading text-ikram-deep">{t("donor_official_documents")}</legend>
            {renderDocument("registration_document")}
          </fieldset>
          <fieldset disabled={saving || !showStep(3)} className={showStep(3) ? "grid min-w-0 gap-4 sm:grid-cols-2" : "hidden"}>
            <legend className="mb-3 font-semibold font-heading text-ikram-deep">{t("donor_identity_images")}</legend>
            {renderDocument("identity_front", true)}
            {renderDocument("identity_back", true)}
          </fieldset>
          {!isApplication && step === steps.length - 1 && (
            <dl className="grid gap-3 rounded-brand bg-ikram-ivory p-4 text-sm sm:grid-cols-2 border border-ikram-sage/40">
              {fields.map(({ name }) => (
                <div key={name}>
                  <dt className="font-medium text-ikram-earth">{t(`donor_${name}`)}</dt>
                  <dd className="break-words text-ikram-deep" dir="auto">{name === "business_activity" ? t(`donor_activity_${details[name]}`) : (details[name] || t("donor_not_provided"))}</dd>
                </div>
              ))}
              {["registration_document", "identity_front", "identity_back"].map((name) => (
                <div key={name}>
                  <dt className="font-medium text-ikram-earth">{t(`donor_${name}`)}</dt>
                  <dd className="break-all text-ikram-deep">{files[name]?.name || t(organization?.documents[name] ? "donor_uploaded" : "donor_not_provided")}</dd>
                </div>
              ))}
            </dl>
          )}
          {submitError && <p role="alert" className="text-sm text-status-danger">{t(submitError)}</p>}
          <div className="flex flex-wrap gap-3">
            {!isApplication && step > 0 && <button type="button" disabled={saving} onClick={() => setStep(step - 1)} className="ikram-btn-secondary px-5 py-2.5 text-sm">{t("donor_previous")}</button>}
            <button type="submit" disabled={saving} className="ikram-btn-primary px-5 py-2.5 text-sm">
              {t(saving ? "donor_saving" : isApplication || step === steps.length - 1 ? "donor_submit_registration" : "donor_next")}
            </button>
          </div>
          {saving && progress !== null && (
            <progress value={progress} max={100} aria-label={t("donor_upload_progress")} className="block w-full accent-ikram-olive" />
          )}
        </form>
      )}
      {!isApplication && <Link to="/restaurant" className="ikram-link inline-block text-sm underline">{t("dashboard")}</Link>}
    </section>
  );
}

function formDetails(organization) {
  return Object.fromEntries(fields.map(({ name }) => [name, organization?.[name] ?? ""]));
}

function DetailField({ field, nameOnForm, value, onChange, invalid }) {
  const { t } = useLang();
  const { name, optional, options, multiline, placeholderKey, ...attributes } = field;
  const props = {
    ...attributes, name: nameOnForm ?? name, value, required: !optional, className: inputClass,
    placeholder: placeholderKey ? t(placeholderKey) : undefined,
    onChange: (event) => onChange(name, event.target.value),
    "aria-invalid": invalid || undefined,
    "aria-describedby": invalid ? `donor-${name}-error` : undefined,
  };

  return (
    <label className="min-w-0 space-y-1.5 text-sm text-ikram-deep">
      <span className="block font-medium">{t(`donor_${name}`)}{!optional && <span aria-hidden="true" className="text-status-danger"> *</span>}</span>
      {options ? (
        <select {...props}>
          <option value="">{t("donor_choose_activity")}</option>
          {options.map((option) => <option key={option} value={option}>{t(`donor_activity_${option}`)}</option>)}
        </select>
      ) : multiline ? <textarea {...props} rows={2} /> : <input {...props} />}
      {invalid && <span id={`donor-${name}-error`} className="block text-status-danger">{t(`donor_${name}_invalid`)}</span>}
    </label>
  );
}

export function DocumentField({ name, identity, optional = false, file, onChange, uploaded, allowDownload, invalid }) {
  const { t } = useLang();
  const [preview, setPreview] = useState(null);
  const label = t(`donor_${name}`);

  useEffect(() => {
    if (!file || !["image/jpeg", "image/png"].includes(file.type)) {
      setPreview(null);
      return;
    }
    const url = URL.createObjectURL(file);
    setPreview(url);
    return () => URL.revokeObjectURL(url);
  }, [file]);

  return (
    <div className="min-w-0 space-y-2 rounded-brand border border-ikram-sage/50 bg-ikram-ivory/60 p-3 text-sm">
      <label className="block space-y-1.5">
        <span className="block font-medium text-ikram-deep">{label}{!uploaded && !optional && <span aria-hidden="true" className="text-status-danger"> *</span>}</span>
        <input name={name} type="file" accept={identity ? identityTypes : `.pdf,${identityTypes}`} required={!uploaded && !optional}
          onChange={(event) => {
            const selected = event.target.files?.[0];
            const types = identity ? ["image/jpeg", "image/png"] : ["application/pdf", "image/jpeg", "image/png"];
            const invalidFile = selected && (!types.includes(selected.type) || selected.size > (identity ? 3 : 5) * 1024 ** 2);
            event.target.setCustomValidity(invalidFile ? t(identity ? "donor_image_invalid" : "donor_document_invalid") : "");
            if (invalidFile) event.target.reportValidity();
            onChange(name, selected);
          }} className={`${inputClass} file:me-2 file:rounded-brand-sm file:border-0 file:bg-ikram-beige file:px-2.5 file:py-1 file:text-ikram-deep file:font-medium`}
          aria-invalid={invalid || undefined} aria-describedby={`donor-${name}-hint${invalid ? ` donor-${name}-error` : ""}`} />
      </label>
      <p id={`donor-${name}-hint`} className="text-xs text-ikram-earth">{t(identity ? "donor_image_types" : "donor_document_types")}</p>
      {invalid && <p id={`donor-${name}-error`} className="text-status-danger">{t(identity ? "donor_image_invalid" : "donor_document_invalid")}</p>}
      {preview && <img src={preview} alt={`${t("donor_preview")} ${label}`} className="max-h-36 max-w-full rounded-brand-sm border border-ikram-sage/40 object-contain" />}
      {file?.type === "application/pdf" && <p className="break-all text-ikram-deep">{file.name}</p>}
      {uploaded && (
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-status-success font-medium">{t("donor_uploaded")}</span>
          {allowDownload && <DonorDocument name={name} allowPreview={false} />}
        </div>
      )}
    </div>
  );
}
