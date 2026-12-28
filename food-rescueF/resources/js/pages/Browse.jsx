import React, { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { MapPin, Clock, Search, RotateCcw } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { ExpirationBadge, StatusBadge } from "../components/Status";
import { useLang } from "../context/LangContext";
import { api } from "../lib/api";
import { formatQuantity } from "../lib/format";

const DEFAULT_FILTERS = {
  q: "",
  category_id: "",
  status: "available",
  expiration: "",
  sort: "newest",
  free_only: false,
};

export default function Browse() {
  const { t, lang } = useLang();
  const [items, setItems] = useState([]);
  const [categories, setCategories] = useState([]);
  const [filters, setFilters] = useState(DEFAULT_FILTERS);
  const [loading, setLoading] = useState(true);

  const load = async (activeFilters = filters) => {
    setLoading(true);
    try {
      const params = {};
      if (activeFilters.q.trim()) params.q = activeFilters.q.trim();
      if (activeFilters.category_id) params.category_id = activeFilters.category_id;
      if (activeFilters.status) params.status = activeFilters.status;
      if (activeFilters.expiration) params.expiration = activeFilters.expiration;
      if (activeFilters.sort) params.sort = activeFilters.sort;
      if (activeFilters.free_only) params.free_only = "1";
      const { data } = await api.get("/food", { params });
      setItems(data);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    api.get("/food/categories")
      .then(({ data }) => setCategories(data.categories || []))
      .catch(() => {});
    load(DEFAULT_FILTERS);
    // eslint-disable-next-line
  }, []);

  const updateFilter = (key, value) => {
    const next = { ...filters, [key]: value };
    setFilters(next);
    if (key !== "q") {
      load(next);
    }
  };

  const resetFilters = () => {
    setFilters(DEFAULT_FILTERS);
    load(DEFAULT_FILTERS);
  };

  return (
    <DashboardLayout role="beneficiary">
      <div className="flex items-end justify-between gap-4 flex-wrap mb-6">
        <div>
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("browse")}</h1>
          <p className="text-gray-500 mt-1">{t("hero_sub")}</p>
        </div>
      </div>

      <form
        onSubmit={(e) => { e.preventDefault(); load(filters); }}
        className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm mb-8 space-y-3"
        data-testid="browse-filters"
      >
        <div className="grid sm:grid-cols-2 lg:grid-cols-5 gap-3">
          <div className="relative lg:col-span-2">
            <Search size={18} className="absolute top-1/2 -translate-y-1/2 start-3.5 text-gray-400" />
            <input
              value={filters.q}
              onChange={(e) => updateFilter("q", e.target.value)}
              placeholder={t("search_placeholder")}
              className="w-full ps-10 pe-4 py-2.5 rounded-xl border border-gray-200 bg-white text-sm focus:ring-2 focus:ring-rose-200 focus:border-rose-400 outline-none"
              data-testid="browse-search"
            />
          </div>

          <select
            value={filters.category_id}
            onChange={(e) => updateFilter("category_id", e.target.value)}
            className="rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-rose-400"
            data-testid="browse-category"
          >
            <option value="">{t("donor_all_categories")}</option>
            {categories.map((c) => (
              <option key={c.category_id} value={c.category_id}>
                {lang === "ar" ? c.category_name_ar : c.category_name}
              </option>
            ))}
          </select>

          <select
            value={filters.status}
            onChange={(e) => updateFilter("status", e.target.value)}
            className="rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-rose-400"
            data-testid="browse-status"
          >
            <option value="available">{t("browse_status_available")}</option>
            <option value="reserved">{t("browse_status_reserved")}</option>
            <option value="completed">{t("browse_status_completed")}</option>
            <option value="expired">{t("browse_status_expired")}</option>
            <option value="all">{t("browse_status_all")}</option>
          </select>

          <select
            value={filters.expiration}
            onChange={(e) => updateFilter("expiration", e.target.value)}
            className="rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-rose-400"
            data-testid="browse-expiration"
          >
            <option value="">{t("donor_all_expirations")}</option>
            <option value="valid">{t("expiration_valid")}</option>
            <option value="near_expiration">{t("expiration_near_expiration")}</option>
            <option value="expired">{t("expiration_expired")}</option>
          </select>
        </div>

        <div className="flex items-center justify-between gap-3 flex-wrap pt-1 text-sm">
          <div className="flex items-center gap-4 flex-wrap">
            <label className="inline-flex items-center gap-2 text-gray-700 cursor-pointer">
              <input
                type="checkbox"
                checked={filters.free_only}
                onChange={(e) => updateFilter("free_only", e.target.checked)}
                className="rounded border-gray-300 text-rose-500 focus:ring-rose-200"
                data-testid="browse-free-only"
              />
              <span>{t("browse_free_only")}</span>
            </label>

            <select
              value={filters.sort}
              onChange={(e) => updateFilter("sort", e.target.value)}
              className="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-700 outline-none focus:border-rose-400"
              data-testid="browse-sort"
            >
              <option value="newest">{t("browse_sort_newest")}</option>
              <option value="expiry">{t("browse_sort_expiry")}</option>
              <option value="oldest">{t("browse_sort_oldest")}</option>
            </select>
          </div>

          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={resetFilters}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-gray-200 text-gray-600 hover:bg-gray-50 text-xs font-medium"
              data-testid="browse-reset"
            >
              <RotateCcw size={13} /> {t("browse_reset_filters")}
            </button>
            <button
              type="submit"
              className="px-4 py-1.5 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-xs font-medium"
            >
              {t("users_search")}
            </button>
          </div>
        </div>
      </form>

      {loading ? (
        <div className="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
          {[...Array(6)].map((_, i) => (
            <div key={i} className="h-80 bg-white rounded-2xl border border-gray-100 animate-pulse" />
          ))}
        </div>
      ) : items.length === 0 ? (
        <EmptyState text={t("no_data")} />
      ) : (
        <div className="grid md:grid-cols-2 lg:grid-cols-3 gap-6" data-testid="food-grid">
          {items.map((f) => {
            const qtyText = f.remaining_quantity != null && f.original_quantity != null && f.unit
              ? `${formatQuantity(f.remaining_quantity)} / ${formatQuantity(f.original_quantity)} ${t("donation_unit_" + f.unit)}`
              : f.quantity;

            return (
              <Link key={f.id} to={`/food/${f.id}`} className="group" data-testid={`food-card-${f.id}`}>
                <div className="bg-white rounded-2xl border border-gray-100 shadow-sm group-hover:shadow-md transition-all overflow-hidden h-full flex flex-col">
                  <div className="h-48 w-full bg-gray-100 relative">
                    {f.image_url && (
                      <img src={f.image_url} alt={f.title} className="w-full h-full object-cover" />
                    )}
                    <div className="absolute top-3 end-3 flex items-center gap-1.5">
                      <StatusBadge donation status={f.status} />
                    </div>
                  </div>
                  <div className="p-5 flex-1 flex flex-col">
                    <div className="flex items-center gap-1.5 flex-wrap mb-2">
                      {f.category && (
                        <span className="text-[11px] px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 font-medium">
                          {lang === "ar" ? f.category.category_name_ar : f.category.category_name}
                        </span>
                      )}
                      <ExpirationBadge condition={f.expiration_condition} secondsUntilExpiry={f.seconds_until_expiry} />
                    </div>
                    <h3 className="text-lg font-semibold text-gray-900 line-clamp-1">{f.title}</h3>
                    <p className="text-sm text-gray-600 mt-1 line-clamp-2">{f.description}</p>
                    <div className="mt-4 space-y-1.5 text-sm text-gray-500">
                      <div className="flex items-center gap-2">
                        <MapPin size={14} className="shrink-0" /> <span className="truncate">{f.location}</span>
                      </div>
                      <div className="flex items-center gap-2">
                        <Clock size={14} className="shrink-0" />
                        <span>
                          {f.expiry_datetime
                            ? `${t("donation_expiry_datetime")}: ${new Date(f.expiry_datetime).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "short", timeStyle: "short" })}`
                            : new Date(f.created_at).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "medium", timeStyle: "short" })}
                        </span>
                      </div>
                    </div>
                    <div className="mt-auto pt-4 flex items-center justify-between border-t border-gray-100">
                      <span className="text-xs font-medium text-gray-700">{qtyText}</span>
                      <span className="text-rose-600 font-semibold">
                        {f.price > 0 ? `$${f.price.toFixed(2)}` : t("free")}
                      </span>
                    </div>
                  </div>
                </div>
              </Link>
            );
          })}
        </div>
      )}
    </DashboardLayout>
  );
}

export function EmptyState({ text }) {
  return (
    <div className="py-20 text-center bg-white border border-dashed border-gray-200 rounded-2xl">
      <p className="text-gray-400">{text}</p>
    </div>
  );
}
