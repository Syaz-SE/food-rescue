import React, { useEffect, useState } from "react";
import { useParams, useNavigate, Link } from "react-router-dom";
import { toast } from "sonner";
import { ArrowLeft, MapPin, Clock, Package, ShieldAlert } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { ExpirationBadge, StatusBadge } from "../components/Status";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { formatQuantity } from "../lib/format";

export default function FoodDetails() {
  const { id } = useParams();
  const { t, lang } = useLang();
  const { user } = useAuth();
  const navigate = useNavigate();
  const [food, setFood] = useState(null);
  const [dailyLimit, setDailyLimit] = useState(null);
  const [type, setType] = useState("pickup");
  const [address, setAddress] = useState("");
  const [notes, setNotes] = useState("");
  const [quantity, setQuantity] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.get(`/food/${id}`).then(({ data }) => setFood(data)).catch(() => toast.error("Not found"));
  }, [id]);

  useEffect(() => {
    if (user?.role === "beneficiary") {
      api.get("/beneficiary/daily-limit").then(({ data }) => setDailyLimit(data)).catch(() => {});
    }
  }, [user]);

  const request = async () => {
    if (!user) return navigate("/login");
    if (user.role !== "beneficiary") return toast.error("Only beneficiaries can request.");
    if (type === "delivery" && !address.trim()) return toast.error("Delivery address is required.");
    if (food.remaining_quantity != null && (!(Number(quantity) > 0) || Number(quantity) > Number(food.remaining_quantity)
      || (food.unit === "meal" && !Number.isInteger(Number(quantity))))) {
      return toast.error(t("benefit_quantity") + " · " + t("donation_remaining_quantity") + " " + formatQuantity(food.remaining_quantity));
    }
    setBusy(true);
    try {
      await api.post("/requests", {
        food_id: id,
        type,
        delivery_address: type === "delivery" ? address : null,
        notes,
        requested_quantity: quantity === "" ? null : quantity,
      });
      toast.success("Request sent!");
      navigate("/my-requests");
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.detail ?? err.response?.data?.message));
    } finally {
      setBusy(false);
    }
  };

  if (!food) {
    return (
      <DashboardLayout role={user?.role || "beneficiary"}>
        <div className="py-20 text-center text-gray-400">Loading...</div>
      </DashboardLayout>
    );
  }

  const remainingFormatted = formatQuantity(food.remaining_quantity);
  const originalFormatted = formatQuantity(food.original_quantity);
  const quantityDisplay = food.remaining_quantity != null && food.original_quantity != null && food.unit
    ? `${remainingFormatted} / ${originalFormatted} ${t("donation_unit_" + food.unit)}`
    : food.quantity;

  const isMeal = food.unit === "meal";
  const hasLimit = isMeal && dailyLimit && dailyLimit.effective_limit != null;
  const limitReached = hasLimit && dailyLimit.remaining_today <= 0;
  const maxAllowed = food.remaining_quantity != null
    ? (hasLimit ? Math.min(Number(food.remaining_quantity), dailyLimit.remaining_today) : Number(food.remaining_quantity))
    : null;

  return (
    <DashboardLayout role={user?.role || "beneficiary"}>
      <Link to="/browse" className="inline-flex items-center gap-2 text-gray-500 hover:text-rose-600 text-sm mb-6" data-testid="back-link">
        <ArrowLeft size={16} className="rtl:rotate-180" /> {t("back")}
      </Link>
      <div className="grid lg:grid-cols-2 gap-10">
        <div>
          <div className="aspect-[4/3] bg-gray-100 rounded-2xl overflow-hidden border border-gray-100">
            {food.image_url && <img src={food.image_url} alt={food.title} className="w-full h-full object-cover" />}
          </div>
        </div>
        <div>
          <div className="flex items-center gap-2 flex-wrap mb-3">
            <StatusBadge donation status={food.status} />
            <ExpirationBadge condition={food.expiration_condition} secondsUntilExpiry={food.seconds_until_expiry} />
            {food.category && (
              <span className="text-xs px-2.5 py-0.5 rounded-full bg-rose-50 text-rose-700 font-medium">
                {lang === "ar" ? food.category.category_name_ar : food.category.category_name}
              </span>
            )}
            <span className="text-xs text-gray-400">{food.restaurant_name}</span>
          </div>
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{food.title}</h1>
          <p className="text-gray-600 mt-3 leading-relaxed">{food.description}</p>

          <div className="grid grid-cols-2 gap-4 mt-6">
            <Info icon={<Package size={16} />} label={t("quantity")} value={quantityDisplay} />
            <Info icon={<MapPin size={16} />} label={t("location")} value={food.location} />
            <Info
              icon={<Clock size={16} />}
              label={food.expiry_datetime ? t("donation_expiry_datetime") : t("donor_donation_date")}
              value={new Date(food.expiry_datetime || food.created_at).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "medium", timeStyle: "short" })}
            />
            <Info label={t("price")} value={<span className="text-rose-600 font-semibold">{food.price > 0 ? `$${food.price.toFixed(2)}` : t("free")}</span>} />
          </div>

          {hasLimit && (
            <div className={`mt-6 rounded-2xl border p-4 text-sm ${limitReached ? "border-rose-200 bg-rose-50 text-rose-800" : "border-blue-100 bg-blue-50/70 text-blue-900"}`} data-testid="daily-limit-banner">
              <div className="flex items-center justify-between gap-2 flex-wrap font-semibold">
                <span className="inline-flex items-center gap-1.5">
                  <ShieldAlert size={16} /> {t("daily_limit_title")} ({t("beneficiary_type_" + dailyLimit.beneficiary_type)})
                </span>
                <span>{dailyLimit.effective_limit} {t("donation_unit_meal")}</span>
              </div>
              <div className="mt-1.5 flex items-center gap-4 flex-wrap text-xs">
                <span>{t("daily_limit_used")}: <strong>{dailyLimit.used_today}</strong></span>
                <span>{t("daily_limit_remaining")}: <strong>{dailyLimit.remaining_today}</strong></span>
              </div>
              {limitReached && <p className="mt-2 text-xs font-medium">{t("daily_limit_reached")}</p>}
            </div>
          )}

          {["available", "partially_reserved", "partially_received"].includes(food.status)
            && (food.remaining_quantity == null || Number(food.remaining_quantity) > 0) && (!user || user.role === "beneficiary") && (
            <div className="mt-8 bg-white border border-gray-100 rounded-2xl p-6 shadow-sm">
              <h3 className="font-semibold text-gray-900 mb-4">{t("request_food")}</h3>
              {food.remaining_quantity != null && (
                <label className="mb-4 block space-y-1 text-sm font-medium">
                  <span>{t("benefit_quantity")} · {t("donation_unit_" + food.unit)}</span>
                  <input
                    type="number"
                    min={food.unit === "meal" ? "1" : "0.001"}
                    max={maxAllowed > 0 ? maxAllowed : Number(food.remaining_quantity)}
                    step={food.unit === "meal" ? "1" : "0.001"}
                    value={quantity}
                    onChange={(e) => setQuantity(e.target.value)}
                    disabled={limitReached}
                    className="w-full rounded-xl border border-gray-200 px-4 py-2 disabled:bg-gray-50"
                    data-testid="req-quantity"
                  />
                  <span className="block text-gray-600 text-xs">
                    {t("donation_remaining_quantity")}: <strong>{remainingFormatted}</strong> {t("donation_unit_" + food.unit)}
                    {food.unit === "meal" && " · " + t("meal_capacity")}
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
                <div className="mt-4">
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
              )}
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
                disabled={busy || limitReached}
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
