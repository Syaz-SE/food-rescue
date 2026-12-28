import React, { useRef, useState } from "react";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { DocumentField } from "./DonorOrganizationForm";
import { DonorStatus } from "./DonorRegistrationDetails";

const inputClass =
  "w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm focus:border-rose-400 focus:ring-2 focus:ring-rose-200 outline-none";

const textFields = [
  { name: "full_name", label: "users_full_name", maxLength: 255 },
  { name: "national_id", label: "beneficiary_national_id", inputMode: "numeric", pattern: "[0-9٠-٩۰-۹]{6,20}", maxLength: 20 },
  { name: "phone_number", label: "users_phone_number", type: "tel", inputMode: "tel", maxLength: 32 },
  { name: "address", label: "users_address", maxLength: 500, multiline: true },
  { name: "vehicle_type", label: "users_vehicle_type", maxLength: 64, optional: true },
  { name: "vehicle_capacity", label: "volunteer_vehicle_capacity", type: "number", min: 1, max: 10000, optional: true },
  { name: "license_number", label: "volunteer_driving_license_number", maxLength: 64, optional: true },
  { name: "latitude", label: "donor_latitude", type: "number", step: "any", min: -90, max: 90, optional: true },
  { name: "longitude", label: "donor_longitude", type: "number", step: "any", min: -180, max: 180, optional: true },
];

export default function VolunteerRegistrationForm({ application, onSubmitted }) {
  const { t } = useLang();
  const { registration, profile, documents = {} } = application.data;
  const [hasRefrigeration, setHasRefrigeration] = useState(Boolean(profile?.has_refrigeration));
  const [vehicleType, setVehicleType] = useState(profile?.vehicle_type ?? "");
  const [files, setFiles] = useState({});
  const [errors, setErrors] = useState({});
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);
  const [progress, setProgress] = useState(null);
  const submitting = useRef(false);

  const documentNames = ["identity_front", "identity_back", "driving_license"];
  const drivingLicenseRequired =
    Boolean(vehicleType.trim()) &&
    !["none", "on_foot", "bicycle"].includes(vehicleType.trim().toLowerCase());

  const submit = async (event) => {
    event.preventDefault();
    if (submitting.current) return;

    const body = new FormData(event.currentTarget);
    body.set("identifier", application.credentials.identifier || application.credentials.email);
    body.set("password", application.credentials.password);
    body.set("version", registration.version);
    body.set("has_refrigeration", hasRefrigeration ? "1" : "0");

    for (const name of documentNames) {
      if (!files[name]) body.delete(name);
    }
    for (const opt of ["vehicle_type", "vehicle_capacity", "license_number", "latitude", "longitude"]) {
      if (!body.get(opt)) body.delete(opt);
    }

    submitting.current = true;
    setErrors({});
    setError("");
    setSaving(true);
    setProgress(null);

    try {
      const { data } = await api.post("/volunteer/registration", body, {
        onUploadProgress: ({ loaded, total }) => {
          if (total) setProgress(Math.round((loaded / total) * 100));
        },
      });
      onSubmitted(data.registration);
    } catch (failure) {
      const { data, status } = failure.response ?? {};
      setErrors(data?.errors ?? {});
      setError(
        status === 409
          ? t("donor_stale")
          : status === 413
            ? t("donor_upload_too_large")
            : data?.errors?.profile
              ? formatApiError(data.errors.profile)
              : t("donor_save_failed")
      );
    } finally {
      submitting.current = false;
      setSaving(false);
    }
  };

  return (
    <form
      className="space-y-5 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6"
      onSubmit={submit}
      aria-busy={saving}
      data-testid="volunteer-registration-form"
    >
      {registration.review_status === "rejected" && <DonorStatus registration={registration} />}

      <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
        <legend className="mb-3 font-medium text-gray-900">{t("volunteer_personal_info")}</legend>
        {textFields.map(({ name, label, optional, multiline, ...attrs }) => {
          const errorId = `volunteer-${name}-error`;
          const props = {
            ...attrs,
            name,
            required: !optional,
            className: inputClass,
            ...(name === "vehicle_type"
              ? { value: vehicleType, onChange: (e) => setVehicleType(e.target.value) }
              : { defaultValue: profile?.[name] ?? "" }),
            "aria-invalid": Boolean(errors[name]),
            "aria-describedby": errors[name] ? errorId : undefined,
          };
          return (
            <label key={name} className="block min-w-0 space-y-1 text-sm font-medium">
              <span>
                {t(label)} {!optional && <span aria-hidden="true" className="text-rose-600">*</span>}
              </span>
              {multiline ? <textarea {...props} rows={2} /> : <input {...props} />}
              {errors[name] && (
                <span id={errorId} className="block text-rose-700">
                  {formatApiError(errors[name])}
                </span>
              )}
            </label>
          );
        })}

        <label className="flex items-center gap-2 text-sm font-medium text-gray-700 sm:col-span-2">
          <input
            type="checkbox"
            checked={hasRefrigeration}
            onChange={(e) => setHasRefrigeration(e.target.checked)}
            className="h-4 w-4 rounded border-gray-300 text-rose-500 focus:ring-rose-400"
          />
          <span>{t("users_has_refrigeration")}</span>
        </label>
      </fieldset>

      <fieldset className="grid gap-4 sm:grid-cols-2" disabled={saving}>
        <legend className="mb-3 font-medium text-gray-900">{t("donor_documents")}</legend>
        {documentNames.map((name) => (
          <DocumentField
            key={name}
            name={name}
            identity={name !== "driving_license"}
            optional={name === "driving_license" && !drivingLicenseRequired}
            file={files[name]}
            onChange={(key, value) => setFiles((current) => ({ ...current, [key]: value }))}
            uploaded={Boolean(documents[name])}
            allowDownload={false}
            invalid={Boolean(errors[name])}
          />
        ))}
      </fieldset>

      {error && (
        <p role="alert" className="text-sm text-rose-700">
          {error}
        </p>
      )}
      {saving && progress !== null && (
        <progress value={progress} max={100} aria-label={t("donor_upload_progress")} className="block w-full accent-rose-500" />
      )}
      <button
        type="submit"
        disabled={saving}
        className="rounded-xl bg-rose-500 px-5 py-2.5 text-sm font-medium text-white hover:bg-rose-600 disabled:opacity-60"
      >
        {t(saving ? "donor_saving" : "donor_submit_registration")}
      </button>
    </form>
  );
}
