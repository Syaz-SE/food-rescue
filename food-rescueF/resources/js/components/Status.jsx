import React from "react";
import { useLang } from "../context/LangContext";

const map = {
  available: { en: "Available", ar: "متاح", cls: "bg-emerald-50 text-emerald-700 border-emerald-200" },
  reserved: { en: "Reserved", ar: "محجوز", cls: "bg-amber-50 text-amber-700 border-amber-200" },
  completed: { en: "Completed", ar: "مكتمل", cls: "bg-gray-100 text-gray-700 border-gray-200" },
  pending: { en: "Pending", ar: "قيد الانتظار", cls: "bg-amber-50 text-amber-700 border-amber-200" },
  accepted: { en: "Accepted", ar: "مقبول", cls: "bg-blue-50 text-blue-700 border-blue-200" },
  rejected: { en: "Rejected", ar: "مرفوض", cls: "bg-gray-100 text-gray-500 border-gray-200" },
  on_the_way: { en: "On the way", ar: "في الطريق", cls: "bg-blue-50 text-blue-700 border-blue-200" },
  awaiting_acceptance: { en: "Awaiting volunteer", ar: "بانتظار قبول المتطوع", cls: "bg-amber-50 text-amber-800 border-amber-200" },
  in_delivery: { en: "In delivery", ar: "قيد التوصيل", cls: "bg-indigo-50 text-indigo-700 border-indigo-200" },
  declined: { en: "Declined", ar: "مرفوض من المتطوع", cls: "bg-rose-50 text-rose-700 border-rose-200" },
  picked_up: { en: "Picked up", ar: "تم الاستلام", cls: "bg-indigo-50 text-indigo-700 border-indigo-200" },
  delivered: { en: "Delivered", ar: "تم التسليم", cls: "bg-emerald-50 text-emerald-700 border-emerald-200" },
  in_progress: { en: "In progress", ar: "قيد التنفيذ", cls: "bg-blue-50 text-blue-700 border-blue-200" },
  partially_reserved: { en: "Partially reserved", ar: "محجوز جزئياً", cls: "bg-amber-50 text-amber-700 border-amber-200" },
  partially_received: { en: "Partially received", ar: "مستلم جزئياً", cls: "bg-indigo-50 text-indigo-700 border-indigo-200" },
  cancelled: { en: "Cancelled", ar: "ملغى", cls: "bg-gray-100 text-gray-700 border-gray-200" },
  expired: { en: "Expired", ar: "منتهي الصلاحية", cls: "bg-rose-50 text-rose-700 border-rose-200" },
};

export function StatusBadge({ status, donation = false }) {
  const { lang, t } = useLang();
  const s = map[status] || { en: status, ar: status, cls: "bg-gray-100 text-gray-700 border-gray-200" };
  return (
    <span
      className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-medium border ${s.cls}`}
      data-testid={`status-${status}`}
    >
      {donation ? t("food_state_" + status) : s[lang] || s.en}
    </span>
  );
}

export function ExpirationBadge({ condition, secondsUntilExpiry }) {
  const { lang, t } = useLang();
  if (!condition || condition === "unknown") return null;

  if (condition === "expired") {
    return (
      <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border bg-rose-50 text-rose-700 border-rose-200">
        {t("expiration_expired")}
      </span>
    );
  }
  if (condition === "near_expiration") {
    const hrs = typeof secondsUntilExpiry === "number" && secondsUntilExpiry > 0 ? Math.ceil(secondsUntilExpiry / 3600) : null;
    const suffix = hrs !== null ? (lang === "ar" ? ` (${hrs} س)` : ` (${hrs}h)`) : "";
    return (
      <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border bg-amber-50 text-amber-800 border-amber-300">
        {t("expiration_near_expiration")}{suffix}
      </span>
    );
  }
  return (
    <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border bg-emerald-50 text-emerald-700 border-emerald-200">
      {t("expiration_valid")}
    </span>
  );
}

export function StatusTracker({ status }) {
  const steps = ["accepted", "on_the_way", "picked_up", "delivered"];
  const { t } = useLang();
  const normalized = status === "in_delivery" ? "picked_up" : status === "awaiting_acceptance" ? "accepted" : status;
  const idx = steps.indexOf(normalized);
  return (
    <div className="flex items-center gap-2 w-full">
      {steps.map((s, i) => (
        <React.Fragment key={s}>
          <div className="flex flex-col items-center gap-1 flex-1">
            <div
              className={`w-8 h-8 rounded-full flex items-center justify-center text-xs font-semibold ${
                i <= idx ? "bg-rose-500 text-white" : "bg-gray-200 text-gray-500"
              }`}
            >
              {i + 1}
            </div>
            <span className={`text-xs text-center ${i <= idx ? "text-gray-900 font-medium" : "text-gray-400"}`}>{t(s)}</span>
          </div>
          {i < steps.length - 1 && (
            <div className={`h-0.5 flex-1 ${i < idx ? "bg-rose-500" : "bg-gray-200"}`} />
          )}
        </React.Fragment>
      ))}
    </div>
  );
}

export function PickupTracker({ status }) {
  const steps = [
    { key: "pending", labelKey: "donor_pickup_step_pending" },
    { key: "accepted", labelKey: "donor_pickup_step_accepted" },
    { key: "completed", labelKey: "donor_pickup_step_completed" },
  ];
  const { t } = useLang();
  const idx = steps.findIndex((s) => s.key === status);
  return (
    <div className="flex items-center gap-2 w-full">
      {steps.map((s, i) => (
        <React.Fragment key={s.key}>
          <div className="flex flex-col items-center gap-1 flex-1">
            <div
              className={`w-7 h-7 rounded-full flex items-center justify-center text-xs font-semibold ${
                i <= idx ? "bg-emerald-600 text-white" : "bg-gray-200 text-gray-500"
              }`}
            >
              {i + 1}
            </div>
            <span className={`text-xs text-center ${i <= idx ? "text-gray-900 font-medium" : "text-gray-400"}`}>{t(s.labelKey)}</span>
          </div>
          {i < steps.length - 1 && (
            <div className={`h-0.5 flex-1 ${i < idx ? "bg-emerald-600" : "bg-gray-200"}`} />
          )}
        </React.Fragment>
      ))}
    </div>
  );
}

/**
 * Unified 4-Stage Donor Request & Delivery Tracker (Requirement 3.3):
 * 1. Reserved -> 2. Food received from donor -> 3. In delivery -> 4. Food delivered to beneficiary
 */
export function FourStageTracker({ stage, collectionMethod = "delivery" }) {
  const { t } = useLang();
  const allSteps = [
    { key: "reserved", labelKey: "stage_reserved" },
    { key: "received_from_donor", labelKey: "stage_received_from_donor" },
    { key: "in_delivery", labelKey: "stage_in_delivery" },
    { key: "delivered_to_beneficiary", labelKey: "stage_delivered_to_beneficiary" },
  ];
  const steps = collectionMethod === "pickup"
    ? allSteps.filter((s) => s.key !== "in_delivery")
    : allSteps;
  const idx = steps.findIndex((s) => s.key === stage);
  return (
    <div className="flex items-center gap-2 w-full" data-testid="four-stage-tracker">
      {steps.map((s, i) => (
        <React.Fragment key={s.key}>
          <div className="flex flex-col items-center gap-1 flex-1">
            <div
              className={`w-7 h-7 rounded-full flex items-center justify-center text-xs font-semibold ${
                i <= idx ? "bg-rose-500 text-white" : "bg-gray-200 text-gray-500"
              }`}
            >
              {i + 1}
            </div>
            <span className={`text-[11px] text-center leading-tight ${i <= idx ? "text-gray-900 font-medium" : "text-gray-400"}`}>
              {t(s.labelKey)}
            </span>
          </div>
          {i < steps.length - 1 && (
            <div className={`h-0.5 flex-1 ${i < idx ? "bg-rose-500" : "bg-gray-200"}`} />
          )}
        </React.Fragment>
      ))}
    </div>
  );
}
