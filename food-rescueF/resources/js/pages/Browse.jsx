import React, { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { MapPin, Clock, Search, LocateFixed, ShieldCheck } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { EmptyState as IkramEmptyState, PageHeader } from "../components/IkramUI";
import { ExpirationBadge, StatusBadge } from "../components/Status";
import { useAuth } from "../context/AuthContext";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";
import { toast } from "sonner";

export default function Browse() {
  const { t, lang } = useLang();
  const { user } = useAuth();
  const [items, setItems] = useState([]);
  const [categories, setCategories] = useState([]);
  const [summary, setSummary] = useState(user?.daily_benefit_summary ?? null);
  const [q, setQ] = useState("");
  const [categoryId, setCategoryId] = useState("");
  const [expiration, setExpiration] = useState("");
  const [maxDistance, setMaxDistance] = useState("");
  const [coords, setCoords] = useState(() => ({
    latitude: user?.profile?.latitude ?? null,
    longitude: user?.profile?.longitude ?? null,
  }));
  const [locating, setLocating] = useState(false);
  const [loading, setLoading] = useState(true);

  const load = async (overrides = {}) => {
    setLoading(true);
    try {
      const nextQ = overrides.q !== undefined ? overrides.q : q;
      const nextCat = overrides.categoryId !== undefined ? overrides.categoryId : categoryId;
      const nextExp = overrides.expiration !== undefined ? overrides.expiration : expiration;
      const nextDist = overrides.maxDistance !== undefined ? overrides.maxDistance : maxDistance;
      const nextCoords = overrides.coords !== undefined ? overrides.coords : coords;

      const params = {};
      if (nextQ) params.q = nextQ;
      if (nextCat) params.category_id = nextCat;
      if (nextExp) params.expiration = nextExp;
      if (nextCoords?.latitude != null && nextCoords?.longitude != null) {
        params.latitude = nextCoords.latitude;
        params.longitude = nextCoords.longitude;
      }
      if (nextDist) params.max_distance_km = nextDist;

      const { data } = await api.get("/food", { params });
      setItems(data);
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_load_failed"));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    api.get("/food/categories")
      .then(({ data }) => setCategories(Array.isArray(data) ? data : (data?.categories || [])))
      .catch(() => {});
    if (user?.role === "beneficiary") {
      api.get("/beneficiary/summary")
        .then(({ data }) => { if (data?.daily_benefit_summary) setSummary(data.daily_benefit_summary); })
        .catch(() => {});
    }
    load();
    // eslint-disable-next-line
  }, []);

  const detectLocation = () => {
    if (!navigator.geolocation) {
      toast.error(t("geo_unsupported"));
      return;
    }
    setLocating(true);
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        const nextCoords = {
          latitude: Number(pos.coords.latitude.toFixed(6)),
          longitude: Number(pos.coords.longitude.toFixed(6)),
        };
        setCoords(nextCoords);
        setLocating(false);
        load({ coords: nextCoords });
      },
      () => {
        toast.error(t("geo_failed"));
        setLocating(false);
      },
      { enableHighAccuracy: true, timeout: 10000 }
    );
  };

  return (
    <DashboardLayout role="beneficiary">
      {summary && (
        <div
          className="mb-6 rounded-brand-lg border border-ikram-sage/60 bg-ikram-olive-soft px-5 py-3.5 flex flex-wrap items-center justify-between gap-3"
          data-testid="daily-benefit-banner"
        >
          <div className="flex items-center gap-2.5 text-sm text-ikram-deep">
            <ShieldCheck size={18} strokeWidth={1.75} className="text-ikram-olive shrink-0" />
            <span className="font-semibold">{t("daily_benefit_balance")}:</span>
            {summary.effective_limit === null ? (
              <span>{t("daily_limit_unlimited")}</span>
            ) : (
              <span>
                {t("daily_remaining_today")}: <strong>{summary.remaining_today}</strong> / {summary.effective_limit} {t("donation_unit_meal")}
                {" · "}
                {t("daily_consumed_today")}: <strong>{summary.consumed_today}</strong>
              </span>
            )}
          </div>
          <Link to="/my-requests" className="ikram-link text-xs font-semibold underline">
            {t("my_requests")}
          </Link>
        </div>
      )}

      <PageHeader title={t("browse")} subtitle={t("hero_sub")} />

      <form
        onSubmit={(e) => { e.preventDefault(); load(); }}
        className="ikram-card p-4 mb-6 flex flex-wrap items-center gap-3"
      >
        <div className="relative flex-1 min-w-52">
          <Search size={17} strokeWidth={1.75} className="absolute top-1/2 -translate-y-1/2 start-3.5 text-ikram-earth" />
          <input
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={t("search_placeholder")}
            className="ikram-input ps-10 pe-4 py-2.5 text-sm"
            data-testid="browse-search"
          />
        </div>
        <select
          value={categoryId}
          onChange={(e) => { setCategoryId(e.target.value); load({ categoryId: e.target.value }); }}
          className="ikram-input w-auto px-3 py-2.5 text-sm"
          data-testid="browse-category"
        >
          <option value="">{t("donation_all_categories")}</option>
          {categories.map((c) => (
            <option key={c.category_id} value={c.category_id}>
              {lang === "ar" ? c.category_name_ar : c.category_name}
            </option>
          ))}
        </select>
        <select
          value={expiration}
          onChange={(e) => { setExpiration(e.target.value); load({ expiration: e.target.value }); }}
          className="ikram-input w-auto px-3 py-2.5 text-sm"
          data-testid="browse-expiration"
        >
          <option value="">{t("donor_all_expirations")}</option>
          <option value="valid">{t("expiration_valid")}</option>
          <option value="near_expiration">{t("expiration_near_expiration")}</option>
        </select>
        <select
          value={maxDistance}
          onChange={(e) => { setMaxDistance(e.target.value); load({ maxDistance: e.target.value }); }}
          className="ikram-input w-auto px-3 py-2.5 text-sm"
          data-testid="browse-distance"
        >
          <option value="">{t("distance_any")}</option>
          {[5, 10, 25, 50, 100].map((km) => (
            <option key={km} value={String(km)}>
              {t("distance_within_km")} {km} {t("distance_km_unit")}
            </option>
          ))}
        </select>
        <button
          type="button"
          disabled={locating}
          onClick={detectLocation}
          className="ikram-btn-secondary px-3.5 py-2.5 text-xs"
          data-testid="browse-detect-location"
        >
          <LocateFixed size={15} strokeWidth={1.75} /> {locating ? t("users_loading") : t("use_current_location")}
        </button>
      </form>

      {loading ? (
        <div className="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
          {[...Array(6)].map((_, i) => (
            <div key={i} className="h-80 bg-ikram-surface rounded-brand-lg border border-ikram-sage/35 animate-pulse" />
          ))}
        </div>
      ) : items.length === 0 ? (
        <EmptyState text={t("no_data")} />
      ) : (
        <div className="grid md:grid-cols-2 lg:grid-cols-3 gap-6" data-testid="food-grid">
          {items.map((f) => (
            <Link key={f.id} to={`/food/${f.id}`} className="group" data-testid={`food-card-${f.id}`}>
              <div className="ikram-card group-hover:shadow-brand-md group-hover:border-ikram-olive/50 transition-all overflow-hidden h-full flex flex-col">
                <div className="h-48 w-full bg-ikram-beige/60 relative">
                  {f.image_url && (
                    <img src={f.image_url} alt={f.title} className="w-full h-full object-cover" />
                  )}
                  <div className="absolute top-3 end-3 flex flex-col items-end gap-1">
                    <StatusBadge status={f.status} />
                    <ExpirationBadge condition={f.expiration_condition} secondsUntilExpiry={f.seconds_until_expiry} />
                    {typeof f.distance_km === "number" && (
                      <span className="ikram-badge inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-ikram-surface/95 text-ikram-deep border border-ikram-sage/60">
                        {f.distance_km} {t("distance_from_you")}
                      </span>
                    )}
                  </div>
                </div>
                <div className="p-5 flex-1 flex flex-col">
                  <h3 className="text-lg font-bold font-heading text-ikram-deep line-clamp-1">{f.title}</h3>
                  <p className="text-sm text-ikram-earth mt-1 line-clamp-2">{f.description}</p>
                  <div className="mt-4 space-y-2 text-sm text-ikram-earth">
                    <div className="flex items-center gap-2">
                      <MapPin size={14} strokeWidth={1.75} className="text-ikram-olive shrink-0" /> {f.location}
                    </div>
                    <div className="flex items-center gap-2">
                      <Clock size={14} strokeWidth={1.75} className="text-ikram-olive shrink-0" />
                      {new Date(f.created_at).toLocaleString(lang === "ar" ? "ar-EG" : "en-US", { dateStyle: "medium", timeStyle: "short" })}
                    </div>
                  </div>
                  <div className="mt-4 flex items-center justify-between pt-4 border-t border-ikram-sage/35">
                    <span className="text-xs text-ikram-earth font-medium">
                      {f.remaining_quantity != null ? `${f.remaining_quantity} ${t("donation_unit_" + f.unit)}` : f.quantity}
                    </span>
                    <span className="text-ikram-olive font-bold">
                      {f.price > 0 ? `$${f.price.toFixed(2)}` : t("free")}
                    </span>
                  </div>
                </div>
              </div>
            </Link>
          ))}
        </div>
      )}
    </DashboardLayout>
  );
}

export function EmptyState({ text }) {
  return <IkramEmptyState text={text} />;
}
