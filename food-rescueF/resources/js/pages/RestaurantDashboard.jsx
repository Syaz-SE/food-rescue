import React, { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { toast } from "sonner";
<<<<<<< Updated upstream
import { Plus, Edit2, Trash2, Package, Check, X } from "lucide-react";
=======
import { Plus, Edit2, Trash2, Package, Check, X, Truck, Lock, Inbox, Clock, MapPin, Phone, Star } from "lucide-react";
>>>>>>> Stashed changes
import { DashboardLayout } from "../components/Layout";
import { StatusBadge } from "../components/Status";
import { DonorStatus, donorOrganizationUrl, donorRegistrationPath } from "../components/DonorRegistrationDetails";
import { EmptyState } from "./Browse";
import { useLang } from "../context/LangContext";
import { useAuth } from "../context/AuthContext";
import { api, formatApiError } from "../lib/api";
import { formatQuantity } from "../lib/format";

const EMPTY_FORM = {
  title: "", description: "", quantity: "", price: 0, location: "", image_url: "",
  category_id: "", original_quantity: "", unit: "", prep_datetime: "", expiry_datetime: "", storage_temp: "",
};

export default function RestaurantDashboard({ tab = "overview" }) {
  const { t } = useLang();
  const { user } = useAuth();
  const [registration, setRegistration] = useState(null);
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
      {canDonate && <RestaurantOperations tab={tab} onAccessDenied={() => { setRegistration(null); reload(); }} />}
    </DashboardLayout>
  );
}

function RestaurantOperations({ tab, onAccessDenied }) {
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

  const handleError = (error) => {
    if (error.response?.data?.code === "DONOR_INACTIVE") onAccessDenied();
    else toast.error(formatApiError(error.response?.data?.errors ?? error.response?.data?.detail));
  };

  const load = async (signal) => {
    try {
      const [f, r, s] = await Promise.all([
        api.get("/food/mine", { signal }),
        api.get("/requests/restaurant", { signal }),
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
    load(request.signal);
    return () => request.abort();
  }, []);

  useEffect(() => {
    if (!showForm || catalog) return;
    const request = new AbortController();
    setCatalogError(false);
    api.get("/food/categories", { signal: request.signal })
      .then(({ data }) => { if (!request.signal.aborted) setCatalog(data); })
      .catch(() => { if (!request.signal.aborted) setCatalogError(true); });
    return () => request.abort();
  }, [showForm, catalog, catalogAttempt]);

  const submit = async (e) => {
    e.preventDefault();
    const payload = {
      ...form,
      price: parseFloat(form.price) || 0,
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

  const edit = (f) => {
    setEditingId(f.id);
    setStructuredQuantity(f.original_quantity != null && Boolean(f.unit));
    setForm({
      title: f.title, description: f.description, quantity: f.quantity,
      price: f.price, location: f.location, image_url: f.image_url || "",
      category_id: f.category_id ?? "", original_quantity: formatQuantity(f.original_quantity), unit: f.unit ?? "",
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

  return (
    <>
      <div className="flex items-center justify-between gap-4 mb-8">
        <div>
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("dashboard")}</h1>
          <p className="text-gray-500 mt-1">{t("for_restaurants")}</p>
        </div>
        <button
          onClick={() => { setEditingId(null); setStructuredQuantity(true); setForm(EMPTY_FORM); setShowForm(true); }}
          className="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors"
          data-testid="add-food-btn"
        >
          <Plus size={18} /> {t("add_food")}
        </button>
      </div>

      {tab === "overview" && stats && (
        <div className="grid grid-cols-2 md:grid-cols-5 gap-4 mb-8">
          <StatCard label={t("stats_total")} value={stats.total} />
          <StatCard label={t("stats_available")} value={stats.available} accent />
          <StatCard label={t("stats_reserved")} value={stats.reserved} />
          <StatCard label={t("stats_completed")} value={stats.completed} />
          <StatCard label={t("stats_pending")} value={stats.pending_requests} accent />
        </div>
      )}

      {(tab === "overview" || tab === "listings") && (
        <section className="mb-10">
          <div className="flex items-center justify-between mb-4">
            <h2 className="text-xl font-semibold text-gray-900">{t("my_listings")}</h2>
          </div>
          {foods.length === 0 ? (
            <EmptyState text={t("no_data")} />
          ) : (
            <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden shadow-sm">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-gray-500 uppercase text-xs tracking-wider">
                  <tr>
                    <th className="p-4 text-start">{t("title")}</th>
                    <th className="p-4 text-start">{t("quantity")}</th>
                    <th className="p-4 text-start">{t("location")}</th>
                    <th className="p-4 text-start">{t("price")}</th>
                    <th className="p-4 text-start">{t("status")}</th>
                    <th className="p-4 text-end">{t("actions")}</th>
                  </tr>
                </thead>
                <tbody>
                  {foods.map((f) => (
                    <tr key={f.id} className="border-t border-gray-100 hover:bg-gray-50/50" data-testid={`listing-${f.id}`}>
                      <td className="p-4 font-medium text-gray-900">{f.title}</td>
                      <td className="p-4 text-gray-600">{f.quantity}</td>
                      <td className="p-4 text-gray-600">{f.location}</td>
                      <td className="p-4 text-rose-600 font-medium">
                        {f.price > 0 ? `$${f.price.toFixed(2)}` : t("free")}
                      </td>
                      <td className="p-4"><StatusBadge donation status={f.status} /></td>
                      <td className="p-4 text-end">
                        <div className="inline-flex gap-2">
                          <button onClick={() => edit(f)} className="p-2 rounded-lg text-gray-500 hover:text-rose-600 hover:bg-rose-50" data-testid={`edit-${f.id}`}>
                            <Edit2 size={16} />
                          </button>
                          <button onClick={() => del(f.id)} className="p-2 rounded-lg text-gray-500 hover:text-rose-600 hover:bg-rose-50" data-testid={`delete-${f.id}`}>
                            <Trash2 size={16} />
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      )}

      {(tab === "overview" || tab === "requests") && (
        <section>
          <h2 className="text-xl font-semibold text-gray-900 mb-4">{t("requests_inbox")}</h2>
          {reqs.length === 0 ? (
            <EmptyState text={t("no_data")} />
          ) : (
<<<<<<< Updated upstream
            <div className="space-y-3" data-testid="requests-inbox">
              {reqs.map((r) => (
                <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 flex items-center gap-5 flex-wrap" data-testid={`inbox-${r.id}`}>
                  <div className="w-14 h-14 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                    <Package size={20} />
=======
            <div className="space-y-4" data-testid="requests-inbox">
              {reqs.map((r) => {
                const reqQty = r.requested_quantity != null ? Number(r.requested_quantity) : null;
                const recQty = r.received_quantity != null ? Number(r.received_quantity) : 0;
                const deliveryStage = r.delivery_status || (r.status === "completed" ? "delivered" : r.status);
                const showDeliveryTrack = r.type === "delivery" && ["accepted", "in_progress", "completed"].includes(r.status);
                const showPickupTrack = r.type === "pickup" && ["pending", "accepted", "completed"].includes(r.status);

                return (
                  <div key={r.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 space-y-4" data-testid={`inbox-${r.id}`}>
                    <div className="flex items-start gap-4 flex-wrap">
                      <div className="w-12 h-12 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                        {r.type === "delivery" ? <Truck size={20} /> : <Package size={20} />}
                      </div>
                      <div className="flex-1 min-w-[220px]">
                        <div className="flex items-center gap-2 flex-wrap">
                          <span className="font-semibold text-gray-900">{r.food_title}</span>
                          <StatusBadge status={r.status} />
                          <span className="text-xs px-2.5 py-0.5 rounded-full bg-gray-100 text-gray-600">{t(r.type)}</span>
                          {r.beneficiary_type && (
                            <span className="text-xs px-2.5 py-0.5 rounded-full bg-blue-50 text-blue-700">
                              {r.beneficiary_type === "organization" ? t("beneficiary_type_organization") : t("users_value_" + r.beneficiary_type)}
                            </span>
                          )}
                        </div>
                        <div className="text-sm text-gray-600 mt-1.5 flex items-center gap-3 flex-wrap">
                          <span><strong>{r.beneficiary_name}</strong></span>
                          {r.beneficiary_phone && (
                            <span className="inline-flex items-center gap-1 text-xs text-gray-500" dir="ltr">
                              <Phone size={12} /> {r.beneficiary_phone}
                            </span>
                          )}
                          {r.delivery_address && (
                            <span className="inline-flex items-center gap-1 text-xs text-gray-500">
                              <MapPin size={12} /> {r.delivery_address}
                            </span>
                          )}
                        </div>

                        {reqQty != null && (
                          <div className="mt-2 flex items-center gap-3 flex-wrap text-xs text-gray-600">
                            <span>
                              {t("benefit_quantity")}: <strong className="text-gray-900">{formatNum(reqQty)} {unitLabel(r.unit)}</strong>
                            </span>
                            <span>·</span>
                            <span>
                              {t("donor_receipt_progress")}: <strong className="text-emerald-700">{formatNum(recQty)} / {formatNum(reqQty)} {unitLabel(r.unit)}</strong>
                            </span>
                          </div>
                        )}

                        {r.notes && <p className="text-xs text-gray-500 mt-1.5">“{r.notes}”</p>}
                        {r.rejection_reason && (
                          <p className="text-xs text-rose-700 mt-1.5">{t("rejection_reason")}: {r.rejection_reason}</p>
                        )}
                        {r.rating && (
                          <div className="mt-2 rounded-xl bg-amber-50/70 border border-amber-200/70 px-3 py-2 text-xs text-amber-900 space-y-1">
                            <div className="inline-flex items-center gap-1 font-semibold">
                              <Star size={13} className="fill-amber-400 text-amber-500" />
                              <span>{t("service_rating")}: {r.rating.rating} / 5</span>
                            </div>
                            {r.rating.feedback && <p className="text-gray-700">“{r.rating.feedback}”</p>}
                          </div>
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
                        {["accepted", "in_progress"].includes(r.status) && r.delivery_status !== "picked_up" && (
                          <button type="button" className="text-sm text-rose-700 underline" onClick={() => decide(r.id, "donor-cancel")}>{t("benefit_cancel")}</button>
                        )}
                      </div>
                    </div>

                    {showDeliveryTrack && (
                      <div className="pt-4 border-t border-gray-100 space-y-3" data-testid={`delivery-track-${r.id}`}>
                        <div className="flex items-center justify-between flex-wrap gap-2 text-xs">
                          <span className="font-semibold text-gray-700 inline-flex items-center gap-1.5">
                            <Truck size={14} className="text-rose-500" /> {t("donor_delivery_tracking")}
                          </span>
                          <span className="text-gray-600">
                            {r.volunteer_name ? (
                              <>
                                {t("volunteer")}: <strong className="text-gray-900">{r.volunteer_name}</strong>
                              </>
                            ) : (
                              <span className="text-amber-700 font-medium">{t("donor_awaiting_volunteer")}</span>
                            )}
                          </span>
                        </div>
                        <StatusTracker status={deliveryStage} />
                      </div>
                    )}

                    {showPickupTrack && (
                      <div className="pt-4 border-t border-gray-100 space-y-3" data-testid={`pickup-track-${r.id}`}>
                        <div className="text-xs font-semibold text-gray-700 inline-flex items-center gap-1.5">
                          <Package size={14} className="text-emerald-600" /> {t("donor_pickup_tracking")}
                        </div>
                        <PickupTracker status={r.status} />
                      </div>
                    )}
>>>>>>> Stashed changes
                  </div>
                  <div className="flex-1 min-w-[200px]">
                    <div className="flex items-center gap-2 flex-wrap">
                      <span className="font-semibold text-gray-900">{r.food_title}</span>
                      <StatusBadge status={r.status} />
                      <span className="text-xs text-gray-400">{t(r.type)}</span>
                    </div>
                    <p className="text-sm text-gray-500 mt-1">{r.beneficiary_name}{r.delivery_address && ` · ${r.delivery_address}`}</p>
                    {r.notes && <p className="text-xs text-gray-400 mt-1">“{r.notes}”</p>}
                  </div>
                  {r.status === "pending" && (
                    <div className="flex gap-2">
                      <button onClick={() => decide(r.id, "accept")} className="inline-flex items-center gap-1 px-4 py-2 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-sm font-medium" data-testid={`accept-${r.id}`}>
                        <Check size={16} /> {t("accept")}
                      </button>
                      <button onClick={() => decide(r.id, "reject")} className="inline-flex items-center gap-1 px-4 py-2 rounded-xl border border-gray-200 hover:border-rose-300 text-gray-700 hover:text-rose-600 text-sm font-medium" data-testid={`reject-${r.id}`}>
                        <X size={16} /> {t("reject")}
                      </button>
                    </div>
                  )}
                  {["accepted", "in_progress"].includes(r.status) && r.delivery_status !== "picked_up" && (
                    <button type="button" className="text-sm text-rose-700 underline" onClick={() => decide(r.id, "donor-cancel")}>{t("benefit_cancel")}</button>
                  )}
                </div>
              ))}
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
            <div className="grid gap-3 sm:grid-cols-2">
              <Input label={t("donation_prep_datetime")} type="datetime-local" step="1"
                value={form.prep_datetime} onChange={(v) => setForm({ ...form, prep_datetime: v })} testid="food-prep" />
              <Input label={t("donation_expiry_datetime")} type="datetime-local" step="1" min={form.prep_datetime || undefined}
                value={form.expiry_datetime} onChange={(v) => setForm({ ...form, expiry_datetime: v })} testid="food-expiry" />
              <Input label={t("donation_storage_temp")} type="number" step="0.01"
                value={form.storage_temp} onChange={(v) => setForm({ ...form, storage_temp: v })} testid="food-storage-temp" />
              <Input label={t("price")} type="number" step="0.01" value={form.price} onChange={(v) => setForm({ ...form, price: v })} testid="food-price" />
            </div>
            <Input label={t("location")} required value={form.location} onChange={(v) => setForm({ ...form, location: v })} testid="food-loc" />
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
