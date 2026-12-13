import React, { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { DashboardLayout, PublicLayout } from "../components/Layout";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";
import DonorOrganizationForm from "../components/DonorOrganizationForm";
import { DonorStatus } from "../components/DonorRegistrationDetails";
import BeneficiaryRegistrationForm from "../components/BeneficiaryRegistrationForm";

export function DonorApplication() {
  return <RegistrationApplication kind="donor" Form={DonorOrganizationForm} />;
}

export function BeneficiaryApplication() {
  return <RegistrationApplication kind="beneficiary" Form={BeneficiaryRegistrationForm} />;
}

function RegistrationApplication({ kind, Form }) {
  const { pendingApplication } = useAuth();
  const { t } = useLang();
  const role = kind === "donor" ? "restaurant" : "beneficiary";
  const [application, setApplication] = useState(() =>
    pendingApplication.current?.role === role ? pendingApplication.current : null);
  const [credentials, setCredentials] = useState({ email: "", password: "" });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const status = application?.data.registration;
  const notice = kind === "beneficiary" && status?.is_active
    ? (status.review_status === "approved" ? "beneficiary_approved_notice" : "beneficiary_active_notice")
    : kind + "_pending_notice";
  useEffect(() => {
    if (pendingApplication.current?.role === role) pendingApplication.current = null;
  }, [pendingApplication, role]);

  const resume = async (event) => {
    event.preventDefault();
    setError("");
    setBusy(true);
    try {
      const { data } = await api.post("/" + kind + "/registration/access", credentials);
      setApplication({ credentials: data.registration.can_submit ? credentials : null, data });
      setCredentials({ email: "", password: "" });
    } catch (failure) {
      const status = failure.response?.status;
      setError(status === 401 ? "donor_resume_invalid" : status === 403 ? kind + "_resume_unavailable" : "donor_resume_failed");
    } finally {
      setBusy(false);
    }
  };

  return (
    <PublicLayout>
      <div className="mx-auto max-w-4xl space-y-5 px-4 py-10">
        <h1 className="text-3xl font-bold text-gray-900">{t(kind + "_complete_registration")}</h1>
        {application?.credentials ? (
          <Form application={application} onSubmitted={(registration) => setApplication({ data: { registration } })} />
        ) : (
          <section className="space-y-4 rounded-2xl border border-gray-200 bg-white p-5 sm:p-6">
            {application ? (
              <>
                <DonorStatus registration={status} />
                <p role="status" className="rounded-xl bg-emerald-50 p-4">
                  {t(notice)}
                </p>
              </>
            ) : (
              <form onSubmit={resume} className="max-w-md space-y-4" aria-busy={busy} data-testid="donor-resume-form">
                <p className="text-sm text-gray-700">{t("donor_resume_notice")}</p>
                {["email", "password"].map((field) => (
                  <label className="block space-y-1 text-sm font-medium" key={field}>
                    <span>{t(field)}</span>
                    <input type={field} name={field} required autoComplete={field === "email" ? "username" : "current-password"}
                      value={credentials[field]} onChange={(event) => setCredentials({ ...credentials, [field]: event.target.value })}
                      className="block w-full rounded-xl border border-gray-200 px-3 py-2.5" />
                  </label>
                ))}
                {error && <p role="alert" className="text-sm text-rose-700">{t(error)}</p>}
                <button type="submit" disabled={busy} className="rounded-xl bg-rose-500 px-5 py-2.5 text-sm font-medium text-white disabled:opacity-60">
                  {t(busy ? "donor_loading" : kind + "_resume_application")}
                </button>
              </form>
            )}
            <Link to="/login" className="inline-block text-sm font-medium text-rose-700 underline">{t("login")}</Link>
          </section>
        )}
      </div>
    </PublicLayout>
  );
}

export default function DonorRegistration() {
  return (
    <DashboardLayout role="restaurant">
      <div className="max-w-3xl">
        <DonorOrganizationForm />
      </div>
    </DashboardLayout>
  );
}
