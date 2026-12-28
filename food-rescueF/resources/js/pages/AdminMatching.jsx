import React, { useEffect, useState } from "react";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { StatusBadge } from "../components/Status";

const card = "rounded-2xl border border-gray-100 bg-white p-5 shadow-sm";
const field = "w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm";
const primary = "rounded-xl bg-rose-500 px-4 py-2 text-sm font-medium text-white hover:bg-rose-600 disabled:opacity-50";
const outline = "rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium hover:bg-gray-50 disabled:opacity-50";

export default function AdminMatching() {
  const { lang, t } = useLang();
  const [foods, setFoods] = useState([]);
  const [selectedFoodId, setSelectedFoodId] = useState("");
  const [matching, setMatching] = useState(null);
  const [loadingMatch, setLoadingMatch] = useState(false);

  const [urgentSettings, setUrgentSettings] = useState({
    urgent_auto_approve_enabled: false,
    urgent_expiry_threshold_hours: 6,
    urgent_admin_wait_minutes: 30,
    volunteer_acceptance_deadline_minutes: 15,
    dual_confirmation_timeout_minutes: 30,
    normal_request_reminder_minutes: 60,
    volunteer_max_active_tasks: 3,
  });
  const [savingSettings, setSavingSettings] = useState(false);

  const [conflicts, setConflicts] = useState([]);
  const [resolvingId, setResolvingId] = useState(null);
  const [resolveForm, setResolveForm] = useState({ resolved_status: "completed", reason: "" });

  const loadAll = async () => {
    try {
      const [foodsRes, settingsRes, conflictsRes] = await Promise.all([
        api.get("/admin/foods/monitor", { params: { page: 1 } }),
        api.get("/admin/settings/urgent-matching"),
        api.get("/admin/conflicts"),
      ]);
      const list = foodsRes.data?.data ?? [];
      setFoods(list);
      if (!selectedFoodId && list.length > 0) {
        setSelectedFoodId(String(list[0].id));
      }
      setUrgentSettings(settingsRes.data);
      setConflicts(conflictsRes.data?.data ?? []);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("users_load_error"));
    }
  };

  useEffect(() => {
    loadAll();
  }, []);

  const loadMatching = async (foodId) => {
    if (!foodId) {
      setMatching(null);
      return;
    }
    setLoadingMatch(true);
    try {
      const { data } = await api.get(`/admin/matching/foods/${foodId}`);
      setMatching(data);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_load_failed"));
    } finally {
      setLoadingMatch(false);
    }
  };

  useEffect(() => {
    if (selectedFoodId) loadMatching(selectedFoodId);
  }, [selectedFoodId]);

  const acceptRec = async (recId) => {
    try {
      await api.post(`/admin/matching/${recId}/accept`);
      toast.success(t("benefit_updated"));
      loadMatching(selectedFoodId);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  const rejectRec = async (recId) => {
    const reason = window.prompt(t("rejection_reason"));
    if (!reason || !reason.trim()) return;
    try {
      const { data } = await api.post(`/admin/matching/${recId}/reject`, { reason: reason.trim() });
      toast.success(data.next_candidate ? t("next_candidate_loaded") : t("benefit_updated"));
      loadMatching(selectedFoodId);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  const saveUrgentSettings = async (e) => {
    e.preventDefault();
    setSavingSettings(true);
    try {
      const { data } = await api.put("/admin/settings/urgent-matching", urgentSettings);
      setUrgentSettings(data);
      toast.success(t("users_saved"));
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("users_save_error"));
    } finally {
      setSavingSettings(false);
    }
  };

  const triggerUrgentRun = async () => {
    try {
      const { data } = await api.post("/admin/matching/process-urgent");
      toast.success(`${t("urgent_run_done")}: ${data.approved_count}`);
      if (selectedFoodId) loadMatching(selectedFoodId);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  const triggerRemindersRun = async () => {
    try {
      const { data } = await api.post("/admin/matching/process-reminders");
      toast.success(`${t("run_reminders_check")}: ${data.reminded_count}`);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  const triggerTimeoutsRun = async () => {
    try {
      const [volRes, confRes] = await Promise.all([
        api.post("/admin/deliveries/process-timeouts"),
        api.post("/admin/conflicts/process-timeouts"),
      ]);
      toast.success(`${t("run_timeouts_check")}: ${(volRes.data.expired_count ?? 0) + (confRes.data.flagged_count ?? 0)}`);
      loadAll();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  const resolveConflict = async (e, requestId) => {
    e.preventDefault();
    if (!resolveForm.reason.trim()) return;
    try {
      await api.post(`/admin/requests/${requestId}/resolve-conflict`, resolveForm);
      toast.success(t("conflict_resolved_success"));
      setResolvingId(null);
      setResolveForm({ resolved_status: "completed", reason: "" });
      loadAll();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    }
  };

  return (
    <DashboardLayout role="admin">
      <div className="space-y-6">
        <h1 className="text-3xl font-bold text-gray-900">{t("admin_matching")}</h1>

        {/* Matching Recommendations */}
        <section className={card + " space-y-4"}>
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div className="min-w-64 flex-1">
              <label className="block text-sm font-medium text-gray-700 mb-1">{t("select_donation_for_matching")}</label>
              <select className={field} value={selectedFoodId} onChange={(e) => setSelectedFoodId(e.target.value)}>
                <option value="">{t("donor_all_statuses")}</option>
                {foods.map((f) => (
                  <option key={f.id} value={f.id}>
                    #{f.id} · {f.title} ({t("food_state_" + f.status)})
                  </option>
                ))}
              </select>
            </div>
            <button type="button" className={outline} onClick={() => selectedFoodId && loadMatching(selectedFoodId)}>
              {t("donor_refresh_status")}
            </button>
          </div>

          {loadingMatch ? (
            <p className="text-sm text-gray-500">{t("users_loading")}</p>
          ) : !matching || matching.recommendations.length === 0 ? (
            <p className="text-sm text-gray-500">{t("no_matching_candidates")}</p>
          ) : (
            <div className="space-y-3" data-testid="matching-recommendations-list">
              {matching.recommendations.map((rec) => (
                <div key={rec.id} className="rounded-xl border border-gray-200 p-4 flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                  <div className="space-y-1">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-gray-900">#{rec.rank} · {rec.beneficiary_name}</span>
                      <span className="rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-semibold text-rose-700">
                        {t("matching_score")}: {rec.score}
                      </span>
                      {rec.is_top_candidate && (
                        <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700">
                          {t("top_candidate")}
                        </span>
                      )}
                      {rec.is_only_candidate && (
                        <span className="rounded-full bg-sky-50 px-2.5 py-0.5 text-xs font-medium text-sky-700">
                          {t("only_candidate")}
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-gray-600">
                      {lang === "ar" ? rec.reasons?.summary_ar : rec.reasons?.summary_en}
                    </p>
                    <div className="text-xs text-gray-500 flex flex-wrap gap-3">
                      <span>{t("users_priority_level")}: <strong>{t("users_value_" + rec.need_level)}</strong></span>
                      <span>{t("quantity")}: <strong>{rec.requested_quantity ?? "—"}</strong></span>
                      <span>{t("request_type")}: <strong>{t(rec.collection_method)}</strong></span>
                      {rec.suggested_volunteer_name && (
                        <span>{t("suggested_volunteer")}: <strong>{rec.suggested_volunteer_name}</strong></span>
                      )}
                    </div>
                  </div>
                  <div className="flex flex-wrap gap-2">
                    <button type="button" className={primary} onClick={() => acceptRec(rec.id)}>{t("accept")}</button>
                    <button type="button" className={outline} onClick={() => rejectRec(rec.id)}>{t("reject_and_next")}</button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </section>

        {/* Conditional Urgent Auto-Approval & Operational Settings */}
        <section className={card + " space-y-4"}>
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-xl font-semibold text-gray-900">{t("urgent_settings_title")}</h2>
            <div className="flex flex-wrap gap-2">
              <button type="button" className={outline} onClick={triggerUrgentRun}>{t("run_urgent_check")}</button>
              <button type="button" className={outline} onClick={triggerRemindersRun}>{t("run_reminders_check")}</button>
              <button type="button" className={outline} onClick={triggerTimeoutsRun}>{t("run_timeouts_check")}</button>
            </div>
          </div>
          <form onSubmit={saveUrgentSettings} className="grid gap-4 sm:grid-cols-3 items-end" data-testid="urgent-settings-form">
            <label className="flex items-center gap-2 text-sm font-medium sm:col-span-3">
              <input
                type="checkbox"
                checked={urgentSettings.urgent_auto_approve_enabled}
                onChange={(e) => setUrgentSettings({ ...urgentSettings, urgent_auto_approve_enabled: e.target.checked })}
                className="h-4 w-4 rounded border-gray-300 text-rose-500"
              />
              <span>{t("urgent_auto_approve_enabled")}</span>
            </label>
            <label className="block space-y-1 text-sm font-medium">
              <span>{t("urgent_expiry_threshold_hours")}</span>
              <input type="number" min={1} max={72} required className={field}
                value={urgentSettings.urgent_expiry_threshold_hours}
                onChange={(e) => setUrgentSettings({ ...urgentSettings, urgent_expiry_threshold_hours: Number(e.target.value) })} />
            </label>
            <label className="block space-y-1 text-sm font-medium">
              <span>{t("urgent_admin_wait_minutes")}</span>
              <input type="number" min={5} max={1440} required className={field}
                value={urgentSettings.urgent_admin_wait_minutes}
                onChange={(e) => setUrgentSettings({ ...urgentSettings, urgent_admin_wait_minutes: Number(e.target.value) })} />
            </label>
            <label className="block space-y-1 text-sm font-medium">
              <span>{t("volunteer_acceptance_deadline_minutes")}</span>
              <input type="number" min={5} max={180} required className={field}
                value={urgentSettings.volunteer_acceptance_deadline_minutes ?? 15}
                onChange={(e) => setUrgentSettings({ ...urgentSettings, volunteer_acceptance_deadline_minutes: Number(e.target.value) })} />
            </label>
            <label className="block space-y-1 text-sm font-medium">
              <span>{t("dual_confirmation_timeout_minutes")}</span>
              <input type="number" min={5} max={1440} required className={field}
                value={urgentSettings.dual_confirmation_timeout_minutes ?? 30}
                onChange={(e) => setUrgentSettings({ ...urgentSettings, dual_confirmation_timeout_minutes: Number(e.target.value) })} />
            </label>
            <label className="block space-y-1 text-sm font-medium">
              <span>{t("normal_request_reminder_minutes")}</span>
              <input type="number" min={10} max={1440} required className={field}
                value={urgentSettings.normal_request_reminder_minutes ?? 60}
                onChange={(e) => setUrgentSettings({ ...urgentSettings, normal_request_reminder_minutes: Number(e.target.value) })} />
            </label>
            <label className="block space-y-1 text-sm font-medium">
              <span>{t("volunteer_max_active_tasks")}</span>
              <input type="number" min={1} max={20} required className={field}
                value={urgentSettings.volunteer_max_active_tasks ?? 3}
                onChange={(e) => setUrgentSettings({ ...urgentSettings, volunteer_max_active_tasks: Number(e.target.value) })} />
            </label>
            <div className="sm:col-span-3">
              <button type="submit" disabled={savingSettings} className={primary}>{t("save")}</button>
            </div>
          </form>
        </section>

        {/* Dual-Confirmation Conflicts */}
        <section className={card + " space-y-4"}>
          <h2 className="text-xl font-semibold text-gray-900">{t("dual_conflicts_title")}</h2>
          {conflicts.length === 0 ? (
            <p className="text-sm text-gray-500">{t("no_data")}</p>
          ) : (
            <div className="space-y-3" data-testid="conflicts-list">
              {conflicts.map((c) => (
                <div key={c.id} className="rounded-xl border border-amber-200 bg-amber-50/40 p-4 space-y-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                      <span className="font-semibold text-gray-900">#{c.id} · {c.food_title}</span>
                      <span className="ms-2 text-xs text-gray-600">({c.beneficiary_name})</span>
                    </div>
                    <div className="flex items-center gap-2">
                      <StatusBadge status={c.status} />
                      <span className="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-900">
                        {c.conflict_type || c.dual_confirmation_status}
                      </span>
                    </div>
                  </div>
                  <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs text-gray-700">
                    <div>{t("donor_confirmed")}: <strong>{c.donor_confirmed_at ? t("users_yes") : t("users_no")}</strong></div>
                    <div>{t("volunteer_pickup_confirmed")}: <strong>{c.volunteer_confirmed_pickup_at ? t("users_yes") : t("users_no")}</strong></div>
                    <div>{t("volunteer_delivery_confirmed")}: <strong>{c.volunteer_confirmed_delivery_at ? t("users_yes") : t("users_no")}</strong></div>
                    <div>{t("beneficiary_confirmed")}: <strong>{c.beneficiary_confirmed_at ? t("users_yes") : t("users_no")}</strong></div>
                  </div>
                  {c.conflict_status !== "resolved" ? (
                    resolvingId === c.id ? (
                      <form onSubmit={(e) => resolveConflict(e, c.id)} className="grid gap-3 sm:grid-cols-3 items-end">
                        <select className={field} value={resolveForm.resolved_status}
                          onChange={(e) => setResolveForm({ ...resolveForm, resolved_status: e.target.value })}>
                          <option value="completed">{t("request_state_completed")}</option>
                          <option value="in_progress">{t("request_state_in_progress")}</option>
                          <option value="accepted">{t("request_state_accepted")}</option>
                          <option value="cancelled">{t("request_state_cancelled")}</option>
                        </select>
                        <input required maxLength={1000} placeholder={t("conflict_resolution_reason")} className={field}
                          value={resolveForm.reason} onChange={(e) => setResolveForm({ ...resolveForm, reason: e.target.value })} />
                        <div className="flex gap-2">
                          <button type="submit" className={primary}>{t("confirm")}</button>
                          <button type="button" className={outline} onClick={() => setResolvingId(null)}>{t("cancel")}</button>
                        </div>
                      </form>
                    ) : (
                      <button type="button" className={primary} onClick={() => setResolvingId(c.id)}>
                        {t("resolve_conflict")}
                      </button>
                    )
                  ) : (
                    <p className="text-xs text-emerald-700">
                      {t("dual_status_resolved")}: {c.conflict_resolution_reason}
                    </p>
                  )}
                </div>
              ))}
            </div>
          )}
        </section>
      </div>
    </DashboardLayout>
  );
}
