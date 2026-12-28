import React, { useEffect, useState } from "react";
import { DashboardLayout } from "../components/Layout";
import { PickupTracker, StatusBadge, StatusTracker } from "../components/Status";
import { EmptyState } from "./Browse";
import ReceiptForm from "../components/ReceiptForm";
import { toast } from "sonner";
import { Star, Truck, Package, ShieldCheck, Search } from "lucide-react";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { formatQuantity } from "../lib/format";

const REQUEST_STATUSES = ["pending", "accepted", "in_progress", "completed", "rejected", "cancelled"];

export default function MyRequests() {
  const { t, lang } = useLang();
  const [items, setItems] = useState([]);
  const [dailyLimit, setDailyLimit] = useState(null);
  const [loading, setLoading] = useState(true);
  const [scope, setScope] = useState("all");
  const [filters, setFilters] = useState({ q: "", status: "", type: "" });

  const load = async (nextScope = scope, nextFilters = filters) => {
    setLoading(true);
    try {
      const params = {};
      if (nextScope !== "all") params.scope = nextScope;
      if (nextFilters.q.trim()) params.q = nextFilters.q.trim();
      if (nextFilters.status) params.status = nextFilters.status;
      if (nextFilters.type) params.type = nextFilters.type;

      const [reqsRes, limitRes] = await Promise.all([
        api.get("/requests/mine", { params }),
        api.get("/beneficiary/daily-limit").catch(() => ({ data: null })),
      ]);
      setItems(reqsRes.data);
      if (limitRes.data) setDailyLimit(limitRes.data);
    } catch {
      toast.error(t("donor_load_failed"));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load("all", filters);
    // eslint-disable-next-line
  }, []);

  async function change(id, action, payload = {}) {
    if (action === "cancel" && !window.confirm(t("benefit_cancel_confirm"))) return;
    try {
      const { data } = await api.patch("/requests/" + id + "/" + action, payload);
      setItems((rows) => rows.map((row) => (row.id === data.id ? data : row)));
      api.get("/beneficiary/daily-limit").then(({ data: lim }) => setDailyLimit(lim)).catch(() => {});
      toast.success(t("benefit_updated"));
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    }
  }

  async function submitRating(id, rating, feedback) {
    const { data } = await api.post(`/requests/${id}/rating`, { rating, feedback });
    setItems((rows) => rows.map((row) => (row.id === data.id ? data : row)));
    toast.success(t("rate_saved"));
  }

  const switchScope = (nextScope) => {
    setScope(nextScope);
    const nextFilters = { ...filters, status: "" };
    setFilters(nextFilters);
    load(nextScope, nextFilters);
  };

  return (
    <DashboardLayout role="beneficiary">
      <div className="flex items-end justify-between gap-4 flex-wrap mb-6">
        <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("my_requests")}</h1>
      </div>

      {dailyLimit && (
        <div className="mb-6 rounded-2xl border border-blue-100 bg-blue-50/70 p-4 text-sm text-blue-900" data-testid="my-requests-daily-limit">
          <div className="flex items-center justify-between gap-3 flex-wrap">
            <span className="inline-flex items-center gap-2 font-semibold">
              <ShieldCheck size={17} className="text-blue-600" />
              {t("daily_limit_title")} ({t("beneficiary_type_" + dailyLimit.beneficiary_type)})
            </span>
            {dailyLimit.effective_limit != null ? (
              <div className="flex items-center gap-4 flex-wrap text-xs">
                <span>{t("effective_limit")}: <strong>{dailyLimit.effective_limit}</strong> {t("donation_unit_meal")}</span>
                <span>{t("daily_limit_used")}: <strong>{dailyLimit.used_today}</strong></span>
                <span>{t("daily_limit_remaining")}: <strong className={dailyLimit.remaining_today === 0 ? "text-rose-700" : "text-emerald-700"}>{dailyLimit.remaining_today}</strong></span>
              </div>
            ) : (
              <span className="text-xs text-blue-700">{t("daily_limit_unlimited")}</span>
            )}
          </div>
        </div>
      )}

      <div className="flex items-center gap-2 flex-wrap mb-4" role="tablist">
        {[
          { key: "all", label: t("requests_tab_all") },
          { key: "active", label: t("requests_tab_active") },
          { key: "history", label: t("requests_tab_history") },
        ].map((tabItem) => (
          <button
            key={tabItem.key}
            type="button"
            role="tab"
            aria-selected={scope === tabItem.key}
            onClick={() => switchScope(tabItem.key)}
            className={`px-4 py-2 rounded-xl text-sm font-medium transition-colors ${
              scope === tabItem.key
                ? "bg-rose-500 text-white"
                : "bg-white border border-gray-200 text-gray-700 hover:bg-gray-50"
            }`}
            data-testid={`requests-tab-${tabItem.key}`}
          >
            {tabItem.label}
          </button>
        ))}
      </div>

      <form
        onSubmit={(e) => { e.preventDefault(); load(scope, filters); }}
        className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm mb-6 grid sm:grid-cols-3 gap-3"
      >
        <div className="relative">
          <Search size={16} className="absolute top-1/2 -translate-y-1/2 start-3 text-gray-400" />
          <input
            value={filters.q}
            onChange={(e) => setFilters({ ...filters, q: e.target.value })}
            placeholder={t("search_placeholder")}
            className="w-full rounded-xl border border-gray-200 ps-9 pe-3 py-2 text-sm"
            data-testid="my-reqs-search"
          />
        </div>
        <select
          value={filters.status}
          onChange={(e) => {
            const next = { ...filters, status: e.target.value };
            setFilters(next);
            load(scope, next);
          }}
          className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
          data-testid="my-reqs-status"
        >
          <option value="">{t("donor_filter_all_statuses")}</option>
          {REQUEST_STATUSES.map((s) => (
            <option key={s} value={s}>{t("request_state_" + s)}</option>
          ))}
        </select>
        <select
          value={filters.type}
          onChange={(e) => {
            const next = { ...filters, type: e.target.value };
            setFilters(next);
            load(scope, next);
          }}
          className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
          data-testid="my-reqs-type"
        >
          <option value="">{t("donor_filter_all_request_types")}</option>
          <option value="pickup">{t("pickup")}</option>
          <option value="delivery">{t("delivery")}</option>
        </select>
      </form>

      {loading ? (
        <div className="py-20 text-center text-gray-400">...</div>
      ) : items.length === 0 ? (
        <EmptyState text={t("no_data")} />
      ) : (
        <div className="space-y-4" data-testid="requests-list">
          {items.map((r) => {
            const deliveryStage = r.delivery_status || (r.status === "completed" ? "delivered" : r.status);
            const showDeliveryTrack = r.type === "delivery" && ["accepted", "in_progress", "completed"].includes(r.status);
            const showPickupTrack = r.type === "pickup" && ["pending", "accepted", "completed"].includes(r.status);

            return (
              <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6" data-testid={`request-${r.id}`}>
                <div className="flex items-start gap-5">
                  <div className="w-24 h-24 rounded-xl bg-gray-100 overflow-hidden shrink-0">
                    {r.food_image && <img src={r.food_image} alt="" className="w-full h-full object-cover" />}
                  </div>
                  <div className="flex-1 min-w-0">
                    <div className="flex items-center gap-2.5 flex-wrap">
                      <h3 className="font-semibold text-gray-900">{r.food_title}</h3>
                      <StatusBadge status={r.status} />
                      <span className="text-xs px-2.5 py-0.5 rounded-full bg-gray-100 text-gray-600">{t(r.type)}</span>
                    </div>
                    <p className="text-sm text-gray-500 mt-1">
                      {t("from")}: {r.restaurant_name}
                      {r.delivery_address && <> · {r.delivery_address}</>}
                    </p>
                    <p className="text-xs text-gray-400 mt-1">
                      {t("requested_on")}: {new Date(r.created_at).toLocaleString(lang === "ar" ? "ar-EG" : "en-US")}
                    </p>
                    {r.requested_quantity != null && (
                      <p className="text-sm text-gray-700 mt-1.5">
                        {t("benefit_quantity")}: <strong>{formatQuantity(r.requested_quantity)} {r.unit ? t("donation_unit_" + r.unit) : ""}</strong>
                        {r.received_quantity != null && Number(r.received_quantity) > 0 && (
                          <> · {t("donation_received_quantity")}: <strong className="text-emerald-700">{formatQuantity(r.received_quantity)} {r.unit ? t("donation_unit_" + r.unit) : ""}</strong></>
                        )}
                      </p>
                    )}
                    {r.rejection_reason && <p className="text-sm text-rose-700 mt-1">{t("rejection_reason")}: {r.rejection_reason}</p>}
                  </div>
                </div>

                {["pending", "accepted", "in_progress"].includes(r.status) && r.delivery_status !== "picked_up" && (
                  <button type="button" className="mt-3 text-sm text-rose-700 underline" onClick={() => change(r.id, "cancel")}>
                    {t("benefit_cancel")}
                  </button>
                )}

                {r.type === "pickup" && r.status === "accepted" && (
                  <div className="mt-4">
                    <ReceiptForm
                      benefit={r}
                      action={t("confirm_receipt")}
                      onSave={(payload) => change(r.id, "receive", payload)}
                    />
                  </div>
                )}

                {showDeliveryTrack && (
                  <div className="mt-5 pt-5 border-t border-gray-100 space-y-3">
                    <div className="flex items-center justify-between flex-wrap gap-2 text-xs">
                      <span className="font-semibold text-gray-700 inline-flex items-center gap-1.5">
                        <Truck size={14} className="text-rose-500" /> {t("donor_delivery_tracking")}
                      </span>
                      <span className="text-gray-600">
                        {r.volunteer_name ? (
                          <>{t("volunteer")}: <strong className="text-gray-900">{r.volunteer_name}</strong></>
                        ) : (
                          <span className="text-amber-700 font-medium">{t("donor_awaiting_volunteer")}</span>
                        )}
                      </span>
                    </div>
                    <StatusTracker status={deliveryStage} />
                  </div>
                )}

                {showPickupTrack && (
                  <div className="mt-5 pt-5 border-t border-gray-100 space-y-3">
                    <div className="text-xs font-semibold text-gray-700 inline-flex items-center gap-1.5">
                      <Package size={14} className="text-emerald-600" /> {t("donor_pickup_tracking")}
                    </div>
                    <PickupTracker status={r.status} />
                  </div>
                )}

                {r.rating ? (
                  <div className="mt-5 pt-4 border-t border-gray-100" data-testid={`rating-display-${r.id}`}>
                    <div className="rounded-xl bg-amber-50/70 border border-amber-200/80 p-3.5 text-sm space-y-1.5">
                      <div className="flex items-center gap-2">
                        <span className="font-semibold text-amber-900">{t("service_rating")}:</span>
                        <span className="inline-flex items-center gap-0.5">
                          {[1, 2, 3, 4, 5].map((star) => (
                            <Star
                              key={star}
                              size={15}
                              className={star <= r.rating.rating ? "fill-amber-400 text-amber-500" : "text-gray-300"}
                            />
                          ))}
                        </span>
                        <span className="text-xs font-medium text-amber-800">({r.rating.rating}/5)</span>
                      </div>
                      {r.rating.feedback && (
                        <p className="text-xs text-gray-700">
                          <strong>{t("rate_feedback_label")}:</strong> {r.rating.feedback}
                        </p>
                      )}
                    </div>
                  </div>
                ) : r.can_rate && (
                  <RatingForm requestId={r.id} onSubmit={submitRating} />
                )}
              </div>
            );
          })}
        </div>
      )}
    </DashboardLayout>
  );
}

function RatingForm({ requestId, onSubmit }) {
  const { t } = useLang();
  const [stars, setStars] = useState(0);
  const [hover, setHover] = useState(0);
  const [feedback, setFeedback] = useState("");
  const [busy, setBusy] = useState(false);

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!stars) {
      toast.error(t("rate_choose_stars"));
      return;
    }
    setBusy(true);
    try {
      await onSubmit(requestId, stars, feedback);
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form
      onSubmit={handleSubmit}
      className="mt-5 pt-4 border-t border-gray-100 space-y-3"
      data-testid={`rating-form-${requestId}`}
    >
      <div className="text-sm font-semibold text-gray-900">{t("rate_service")}</div>
      <p className="text-xs text-gray-500">{t("rate_service_prompt")}</p>
      <div className="flex items-center gap-1.5">
        {[1, 2, 3, 4, 5].map((n) => (
          <button
            key={n}
            type="button"
            onClick={() => setStars(n)}
            onMouseEnter={() => setHover(n)}
            onMouseLeave={() => setHover(0)}
            className="p-1 rounded-lg hover:bg-amber-50 transition-colors"
            aria-label={`${n} / 5`}
            data-testid={`star-${requestId}-${n}`}
          >
            <Star
              size={22}
              className={(hover || stars) >= n ? "fill-amber-400 text-amber-500" : "text-gray-300"}
            />
          </button>
        ))}
        {stars > 0 && <span className="text-xs font-medium text-amber-700 ms-1">{stars} / 5</span>}
      </div>
      <textarea
        rows={2}
        maxLength={1000}
        value={feedback}
        onChange={(e) => setFeedback(e.target.value)}
        placeholder={t("rate_feedback_placeholder")}
        className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:border-rose-400 focus:ring-2 focus:ring-rose-200 outline-none resize-none"
        data-testid={`feedback-${requestId}`}
      />
      <button
        type="submit"
        disabled={busy}
        className="rounded-xl bg-rose-500 hover:bg-rose-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-60"
        data-testid={`rate-submit-${requestId}`}
      >
        {busy ? "..." : t("rate_submit")}
      </button>
    </form>
  );
}
