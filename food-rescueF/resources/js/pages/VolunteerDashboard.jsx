import React, { useEffect, useState } from "react";
import { toast } from "sonner";
import { Truck, MapPin, Package, Phone, Clock, Navigation } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { StatusBadge, StatusTracker } from "../components/Status";
import { EmptyState } from "./Browse";
import ReceiptForm from "../components/ReceiptForm";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

export default function VolunteerDashboard({ tab = "available" }) {
<<<<<<< Updated upstream
  const { t } = useLang();
=======
  const { t, lang } = useLang();
  const { user, setUser } = useAuth();
>>>>>>> Stashed changes
  const [avail, setAvail] = useState([]);
  const [mine, setMine] = useState([]);
  const [loading, setLoading] = useState(true);
<<<<<<< Updated upstream
=======
  const [togglingAvail, setTogglingAvail] = useState(false);
  const [handoverOtps, setHandoverOtps] = useState({});
  const [pickupOtpInputs, setPickupOtpInputs] = useState({});
  const [verifyingPickupId, setVerifyingPickupId] = useState(null);
  const [deliveryOtpInputs, setDeliveryOtpInputs] = useState({});
  const [verifyingDeliveryId, setVerifyingDeliveryId] = useState(null);
>>>>>>> Stashed changes

  const load = async () => {
    setLoading(true);
    try {
<<<<<<< Updated upstream
      const [a, m] = await Promise.all([api.get("/deliveries/available"), api.get("/deliveries/mine")]);
=======
      const availParams = q.trim() ? { q: q.trim() } : {};
      const mineParams = {};
      if (q.trim()) mineParams.q = q.trim();
      if (tab === "history") {
        mineParams.history = 1;
      } else if (status) {
        mineParams.status = status;
      }
      const [a, m] = await Promise.all([
        tab === "available" ? api.get("/deliveries/available", { params: availParams, signal }) : Promise.resolve({ data: [] }),
        api.get("/deliveries/mine", { params: mineParams, signal }),
      ]);
      if (signal?.aborted) return;
>>>>>>> Stashed changes
      setAvail(a.data);
      setMine(m.data);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const accept = async (id) => {
    try {
      await api.post(`/deliveries/${id}/accept`);
      toast.success("Delivery accepted");
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.detail) || err.message);
    }
  };

  const updateStatus = async (id, status, payload = {}) => {
    try {
      await api.patch(`/deliveries/${id}/status`, { status, ...payload });
      toast.success("Status updated");
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.detail ?? err.response?.data?.message));
    }
  };

<<<<<<< Updated upstream
  return (
    <DashboardLayout role="volunteer">
      <h1 className="text-3xl font-bold text-gray-900 tracking-tight mb-2">{tab === "available" ? t("available_deliveries") : t("deliveries")}</h1>
      <p className="text-gray-500 mb-8">{t("for_volunteers")}</p>
=======
  const verifyPickupOtp = async (deliveryId) => {
    const code = (pickupOtpInputs[deliveryId] || "").trim();
    if (!/^[0-9]{6}$/.test(code)) {
      toast.error(t("handover_otp_6_digits"));
      return;
    }
    setVerifyingPickupId(deliveryId);
    try {
      await api.post(`/deliveries/${deliveryId}/confirm-pickup-otp`, { otp: code });
      toast.success(t("pickup_otp_confirmed_success"));
      setPickupOtpInputs((prev) => ({ ...prev, [deliveryId]: "" }));
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || err.message);
    } finally {
      setVerifyingPickupId(null);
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

  const formatTime = (iso) =>
    iso ? new Date(iso).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "short", timeStyle: "short" }) : "—";

  const heading = tab === "available"
    ? t("available_deliveries")
    : tab === "history"
      ? t("delivery_history")
      : t("deliveries");

  const completedHistoryCount = mine.filter((d) => d.status === "delivered").length;
  const declinedHistoryCount = mine.filter((d) => ["declined", "cancelled"].includes(d.status)).length;

  return (
    <DashboardLayout role="volunteer">
      <div className="flex flex-wrap items-end justify-between gap-4 mb-6">
        <div>
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight mb-1">{heading}</h1>
          <p className="text-gray-500">{t("for_volunteers")}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            disabled={togglingAvail}
            onClick={toggleAvailability}
            className={`px-3 py-2 rounded-xl text-xs font-medium border ${
              availability === "available"
                ? "bg-emerald-50 text-emerald-800 border-emerald-200"
                : "bg-gray-100 text-gray-700 border-gray-200"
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
            className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
            data-testid="volunteer-search"
          />
          {tab === "mine" && (
            <select
              value={status}
              onChange={(e) => setStatus(e.target.value)}
              className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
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
>>>>>>> Stashed changes

      {tab === "history" && !loading && (
        <div className="grid grid-cols-2 sm:grid-cols-3 gap-4 mb-6" data-testid="volunteer-history-summary">
          <div className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm">
            <div className="text-xs text-gray-500">{t("delivery_history")}</div>
            <div className="text-2xl font-bold text-gray-900 mt-1 tabular-nums">{mine.length}</div>
          </div>
          <div className="bg-white rounded-2xl border border-emerald-200 p-4 shadow-sm">
            <div className="text-xs text-emerald-700">{t("completed_tasks_summary")}</div>
            <div className="text-2xl font-bold text-emerald-700 mt-1 tabular-nums">{completedHistoryCount}</div>
          </div>
          <div className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm">
            <div className="text-xs text-gray-500">{t("declined_tasks_summary")}</div>
            <div className="text-2xl font-bold text-gray-700 mt-1 tabular-nums">{declinedHistoryCount}</div>
          </div>
        </div>
      )}

      {loading ? (
        <div className="py-10 text-center text-gray-400">...</div>
      ) : tab === "available" ? (
        avail.length === 0 ? (
          <EmptyState text={t("no_data")} />
        ) : (
          <div className="space-y-4" data-testid="avail-deliveries">
            {avail.map((r) => (
              <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 flex items-center gap-5 flex-wrap" data-testid={`avail-${r.id}`}>
                <div className="w-14 h-14 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                  <Truck size={20} />
                </div>
                <div className="flex-1 min-w-[220px]">
                  <h3 className="font-semibold text-gray-900">{r.food_title}</h3>
                  <p className="text-sm text-gray-500 mt-1 flex items-center gap-1"><MapPin size={14} /> {t("from")}: {r.restaurant_name} ({r.food_location})</p>
                  <p className="text-sm text-gray-500 flex items-center gap-1"><MapPin size={14} /> {t("to")}: {r.delivery_address}</p>
                  {r.requested_quantity != null && (
                    <p className="text-xs text-gray-600 mt-1">
                      {t("quantity")}: <strong>{r.requested_quantity} {r.unit ? t("donation_unit_" + r.unit) : ""}</strong>
                    </p>
                  )}
                </div>
                <button
                  onClick={() => accept(r.id)}
                  className="px-5 py-2.5 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium text-sm"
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
<<<<<<< Updated upstream
        <div className="space-y-4" data-testid="mine-deliveries">
          {mine.map((r) => (
            <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6" data-testid={`mine-${r.id}`}>
              <div className="flex items-start gap-4 flex-wrap">
                <div className="w-14 h-14 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                  <Package size={20} />
                </div>
                <div className="flex-1 min-w-[200px]">
                  <div className="flex items-center gap-3 flex-wrap">
                    <h3 className="font-semibold text-gray-900">{r.request?.food_title}</h3>
                    <StatusBadge status={r.status} />
                  </div>
                  <p className="text-sm text-gray-500 mt-1">{t("from")}: {r.request?.restaurant_name}</p>
                  <p className="text-sm text-gray-500">{t("to")}: {r.request?.delivery_address}</p>
                  {r.request?.received_quantity != null && <p className="text-sm">{t("donation_received_quantity")} {r.request.received_quantity}</p>}
                </div>
                <div className="flex gap-2">
                  {r.status === "on_the_way" && (
                    <button onClick={() => updateStatus(r.id, "picked_up")} className="px-4 py-2 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-sm font-medium" data-testid={`picked-${r.id}`}>
                      {t("mark_picked_up")}
                    </button>
                  )}
                </div>
              </div>
              {r.status === "picked_up" && r.request && <div className="mt-3"><ReceiptForm benefit={r.request} action={t("mark_delivered")}
                onSave={(payload) => updateStatus(r.id, "delivered", payload)} /></div>}
              {r.status !== "cancelled" && <div className="mt-6 pt-6 border-t border-gray-100">
                <StatusTracker status={r.status} />
              </div>}
            </div>
          ))}
=======
        <div className="space-y-4" data-testid={tab === "history" ? "history-deliveries" : "mine-deliveries"}>
          {mine.map((r) => {
            const hasPickupCoords = r.pickup_latitude != null && r.pickup_longitude != null;
            const hasDeliveryCoords = r.delivery_latitude != null && r.delivery_longitude != null;
            const hasBothCoords = hasPickupCoords && hasDeliveryCoords;
            const deadlinePassed = r.status === "awaiting_acceptance" && r.acceptance_seconds_remaining != null && r.acceptance_seconds_remaining <= 0;

            return (
              <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6" data-testid={`mine-${r.id}`}>
                <div className="flex items-start gap-4 flex-wrap">
                  <div className="w-14 h-14 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                    <Package size={20} />
                  </div>
                  <div className="flex-1 min-w-[220px] space-y-1">
                    <div className="flex items-center gap-3 flex-wrap">
                      <h3 className="font-semibold text-gray-900">{r.food_title || r.request?.food_title}</h3>
                      <StatusBadge status={r.status} />
                      {r.requested_quantity != null && (
                        <span className="text-xs rounded-full bg-gray-100 text-gray-700 px-2.5 py-0.5 font-medium">
                          {r.requested_quantity} {r.unit ? t("donation_unit_" + r.unit) : ""}
                        </span>
                      )}
                      {r.route_distance_km != null && (
                        <span className="text-xs rounded-full bg-sky-50 text-sky-700 px-2.5 py-0.5 font-medium">
                          {t("route_distance_label")}: {r.route_distance_km} km
                        </span>
                      )}
                    </div>

                    {r.status === "awaiting_acceptance" && r.acceptance_deadline_at && (
                      <p className={`text-xs font-medium flex items-center gap-1 ${deadlinePassed ? "text-rose-700" : "text-amber-700"}`}>
                        <Clock size={13} />
                        {deadlinePassed
                          ? t("acceptance_expired")
                          : `${t("acceptance_deadline_label")}: ${formatTime(r.acceptance_deadline_at)}`}
                      </p>
                    )}

                    <p className="text-sm text-gray-600">
                      <span className="font-medium">{t("pickup_location_label")}:</span>{" "}
                      {r.restaurant_name || r.request?.restaurant_name} — {r.pickup_address || r.food_location || "—"}
                      {hasPickupCoords && (
                        <a
                          href={`https://www.openstreetmap.org/?mlat=${r.pickup_latitude}&mlon=${r.pickup_longitude}#map=16/${r.pickup_latitude}/${r.pickup_longitude}`}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="ms-2 text-xs text-rose-700 underline"
                        >
                          {t("open_on_map")}
                        </a>
                      )}
                    </p>

                    <p className="text-sm text-gray-600">
                      <span className="font-medium">{t("delivery_location_label")}:</span>{" "}
                      {r.beneficiary_name || r.request?.beneficiary_name} — {r.delivery_address || r.request?.delivery_address || "—"}
                      {hasDeliveryCoords && (
                        <a
                          href={`https://www.openstreetmap.org/?mlat=${r.delivery_latitude}&mlon=${r.delivery_longitude}#map=16/${r.delivery_latitude}/${r.delivery_longitude}`}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="ms-2 text-xs text-rose-700 underline"
                        >
                          {t("open_on_map")}
                        </a>
                      )}
                    </p>

                    {(r.donor_phone || r.beneficiary_phone) && (
                      <div className="flex flex-wrap gap-4 pt-1 text-xs text-gray-700" data-testid={`delivery-contacts-${r.id}`}>
                        {r.donor_phone && (
                          <span className="inline-flex items-center gap-1">
                            <Phone size={12} className="text-emerald-600" />
                            {t("donor_contact_label")}: <strong>{r.donor_contact_person || r.restaurant_name}</strong> (<bdi>{r.donor_phone}</bdi>)
                          </span>
                        )}
                        {r.beneficiary_phone && (
                          <span className="inline-flex items-center gap-1">
                            <Phone size={12} className="text-indigo-600" />
                            {t("beneficiary_contact_label")}: <strong>{r.beneficiary_name}</strong> (<bdi>{r.beneficiary_phone}</bdi>)
                          </span>
                        )}
                      </div>
                    )}

                    {hasBothCoords && !["cancelled", "declined"].includes(r.status) && (
                      <div className="pt-1 flex flex-wrap gap-3 text-xs">
                        <a
                          href={`https://www.openstreetmap.org/directions?engine=fossgis_osrm_car&route=${r.pickup_latitude},${r.pickup_longitude};${r.delivery_latitude},${r.delivery_longitude}`}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="inline-flex items-center gap-1 rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 font-medium text-sky-800 hover:bg-sky-100"
                          data-testid={`delivery-route-link-${r.id}`}
                        >
                          <Navigation size={12} /> {t("open_route_map")} (OSM)
                        </a>
                        <a
                          href={`https://www.google.com/maps/dir/?api=1&origin=${r.pickup_latitude},${r.pickup_longitude}&destination=${r.delivery_latitude},${r.delivery_longitude}&travelmode=driving`}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="inline-flex items-center gap-1 rounded-lg border border-gray-200 bg-gray-50 px-2.5 py-1 font-medium text-gray-700 hover:bg-gray-100"
                        >
                          <Navigation size={12} /> {t("open_route_map")} (Google)
                        </a>
                      </div>
                    )}

                    {r.request?.received_quantity != null && <p className="text-sm">{t("donation_received_quantity")}: {r.request.received_quantity}</p>}
                    {r.delivered_at && <p className="text-xs text-emerald-700">{t("delivered")}: {formatTime(r.delivered_at)}</p>}
                    {r.decline_reason && <p className="text-xs text-rose-700 mt-1">{r.decline_reason}</p>}
                  </div>

                  <div className="flex flex-wrap gap-2">
                    {r.status === "awaiting_acceptance" && (
                      <>
                        <button onClick={() => acceptAssignment(r.id)} disabled={deadlinePassed}
                          className="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium disabled:opacity-50">
                          {t("accept")}
                        </button>
                        <button onClick={() => declineAssignment(r.id)} className="px-4 py-2 rounded-xl border border-gray-200 hover:bg-gray-50 text-gray-700 text-sm font-medium">
                          {t("reject")}
                        </button>
                      </>
                    )}
                    {r.status === "on_the_way" && (
                      <>
                        <button type="button" onClick={() => revealOtp(r.request_id)}
                          className="px-3 py-2 rounded-xl border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-900 text-xs font-medium"
                          data-testid={`vol-show-otp-${r.request_id}`}>
                          {t("show_handover_otp")}
                        </button>
                        <button onClick={() => updateStatus(r.id, "picked_up")} className="px-4 py-2 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-sm font-medium" data-testid={`picked-${r.id}`}>
                          {t("mark_picked_up")}
                        </button>
                        <button onClick={() => declineAssignment(r.id)} className="px-4 py-2 rounded-xl border border-gray-200 hover:bg-gray-50 text-gray-700 text-sm font-medium">
                          {t("cancel")}
                        </button>
                      </>
                    )}
                    {r.status === "picked_up" && (
                      <button onClick={() => updateStatus(r.id, "in_delivery")} className="px-4 py-2 rounded-xl border border-rose-200 text-rose-700 hover:bg-rose-50 text-sm font-medium">
                        {t("delivery_state_in_delivery")}
                      </button>
                    )}
                  </div>
                </div>

                {r.status === "on_the_way" && (
                  <div className="mt-3 space-y-2">
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3 flex flex-wrap items-center gap-2" data-testid={`vol-verify-pickup-otp-${r.id}`}>
                      <span className="text-xs font-medium text-emerald-950">{t("verify_pickup_otp_label")}</span>
                      <input
                        type="text"
                        dir="ltr"
                        inputMode="numeric"
                        maxLength={6}
                        placeholder="000000"
                        value={pickupOtpInputs[r.id] || ""}
                        onChange={(e) => setPickupOtpInputs((prev) => ({ ...prev, [r.id]: e.target.value.replace(/[^0-9]/g, "") }))}
                        className="w-28 rounded-lg border border-emerald-300 bg-white px-2.5 py-1.5 text-center font-mono text-sm tracking-widest"
                        data-testid={`vol-pickup-otp-input-${r.id}`}
                      />
                      <button
                        type="button"
                        disabled={verifyingPickupId === r.id}
                        onClick={() => verifyPickupOtp(r.id)}
                        className="rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-1.5 text-xs font-medium disabled:opacity-50"
                        data-testid={`vol-pickup-otp-submit-${r.id}`}
                      >
                        {verifyingPickupId === r.id ? "..." : t("verify_pickup_otp_btn")}
                      </button>
                    </div>
                    {handoverOtps[r.request_id] && (
                      <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        <span className="font-medium">{t("handover_otp_label")}: </span>
                        <code className="text-lg font-bold tracking-widest bg-white px-2.5 py-0.5 rounded-lg border border-amber-300" data-testid={`vol-handover-otp-${r.request_id}`}>
                          {handoverOtps[r.request_id].code}
                        </code>
                        <span className="block text-xs text-amber-800 mt-1">{t("handover_otp_show_donor")}</span>
                      </div>
                    )}
                  </div>
                )}

                {["picked_up", "in_delivery"].includes(r.status) && r.request && (
                  <div className="mt-3 space-y-3">
                    <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 p-3 flex flex-wrap items-center gap-2" data-testid={`vol-verify-delivery-otp-${r.id}`}>
                      <span className="text-xs font-medium text-indigo-950">{t("verify_delivery_otp_label")}</span>
                      <input
                        type="text"
                        dir="ltr"
                        inputMode="numeric"
                        maxLength={6}
                        placeholder="000000"
                        value={deliveryOtpInputs[r.id] || ""}
                        onChange={(e) => setDeliveryOtpInputs((prev) => ({ ...prev, [r.id]: e.target.value.replace(/[^0-9]/g, "") }))}
                        className="w-28 rounded-lg border border-indigo-300 bg-white px-2.5 py-1.5 text-center font-mono text-sm tracking-widest"
                        data-testid={`vol-delivery-otp-input-${r.id}`}
                      />
                      <button
                        type="button"
                        disabled={verifyingDeliveryId === r.id}
                        onClick={() => verifyDeliveryOtp(r.id)}
                        className="rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white px-3 py-1.5 text-xs font-medium disabled:opacity-50"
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
                  <div className="mt-6 pt-6 border-t border-gray-100">
                    <StatusTracker status={r.status === "in_delivery" ? "picked_up" : r.status} />
                  </div>
                )}
              </div>
            );
          })}
>>>>>>> Stashed changes
        </div>
      )}
    </DashboardLayout>
  );
}
