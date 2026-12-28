import React, { useEffect, useState } from "react";
import { useParams, useNavigate, Link } from "react-router-dom";
import { toast } from "sonner";
import { ArrowLeft, MapPin, Clock, Package, ShieldCheck } from "lucide-react";
import { DashboardLayout, roleHome } from "../components/Layout";
import { LoadingState } from "../components/IkramUI";
import LocationPicker from "../components/LocationPicker";
import { ExpirationBadge, StatusBadge } from "../components/Status";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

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
      toast.success(t("benefit_updated"));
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
        <LoadingState />
      </DashboardLayout>
    );
  }

  if (notFound || !food) {
    return (
      <DashboardLayout role={user?.role || "beneficiary"}>
        <div className="py-20 text-center space-y-4">
          <p className="text-ikram-earth">{t("no_data")}</p>
          <Link to={roleHome(user?.role)} className="ikram-link inline-flex items-center gap-2 text-sm">
            <ArrowLeft size={16} strokeWidth={1.75} className="rtl:rotate-180" /> {t("back")}
          </Link>
        </div>
      </DashboardLayout>
    );
  }

  return (
    <DashboardLayout role={user?.role || "beneficiary"}>
      <Link to={roleHome(user?.role)} className="inline-flex items-center gap-2 text-ikram-earth hover:text-ikram-olive text-sm mb-6 font-medium" data-testid="back-link">
        <ArrowLeft size={16} strokeWidth={1.75} className="rtl:rotate-180" /> {t("back")}
      </Link>
      <div className="grid lg:grid-cols-2 gap-8 lg:gap-10">
        <div>
          <div className="aspect-[4/3] bg-ikram-beige/60 rounded-brand-lg overflow-hidden border border-ikram-sage/45">
            {food.image_url && <img src={food.image_url} alt={food.title} className="w-full h-full object-cover" />}
          </div>
        </div>
        <div>
          <div className="flex items-center flex-wrap gap-2 mb-3">
            <StatusBadge donation status={food.status} />
            <ExpirationBadge condition={food.expiration_condition} secondsUntilExpiry={food.seconds_until_expiry} />
            {typeof food.distance_km === "number" && (
              <span className="ikram-badge inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-ikram-beige text-ikram-deep border border-ikram-sage/60">
                {food.distance_km} {t("distance_from_you")}
              </span>
            )}
            <span className="text-xs text-ikram-earth">{food.restaurant_name}</span>
          </div>
          <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep tracking-tight">{food.title}</h1>
          <p className="text-ikram-earth mt-3 leading-relaxed">{food.description}</p>

          <div className="grid grid-cols-2 gap-4 mt-6">
            <Info icon={<Package size={16} strokeWidth={1.75} />} label={t("quantity")} value={food.quantity} />
            <Info icon={<MapPin size={16} strokeWidth={1.75} />} label={t("donor_handover_location")} value={
              <div>
                <span>{food.location}</span>
                {food.pickup_latitude != null && food.pickup_longitude != null && (
                  <a
                    href={`https://www.openstreetmap.org/?mlat=${food.pickup_latitude}&mlon=${food.pickup_longitude}#map=16/${food.pickup_latitude}/${food.pickup_longitude}`}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="ikram-link block text-xs underline mt-1"
                  >
                    {t("open_on_map")}
                  </a>
                )}
              </div>
            } />
            <Info icon={<Clock size={16} strokeWidth={1.75} />} label={t("donation_expiry_datetime")} value={
              food.expiry_datetime
                ? new Date(food.expiry_datetime).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "medium", timeStyle: "short" })
                : "—"
            } />
            <Info label={t("price")} value={<span className="text-ikram-olive font-bold">{food.price > 0 ? `$${food.price.toFixed(2)}` : t("free")}</span>} />
          </div>

          {["available", "partially_reserved", "partially_received"].includes(food.status)
            && (food.remaining_quantity == null || Number(food.remaining_quantity) > 0) && (!user || user.role === "beneficiary") && (
            <div className="mt-8 ikram-card p-6">
              <h3 className="font-bold font-heading text-ikram-deep mb-4">{t("request_food")}</h3>
              {summary && summary.effective_limit !== null && (
                <div className="mb-4 rounded-brand border border-ikram-sage/60 bg-ikram-olive-soft px-3.5 py-2.5 text-xs text-ikram-deep flex items-center gap-2" data-testid="food-details-daily-limit">
                  <ShieldCheck size={15} strokeWidth={1.75} className="text-ikram-olive shrink-0" />
                  <span>
                    {t("daily_remaining_today")}: <strong>{summary.remaining_today}</strong> / {summary.effective_limit} {t("donation_unit_meal")}
                  </span>
                </div>
              )}
              {food.remaining_quantity != null && (
                <label className="mb-4 block space-y-1 text-sm font-medium text-ikram-deep">
                  <span>{t("benefit_quantity")} · {t("donation_unit_" + food.unit)}</span>
                  <input type="number" min={food.unit === "meal" ? "1" : "0.001"} max={food.remaining_quantity}
                    step={food.unit === "meal" ? "1" : "0.001"} value={quantity} onChange={(e) => setQuantity(e.target.value)}
                    className="ikram-input px-4 py-2.5 text-sm" />
                  <span className="block text-xs text-ikram-earth">
                    {t("donation_remaining_quantity")}: {food.remaining_quantity}
                    {food.unit === "meal" && " · " + t("meal_capacity")}
                    {food.unit !== "meal" && food.meal_equivalent != null && ` · ${t("donation_meal_equivalent")}: ${food.meal_equivalent}`}
                  </span>
                </label>
              )}
              <div>
                <span className="text-sm font-medium text-ikram-deep mb-2 block">{t("request_type")}</span>
                <div className="grid grid-cols-2 gap-3">
                  {["pickup", "delivery"].map((x) => (
                    <button
                      key={x}
                      type="button"
                      onClick={() => setType(x)}
                      className={`px-4 py-3 rounded-brand border font-medium text-sm transition-all ${
                        type === x
                          ? "border-ikram-olive bg-ikram-beige/80 text-ikram-deep ring-2 ring-ikram-olive/20"
                          : "border-ikram-sage/60 text-ikram-earth hover:border-ikram-olive/60 hover:bg-ikram-ivory"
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
                    <label className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("delivery_address")}</label>
                    <textarea
                      rows={3}
                      value={address}
                      onChange={(e) => setAddress(e.target.value)}
                      placeholder={t("delivery_placeholder")}
                      className="ikram-input px-4 py-3 text-sm resize-none"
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
                <label className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("expected_collection_time")}</label>
                <input
                  type="datetime-local"
                  value={expectedCollectionTime}
                  onChange={(e) => setExpectedCollectionTime(e.target.value)}
                  className="ikram-input px-4 py-3 text-sm"
                  data-testid="req-expected-time"
                />
              </div>
              <div className="mt-4">
                <label className="text-sm font-medium text-ikram-deep mb-1.5 block">{t("notes")}</label>
                <input
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  className="ikram-input px-4 py-3 text-sm"
                  data-testid="req-notes"
                />
              </div>
              <button
                disabled={busy}
                onClick={request}
                className="ikram-btn-primary mt-5 w-full py-3 text-sm sm:text-base"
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
    <div className="bg-ikram-beige/55 rounded-brand p-4 border border-ikram-sage/40">
      <div className="text-xs text-ikram-earth flex items-center gap-1.5">
        <span className="text-ikram-olive">{icon}</span> {label}
      </div>
      <div className="text-sm font-semibold text-ikram-deep mt-1">{value}</div>
    </div>
  );
}
