import React, { useEffect, useState } from "react";
import { toast } from "sonner";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

const endpoint = "/admin/beneficiary-limits";
const panel = "space-y-4 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm";
const types = ["individual", "association", "organization"];

export function BeneficiaryDailyLimits({ beneficiary, onChange }) {
  const { t } = useLang();
  const [defaults, setDefaults] = useState(null);
  const [error, setError] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const id = beneficiary?.id;

  useEffect(() => {
    if (id) return;
    const request = new AbortController();
    setError(false);
    api.get(endpoint, { signal: request.signal })
      .then(({ data }) => { if (!request.signal.aborted) setDefaults(data); })
      .catch(() => { if (!request.signal.aborted) setError(true); });
    return () => request.abort();
  }, [id, attempt]);

  const limits = beneficiary?.daily_limits;
  return <section className={panel} aria-labelledby="beneficiary-daily-limits">
    <h2 id="beneficiary-daily-limits" className="font-semibold">{t("beneficiary_daily_limits")}</h2>
    <p className="text-sm text-gray-700">{t(id ? "limit_override_help" : "limit_default_help")}</p>
    {id && limits ? <>
      <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
        {["default_limit", "override_limit", "effective_limit"].map((key) => <div key={key}>
          <dt className="text-gray-600">{t(key)}</dt>
          <dd className="font-medium">{limits[key] ?? t(key === "override_limit" ? "limit_use_default" : "limit_unconfigured")}</dd>
        </div>)}
      </dl>
      <LimitForm value={limits.override_limit} label={t("override_limit")} url={"/admin/beneficiaries/" + id + "/daily-limit"} onSaved={onChange} />
    </> : defaults ? <div className="grid gap-3 sm:grid-cols-3">
      {types.map((type) => <LimitForm key={type} value={defaults[type]} label={t("beneficiary_type_" + type)}
        url={endpoint + "/" + type} onSaved={setDefaults} />)}
    </div> : error ? <p role="alert">{t("donor_load_failed")} <button type="button" className="underline"
      onClick={() => setAttempt((value) => value + 1)}>{t("donor_retry")}</button></p> : <p role="status">{t("donor_loading")}</p>}
  </section>;
}

function LimitForm({ value, label, url, onSaved }) {
  const { t } = useLang();
  const [amount, setAmount] = useState(value ?? "");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  useEffect(() => setAmount(value ?? ""), [value]);

  async function save(event) {
    event.preventDefault();
    if (busy || !window.confirm(t("limit_confirm"))) return;
    setBusy(true);
    setError("");
    try {
      const { data } = await api.put(url, { daily_limit: amount === "" ? null : Number(amount) });
      onSaved(data);
      toast.success(t("limit_saved"));
    } catch (err) {
      setError(formatApiError(err.response?.data?.errors ?? t("donor_action_failed")));
    } finally {
      setBusy(false);
    }
  }

  return <form onSubmit={save} className="flex flex-wrap items-end gap-2">
    <label className="min-w-36 flex-1 space-y-1 text-sm font-medium"><span>{label}</span>
      <input type="number" min="0" max="2147483647" step="1" value={amount} disabled={busy}
        className="w-full rounded-xl border border-gray-200 px-3 py-2" onChange={(e) => setAmount(e.target.value)} />
    </label>
    <button type="submit" className="rounded-xl bg-rose-500 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
      disabled={busy || String(amount) === String(value ?? "")}>{t("save")}</button>
    {error && <p role="alert" className="w-full text-sm text-rose-700">{error}</p>}
  </form>;
}
