import React, { useEffect, useState } from "react";
import { DashboardLayout } from "../components/Layout";
import { StatusBadge, StatusTracker } from "../components/Status";
import { EmptyState } from "./Browse";
import ReceiptForm from "../components/ReceiptForm";
import { toast } from "sonner";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

export default function MyRequests() {
  const { t, lang } = useLang();
  const [items, setItems] = useState([]);
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [type, setType] = useState("");
  const [loading, setLoading] = useState(true);
  const [handoverOtps, setHandoverOtps] = useState({});

  const revealOtp = async (requestId) => {
    try {
      const { data } = await api.get(`/requests/${requestId}/handover-otp`);
      setHandoverOtps((prev) => ({ ...prev, [requestId]: data }));
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    }
  };

  useEffect(() => {
    setLoading(true);
    const timer = window.setTimeout(() => {
      const params = {};
      if (q.trim()) params.q = q.trim();
      if (status) params.status = status;
      if (type) params.type = type;
      api.get("/requests/mine", { params }).then(({ data }) => setItems(data))
        .catch(() => toast.error(t("donor_load_failed"))).finally(() => setLoading(false));
    }, 180);
    return () => window.clearTimeout(timer);
  }, [q, status, type]);

  async function change(id, action, payload = {}) {
    if (action === "cancel" && !window.confirm(t("benefit_cancel_confirm"))) return;
    try {
      const { data } = await api.patch("/requests/" + id + "/" + action, payload);
      setItems((rows) => rows.map((row) => row.id === data.id ? data : row));
      toast.success(t("benefit_updated"));
    } catch (error) {
      toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.message ?? t("donor_action_failed")));
    }
  }

  return (
    <DashboardLayout role="beneficiary">
      <div className="flex flex-wrap items-end justify-between gap-4 mb-6">
        <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("my_requests")}</h1>
        <div className="flex flex-wrap gap-2">
          <input
            type="search"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={t("search_placeholder")}
            className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
            data-testid="my-requests-search"
          />
          <select
            value={status}
            onChange={(e) => setStatus(e.target.value)}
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
            onChange={(e) => setType(e.target.value)}
            className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
          >
            <option value="">{t("donor_filter_all_request_types")}</option>
            <option value="pickup">{t("pickup")}</option>
            <option value="delivery">{t("delivery")}</option>
          </select>
        </div>
      </div>
      {loading ? (
        <div className="py-20 text-center text-gray-400">...</div>
      ) : items.length === 0 ? (
        <EmptyState text={t("no_data")} />
      ) : (
        <div className="space-y-4" data-testid="requests-list">
          {items.map((r) => (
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
                  {r.requested_quantity != null && <p className="text-sm text-gray-700">{t("benefit_quantity")} {r.requested_quantity} {t("donation_unit_" + r.unit)}</p>}
                  {r.received_quantity != null && <p className="text-sm text-gray-700">{t("donation_received_quantity")} {r.received_quantity}</p>}
                  {r.rejection_reason && <p className="text-sm text-gray-700">{t("rejection_reason")} · {r.rejection_reason}</p>}
                </div>
              </div>
              {["pending", "accepted", "in_progress"].includes(r.status) && !["picked_up", "in_delivery", "delivered"].includes(r.delivery_status) && (
                <button type="button" className="mt-3 text-sm text-rose-700 underline" onClick={() => change(r.id, "cancel")}>{t("benefit_cancel")}</button>
              )}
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
              {r.type === "delivery" && r.status === "in_progress" && r.volunteer_confirmed_delivery_at && !r.beneficiary_confirmed_at && (
                <div className="mt-4 rounded-xl border border-emerald-200 bg-emerald-50/50 p-3.5 space-y-2" data-testid={`confirm-delivery-${r.id}`}>
                  <p className="text-xs font-medium text-emerald-900">{t("dual_confirm_delivery_prompt")}</p>
                  <ReceiptForm benefit={r} action={t("confirm_receipt")} onSave={(payload) => change(r.id, "receive", payload)} />
                </div>
              )}
              {r.type === "delivery" && ["accepted", "in_progress", "completed"].includes(r.status) && (
                <div className="mt-6 pt-6 border-t border-gray-100">
                  <StatusTracker status={r.delivery_status ?? r.status} />
                </div>
              )}
            </div>
          ))}
        </div>
      )}
    </DashboardLayout>
  );
}
