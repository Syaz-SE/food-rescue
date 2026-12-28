import React, { useEffect, useState } from "react";
import { toast } from "sonner";
import { Truck, MapPin, Package } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { LoadingState } from "../components/IkramUI";
import { StatusBadge, StatusTracker } from "../components/Status";
import { EmptyState } from "./Browse";
import ReceiptForm from "../components/ReceiptForm";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

export default function VolunteerDashboard({ tab = "available" }) {
  const { t } = useLang();
  const { user, setUser } = useAuth();
  const [avail, setAvail] = useState([]);
  const [mine, setMine] = useState([]);
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [loading, setLoading] = useState(true);
  const [togglingAvail, setTogglingAvail] = useState(false);
  const [handoverOtps, setHandoverOtps] = useState({});
  const [deliveryOtpInputs, setDeliveryOtpInputs] = useState({});
  const [verifyingDeliveryId, setVerifyingDeliveryId] = useState(null);

  const revealOtp = async (requestId) => {
    try {
      const { data } = await api.get(`/requests/${requestId}/handover-otp`);
      setHandoverOtps((prev) => ({ ...prev, [requestId]: data }));
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || err.message);
    }
  };

  const availability = user?.profile?.availability_status ?? "available";

  const load = async (signal) => {
    setLoading(true);
    try {
      const availParams = q.trim() ? { q: q.trim() } : {};
      const mineParams = {};
      if (q.trim()) mineParams.q = q.trim();
      if (status) mineParams.status = status;
      const [a, m] = await Promise.all([
        api.get("/deliveries/available", { params: availParams, signal }),
        api.get("/deliveries/mine", { params: mineParams, signal }),
      ]);
      if (signal?.aborted) return;
      setAvail(a.data);
      setMine(m.data);
    } catch (err) {
      if (!signal?.aborted) {
        toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_load_failed"));
      }
    } finally {
      if (!signal?.aborted) setLoading(false);
    }
  };

  useEffect(() => {
    const controller = new AbortController();
    const timer = window.setTimeout(() => load(controller.signal), 180);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
    // eslint-disable-next-line
  }, [q, status, tab]);

  const toggleAvailability = async () => {
    const next = availability === "available" ? "unavailable" : "available";
    setTogglingAvail(true);
    try {
      const { data } = await api.patch("/volunteer/availability", { availability_status: next });
      setUser(data);
      toast.success(t("users_saved"));
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("users_save_error"));
    } finally {
      setTogglingAvail(false);
    }
  };

  const accept = async (id) => {
    try {
      await api.post(`/deliveries/${id}/accept`);
      toast.success(t("delivery_state_on_the_way"));
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.detail ?? err.response?.data?.message) || err.message);
    }
  };

  const acceptAssignment = async (deliveryId) => {
    try {
      await api.post(`/deliveries/${deliveryId}/accept-assignment`);
      toast.success(t("delivery_state_on_the_way"));
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || err.message);
    }
  };

  const declineAssignment = async (deliveryId) => {
    const reason = window.prompt(t("donor_reason"));
    if (!reason || !reason.trim()) return;
    try {
      await api.post(`/deliveries/${deliveryId}/decline-assignment`, { reason: reason.trim() });
      toast.success(t("delivery_state_declined"));
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || err.message);
    }
  };

  const updateStatus = async (id, nextStatus, payload = {}) => {
    try {
      await api.patch(`/deliveries/${id}/status`, { status: nextStatus, ...payload });
      toast.success(t("benefit_updated"));
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.detail ?? err.response?.data?.message));
    }
  };

  const verifyDeliveryOtp = async (deliveryId) => {
    const code = (deliveryOtpInputs[deliveryId] || "").trim();
    if (!/^[0-9]{6}$/.test(code)) {
      toast.error(t("handover_otp_6_digits"));
      return;
    }
    setVerifyingDeliveryId(deliveryId);
    try {
      await api.post(`/deliveries/${deliveryId}/confirm-delivery-otp`, { otp: code });
      toast.success(t("delivery_otp_confirmed_success"));
      setDeliveryOtpInputs((prev) => ({ ...prev, [deliveryId]: "" }));
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || err.message);
    } finally {
      setVerifyingDeliveryId(null);
    }
  };

  return (
    <DashboardLayout role="volunteer">
      <div className="flex flex-wrap items-end justify-between gap-4 mb-6">
        <div>
          <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep tracking-tight mb-1">
            {tab === "available" ? t("available_deliveries") : t("deliveries")}
          </h1>
          <p className="text-ikram-earth text-sm">{t("for_volunteers")}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            disabled={togglingAvail}
            onClick={toggleAvailability}
            className={`px-3.5 py-2 rounded-brand text-xs font-medium border ikram-nav-font transition-colors ${
              availability === "available"
                ? "bg-status-success-bg text-status-success border-emerald-200"
                : "bg-ikram-beige text-ikram-earth border-ikram-sage"
            }`}
            data-testid="volunteer-availability-toggle"
          >
            {t("users_availability_status")}: {t("users_value_" + availability)}
          </button>
          <input
            type="search"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={t("search_placeholder")}
            className="ikram-input w-auto px-3 py-2 text-sm"
            data-testid="volunteer-search"
          />
          {tab === "mine" && (
            <select
              value={status}
              onChange={(e) => setStatus(e.target.value)}
              className="ikram-input w-auto px-3 py-2 text-sm"
              data-testid="volunteer-status-filter"
            >
              <option value="">{t("donor_filter_all_statuses")}</option>
              {["awaiting_acceptance", "on_the_way", "picked_up", "in_delivery", "delivered", "declined", "cancelled"].map((s) => (
                <option key={s} value={s}>{t("delivery_state_" + s)}</option>
              ))}
            </select>
          )}
        </div>
      </div>

      {loading ? (
        <LoadingState />
      ) : tab === "available" ? (
        avail.length === 0 ? (
          <EmptyState text={t("no_data")} />
        ) : (
          <div className="space-y-4" data-testid="avail-deliveries">
            {avail.map((r) => (
              <div key={r.id} className="ikram-card p-5 flex items-center gap-5 flex-wrap" data-testid={`avail-${r.id}`}>
                <div className="w-14 h-14 rounded-brand bg-ikram-olive-soft text-ikram-olive border border-ikram-sage/45 flex items-center justify-center shrink-0">
                  <Truck size={20} strokeWidth={1.75} />
                </div>
                <div className="flex-1 min-w-[220px]">
                  <h3 className="font-bold font-heading text-ikram-deep">{r.food_title}</h3>
                  <p className="text-sm text-ikram-earth mt-1 flex items-center gap-1"><MapPin size={14} strokeWidth={1.75} className="text-ikram-olive" /> {t("from")}: {r.restaurant_name}</p>
                  <p className="text-sm text-ikram-earth flex items-center gap-1"><MapPin size={14} strokeWidth={1.75} className="text-ikram-olive" /> {t("to")}: {r.delivery_address}</p>
                </div>
                <button
                  onClick={() => accept(r.id)}
                  className="ikram-btn-primary px-5 py-2.5 text-sm"
                  data-testid={`accept-delivery-${r.id}`}
                >
                  {t("accept_delivery")}
                </button>
              </div>
            ))}
          </div>
        )
      ) : mine.length === 0 ? (
        <EmptyState text={t("no_data")} />
      ) : (
        <div className="space-y-4" data-testid="mine-deliveries">
          {mine.map((r) => (
            <div key={r.id} className="ikram-card p-5 sm:p-6" data-testid={`mine-${r.id}`}>
              <div className="flex items-start gap-4 flex-wrap">
                <div className="w-14 h-14 rounded-brand bg-ikram-olive-soft text-ikram-olive border border-ikram-sage/45 flex items-center justify-center shrink-0">
                  <Package size={20} strokeWidth={1.75} />
                </div>
                <div className="flex-1 min-w-[200px]">
                  <div className="flex items-center gap-3 flex-wrap">
                    <h3 className="font-bold font-heading text-ikram-deep">{r.food_title || r.request?.food_title}</h3>
                    <StatusBadge status={r.status} />
                  </div>
                  <p className="text-sm text-ikram-earth mt-1">{t("from")}: {r.restaurant_name || r.request?.restaurant_name}</p>
                  <p className="text-sm text-ikram-earth">
                    {t("to")}: {r.delivery_address || r.request?.delivery_address}
                    {r.delivery_latitude != null && r.delivery_longitude != null && (
                      <a
                        href={`https://www.openstreetmap.org/?mlat=${r.delivery_latitude}&mlon=${r.delivery_longitude}#map=16/${r.delivery_latitude}/${r.delivery_longitude}`}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="ikram-link ms-2 text-xs underline"
                      >
                        {t("open_on_map")}
                      </a>
                    )}
                  </p>
                  {r.request?.received_quantity != null && <p className="text-sm text-ikram-deep">{t("donation_received_quantity")}: {r.request.received_quantity}</p>}
                  {r.decline_reason && <p className="text-xs text-status-danger mt-1">{r.decline_reason}</p>}
                </div>
                <div className="flex flex-wrap gap-2">
                  {r.status === "awaiting_acceptance" && (
                    <>
                      <button onClick={() => acceptAssignment(r.id)} className="ikram-btn-primary px-4 py-2 text-sm">
                        {t("accept")}
                      </button>
                      <button onClick={() => declineAssignment(r.id)} className="ikram-btn-secondary px-4 py-2 text-sm">
                        {t("reject")}
                      </button>
                    </>
                  )}
                  {r.status === "on_the_way" && (
                    <>
                      <button type="button" onClick={() => revealOtp(r.request_id)}
                        className="px-3 py-2 rounded-brand border border-amber-300 bg-status-warning-bg hover:bg-amber-100/70 text-status-warning text-xs font-medium"
                        data-testid={`vol-show-otp-${r.request_id}`}>
                        {t("show_handover_otp")}
                      </button>
                      <button onClick={() => updateStatus(r.id, "picked_up")} className="ikram-btn-primary px-4 py-2 text-sm" data-testid={`picked-${r.id}`}>
                        {t("mark_picked_up")}
                      </button>
                      <button onClick={() => declineAssignment(r.id)} className="ikram-btn-secondary px-4 py-2 text-sm">
                        {t("cancel")}
                      </button>
                    </>
                  )}
                  {r.status === "picked_up" && (
                    <button onClick={() => updateStatus(r.id, "in_delivery")} className="ikram-btn-secondary px-4 py-2 text-sm">
                      {t("delivery_state_in_delivery")}
                    </button>
                  )}
                </div>
              </div>
              {r.status === "on_the_way" && handoverOtps[r.request_id] && (
                <div className="mt-3 rounded-brand border border-amber-300 bg-status-warning-bg p-3 text-sm text-ikram-deep">
                  <span className="font-medium">{t("handover_otp_label")}: </span>
                  <code dir="ltr" className="text-lg font-bold tracking-widest bg-ikram-surface px-2.5 py-0.5 rounded-brand-sm border border-amber-300" data-testid={`vol-handover-otp-${r.request_id}`}>
                    {handoverOtps[r.request_id].code}
                  </code>
                  <span className="block text-xs text-status-warning mt-1">{t("handover_otp_show_donor")}</span>
                </div>
              )}
              {["picked_up", "in_delivery"].includes(r.status) && r.request && (
                <div className="mt-3 space-y-3">
                  <div className="rounded-brand border border-ikram-olive/45 bg-ikram-olive-soft p-3 flex flex-wrap items-center gap-2" data-testid={`vol-verify-delivery-otp-${r.id}`}>
                    <span className="text-xs font-medium text-ikram-deep">{t("verify_delivery_otp_label")}</span>
                    <input
                      type="text"
                      inputMode="numeric"
                      dir="ltr"
                      maxLength={6}
                      placeholder="000000"
                      value={deliveryOtpInputs[r.id] || ""}
                      onChange={(e) => setDeliveryOtpInputs((prev) => ({ ...prev, [r.id]: e.target.value.replace(/[^0-9]/g, "") }))}
                      className="ikram-input w-28 px-2.5 py-1.5 text-center font-mono text-sm tracking-widest"
                      data-testid={`vol-delivery-otp-input-${r.id}`}
                    />
                    <button
                      type="button"
                      disabled={verifyingDeliveryId === r.id}
                      onClick={() => verifyDeliveryOtp(r.id)}
                      className="ikram-btn-primary px-3 py-1.5 text-xs"
                      data-testid={`vol-delivery-otp-submit-${r.id}`}
                    >
                      {verifyingDeliveryId === r.id ? "..." : t("verify_delivery_otp_btn")}
                    </button>
                  </div>
                  <ReceiptForm benefit={r.request} action={t("mark_delivered")}
                    onSave={(payload) => updateStatus(r.id, "delivered", payload)} />
                </div>
              )}
              {!["cancelled", "declined"].includes(r.status) && (
                <div className="mt-6 pt-6 border-t border-ikram-sage/35">
                  <StatusTracker status={r.status === "in_delivery" ? "picked_up" : r.status} />
                </div>
              )}
            </div>
          ))}
        </div>
      )}
    </DashboardLayout>
  );
}
