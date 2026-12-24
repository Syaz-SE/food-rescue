import React, { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { toast } from "sonner";
import { Plus, Edit2, Trash2, Package, Check, X, Truck, Lock, Inbox, Clock, MapPin, ShieldCheck, AlertCircle } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { ExpirationBadge, FourStageTracker, StatusBadge } from "../components/Status";
import { DonorStatus, donorOrganizationUrl, donorRegistrationPath } from "../components/DonorRegistrationDetails";
import LocationPicker from "../components/LocationPicker";
import { EmptyState } from "./Browse";
import { useLang } from "../context/LangContext";
import { useAuth } from "../context/AuthContext";
import { api, formatApiError } from "../lib/api";

const EMPTY_FORM = {
  title: "", description: "", quantity: "", price: 0, location: "", image_url: "",
  pickup_latitude: "", pickup_longitude: "",
  category_id: "", original_quantity: "", unit: "", meal_equivalent: "",
  prep_datetime: "", expiry_datetime: "", storage_temp: "",
};

const FOOD_STATUSES = [
  "available",
  "partially_reserved",
  "reserved",
  "partially_received",
  "completed",
  "cancelled",
  "expired",
];

const REQUEST_STATUSES = ["pending", "accepted", "in_progress", "completed", "rejected", "cancelled"];

export default function RestaurantDashboard({ tab = "overview" }) {
  const { t } = useLang();
  const { user } = useAuth();
  const [registration, setRegistration] = useState(null);
  const [orgLocation, setOrgLocation] = useState({ address: "", latitude: "", longitude: "" });
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const reload = () => setAttempt((current) => current + 1);

  useEffect(() => {
    let request;
    const load = () => {
      request?.abort();
      const current = new AbortController();
      request = current;
      api.get(`${donorOrganizationUrl}/status`, { signal: current.signal }).then(({ data }) => {
        if (!current.signal.aborted) {
          setRegistration(data);
          setFailed(false);
        }
      }).catch(() => {
        if (!current.signal.aborted) {
          setRegistration(null);
          setFailed(true);
        }
      });
    };

    load();
    api.get(donorOrganizationUrl).then(({ data }) => {
      if (data?.organization) {
        setOrgLocation({
          address: data.organization.address ?? "",
          latitude: data.organization.latitude ?? "",
          longitude: data.organization.longitude ?? "",
        });
      }
    }).catch(() => {});

    const timer = window.setInterval(() => { if (!document.hidden) load(); }, 15000);
    window.addEventListener("focus", load);
    return () => {
      request?.abort();
      window.clearInterval(timer);
      window.removeEventListener("focus", load);
    };
  }, [attempt, user.id]);

  const canDonate = !!registration?.is_active && !user.needs_terms_acceptance;
  const statusMessage = registration?.review_status === "approved"
    ? (registration.is_active ? "donor_approved_notice" : "donor_deactivated_notice")
    : `donor_${registration?.review_status}_notice`;

  return (
    <DashboardLayout role="restaurant" donorOperations={canDonate}>
      {!canDonate && <h1 className="mb-5 text-3xl font-bold text-gray-900">{t("dashboard")}</h1>}
      {failed && <p role="alert" className="text-rose-700">{t("donor_load_failed")} <button type="button" onClick={reload} className="underline">{t("donor_retry")}</button></p>}
      {!registration && !failed && <p role="status" className="text-gray-600">{t("donor_loading")}</p>}
      {registration && (
        <section className={`mb-6 space-y-3 rounded-2xl border p-4 ${registration.is_active ? "border-emerald-200 bg-emerald-50" : "border-amber-200 bg-amber-50"}`}>
          <DonorStatus registration={registration} />
          <p className="text-sm text-gray-900" role="status">{t(statusMessage)}</p>
          <div className="flex flex-wrap gap-4 text-sm font-medium text-rose-700">
            <Link to={donorRegistrationPath} className="underline">{t(registration.review_status === "incomplete" ? "donor_finish_registration" : "donor_view_registration")}</Link>
            {user.needs_terms_acceptance && <Link to="/terms" className="underline">{t("review_terms")}</Link>}
            <button type="button" onClick={reload} className="underline">{t("donor_refresh_status")}</button>
          </div>
        </section>
      )}
      {canDonate && (
        <RestaurantOperations
          tab={tab}
          orgLocation={orgLocation}
          onAccessDenied={() => { setRegistration(null); reload(); }}
        />
      )}
    </DashboardLayout>
  );
}

function RestaurantOperations({ tab, orgLocation, onAccessDenied }) {
  const { t, lang } = useLang();
  const [foods, setFoods] = useState([]);
  const [reqs, setReqs] = useState([]);
  const [stats, setStats] = useState(null);
  const [showForm, setShowForm] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [form, setForm] = useState(EMPTY_FORM);
  const [structuredQuantity, setStructuredQuantity] = useState(true);
  const [catalog, setCatalog] = useState(null);
  const [catalogError, setCatalogError] = useState(false);
  const [catalogAttempt, setCatalogAttempt] = useState(0);
  const [otpInputs, setOtpInputs] = useState({});
  const [verifyingOtpId, setVerifyingOtpId] = useState(null);

  // Filters for listings & requests
  const [foodFilters, setFoodFilters] = useState({ q: "", category_id: "", status: "", expiration: "" });
  const [reqFilters, setReqFilters] = useState({ q: "", status: "", type: "", food_id: "", food_title: "" });

  const cleanParams = (obj) => Object.fromEntries(Object.entries(obj).filter(([k, v]) => k !== "food_title" && v !== ""));

  const handleError = (error) => {
    if (error.response?.data?.code === "DONOR_INACTIVE") onAccessDenied();
    else toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.detail ?? error.response?.data?.message));
  };

  const load = async (overrides = {}, signal) => {
    const fParams = cleanParams(overrides.foodFilters ?? foodFilters);
    const rParams = cleanParams(overrides.reqFilters ?? reqFilters);
    try {
      const [f, r, s] = await Promise.all([
        api.get("/food/mine", { params: fParams, signal }),
        api.get("/requests/restaurant", { params: rParams, signal }),
        api.get("/stats/restaurant", { signal }),
      ]);
      setFoods(f.data);
      setReqs(r.data);
      setStats(s.data);
    } catch (error) {
      if (!signal?.aborted) handleError(error);
    }
  };

  useEffect(() => {
    const request = new AbortController();
    load({}, request.signal);
    return () => request.abort();
    // eslint-disable-next-line
  }, []);

  useEffect(() => {
    if (catalog) return;
    const request = new AbortController();
    setCatalogError(false);
    api.get("/food/categories", { signal: request.signal })
      .then(({ data }) => { if (!request.signal.aborted) setCatalog(data); })
      .catch(() => { if (!request.signal.aborted) setCatalogError(true); });
    return () => request.abort();
  }, [catalog, catalogAttempt]);

  const submit = async (e) => {
    e.preventDefault();
    const payload = {
      ...form,
      price: parseFloat(form.price) || 0,
      pickup_latitude: form.pickup_latitude !== "" ? Number(form.pickup_latitude) : null,
      pickup_longitude: form.pickup_longitude !== "" ? Number(form.pickup_longitude) : null,
      meal_equivalent: form.meal_equivalent !== "" && form.unit !== "meal" ? Number(form.meal_equivalent) : null,
      prep_datetime: form.prep_datetime ? new Date(form.prep_datetime).toISOString() : null,
      expiry_datetime: form.expiry_datetime ? new Date(form.expiry_datetime).toISOString() : null,
    };
    if (structuredQuantity) delete payload.quantity;
    else {
      delete payload.original_quantity;
      delete payload.unit;
    }
    try {
      if (editingId) {
        await api.put(`/food/${editingId}`, payload);
        toast.success("Updated");
      } else {
        await api.post("/food", payload);
        toast.success("Listing added");
      }
      setShowForm(false);
      setEditingId(null);
      setForm(EMPTY_FORM);
      load();
    } catch (err) {
      handleError(err);
    }
  };

  const del = async (id) => {
    if (!window.confirm(t("food_cancel_confirm"))) return;
    try {
      await api.delete(`/food/${id}`);
      toast.success(t("benefit_updated"));
      load();
    } catch (error) {
      handleError(error);
    }
  };

  const requestCancellation = async (id) => {
    const reason = window.prompt(t("cancellation_request_prompt"));
    if (!reason || !reason.trim()) return;
    try {
      await api.post(`/food/${id}/cancellation-request`, { reason: reason.trim() });
      toast.success(t("cancellation_request_submitted"));
      load();
    } catch (error) {
      handleError(error);
    }
  };

  const verifyHandoverOtp = async (e, requestId) => {
    e.preventDefault();
    const otp = (otpInputs[requestId] || "").trim();
    if (!/^\d{6}$/.test(otp)) {
      toast.error(t("handover_otp_6_digits"));
      return;
    }
    setVerifyingOtpId(requestId);
    try {
      await api.post(`/requests/${requestId}/confirm-handover-otp`, { otp });
      setOtpInputs((prev) => ({ ...prev, [requestId]: "" }));
      toast.success(t("handover_confirmed_success"));
      load();
    } catch (err) {
      handleError(err);
    } finally {
      setVerifyingOtpId(null);
    }
  };

  const openCreateForm = () => {
    setEditingId(null);
    setStructuredQuantity(true);
    setForm({
      ...EMPTY_FORM,
      location: orgLocation?.address || "",
      pickup_latitude: orgLocation?.latitude ?? "",
      pickup_longitude: orgLocation?.longitude ?? "",
    });
    setShowForm(true);
  };

  const edit = (f) => {
    setEditingId(f.id);
    setStructuredQuantity(f.original_quantity != null && Boolean(f.unit));
    setForm({
      title: f.title, description: f.description, quantity: f.quantity,
      price: f.price, location: f.location, image_url: f.image_url || "",
      pickup_latitude: f.pickup_latitude ?? "", pickup_longitude: f.pickup_longitude ?? "",
      category_id: f.category_id ?? "", original_quantity: f.original_quantity ?? "", unit: f.unit ?? "",
      meal_equivalent: f.meal_equivalent ?? "",
      prep_datetime: localDateTime(f.prep_datetime), expiry_datetime: localDateTime(f.expiry_datetime),
      storage_temp: f.storage_temp ?? "",
    });
    setShowForm(true);
  };

  const decide = async (id, action) => {
    try {
      if (action === "donor-cancel" && !window.confirm(t("benefit_cancel_confirm"))) return;
      let payload;
      if (action === "reject") {
        const reason = window.prompt(t("rejection_reason"));
        if (reason === null) return;
        payload = { reason: reason.trim() || null };
      }
      await api.patch(`/requests/${id}/${action}`, payload);
      toast.success(t("benefit_updated"));
      load();
    } catch (err) {
      handleError(err);
    }
  };

  const filterRequestsByFood = (food) => {
    const next = { ...reqFilters, food_id: String(food.id), food_title: food.title };
    setReqFilters(next);
    load({ reqFilters: next });
    const el = document.getElementById("donor-requests-section");
    if (el) el.scrollIntoView({ behavior: "smooth" });
  };

  const formatNum = (val) => {
    if (val === null || val === undefined || val === "") return "0";
    return Number(val).toString();
  };

  const unitLabel = (unit) => (unit ? t("donation_unit_" + unit) : "");

  return (
    <>
      <div className="flex items-center justify-between gap-4 flex-wrap mb-8">
        <div>
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("dashboard")}</h1>
          <p className="text-gray-500 mt-1">{t("for_restaurants")}</p>
        </div>
        <button
          onClick={openCreateForm}
          className="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors"
          data-testid="add-food-btn"
        >
          <Plus size={18} /> {t("add_food")}
        </button>
      </div>

      {tab === "overview" && stats && (
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4 mb-8">
          <StatCard label={t("stats_total")} value={stats.total} />
          <StatCard label={t("stats_available")} value={stats.available} accent />
          <StatCard label={t("stats_reserved")} value={stats.reserved} />
          <StatCard label={t("stats_completed")} value={stats.completed} />
          <StatCard label={t("donor_near_expiration")} value={stats.near_expiration ?? 0} />
          <StatCard label={t("donor_active_deliveries")} value={stats.active_deliveries ?? 0} accent />
        </div>
      )}

      {(tab === "overview" || tab === "listings") && (
        <section className="mb-10">
          <div className="flex items-center justify-between flex-wrap gap-3 mb-4">
            <h2 className="text-xl font-semibold text-gray-900">{t("my_listings")}</h2>
          </div>

          <form
            onSubmit={(e) => { e.preventDefault(); load(); }}
            className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm mb-4 grid sm:grid-cols-2 lg:grid-cols-4 gap-3"
          >
            <input
              value={foodFilters.q}
              onChange={(e) => setFoodFilters({ ...foodFilters, q: e.target.value })}
              placeholder={t("search_placeholder")}
              className="rounded-xl border border-gray-200 px-3 py-2 text-sm"
              data-testid="donor-foods-search"
            />
            <select
              value={foodFilters.category_id}
              onChange={(e) => {
                const next = { ...foodFilters, category_id: e.target.value };
                setFoodFilters(next);
                load({ foodFilters: next });
              }}
              className="rounded-xl border border-gray-200 px-3 py-2 text-sm bg-white"
              data-testid="donor-foods-category"
            >
              <option value="">{t("donor_all_categories")}</option>
              {catalog?.categories.map((c) => (
                <option key={c.category_id} value={c.category_id}>{lang === "ar" ? c.category_name_ar : c.category_name}</option>
              ))}
            </select>
            <select
              value={foodFilters.status}
              onChange={(e) => {
                const next = { ...foodFilters, status: e.target.value };
                setFoodFilters(next);
                load({ foodFilters: next });
              }}
              className="rounded-xl border border-gray-200 px-3 py-2 text-sm bg-white"
              data-testid="donor-foods-status"
            >
              <option value="">{t("donor_filter_all_statuses")}</option>
              {FOOD_STATUSES.map((s) => (
                <option key={s} value={s}>{t("food_state_" + s)}</option>
              ))}
            </select>
            <select
              value={foodFilters.expiration}
              onChange={(e) => {
                const next = { ...foodFilters, expiration: e.target.value };
                setFoodFilters(next);
                load({ foodFilters: next });
              }}
              className="rounded-xl border border-gray-200 px-3 py-2 text-sm bg-white"
              data-testid="donor-foods-expiration"
            >
              <option value="">{t("donor_all_expirations")}</option>
              <option value="valid">{t("expiration_valid")}</option>
              <option value="near_expiration">{t("expiration_near_expiration")}</option>
              <option value="expired">{t("expiration_expired")}</option>
            </select>
          </form>

          {foods.length === 0 ? (
            <EmptyState text={t("no_data")} />
          ) : (
            <div className="bg-white rounded-2xl border border-gray-100 overflow-x-auto shadow-sm">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-gray-500 uppercase text-xs tracking-wider">
                  <tr>
                    <th className="p-4 text-start">{t("title")}</th>
                    <th className="p-4 text-start">{t("donor_remaining_short")} / {t("quantity")}</th>
                    <th className="p-4 text-start">{t("expiration_condition")}</th>
                    <th className="p-4 text-start">{t("location")}</th>
                    <th className="p-4 text-start">{t("status")}</th>
                    <th className="p-4 text-end">{t("actions")}</th>
                  </tr>
                </thead>
                <tbody>
                  {foods.map((f) => {
                    const orig = f.original_quantity != null ? Number(f.original_quantity) : null;
                    const rem = f.remaining_quantity != null ? Number(f.remaining_quantity) : orig;
                    const resv = f.reserved_quantity != null ? Number(f.reserved_quantity) : 0;
                    const col = f.collected_quantity != null ? Number(f.collected_quantity) : 0;
                    const rec = f.received_quantity != null ? Number(f.received_quantity) : 0;
                    const recPct = orig && orig > 0 ? Math.min(100, Math.round((rec / orig) * 100)) : 0;
                    const resvPct = orig && orig > 0 ? Math.min(100 - recPct, Math.round((resv / orig) * 100)) : 0;
                    const editable = f.can_edit !== undefined ? f.can_edit : (f.status === "available" && resv === 0 && rec === 0);
                    const canDirectCancel = f.can_direct_cancel !== undefined ? f.can_direct_cancel : (f.status === "available" && resv === 0 && rec === 0);
                    const needsCancelRequest = !canDirectCancel && !["cancelled", "completed"].includes(f.status);

                    return (
                      <tr key={f.id} className="border-t border-gray-100 hover:bg-gray-50/50" data-testid={`listing-${f.id}`}>
                        <td className="p-4">
                          <div className="font-medium text-gray-900">{f.title}</div>
                          <div className="flex items-center gap-2 flex-wrap mt-1">
                            {f.category && (
                              <span className="text-[11px] px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 font-medium">
                                {lang === "ar" ? f.category.category_name_ar : f.category.category_name}
                              </span>
                            )}
                            {typeof f.requests_count === "number" && f.requests_count > 0 && (
                              <button
                                type="button"
                                onClick={() => filterRequestsByFood(f)}
                                className="text-[11px] text-blue-700 hover:underline inline-flex items-center gap-1"
                              >
                                <Inbox size={12} /> {f.requests_count} {t("donor_requests_count")}
                              </button>
                            )}
                          </div>
                        </td>
                        <td className="p-4 min-w-[200px]">
                          {orig != null ? (
                            <div className="space-y-1.5">
                              <div className="text-gray-900 font-semibold">
                                {formatNum(rem)} / {formatNum(orig)} {unitLabel(f.unit)}
                              </div>
                              <div className="w-full h-1.5 bg-gray-100 rounded-full overflow-hidden flex">
                                {recPct > 0 && <div className="bg-emerald-500 h-full" style={{ width: `${recPct}%` }} />}
                                {resvPct > 0 && <div className="bg-amber-400 h-full" style={{ width: `${resvPct}%` }} />}
                              </div>
                              <div className="grid grid-cols-2 gap-x-3 gap-y-0.5 text-[11px] text-gray-600">
                                <span>{t("donor_remaining_short")}: <strong className="text-gray-900">{formatNum(rem)}</strong></span>
                                <span>{t("donor_reserved_short")}: <strong className="text-amber-700">{formatNum(resv)}</strong></span>
                                <span>{t("donation_collected_quantity")}: <strong className="text-indigo-700">{formatNum(col)}</strong></span>
                                <span>{t("donor_received_short")}: <strong className="text-emerald-700">{formatNum(rec)}</strong></span>
                              </div>
                              {f.meal_equivalent != null && f.unit !== "meal" && (
                                <div className="text-[11px] text-rose-700 font-medium">
                                  ≈ {formatNum(f.meal_equivalent)} {t("donation_unit_meal")}
                                </div>
                              )}
                            </div>
                          ) : (
                            <span className="text-gray-600">{f.quantity}</span>
                          )}
                        </td>
                        <td className="p-4">
                          <div className="flex flex-col gap-1 items-start">
                            <ExpirationBadge condition={f.expiration_condition} secondsUntilExpiry={f.seconds_until_expiry} />
                            {f.expiry_datetime ? (
                              <span className="text-[11px] text-gray-500 inline-flex items-center gap-1">
                                <Clock size={11} />
                                {new Date(f.expiry_datetime).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "short", timeStyle: "short" })}
                              </span>
                            ) : (
                              <span className="text-[11px] text-gray-400">{t("expiration_unknown")}</span>
                            )}
                          </div>
                        </td>
                        <td className="p-4 text-gray-600">
                          <span className="inline-flex items-center gap-1"><MapPin size={13} className="text-gray-400 shrink-0" /> {f.location}</span>
                        </td>
                        <td className="p-4"><StatusBadge donation status={f.status} /></td>
                        <td className="p-4 text-end">
                          <div className="inline-flex items-center gap-1.5">
                            {editable ? (
                              <button onClick={() => edit(f)} className="p-2 rounded-lg text-gray-500 hover:text-rose-600 hover:bg-rose-50" title={t("edit")} data-testid={`edit-${f.id}`}>
                                <Edit2 size={16} />
                              </button>
                            ) : (
                              <span className="p-2 text-gray-300" title={t("donor_locked_after_receipt")}>
                                <Lock size={15} />
                              </span>
                            )}
                            {canDirectCancel && (
                              <button onClick={() => del(f.id)} className="p-2 rounded-lg text-gray-500 hover:text-rose-600 hover:bg-rose-50" title={t("cancel")} data-testid={`delete-${f.id}`}>
                                <Trash2 size={16} />
                              </button>
                            )}
                            {needsCancelRequest && (
                              f.pending_cancellation_request ? (
                                <span className="inline-flex items-center gap-1 rounded-full bg-amber-50 border border-amber-200 px-2.5 py-1 text-[11px] font-medium text-amber-800">
                                  <AlertCircle size={12} /> {t("cancellation_request_pending")}
                                </span>
                              ) : (
                                <button type="button" onClick={() => requestCancellation(f.id)}
                                  className="px-2.5 py-1.5 rounded-lg border border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100 text-xs font-medium"
                                  data-testid={`request-cancel-${f.id}`}>
                                  {t("request_cancellation")}
                                </button>
                              )
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </section>
      )}

      {(tab === "overview" || tab === "requests") && (
        <section id="donor-requests-section">
          <div className="flex items-center justify-between flex-wrap gap-3 mb-4">
            <h2 className="text-xl font-semibold text-gray-900">{t("requests_inbox")}</h2>
            {reqFilters.food_id && (
              <div className="inline-flex items-center gap-2 text-xs bg-rose-50 text-rose-700 border border-rose-200 px-3 py-1.5 rounded-full">
                <span>{t("donor_filtered_by_food")}: <strong>{reqFilters.food_title}</strong></span>
                <button
                  type="button"
                  onClick={() => {
                    const next = { ...reqFilters, food_id: "", food_title: "" };
                    setReqFilters(next);
                    load({ reqFilters: next });
                  }}
                  className="underline font-semibold"
                >
                  {t("donor_clear_food_filter")}
                </button>
              </div>
            )}
          </div>

          <form
            onSubmit={(e) => { e.preventDefault(); load(); }}
            className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm mb-4 grid sm:grid-cols-3 gap-3"
          >
            <input
              value={reqFilters.q}
              onChange={(e) => setReqFilters({ ...reqFilters, q: e.target.value })}
              placeholder={t("benefit_search")}
              className="rounded-xl border border-gray-200 px-3 py-2 text-sm"
              data-testid="donor-reqs-search"
            />
            <select
              value={reqFilters.status}
              onChange={(e) => {
                const next = { ...reqFilters, status: e.target.value };
                setReqFilters(next);
                load({ reqFilters: next });
              }}
              className="rounded-xl border border-gray-200 px-3 py-2 text-sm bg-white"
              data-testid="donor-reqs-status"
            >
              <option value="">{t("donor_filter_all_statuses")}</option>
              {REQUEST_STATUSES.map((s) => (
                <option key={s} value={s}>{t("request_state_" + s)}</option>
              ))}
            </select>
            <select
              value={reqFilters.type}
              onChange={(e) => {
                const next = { ...reqFilters, type: e.target.value };
                setReqFilters(next);
                load({ reqFilters: next });
              }}
              className="rounded-xl border border-gray-200 px-3 py-2 text-sm bg-white"
              data-testid="donor-reqs-type"
            >
              <option value="">{t("donor_filter_all_request_types")}</option>
              <option value="pickup">{t("pickup")}</option>
              <option value="delivery">{t("delivery")}</option>
            </select>
          </form>

          {reqs.length === 0 ? (
            <EmptyState text={t("no_data")} />
          ) : (
            <div className="space-y-4" data-testid="requests-inbox">
              {reqs.map((r) => {
                const reqQty = r.reserved_quantity != null ? Number(r.reserved_quantity) : (r.requested_quantity != null ? Number(r.requested_quantity) : null);
                const recQty = r.received_quantity != null ? Number(r.received_quantity) : 0;
                const showTrack = ["accepted", "in_progress", "completed"].includes(r.status);

                return (
                  <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 space-y-4" data-testid={`inbox-${r.id}`}>
                    <div className="flex items-start gap-4 flex-wrap">
                      <div className="w-12 h-12 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                        {r.type === "delivery" ? <Truck size={20} /> : <Package size={20} />}
                      </div>
                      <div className="flex-1 min-w-[220px]">
                        <div className="flex items-center gap-2 flex-wrap">
                          <span className="font-semibold text-gray-900">#{r.id} · {r.food_title}</span>
                          <StatusBadge status={r.status} />
                          <span className="text-xs px-2.5 py-0.5 rounded-full bg-gray-100 text-gray-700 font-medium">{t(r.type)}</span>
                          {r.handover_verified_at && (
                            <span className="inline-flex items-center gap-1 text-xs px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                              <ShieldCheck size={12} /> {t("handover_otp_verified")}
                            </span>
                          )}
                        </div>

                        <div className="mt-2 flex items-center gap-3 flex-wrap text-xs text-gray-600">
                          {reqQty != null && (
                            <span>
                              {t("donation_reserved_quantity")}: <strong className="text-gray-900">{formatNum(reqQty)} {unitLabel(r.unit)}</strong>
                            </span>
                          )}
                          {reqQty != null && (
                            <>
                              <span>·</span>
                              <span>
                                {t("donor_receipt_progress")}: <strong className="text-emerald-700">{formatNum(recQty)} / {formatNum(reqQty)} {unitLabel(r.unit)}</strong>
                              </span>
                            </>
                          )}
                          {r.expected_collection_time && (
                            <>
                              <span>·</span>
                              <span className="inline-flex items-center gap-1">
                                <Clock size={12} className="text-gray-400" />
                                {t("expected_collection_time")}:{" "}
                                <strong className="text-gray-900">
                                  {new Date(r.expected_collection_time).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "short", timeStyle: "short" })}
                                </strong>
                              </span>
                            </>
                          )}
                        </div>

                        {r.type === "delivery" && (
                          <div className="mt-1.5 text-xs text-gray-600">
                            {r.volunteer_name ? (
                              <span>{t("volunteer")}: <strong className="text-gray-900">{r.volunteer_name}</strong></span>
                            ) : (
                              <span className="text-amber-700 font-medium">{t("donor_awaiting_volunteer")}</span>
                            )}
                          </div>
                        )}

                        {r.rejection_reason && (
                          <p className="text-xs text-rose-700 mt-1.5">{t("rejection_reason")}: {r.rejection_reason}</p>
                        )}
                      </div>

                      <div className="flex items-center gap-2 shrink-0">
                        {r.status === "pending" && (
                          <>
                            <button onClick={() => decide(r.id, "accept")} className="inline-flex items-center gap-1 px-4 py-2 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-sm font-medium" data-testid={`accept-${r.id}`}>
                              <Check size={16} /> {t("accept")}
                            </button>
                            <button onClick={() => decide(r.id, "reject")} className="inline-flex items-center gap-1 px-4 py-2 rounded-xl border border-gray-200 hover:border-rose-300 text-gray-700 hover:text-rose-600 text-sm font-medium" data-testid={`reject-${r.id}`}>
                              <X size={16} /> {t("reject")}
                            </button>
                          </>
                        )}
                        {["accepted", "in_progress"].includes(r.status) && !["picked_up", "in_delivery", "delivered"].includes(r.delivery_status) && !r.handover_verified_at && (
                          <button type="button" className="text-sm text-rose-700 underline" onClick={() => decide(r.id, "donor-cancel")}>{t("benefit_cancel")}</button>
                        )}
                      </div>
                    </div>

                    {r.can_verify_handover_otp && (
                      <form onSubmit={(e) => verifyHandoverOtp(e, r.id)} className="rounded-xl border border-emerald-200 bg-emerald-50/50 p-3.5 flex flex-wrap items-center gap-3" data-testid={`handover-otp-form-${r.id}`}>
                        <span className="text-xs font-medium text-emerald-900">
                          {r.type === "delivery" ? t("confirm_handover_to_volunteer_otp") : t("confirm_handover_to_beneficiary_otp")}
                        </span>
                        <input
                          type="text"
                          dir="ltr"
                          inputMode="numeric"
                          maxLength={6}
                          required
                          placeholder="000000"
                          value={otpInputs[r.id] || ""}
                          onChange={(e) => setOtpInputs((prev) => ({ ...prev, [r.id]: e.target.value.replace(/\D/g, "").slice(0, 6) }))}
                          className="w-32 rounded-lg border border-emerald-300 bg-white px-3 py-1.5 text-sm font-mono tracking-widest text-center"
                          data-testid={`handover-otp-input-${r.id}`}
                        />
                        <button
                          type="submit"
                          disabled={verifyingOtpId === r.id}
                          className="rounded-lg bg-emerald-600 hover:bg-emerald-700 px-3.5 py-1.5 text-xs font-medium text-white disabled:opacity-50"
                          data-testid={`handover-otp-submit-${r.id}`}
                        >
                          {t("verify_handover_otp")}
                        </button>
                      </form>
                    )}

                    {showTrack && (
                      <div className="pt-4 border-t border-gray-100 space-y-3" data-testid={`delivery-track-${r.id}`}>
                        <FourStageTracker stage={r.tracking_stage} collectionMethod={r.type} />
                      </div>
                    )}
                  </div>
                );
              })}
            </div>
          )}
        </section>
      )}

      {showForm && (
        <Modal onClose={() => setShowForm(false)}>
          <h3 className="text-xl font-semibold text-gray-900 mb-4">{editingId ? t("edit") : t("add_food")}</h3>
          <form onSubmit={submit} className="space-y-4" data-testid="food-form">
            <Input label={t("title")} required value={form.title} onChange={(v) => setForm({ ...form, title: v })} testid="food-title" />
            <Input label={t("description")} required value={form.description} onChange={(v) => setForm({ ...form, description: v })} textarea testid="food-desc" />
            {catalogError && <p role="alert" className="text-sm text-rose-700">
              {t("donor_load_failed")} <button type="button" className="underline" onClick={() => setCatalogAttempt((attempt) => attempt + 1)}>{t("donor_retry")}</button>
            </p>}
            <Select label={t("donation_category")} value={form.category_id} required={!editingId} testid="food-category"
              onChange={(v) => {
                const mealBased = catalog?.categories.find((item) => String(item.category_id) === v)?.meal_based;
                if (mealBased) setStructuredQuantity(true);
                setForm({ ...form, category_id: v, unit: mealBased ? "meal" : form.unit,
                  original_quantity: mealBased && form.unit !== "meal" ? "" : form.original_quantity });
              }}>
              <option value="">{t("donation_choose_category")}</option>
              {catalog?.categories.map((category) => (
                <option key={category.category_id} value={category.category_id}>{lang === "ar" ? category.category_name_ar : category.category_name}</option>
              ))}
            </Select>
            {structuredQuantity ? (
              <div className="grid grid-cols-2 gap-3">
                <Input label={t("donation_original_quantity")} type="number" min={form.unit === "meal" ? "1" : "0.001"} max="999999999.999" step={form.unit === "meal" ? "1" : "0.001"} required
                  value={form.original_quantity} onChange={(v) => setForm({ ...form, original_quantity: v })} testid="food-qty" />
                <Select label={t("donation_unit")} required value={form.unit} testid="food-unit" onChange={(v) => setForm({ ...form, unit: v })}>
                  <option value="">{t("donation_choose_unit")}</option>
                  {catalog?.units.filter((unit) => unit === "meal" || !catalog.categories.find((item) => String(item.category_id) === String(form.category_id))?.meal_based)
                    .map((unit) => <option key={unit} value={unit}>{t("donation_unit_" + unit)}</option>)}
                </Select>
              </div>
            ) : (
              <div className="space-y-2">
                <Input label={t("quantity")} required value={form.quantity} onChange={(v) => setForm({ ...form, quantity: v })} testid="food-qty" />
                <button type="button" onClick={() => setStructuredQuantity(true)} className="text-sm text-rose-700 underline">{t("donation_define_quantity")}</button>
              </div>
            )}
            {form.unit === "meal" && <p className="text-sm text-gray-600">{t("meal_capacity")}</p>}
            {structuredQuantity && form.unit && form.unit !== "meal" && (
              <Input
                label={t("uncooked_meal_equivalent_label")}
                type="number"
                min="0.001"
                step="0.5"
                value={form.meal_equivalent}
                onChange={(v) => setForm({ ...form, meal_equivalent: v })}
                testid="food-meal-equivalent"
              />
            )}
            <div className="grid gap-3 sm:grid-cols-2">
              <Input label={t("donation_prep_datetime")} type="datetime-local" step="1"
                value={form.prep_datetime} onChange={(v) => setForm({ ...form, prep_datetime: v })} testid="food-prep" />
              <Input label={t("donation_expiry_datetime")} type="datetime-local" step="1" required
                min={form.prep_datetime || localDateTime(new Date().toISOString())}
                value={form.expiry_datetime} onChange={(v) => setForm({ ...form, expiry_datetime: v })} testid="food-expiry" />
              <Input label={t("donation_storage_temp")} type="number" step="0.01"
                value={form.storage_temp} onChange={(v) => setForm({ ...form, storage_temp: v })} testid="food-storage-temp" />
              <Input label={t("price")} type="number" step="0.01" value={form.price} onChange={(v) => setForm({ ...form, price: v })} testid="food-price" />
            </div>
            <div className="space-y-2">
              <Input label={t("donation_pickup_address")} required value={form.location} onChange={(v) => setForm({ ...form, location: v })} testid="food-loc" />
              {orgLocation?.address && (
                <button
                  type="button"
                  onClick={() => setForm({
                    ...form,
                    location: orgLocation.address,
                    pickup_latitude: orgLocation.latitude ?? "",
                    pickup_longitude: orgLocation.longitude ?? "",
                  })}
                  className="text-xs text-rose-700 underline"
                >
                  {t("donor_use_org_address")}: {orgLocation.address}
                </button>
              )}
              <LocationPicker
                latitude={form.pickup_latitude}
                longitude={form.pickup_longitude}
                onChange={({ latitude, longitude }) => setForm({ ...form, pickup_latitude: latitude, pickup_longitude: longitude })}
              />
            </div>
            <Input label={t("image_url")} value={form.image_url} onChange={(v) => setForm({ ...form, image_url: v })} testid="food-img" />
            <div className="flex gap-2 pt-2">
              <button type="submit" disabled={!catalog && structuredQuantity} className="flex-1 py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium disabled:opacity-50" data-testid="food-save">
                {t("save")}
              </button>
              <button type="button" onClick={() => setShowForm(false)} className="px-5 rounded-xl border border-gray-200 hover:border-rose-300 text-gray-700 hover:text-rose-600">
                {t("cancel")}
              </button>
            </div>
          </form>
        </Modal>
      )}
    </>
  );
}

function StatCard({ label, value, accent }) {
  return (
    <div className={`bg-white rounded-2xl border p-5 shadow-sm ${accent ? "border-rose-200" : "border-gray-100"}`}>
      <div className="text-xs uppercase tracking-wider text-gray-400">{label}</div>
      <div className={`text-3xl font-bold mt-2 ${accent ? "text-rose-600" : "text-gray-900"}`}>{value}</div>
    </div>
  );
}

function Input({ label, value, onChange, type = "text", textarea, required, step, min, max, testid }) {
  const cls = "w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none";
  return (
    <label className="block">
      <span className="text-sm font-medium text-gray-700 mb-1.5 block">{label}</span>
      {textarea ? (
        <textarea rows={3} required={required} value={value} onChange={(e) => onChange(e.target.value)} className={`${cls} resize-none`} data-testid={testid} />
      ) : (
        <input type={type} step={step} min={min} max={max} required={required} value={value} onChange={(e) => onChange(e.target.value)} className={cls} data-testid={testid} />
      )}
    </label>
  );
}

function Select({ label, value, onChange, children, required, testid }) {
  return (
    <label className="block">
      <span className="mb-1.5 block text-sm font-medium text-gray-700">{label}</span>
      <select className="w-full rounded-xl border border-gray-200 bg-white px-4 py-3" value={value}
        onChange={(event) => onChange(event.target.value)} required={required} data-testid={testid}>{children}</select>
    </label>
  );
}

function localDateTime(value) {
  if (!value) return "";
  const date = new Date(value);
  return new Date(date.getTime() - date.getTimezoneOffset() * 60_000).toISOString().slice(0, 19);
}

function Modal({ children, onClose }) {
  return (
    <div className="fixed inset-0 z-50 bg-black/30 flex items-start md:items-center justify-center p-4 overflow-auto" onClick={onClose}>
      <div className="bg-white rounded-2xl p-6 w-full max-w-lg shadow-xl my-8" onClick={(e) => e.stopPropagation()}>
        {children}
      </div>
    </div>
  );
}
