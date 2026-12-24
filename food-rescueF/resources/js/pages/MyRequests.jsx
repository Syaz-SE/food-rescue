import React, { useEffect, useState } from "react";
import { ShieldCheck, Star, MessageSquare, Clock } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { FourStageTracker, StatusBadge } from "../components/Status";
import { EmptyState } from "./Browse";
import ReceiptForm from "../components/ReceiptForm";
import { toast } from "sonner";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

export default function MyRequests() {
  const { t, lang } = useLang();
  const { user } = useAuth();
  const [activeTab, setActiveTab] = useState("requests");
  const [items, setItems] = useState([]);
  const [summary, setSummary] = useState(user?.daily_benefit_summary ?? null);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [type, setType] = useState("");
  const [loading, setLoading] = useState(true);
  const [handoverOtps, setHandoverOtps] = useState({});
  const [ratingDrafts, setRatingDrafts] = useState({});
  const [ratingBusy, setRatingBusy] = useState(null);

  // Feedback tab state
  const [feedbackList, setFeedbackList] = useState([]);
  const [feedbackLoading, setFeedbackLoading] = useState(false);
  const [fbSubject, setFbSubject] = useState("");
  const [fbMessage, setFbMessage] = useState("");
  const [fbRequestId, setFbRequestId] = useState("");
  const [fbSubmitting, setFbSubmitting] = useState(false);

  const revealOtp = async (requestId) => {
    try {
      const { data } = await api.get(`/requests/${requestId}/handover-otp`);
      setHandoverOtps((prev) => ({ ...prev, [requestId]: data }));
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    }
  };

  const fetchRequests = (targetPage = page) => {
    setLoading(true);
    const params = { paginate: 1, page: targetPage, per_page: 10 };
    if (q.trim()) params.q = q.trim();
    if (status) params.status = status;
    if (type) params.type = type;

    api.get("/requests/mine", { params })
      .then(({ data }) => {
        if (Array.isArray(data)) {
          setItems(data);
          setLastPage(1);
          setTotal(data.length);
        } else {
          setItems(data.data || []);
          setPage(data.current_page || 1);
          setLastPage(data.last_page || 1);
          setTotal(data.total || 0);
          if (data.daily_benefit_summary) {
            setSummary(data.daily_benefit_summary);
          }
        }
      })
      .catch(() => toast.error(t("donor_load_failed")))
      .finally(() => setLoading(false));
  };

  useEffect(() => {
    const timer = window.setTimeout(() => fetchRequests(page), 180);
    return () => window.clearTimeout(timer);
    // eslint-disable-next-line
  }, [q, status, type, page]);

  const loadFeedback = () => {
    setFeedbackLoading(true);
    api.get("/beneficiary/feedback")
      .then(({ data }) => setFeedbackList(data.data || []))
      .catch(() => toast.error(t("donor_load_failed")))
      .finally(() => setFeedbackLoading(false));
  };

  useEffect(() => {
    if (activeTab === "feedback") {
      loadFeedback();
    }
    // eslint-disable-next-line
  }, [activeTab]);

  async function change(id, action, payload = {}) {
    if (action === "cancel" && !window.confirm(t("benefit_cancel_confirm"))) return;
    try {
      const { data } = await api.patch("/requests/" + id + "/" + action, payload);
      setItems((rows) => rows.map((row) => (row.id === data.id ? data : row)));
      toast.success(t("benefit_updated"));
      api.get("/beneficiary/summary")
        .then(({ data: s }) => { if (s?.daily_benefit_summary) setSummary(s.daily_benefit_summary); })
        .catch(() => {});
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    }
  }

  async function submitRating(requestId) {
    const draft = ratingDrafts[requestId] || { rating: 5, comment: "" };
    setRatingBusy(requestId);
    try {
      const { data } = await api.post(`/requests/${requestId}/rate`, {
        rating: Number(draft.rating || 5),
        comment: draft.comment || null,
      });
      setItems((rows) => rows.map((row) => (row.id === requestId ? { ...row, rating: data, can_rate: false } : row)));
      toast.success(t("rating_submitted_success"));
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    } finally {
      setRatingBusy(null);
    }
  }

  async function submitFeedback(e) {
    e.preventDefault();
    if (!fbSubject.trim() || !fbMessage.trim()) return;
    setFbSubmitting(true);
    try {
      await api.post("/beneficiary/feedback", {
        subject: fbSubject.trim(),
        message: fbMessage.trim(),
        request_id: fbRequestId ? Number(fbRequestId) : null,
      });
      toast.success(t("feedback_submitted_success"));
      setFbSubject("");
      setFbMessage("");
      setFbRequestId("");
      loadFeedback();
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    } finally {
      setFbSubmitting(false);
    }
  }

  const formatTime = (iso) =>
    iso ? new Date(iso).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "short", timeStyle: "short" }) : null;

  return (
    <DashboardLayout role="beneficiary">
      {summary && (
        <div
          className="mb-6 rounded-2xl border border-emerald-200 bg-emerald-50/70 p-4 flex flex-wrap items-center justify-between gap-4"
          data-testid="my-requests-daily-balance"
        >
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center shrink-0">
              <ShieldCheck size={20} />
            </div>
            <div>
              <div className="text-xs font-medium text-emerald-800">{t("daily_benefit_balance")}</div>
              {summary.effective_limit === null ? (
                <div className="text-sm font-semibold text-emerald-950">{t("daily_limit_unlimited")}</div>
              ) : (
                <div className="text-sm text-emerald-950">
                  {t("daily_remaining_today")}: <strong className="text-lg">{summary.remaining_today}</strong> / {summary.effective_limit} {t("donation_unit_meal")}
                  <span className="text-xs text-emerald-800 ms-2">
                    ({t("daily_consumed_today")}: {summary.consumed_today})
                  </span>
                </div>
              )}
            </div>
          </div>
          <div className="text-xs text-emerald-800">
            {t("users_beneficiary_type")}: <strong>{t("beneficiary_type_" + (summary.beneficiary_type || "individual"))}</strong>
          </div>
        </div>
      )}

      <div className="flex flex-wrap items-end justify-between gap-4 mb-6">
        <div className="space-y-2">
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("my_requests")}</h1>
          <div className="inline-flex rounded-xl border border-gray-200 bg-white p-1 gap-1">
            <button
              type="button"
              onClick={() => setActiveTab("requests")}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-medium transition-colors ${
                activeTab === "requests" ? "bg-rose-500 text-white" : "text-gray-600 hover:bg-gray-50"
              }`}
              data-testid="tab-my-requests"
            >
              {t("feedback_tab_requests")} ({total})
            </button>
            <button
              type="button"
              onClick={() => setActiveTab("feedback")}
              className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-medium transition-colors ${
                activeTab === "feedback" ? "bg-rose-500 text-white" : "text-gray-600 hover:bg-gray-50"
              }`}
              data-testid="tab-beneficiary-feedback"
            >
              <MessageSquare size={14} /> {t("feedback_tab_send")}
            </button>
          </div>
        </div>

        {activeTab === "requests" && (
          <div className="flex flex-wrap gap-2">
            <input
              type="search"
              value={q}
              onChange={(e) => { setQ(e.target.value); setPage(1); }}
              placeholder={t("search_placeholder")}
              className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
              data-testid="my-requests-search"
            />
            <select
              value={status}
              onChange={(e) => { setStatus(e.target.value); setPage(1); }}
              className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
              data-testid="my-requests-status"
            >
              <option value="">{t("donor_filter_all_statuses")}</option>
              {["pending", "accepted", "in_progress", "completed", "rejected", "cancelled"].map((s) => (
                <option key={s} value={s}>{t("request_state_" + s)}</option>
              ))}
            </select>
            <select
              value={type}
              onChange={(e) => { setType(e.target.value); setPage(1); }}
              className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
            >
              <option value="">{t("donor_filter_all_request_types")}</option>
              <option value="pickup">{t("pickup")}</option>
              <option value="delivery">{t("delivery")}</option>
            </select>
          </div>
        )}
      </div>

      {activeTab === "feedback" ? (
        <div className="grid lg:grid-cols-2 gap-6" data-testid="beneficiary-feedback-section">
          <form onSubmit={submitFeedback} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-4">
            <h2 className="text-lg font-semibold text-gray-900">{t("feedback_to_admin")}</h2>
            <label className="block space-y-1 text-sm">
              <span className="font-medium text-gray-700">{t("feedback_subject")}</span>
              <input
                required
                minLength={3}
                maxLength={255}
                value={fbSubject}
                onChange={(e) => setFbSubject(e.target.value)}
                placeholder={t("feedback_subject_placeholder")}
                className="w-full rounded-xl border border-gray-200 px-3 py-2.5 text-sm outline-none focus:border-rose-400 focus:ring-2 focus:ring-rose-200"
                data-testid="feedback-subject-input"
              />
            </label>
            <label className="block space-y-1 text-sm">
              <span className="font-medium text-gray-700">{t("feedback_related_request")}</span>
              <select
                value={fbRequestId}
                onChange={(e) => setFbRequestId(e.target.value)}
                className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm"
                data-testid="feedback-request-select"
              >
                <option value="">{t("feedback_no_request")}</option>
                {items.map((r) => (
                  <option key={r.id} value={r.id}>#{r.id} — {r.food_title}</option>
                ))}
              </select>
            </label>
            <label className="block space-y-1 text-sm">
              <span className="font-medium text-gray-700">{t("feedback_message")}</span>
              <textarea
                required
                minLength={5}
                maxLength={2000}
                rows={4}
                value={fbMessage}
                onChange={(e) => setFbMessage(e.target.value)}
                placeholder={t("feedback_message_placeholder")}
                className="w-full rounded-xl border border-gray-200 px-3 py-2.5 text-sm outline-none focus:border-rose-400 focus:ring-2 focus:ring-rose-200 resize-none"
                data-testid="feedback-message-input"
              />
            </label>
            <button
              type="submit"
              disabled={fbSubmitting}
              className="rounded-xl bg-rose-500 hover:bg-rose-600 text-white px-5 py-2.5 text-sm font-medium disabled:opacity-60"
              data-testid="feedback-submit-btn"
            >
              {fbSubmitting ? "..." : t("submit_feedback")}
            </button>
          </form>

          <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-4">
            <h2 className="text-lg font-semibold text-gray-900">{t("feedback_history")}</h2>
            {feedbackLoading ? (
              <p className="text-sm text-gray-400">...</p>
            ) : feedbackList.length === 0 ? (
              <p className="text-sm text-gray-400">{t("no_data")}</p>
            ) : (
              <div className="space-y-3" data-testid="beneficiary-feedback-list">
                {feedbackList.map((fb) => (
                  <div key={fb.id} className="rounded-xl border border-gray-100 bg-gray-50/70 p-4 space-y-1.5">
                    <div className="flex items-center justify-between gap-2">
                      <span className="font-medium text-sm text-gray-900">{fb.subject}</span>
                      <span className={`px-2.5 py-0.5 rounded-full text-xs font-medium ${
                        fb.status === "resolved"
                          ? "bg-emerald-100 text-emerald-800"
                          : fb.status === "reviewed"
                          ? "bg-blue-100 text-blue-800"
                          : "bg-amber-100 text-amber-800"
                      }`}>
                        {t("feedback_status_" + fb.status)}
                      </span>
                    </div>
                    <p className="text-xs text-gray-600 whitespace-pre-line">{fb.message}</p>
                    {fb.food_title && <p className="text-[11px] text-gray-500">#{fb.request_id} · {fb.food_title}</p>}
                    {fb.admin_response && (
                      <div className="mt-2 rounded-lg bg-white border border-emerald-200 p-2.5 text-xs text-emerald-950">
                        <span className="font-semibold block">{t("feedback_admin_response")}:</span>
                        <span>{fb.admin_response}</span>
                      </div>
                    )}
                    <p className="text-[11px] text-gray-400">{formatTime(fb.created_at)}</p>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      ) : loading ? (
        <div className="py-20 text-center text-gray-400">...</div>
      ) : items.length === 0 ? (
        <EmptyState text={t("no_data")} />
      ) : (
        <div className="space-y-4" data-testid="requests-list">
          {items.map((r) => {
            const draft = ratingDrafts[r.id] || { rating: 5, comment: "" };
            const canCancel = r.can_cancel !== undefined
              ? r.can_cancel
              : (["pending", "accepted", "in_progress"].includes(r.status)
                && !r.handover_verified_at && !r.donor_confirmed_at
                && !["picked_up", "in_delivery", "delivered"].includes(r.delivery_status));

            return (
              <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6" data-testid={`request-${r.id}`}>
                <div className="flex items-start gap-5">
                  <div className="w-24 h-24 rounded-xl bg-gray-100 overflow-hidden shrink-0">
                    {r.food_image && <img src={r.food_image} alt="" className="w-full h-full object-cover" />}
                  </div>
                  <div className="flex-1 min-w-0">
                    <div className="flex items-center gap-3 flex-wrap">
                      <h3 className="font-semibold text-gray-900">{r.food_title}</h3>
                      <StatusBadge status={r.status} />
                      <span className="text-xs text-gray-400">{t(r.type)}</span>
                    </div>
                    <p className="text-sm text-gray-500 mt-1">
                      {t("from")}: {r.restaurant_name}
                      {r.delivery_address && <> · {r.delivery_address}</>}
                    </p>
                    <p className="text-xs text-gray-400 mt-1">
                      {t("requested_on")}: {new Date(r.created_at).toLocaleString(lang === "ar" ? "ar-EG" : "en-US")}
                    </p>
                    {r.requested_quantity != null && (
                      <p className="text-sm text-gray-700">
                        {t("benefit_quantity")}: {r.requested_quantity} {t("donation_unit_" + r.unit)}
                      </p>
                    )}
                    {r.received_quantity != null && (
                      <p className="text-sm text-gray-700">{t("donation_received_quantity")}: {r.received_quantity}</p>
                    )}
                    {r.notes && <p className="text-xs text-gray-600 mt-1">{t("notes")}: {r.notes}</p>}
                    {r.rejection_reason && <p className="text-sm text-rose-700 mt-1">{t("rejection_reason")} · {r.rejection_reason}</p>}
                  </div>
                </div>

                {canCancel && (
                  <button
                    type="button"
                    className="mt-3 text-sm text-rose-700 underline"
                    onClick={() => change(r.id, "cancel")}
                    data-testid={`cancel-request-${r.id}`}
                  >
                    {t("benefit_cancel")}
                  </button>
                )}

                {/* Self-Collection (Pickup) Handover OTP + Receipt confirmation */}
                {r.type === "pickup" && r.status === "accepted" && (
                  <div className="mt-4 space-y-3">
                    {!r.handover_verified_at && (
                      <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 flex flex-wrap items-center justify-between gap-2">
                        {handoverOtps[r.id] ? (
                          <div className="text-sm text-amber-900">
                            <span className="font-medium">{t("handover_otp_label")}: </span>
                            <code className="text-lg font-bold tracking-widest bg-white px-2.5 py-0.5 rounded-lg border border-amber-300" data-testid={`handover-otp-${r.id}`}>
                              {handoverOtps[r.id].code}
                            </code>
                            <span className="block text-xs text-amber-800 mt-1">{t("handover_otp_show_donor")}</span>
                          </div>
                        ) : (
                          <>
                            <span className="text-xs text-amber-900">{t("handover_otp_show_donor")}</span>
                            <button type="button" onClick={() => revealOtp(r.id)}
                              className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-amber-700"
                              data-testid={`show-otp-${r.id}`}>
                              {t("show_handover_otp")}
                            </button>
                          </>
                        )}
                      </div>
                    )}
                    <ReceiptForm benefit={r} action={t("confirm_receipt")} onSave={(payload) => change(r.id, "receive", payload)} />
                  </div>
                )}

                {/* Volunteer Delivery Final Receipt OTP (Scenario A — Beneficiary shows OTP to volunteer) */}
                {r.type === "delivery" && r.can_view_delivery_otp && (
                  <div className="mt-4 rounded-xl border border-indigo-200 bg-indigo-50 p-3.5 flex flex-wrap items-center justify-between gap-2" data-testid={`delivery-otp-box-${r.id}`}>
                    {handoverOtps[r.id] ? (
                      <div className="text-sm text-indigo-950">
                        <span className="font-medium">{t("delivery_otp_label")}: </span>
                        <code className="text-lg font-bold tracking-widest bg-white px-2.5 py-0.5 rounded-lg border border-indigo-300" data-testid={`delivery-otp-${r.id}`}>
                          {handoverOtps[r.id].code}
                        </code>
                        <span className="block text-xs text-indigo-800 mt-1">{t("delivery_otp_show_volunteer")}</span>
                      </div>
                    ) : (
                      <>
                        <span className="text-xs text-indigo-900">{t("delivery_otp_show_volunteer")}</span>
                        <button type="button" onClick={() => revealOtp(r.id)}
                          className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700"
                          data-testid={`show-delivery-otp-${r.id}`}>
                          {t("show_delivery_otp")}
                        </button>
                      </>
                    )}
                  </div>
                )}

                {/* Dual-Confirmation Fallback when volunteer marked delivered awaiting beneficiary confirmation */}
                {r.type === "delivery" && r.status === "in_progress" && r.volunteer_confirmed_delivery_at && !r.beneficiary_confirmed_at && (
                  <div className="mt-4 rounded-xl border border-emerald-200 bg-emerald-50/50 p-3.5 space-y-2" data-testid={`confirm-delivery-${r.id}`}>
                    <p className="text-xs font-medium text-emerald-900">{t("dual_confirm_delivery_prompt")}</p>
                    <ReceiptForm benefit={r} action={t("confirm_receipt")} onSave={(payload) => change(r.id, "receive", payload)} />
                  </div>
                )}

                {/* Unified 4-Stage Tracking + Timestamps */}
                {["accepted", "in_progress", "completed"].includes(r.status) && (
                  <div className="mt-6 pt-6 border-t border-gray-100 space-y-3">
                    <FourStageTracker stage={r.tracking_stage} collectionMethod={r.type} />
                    {r.tracking_timeline && (
                      <div className="flex flex-wrap gap-x-5 gap-y-1 text-[11px] text-gray-500">
                        {r.tracking_timeline.reserved_at && (
                          <span className="inline-flex items-center gap-1">
                            <Clock size={11} /> {t("stage_reserved")}: {formatTime(r.tracking_timeline.reserved_at)}
                          </span>
                        )}
                        {r.tracking_timeline.received_from_donor_at && (
                          <span className="inline-flex items-center gap-1">
                            <Clock size={11} /> {t("stage_received_from_donor")}: {formatTime(r.tracking_timeline.received_from_donor_at)}
                          </span>
                        )}
                        {r.type === "delivery" && r.tracking_timeline.in_delivery_at && (
                          <span className="inline-flex items-center gap-1">
                            <Clock size={11} /> {t("stage_in_delivery")}: {formatTime(r.tracking_timeline.in_delivery_at)}
                          </span>
                        )}
                        {r.tracking_timeline.delivered_to_beneficiary_at && (
                          <span className="inline-flex items-center gap-1">
                            <Clock size={11} /> {t("stage_delivered_to_beneficiary")}: {formatTime(r.tracking_timeline.delivered_to_beneficiary_at)}
                          </span>
                        )}
                      </div>
                    )}
                  </div>
                )}

                {/* Service Rating (Requirement 4.1 — Allowed ONLY after Completed/Delivered) */}
                {r.status === "completed" && (
                  <div className="mt-4 pt-4 border-t border-gray-100">
                    {r.rating ? (
                      <div className="rounded-xl bg-amber-50/70 border border-amber-200 px-4 py-3 text-sm" data-testid={`rating-display-${r.id}`}>
                        <div className="flex items-center gap-2">
                          <span className="font-medium text-amber-950">{t("your_rating")}:</span>
                          <span className="inline-flex items-center gap-0.5 text-amber-500">
                            {[1, 2, 3, 4, 5].map((n) => (
                              <Star key={n} size={15} fill={n <= r.rating.rating ? "currentColor" : "none"} />
                            ))}
                          </span>
                          <span className="text-xs font-semibold text-amber-900">({r.rating.rating}/5)</span>
                        </div>
                        {r.rating.comment && <p className="text-xs text-amber-900 mt-1">{r.rating.comment}</p>}
                      </div>
                    ) : (
                      <div className="rounded-xl bg-gray-50 border border-gray-200 p-4 space-y-3" data-testid={`rating-form-${r.id}`}>
                        <div className="text-sm font-medium text-gray-800">{t("rate_experience")}</div>
                        <div className="flex items-center gap-1">
                          {[1, 2, 3, 4, 5].map((star) => (
                            <button
                              key={star}
                              type="button"
                              onClick={() => setRatingDrafts((prev) => ({ ...prev, [r.id]: { ...draft, rating: star } }))}
                              className={`p-1 rounded-lg transition-colors ${star <= draft.rating ? "text-amber-500" : "text-gray-300 hover:text-amber-300"}`}
                              aria-label={`${star} stars`}
                              data-testid={`rate-star-${r.id}-${star}`}
                            >
                              <Star size={20} fill={star <= draft.rating ? "currentColor" : "none"} />
                            </button>
                          ))}
                          <span className="text-xs text-gray-600 ms-2">{draft.rating} / 5</span>
                        </div>
                        <input
                          value={draft.comment}
                          onChange={(e) => setRatingDrafts((prev) => ({ ...prev, [r.id]: { ...draft, comment: e.target.value } }))}
                          placeholder={t("rating_comment_placeholder")}
                          maxLength={1000}
                          className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm outline-none focus:border-rose-400"
                          data-testid={`rate-comment-${r.id}`}
                        />
                        <button
                          type="button"
                          disabled={ratingBusy === r.id}
                          onClick={() => submitRating(r.id)}
                          className="rounded-xl bg-rose-500 hover:bg-rose-600 text-white px-4 py-2 text-xs font-medium disabled:opacity-50"
                          data-testid={`rate-submit-${r.id}`}
                        >
                          {ratingBusy === r.id ? "..." : t("submit_rating")}
                        </button>
                      </div>
                    )}
                  </div>
                )}
              </div>
            );
          })}

          {lastPage > 1 && (
            <div className="flex items-center justify-between pt-4" data-testid="requests-pagination">
              <button
                type="button"
                disabled={page <= 1}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
                className="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40"
              >
                {t("pagination_previous")}
              </button>
              <span className="text-xs text-gray-500">
                {t("pagination_page_of")} {page} / {lastPage}
              </span>
              <button
                type="button"
                disabled={page >= lastPage}
                onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
                className="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40"
              >
                {t("pagination_next")}
              </button>
            </div>
          )}
        </div>
      )}
    </DashboardLayout>
  );
}
