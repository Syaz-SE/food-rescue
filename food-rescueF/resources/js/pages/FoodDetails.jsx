import React, { useEffect, useState } from "react";
import { useParams, useNavigate, Link } from "react-router-dom";
import { toast } from "sonner";
import { ArrowLeft, MapPin, Clock, Package, ShieldCheck, Utensils } from "lucide-react";
import { DashboardLayout, roleHome } from "../components/Layout";
import LocationPicker from "../components/LocationPicker";
import { ExpirationBadge, StatusBadge } from "../components/Status";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError, resolveMediaUrl } from "../lib/api";

export default function FoodDetails() {
  const { id } = useParams();
  const { t, lang } = useLang();
  const { user } = useAuth();
  const navigate = useNavigate();
  const [food, setFood] = useState(null);
  const [summary, setSummary] = useState(user?.daily_benefit_summary ?? null);
  const [loading, setLoading] = useState(true);
  const [notFound, setNotFound] = useState(false);
  const [type, setType] = useState("pickup");
  const [address, setAddress] = useState(user?.profile?.address ?? user?.address ?? "");
  const [deliveryCoords, setDeliveryCoords] = useState({
    latitude: user?.profile?.latitude ?? "",
    longitude: user?.profile?.longitude ?? "",
  });
  const [notes, setNotes] = useState("");
  const [quantity, setQuantity] = useState("");
  const [expectedCollectionTime, setExpectedCollectionTime] = useState("");
  const [busy, setBusy] = useState(false);
  const [imageBroken, setImageBroken] = useState(false);

  useEffect(() => {
    setImageBroken(false);
  }, [food?.image_url]);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setNotFound(false);
    api.get(`/food/${id}`, { signal: controller.signal })
      .then(({ data }) => {
        if (!controller.signal.aborted) setFood(data);
      })
      .catch(() => {
        if (!controller.signal.aborted) {
          setFood(null);
          setNotFound(true);
          toast.error(t("no_data"));
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false);
      });
    if (user?.role === "beneficiary") {
      api.get("/beneficiary/summary", { signal: controller.signal })
        .then(({ data }) => {
          if (!controller.signal.aborted && data?.daily_benefit_summary) {
            setSummary(data.daily_benefit_summary);
          }
        })
        .catch(() => {});
    }
    return () => controller.abort();
  }, [id, user?.role]);

  const request = async () => {
    if (!user) return navigate("/login");
    if (user.role !== "beneficiary") return toast.error("Only beneficiaries can request.");
    if (type === "delivery" && !address.trim()) return toast.error("Delivery address is required.");
    if (food.remaining_quantity != null && (!(Number(quantity) > 0) || Number(quantity) > Number(food.remaining_quantity)
      || (food.unit === "meal" && !Number.isInteger(Number(quantity))))) {
      return toast.error(t("benefit_quantity") + " · " + t("donation_remaining_quantity") + " " + food.remaining_quantity);
    }
    const payload = {
      food_id: id,
      type,
      delivery_address: type === "delivery" ? address.trim() : null,
      notes,
      requested_quantity: quantity === "" ? null : quantity,
      expected_collection_time: expectedCollectionTime ? new Date(expectedCollectionTime).toISOString() : null,
    };
    if (type === "delivery"
      && deliveryCoords.latitude !== "" && deliveryCoords.latitude !== null
      && deliveryCoords.longitude !== "" && deliveryCoords.longitude !== null) {
      payload.delivery_latitude = Number(deliveryCoords.latitude);
      payload.delivery_longitude = Number(deliveryCoords.longitude);
    }

    setBusy(true);
    try {
      await api.post("/requests", payload);
      toast.success("Request sent!");
      navigate("/my-requests");
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.detail ?? err.response?.data?.message));
    } finally {
      setBusy(false);
    }
  };

  if (loading) {
    return (
      <DashboardLayout role={user?.role || "beneficiary"}>
        <div className="py-20 text-center text-gray-400">Loading...</div>
      </DashboardLayout>
    );
  }

  if (notFound || !food) {
    return (
      <DashboardLayout role={user?.role || "beneficiary"}>
        <div className="py-20 text-center space-y-4">
          <p className="text-gray-500">{t("no_data")}</p>
          <Link to={roleHome(user?.role)} className="inline-flex items-center gap-2 text-rose-600 hover:underline text-sm font-medium">
            <ArrowLeft size={16} className="rtl:rotate-180" /> {t("back")}
          </Link>
        </div>
      </DashboardLayout>
    );
  }

  return (
    <DashboardLayout role={user?.role || "beneficiary"}>
      <Link to={roleHome(user?.role)} className="inline-flex items-center gap-2 text-gray-500 hover:text-rose-600 text-sm mb-6" data-testid="back-link">
        <ArrowLeft size={16} className="rtl:rotate-180" /> {t("back")}
      </Link>
      <div className="grid lg:grid-cols-2 gap-10">
        <div>
          <div className="aspect-[4/3] bg-gray-100 rounded-2xl overflow-hidden border border-gray-100 flex items-center justify-center">
            {resolveMediaUrl(food.image_url) && !imageBroken ? (
              <img
                src={resolveMediaUrl(food.image_url)}
                alt={food.title}
                onError={() => setImageBroken(true)}
                className="w-full h-full object-cover"
              />
            ) : (
              <Utensils size={48} className="text-gray-300" />
            )}
          </div>
        </div>
        <div>
          <div className="flex items-center flex-wrap gap-2 mb-3">
            <StatusBadge donation status={food.status} />
            <ExpirationBadge condition={food.expiration_condition} secondsUntilExpiry={food.seconds_until_expiry} />
            {typeof food.distance_km === "number" && (
              <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700 border border-gray-200">
                {food.distance_km} {t("distance_from_you")}
              </span>
            )}
            <span className="text-xs text-gray-400">{food.restaurant_name}</span>
          </div>
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{food.title}</h1>
          <p className="text-gray-600 mt-3 leading-relaxed">{food.description}</p>

          <div className="grid grid-cols-2 gap-4 mt-6">
            <Info icon={<Package size={16} />} label={t("quantity")} value={food.quantity} />
            <Info icon={<MapPin size={16} />} label={t("donor_handover_location")} value={
              <div>
                <span>{food.location}</span>
                {food.pickup_latitude != null && food.pickup_longitude != null && (
                  <a
                    href={`https://www.openstreetmap.org/?mlat=${food.pickup_latitude}&mlon=${food.pickup_longitude}#map=16/${food.pickup_latitude}/${food.pickup_longitude}`}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="block text-xs text-rose-700 underline mt-1"
                  >
                    {t("open_on_map")}
                  </a>
                )}
              </div>
            } />
            <Info icon={<Clock size={16} />} label={t("donation_expiry_datetime")} value={
              food.expiry_datetime
                ? new Date(food.expiry_datetime).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "medium", timeStyle: "short" })
                : "—"
            } />
            <Info label={t("price")} value={<span className="text-rose-600 font-semibold">{food.price > 0 ? `$${food.price.toFixed(2)}` : t("free")}</span>} />
          </div>

          {["available", "partially_reserved", "partially_received"].includes(food.status)
            && (food.remaining_quantity == null || Number(food.remaining_quantity) > 0) && (!user || user.role === "beneficiary") && (
            <div className="mt-8 bg-white border border-gray-100 rounded-2xl p-6 shadow-sm">
              <h3 className="font-semibold text-gray-900 mb-4">{t("request_food")}</h3>
              {summary && summary.effective_limit !== null && (
                <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50/70 px-3.5 py-2.5 text-xs text-emerald-900 flex items-center gap-2" data-testid="food-details-daily-limit">
                  <ShieldCheck size={15} className="text-emerald-600 shrink-0" />
                  <span>
                    {t("daily_remaining_today")}: <strong>{summary.remaining_today}</strong> / {summary.effective_limit} {t("donation_unit_meal")}
                  </span>
                </div>
              )}
              {food.remaining_quantity != null && (
                <label className="mb-4 block space-y-1 text-sm font-medium">
                  <span>{t("benefit_quantity")} · {t("donation_unit_" + food.unit)}</span>
                  <input type="number" min={food.unit === "meal" ? "1" : "0.001"} max={food.remaining_quantity}
                    step={food.unit === "meal" ? "1" : "0.001"} value={quantity} onChange={(e) => setQuantity(e.target.value)}
                    className="w-full rounded-xl border border-gray-200 px-4 py-2" />
                  <span className="block text-xs text-gray-600">
                    {t("donation_remaining_quantity")}: {food.remaining_quantity}
                    {food.unit === "meal" && " · " + t("meal_capacity")}
                    {food.unit !== "meal" && food.meal_equivalent != null && ` · ${t("donation_meal_equivalent")}: ${food.meal_equivalent}`}
                  </span>
                </label>
              )}
              <div>
                <span className="text-sm font-medium text-gray-700 mb-2 block">{t("request_type")}</span>
                <div className="grid grid-cols-2 gap-3">
                  {["pickup", "delivery"].map((x) => (
                    <button
                      key={x}
                      type="button"
                      onClick={() => setType(x)}
                      className={`px-4 py-3 rounded-xl border font-medium text-sm transition-all ${
                        type === x ? "border-rose-400 bg-rose-50 text-rose-700" : "border-gray-200 text-gray-600 hover:border-rose-200"
                      }`}
                      data-testid={`req-type-${x}`}
                    >
                      {t(x)}
                    </button>
                  ))}
                </div>
              </div>
              {type === "delivery" && (
                <div className="mt-4 space-y-3">
                  <div>
                    <label className="text-sm font-medium text-gray-700 mb-1.5 block">{t("delivery_address")}</label>
                    <textarea
                      rows={3}
                      value={address}
                      onChange={(e) => setAddress(e.target.value)}
                      placeholder={t("delivery_placeholder")}
                      className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none resize-none"
                      data-testid="req-address"
                    />
                  </div>
                  <LocationPicker
                    latitude={deliveryCoords.latitude}
                    longitude={deliveryCoords.longitude}
                    onChange={setDeliveryCoords}
                    disabled={busy}
                  />
                </div>
              )}
              <div className="mt-4">
                <label className="text-sm font-medium text-gray-700 mb-1.5 block">{t("expected_collection_time")}</label>
                <input
                  type="datetime-local"
                  value={expectedCollectionTime}
                  onChange={(e) => setExpectedCollectionTime(e.target.value)}
                  className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
                  data-testid="req-expected-time"
                />
              </div>
              <div className="mt-4">
                <label className="text-sm font-medium text-gray-700 mb-1.5 block">{t("notes")}</label>
                <input
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  className="w-full border border-gray-200 rounded-xl px-4 py-3 bg-white focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
                  data-testid="req-notes"
                />
              </div>
              <button
                disabled={busy}
                onClick={request}
                className="mt-5 w-full py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors disabled:opacity-60"
                data-testid="req-submit"
              >
                {busy ? "..." : t("confirm")}
              </button>
            </div>
          )}
        </div>
      </div>
    </DashboardLayout>
  );
}

function Info({ icon, label, value }) {
  return (
    <div className="bg-gray-50 rounded-xl p-4 border border-gray-100">
      <div className="text-xs uppercase tracking-wider text-gray-400 flex items-center gap-1.5">
        {icon} {label}
      </div>
      <div className="text-sm font-medium text-gray-900 mt-1">{value}</div>
    </div>
  );
}
