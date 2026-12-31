import React, { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { toast } from "sonner";
import { Users, Utensils, Truck, Activity, Inbox, CheckCircle2, Recycle, Package, Download, AlertTriangle } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { LoadingState } from "../components/IkramUI";
import AdminFoodMonitoring from "../components/AdminFoodMonitoring";
import { StatusBadge } from "../components/Status";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

const REPORT_TYPES = [
  "donations",
  "requests",
  "matching",
  "users",
  "pickups",
  "deliveries",
  "conflicts",
  "volunteer_performance",
];

const DELIVERY_STATUSES = [
  "awaiting_acceptance",
  "on_the_way",
  "picked_up",
  "in_delivery",
  "delivered",
  "declined",
  "cancelled",
];

export default function AdminDashboard({ tab = "overview" }) {
  const { t } = useLang();
  const [overview, setOverview] = useState(null);
  const [comprehensive, setComprehensive] = useState(null);
  const [expiring, setExpiring] = useState([]);
  const [deliveryState, setDeliveryState] = useState({ deliveries: [], unassigned_requests: [] });
  const [deliveryFilters, setDeliveryFilters] = useState({ status: "", search: "" });
  const [analytics, setAnalytics] = useState([]);
  const [loading, setLoading] = useState(true);

  const load = async (signal) => {
    if (["foods", "requests"].includes(tab)) {
      setLoading(false);
      return;
    }
    setLoading(true);
    try {
      if (tab === "overview") {
        const [{ data: o }, { data: c }, { data: e }] = await Promise.all([
          api.get("/admin/stats/overview", { signal }),
          api.get("/admin/stats/comprehensive", { signal }),
          api.get("/admin/foods/expiring", { signal }),
        ]);
        if (signal?.aborted) return;
        setOverview(o);
        setComprehensive(c);
        setExpiring(e.data || []);
      } else if (tab === "deliveries") {
        const { data } = await api.get("/admin/deliveries/manage", { params: deliveryFilters, signal });
        if (signal?.aborted) return;
        setDeliveryState(data);
      } else if (tab === "analytics") {
        const [{ data: a }, { data: o }, { data: c }, { data: e }] = await Promise.all([
          api.get("/admin/analytics", { signal }),
          api.get("/admin/stats/overview", { signal }),
          api.get("/admin/stats/comprehensive", { signal }),
          api.get("/admin/foods/expiring", { signal }),
        ]);
        if (signal?.aborted) return;
        setAnalytics(a);
        setOverview(o);
        setComprehensive(c);
        setExpiring(e.data || []);
      }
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
    const delay = tab === "deliveries" ? 180 : 0;
    const timer = window.setTimeout(() => load(controller.signal), delay);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
    // eslint-disable-next-line
  }, [tab, deliveryFilters.status, deliveryFilters.search]);

  return (
    <DashboardLayout role="admin">
      <div className="mb-8">
        <h1 className="text-2xl sm:text-3xl font-bold font-heading text-ikram-deep tracking-tight">{t("admin_dashboard")}</h1>
        <p className="text-ikram-earth mt-1 text-sm">{t(`admin_${tab}`)}</p>
        <div className="mt-2 flex flex-wrap gap-4 text-sm font-medium lg:hidden">
          <Link to="/admin/donors" className="ikram-link underline">{t("admin_donors")}</Link>
          <Link to="/admin/beneficiaries" className="ikram-link underline">{t("admin_beneficiaries")}</Link>
          <Link to="/admin/volunteers" className="ikram-link underline">{t("admin_volunteers")}</Link>
          <Link to="/admin/matching" className="ikram-link underline">{t("admin_matching")}</Link>
          <Link to="/admin/feedback" className="ikram-link underline">{t("admin_feedback")}</Link>
        </div>
      </div>

      {["foods", "requests"].includes(tab) ? (
        <AdminFoodMonitoring key={tab} donations={tab === "foods"} />
      ) : loading ? (
        <LoadingState />
      ) : tab === "overview" ? (
        <div className="space-y-6">
          {overview && <OverviewGrid overview={overview} t={t} />}
          {comprehensive && <ComprehensiveLedger comprehensive={comprehensive} t={t} />}
          <ExpiringFoodsCard items={expiring} t={t} />
        </div>
      ) : tab === "deliveries" ? (
        <DeliveriesPanel
          state={deliveryState}
          filters={deliveryFilters}
          setFilters={setDeliveryFilters}
          reload={load}
          t={t}
        />
      ) : tab === "analytics" ? (
        <AnalyticsView analytics={analytics} overview={overview} comprehensive={comprehensive} expiring={expiring} t={t} />
      ) : null}
    </DashboardLayout>
  );
}

function OverviewGrid({ overview, t }) {
  const cards = [
    { icon: <Users />, label: t("total_users"), value: overview.total_users, accent: true },
    { icon: <Utensils />, label: t("total_restaurants"), value: overview.total_restaurants },
    { icon: <Inbox />, label: t("total_beneficiaries"), value: overview.total_beneficiaries },
    { icon: <Truck />, label: t("total_volunteers"), value: overview.total_volunteers },
    { icon: <Package />, label: t("active_listings"), value: overview.active_listings },
    { icon: <CheckCircle2 />, label: t("stats_meals_saved"), value: overview.meals_saved, accent: true },
    { icon: <Truck />, label: t("active_deliveries"), value: overview.active_deliveries },
    { icon: <Activity />, label: t("success_rate"), value: `${overview.success_rate}%` },
    { icon: <Recycle />, label: t("waste_reduction_rate"), value: `${overview.waste_reduction_rate}%`, accent: true },
  ];
  return (
    <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4" data-testid="admin-overview">
      {cards.map((c, i) => (
        <div
          key={i}
          className={`ikram-card p-5 ${c.accent ? "border-ikram-olive/60 bg-ikram-beige/45" : ""}`}
          data-testid={`stat-${i}`}
        >
          <div className={`w-10 h-10 rounded-brand flex items-center justify-center mb-3 ${c.accent ? "bg-ikram-olive text-ikram-ivory" : "bg-ikram-beige text-ikram-olive"}`}>
            {c.icon}
          </div>
          <div className="text-xs text-ikram-earth font-medium">{c.label}</div>
          <div className={`text-3xl font-bold font-heading tabular-nums mt-1 ${c.accent ? "text-ikram-olive" : "text-ikram-deep"}`}>{c.value}</div>
        </div>
      ))}
    </div>
  );
}

function ComprehensiveLedger({ comprehensive, t }) {
  const q = comprehensive.quantities || {};
  const d = comprehensive.donations || {};
  const quantity = (key) => Object.entries(q.by_unit || {})
    .map(([unit, amounts]) => `${amounts[key]} ${t("donation_unit_" + unit)}`).join(" · ") || "—";
  const rve = comprehensive.rescued_vs_expired || null;
  const items = [
    [t("donation_original_quantity"), quantity("original_quantity")],
    [t("donation_remaining_quantity"), quantity("remaining_quantity")],
    [t("donation_reserved_quantity"), quantity("reserved_quantity")],
    [t("donation_collected_quantity"), quantity("collected_quantity")],
    [t("donation_received_quantity"), quantity("delivered_quantity")],
    [t("donation_cancelled_quantity"), quantity("cancelled_quantity")],
    [t("donation_meal_equivalent"), q.meal_equivalent_total ?? 0],
    [t("donor_near_expiration"), d.near_expiration ?? 0],
    [t("donor_expired"), d.expired ?? 0],
  ];
  return (
    <div className="space-y-6">
      <section className="ikram-card p-5 space-y-3">
        <h2 className="font-bold font-heading text-ikram-deep">{t("comprehensive_quantity_ledger")}</h2>
        <dl className="grid grid-cols-2 sm:grid-cols-4 gap-3">
          {items.map(([label, val]) => (
            <div key={label} className="rounded-brand bg-ikram-ivory border border-ikram-sage/35 p-3">
              <dt className="text-xs text-ikram-earth">{label}</dt>
              <dd className="text-xl font-bold font-heading text-ikram-deep tabular-nums mt-1">{val}</dd>
            </div>
          ))}
        </dl>
      </section>
      {rve && (
        <section className="ikram-card p-5 space-y-3" data-testid="rescued-vs-expired-card">
          <h2 className="font-bold font-heading text-ikram-deep">{t("rescued_vs_expired_title")}</h2>
          <dl className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div className="rounded-brand bg-status-success-bg border border-emerald-200 p-3.5">
              <dt className="text-xs text-status-success">{t("rescued_meals_label")}</dt>
              <dd className="text-2xl font-bold font-heading text-status-success tabular-nums mt-1">{rve.rescued_meals}</dd>
            </div>
            <div className="rounded-brand bg-status-danger-bg border border-red-200 p-3.5">
              <dt className="text-xs text-status-danger">{t("expired_meals_label")}</dt>
              <dd className="text-2xl font-bold font-heading text-status-danger tabular-nums mt-1">{rve.expired_meals}</dd>
            </div>
            <div className="rounded-brand bg-ikram-olive-soft border border-ikram-sage/50 p-3.5">
              <dt className="text-xs text-ikram-deep">{t("rescue_rate_label")}</dt>
              <dd className="text-2xl font-bold font-heading text-ikram-olive tabular-nums mt-1">{rve.rescue_rate_pct}%</dd>
            </div>
          </dl>
        </section>
      )}
    </div>
  );
}

function ExpiringFoodsCard({ items, t }) {
  return (
    <section className="ikram-card p-5 space-y-3" data-testid="expiring-foods-list">
      <div className="flex items-center gap-2">
        <AlertTriangle size={18} strokeWidth={1.75} className="text-status-warning" />
        <h2 className="font-bold font-heading text-ikram-deep">{t("expiring_and_expired_donations")}</h2>
      </div>
      {items.length === 0 ? (
        <p className="text-sm text-ikram-earth">{t("no_data")}</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="ikram-table-head text-xs">
              <tr>
                <th className="p-3 text-start">#</th>
                <th className="p-3 text-start">{t("title")}</th>
                <th className="p-3 text-start">{t("donation_remaining_quantity")}</th>
                <th className="p-3 text-start">{t("expiration_condition")}</th>
                <th className="p-3 text-start">{t("donation_expiry_datetime")}</th>
              </tr>
            </thead>
            <tbody>
              {items.map((f) => (
                <tr key={f.id} className="border-t border-ikram-sage/30">
                  <td className="p-3 tabular-nums">{f.id}</td>
                  <td className="p-3 font-medium">
                    <Link to={`/admin/foods?food=${f.id}`} className="ikram-link">{f.title}</Link>
                  </td>
                  <td className="p-3 tabular-nums">{f.remaining_quantity ?? f.quantity}</td>
                  <td className="p-3">
                    <span className={`ikram-badge px-2.5 py-0.5 rounded-full text-xs font-medium ${f.expiration_condition === "expired" ? "bg-status-danger-bg text-status-danger" : "bg-status-warning-bg text-status-warning"}`}>
                      {t("expiration_" + f.expiration_condition)}
                    </span>
                  </td>
                  <td className="p-3 text-xs text-ikram-earth">{f.expiry_datetime ? new Date(f.expiry_datetime).toLocaleString() : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

function DeliveriesPanel({ state, filters, setFilters, reload, t }) {
  const [suggestedByRequest, setSuggestedByRequest] = useState({});
  const [selectedVol, setSelectedVol] = useState({});
  const [busyId, setBusyId] = useState(null);

  const loadSuggestions = async (reqId) => {
    try {
      const { data } = await api.get(`/admin/requests/${reqId}/suggested-volunteers`);
      setSuggestedByRequest((prev) => ({ ...prev, [reqId]: data.volunteers || [] }));
      if (data.volunteers?.length > 0 && !selectedVol[reqId]) {
        setSelectedVol((prev) => ({ ...prev, [reqId]: String(data.volunteers[0].volunteer_id) }));
      }
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("users_load_error"));
    }
  };

  const assign = async (reqId) => {
    const volId = selectedVol[reqId];
    if (!volId) return;
    setBusyId(reqId);
    try {
      await api.post(`/admin/requests/${reqId}/assign-volunteer`, { volunteer_id: Number(volId) });
      toast.success(t("volunteer_assigned_success"));
      reload();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    } finally {
      setBusyId(null);
    }
  };

  const deliveries = state.deliveries || [];
  const unassigned = state.unassigned_requests || [];

  return (
    <div className="space-y-6">
      {unassigned.length > 0 && (
        <section className="ikram-card border-amber-300 p-5 space-y-3" data-testid="unassigned-deliveries">
          <h2 className="font-bold font-heading text-ikram-deep">{t("unassigned_delivery_requests")} ({unassigned.length})</h2>
          <div className="space-y-3">
            {unassigned.map((req) => {
              const suggestions = suggestedByRequest[req.id];
              return (
                <div key={req.id} className="rounded-brand border border-ikram-sage/45 bg-ikram-ivory/60 p-4 flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                  <div className="text-sm">
                    <div className="font-semibold text-ikram-deep">#{req.id} · {req.food_title}</div>
                    <div className="text-xs text-ikram-earth">{t("from")}: {req.restaurant_name} → {t("to")}: {req.beneficiary_name} ({req.delivery_address})</div>
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    {!suggestions ? (
                      <button type="button" onClick={() => loadSuggestions(req.id)}
                        className="ikram-btn-secondary px-3 py-2 text-xs">
                        {t("load_suggested_volunteers")}
                      </button>
                    ) : suggestions.length === 0 ? (
                      <span className="text-xs text-ikram-earth">{t("no_available_volunteers")}</span>
                    ) : (
                      <>
                        <select className="ikram-input w-auto px-3 py-2 text-xs"
                          value={selectedVol[req.id] || ""} onChange={(e) => setSelectedVol((p) => ({ ...p, [req.id]: e.target.value }))}>
                          {suggestions.map((v) => (
                            <option key={v.volunteer_id} value={v.volunteer_id}>
                              {v.name} ({t("matching_score")}: {v.score}, {t("active_assignments")}: {v.active_assignments_count})
                            </option>
                          ))}
                        </select>
                        <button type="button" disabled={busyId === req.id} onClick={() => assign(req.id)}
                          className="ikram-btn-primary px-3 py-2 text-xs">
                          {t("assign_volunteer")}
                        </button>
                      </>
                    )}
                  </div>
                </div>
              );
            })}
          </div>
        </section>
      )}

      <div className="ikram-card p-4 flex flex-wrap gap-3 items-center">
        <input
          type="search"
          placeholder={t("search_placeholder")}
          value={filters.search}
          onChange={(e) => setFilters((f) => ({ ...f, search: e.target.value }))}
          className="ikram-input flex-1 min-w-48 px-3 py-2 text-sm"
        />
        <select
          value={filters.status}
          onChange={(e) => setFilters((f) => ({ ...f, status: e.target.value }))}
          className="ikram-input w-auto px-3 py-2 text-sm"
        >
          <option value="">{t("donor_all_statuses")}</option>
          {DELIVERY_STATUSES.map((s) => (
            <option key={s} value={s}>{t("delivery_state_" + s)}</option>
          ))}
        </select>
      </div>

      {deliveries.length === 0 ? (
        <div className="py-16 text-center text-ikram-earth bg-ikram-surface border border-dashed border-ikram-sage rounded-brand-lg">{t("no_data")}</div>
      ) : (
        <div className="ikram-table-wrap" data-testid="deliveries-table">
          <table className="w-full text-sm">
            <thead className="ikram-table-head text-xs">
              <tr>
                <th className="p-4 text-start">#</th>
                <th className="p-4 text-start">{t("title")}</th>
                <th className="p-4 text-start">{t("from")}</th>
                <th className="p-4 text-start">{t("to")}</th>
                <th className="p-4 text-start">{t("volunteer")}</th>
                <th className="p-4 text-start">{t("status")}</th>
                <th className="p-4 text-start">{t("notes")}</th>
              </tr>
            </thead>
            <tbody>
              {deliveries.map((d) => (
                <tr key={d.id} className="border-t border-ikram-sage/30 hover:bg-ikram-ivory/60">
                  <td className="p-4 tabular-nums">{d.id}</td>
                  <td className="p-4 font-medium text-ikram-deep">{d.food_title || d.request?.food_title || "—"}</td>
                  <td className="p-4 text-ikram-earth">{d.restaurant_name || d.request?.restaurant_name || "—"}</td>
                  <td className="p-4 text-ikram-earth">{d.beneficiary_name || d.request?.beneficiary_name || "—"}</td>
                  <td className="p-4 text-ikram-earth">{d.volunteer_name || "—"}</td>
                  <td className="p-4"><StatusBadge status={d.status} /></td>
                  <td className="p-4 text-xs text-ikram-earth">{d.decline_reason || d.delivery_address || "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

function AnalyticsView({ analytics, overview, comprehensive, expiring, t }) {
  const max = Math.max(1, ...analytics.map((d) => d.meals_saved));
  const [reportType, setReportType] = useState("donations");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [reportData, setReportData] = useState(null);
  const [busyReport, setBusyReport] = useState(false);

  const fetchReport = async (format = "json") => {
    setBusyReport(true);
    try {
      const params = { format, ...(from ? { from } : {}), ...(to ? { to } : {}) };
      if (format === "csv") {
        const res = await api.get(`/admin/reports/${reportType}`, { params, responseType: "blob" });
        const url = URL.createObjectURL(res.data);
        const a = document.createElement("a");
        a.href = url;
        a.download = `ekkram-report-${reportType}.csv`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
        toast.success(t("report_exported_success"));
      } else {
        const { data } = await api.get(`/admin/reports/${reportType}`, { params });
        setReportData(data);
      }
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_load_failed"));
    } finally {
      setBusyReport(false);
    }
  };

  return (
    <div className="space-y-6">
      {overview && <OverviewGrid overview={overview} t={t} />}
      {comprehensive && <ComprehensiveLedger comprehensive={comprehensive} t={t} />}
      <ExpiringFoodsCard items={expiring} t={t} />

      {/* Periodic Reports Export */}
      <section className="ikram-card p-6 space-y-4" data-testid="admin-reports-panel">
        <h3 className="font-bold font-heading text-ikram-deep">{t("admin_reports")}</h3>
        <div className="grid gap-3 sm:grid-cols-4 items-end">
          <label className="text-sm space-y-1">
            <span className="text-ikram-earth">{t("report_type_label")}</span>
            <select value={reportType} onChange={(e) => setReportType(e.target.value)} className="ikram-input px-3 py-2 text-sm">
              {REPORT_TYPES.map((type) => (
                <option key={type} value={type}>{t("report_type_" + type)}</option>
              ))}
            </select>
          </label>
          <label className="text-sm space-y-1">
            <span className="text-ikram-earth">{t("donation_submitted_from")}</span>
            <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className="ikram-input px-3 py-2 text-sm" />
          </label>
          <label className="text-sm space-y-1">
            <span className="text-ikram-earth">{t("donation_submitted_to")}</span>
            <input type="date" value={to} onChange={(e) => setTo(e.target.value)} className="ikram-input px-3 py-2 text-sm" />
          </label>
          <div className="flex gap-2">
            <button type="button" disabled={busyReport} onClick={() => fetchReport("json")}
              className="ikram-btn-secondary flex-1 px-3 py-2 text-sm">
              {t("preview_report")}
            </button>
            <button type="button" disabled={busyReport} onClick={() => fetchReport("csv")}
              className="ikram-btn-primary flex-1 px-3 py-2 text-sm">
              <Download size={14} strokeWidth={1.75} /> CSV
            </button>
          </div>
        </div>

        {reportData && (
          <div className="overflow-x-auto rounded-brand border border-ikram-sage/45">
            <p className="p-3 text-xs text-ikram-earth bg-ikram-beige/60">
              {t("report_type_" + reportData.report_type)} — {reportData.count} rows
            </p>
            {reportData.rows.length > 0 ? (
              <table className="w-full text-xs">
                <thead className="ikram-table-head">
                  <tr>
                    {reportData.columns.map((col) => <th key={col} className="p-2 text-start">{col}</th>)}
                  </tr>
                </thead>
                <tbody>
                  {reportData.rows.slice(0, 50).map((row, idx) => (
                    <tr key={idx} className="border-t border-ikram-sage/30">
                      {reportData.columns.map((col) => <td key={col} className="p-2">{String(row[col] ?? "—")}</td>)}
                    </tr>
                  ))}
                </tbody>
              </table>
            ) : <p className="p-4 text-sm text-ikram-earth">{t("no_data")}</p>}
          </div>
        )}
      </section>

      <div className="ikram-card p-6" data-testid="analytics-chart">
        <h3 className="font-bold font-heading text-ikram-deep mb-6">{t("stats_meals_saved")} — last 7 days</h3>
        <div className="flex items-end gap-3 h-48">
          {!analytics.length && <p>{t("no_data")}</p>}
          {analytics.map((d) => (
            <div key={d.date} className="flex-1 flex flex-col items-center gap-2">
              <div className="w-full bg-ikram-beige/70 rounded-brand relative" style={{ height: "100%" }}>
                <div
                  className="absolute bottom-0 left-0 right-0 bg-ikram-olive rounded-brand transition-all"
                  style={{ height: `${(d.meals_saved / max) * 100}%` }}
                  title={`${d.meals_saved} meals`}
                />
              </div>
              <div className="text-xs text-ikram-earth">{d.date.slice(5)}</div>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
