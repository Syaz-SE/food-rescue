import React, { useEffect, useState } from "react";
import { Star, MessageSquare } from "lucide-react";
import { toast } from "sonner";
import { DashboardLayout } from "../components/Layout";
import { useLang } from "../context/LangContext";
import { api, formatApiError } from "../lib/api";

export default function AdminFeedback() {
  const { t, lang } = useLang();
  const [tab, setTab] = useState("feedback");
  const [feedback, setFeedback] = useState([]);
  const [counts, setCounts] = useState({ open: 0, reviewed: 0, resolved: 0 });
  const [ratings, setRatings] = useState([]);
  const [avgRating, setAvgRating] = useState(null);
  const [totalRatings, setTotalRatings] = useState(0);
  const [statusFilter, setStatusFilter] = useState("");
  const [minRating, setMinRating] = useState("");
  const [search, setSearch] = useState("");
  const [drafts, setDrafts] = useState({});
  const [savingId, setSavingId] = useState(null);
  const [loading, setLoading] = useState(true);

  const load = async (signal) => {
    setLoading(true);
    try {
      if (tab === "feedback") {
        const params = {};
        if (statusFilter) params.status = statusFilter;
        if (search.trim()) params.search = search.trim();
        const { data } = await api.get("/admin/feedback", { params, signal });
        if (signal?.aborted) return;
        setFeedback(data.data || []);
        setCounts(data.counts || { open: 0, reviewed: 0, resolved: 0 });
      } else {
        const params = {};
        if (minRating) params.min_rating = minRating;
        if (search.trim()) params.search = search.trim();
        const { data } = await api.get("/admin/ratings", { params, signal });
        if (signal?.aborted) return;
        setRatings(data.data || []);
        setAvgRating(data.average_rating);
        setTotalRatings(data.total || 0);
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
    const timer = window.setTimeout(() => load(controller.signal), 180);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
    // eslint-disable-next-line
  }, [tab, statusFilter, minRating, search]);

  const updateFeedback = async (item) => {
    const draft = drafts[item.id] || { status: item.status, admin_response: item.admin_response || "" };
    setSavingId(item.id);
    try {
      const { data } = await api.patch(`/admin/feedback/${item.id}`, {
        status: draft.status,
        admin_response: draft.admin_response,
      });
      setFeedback((prev) => prev.map((f) => (f.id === item.id ? { ...f, ...data } : f)));
      toast.success(t("users_saved"));
      load();
    } catch (err) {
      toast.error(formatApiError(err.response?.data?.errors ?? err.response?.data?.message) || t("donor_action_failed"));
    } finally {
      setSavingId(null);
    }
  };

  return (
    <DashboardLayout role="admin">
      <div className="flex flex-wrap items-end justify-between gap-4 mb-6">
        <div>
          <h1 className="text-3xl font-bold text-gray-900 tracking-tight">{t("admin_feedback")}</h1>
          <div className="mt-3 inline-flex rounded-xl border border-gray-200 bg-white p-1 gap-1">
            <button
              type="button"
              onClick={() => setTab("feedback")}
              className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-medium ${
                tab === "feedback" ? "bg-rose-500 text-white" : "text-gray-600 hover:bg-gray-50"
              }`}
              data-testid="admin-tab-feedback"
            >
              <MessageSquare size={14} /> {t("admin_feedback_tab")} ({counts.open})
            </button>
            <button
              type="button"
              onClick={() => setTab("ratings")}
              className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-medium ${
                tab === "ratings" ? "bg-rose-500 text-white" : "text-gray-600 hover:bg-gray-50"
              }`}
              data-testid="admin-tab-ratings"
            >
              <Star size={14} /> {t("admin_ratings_tab")}
            </button>
          </div>
        </div>

        <div className="flex flex-wrap gap-2">
          <input
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t("search_placeholder")}
            className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
          />
          {tab === "feedback" ? (
            <select
              value={statusFilter}
              onChange={(e) => setStatusFilter(e.target.value)}
              className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
            >
              <option value="">{t("donor_filter_all_statuses")}</option>
              {["open", "reviewed", "resolved"].map((s) => (
                <option key={s} value={s}>{t("feedback_status_" + s)}</option>
              ))}
            </select>
          ) : (
            <select
              value={minRating}
              onChange={(e) => setMinRating(e.target.value)}
              className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm"
            >
              <option value="">{t("donor_filter_all_statuses")}</option>
              {[5, 4, 3, 2, 1].map((n) => (
                <option key={n} value={String(n)}>{n}+ ★</option>
              ))}
            </select>
          )}
        </div>
      </div>

      {loading ? (
        <div className="py-16 text-center text-gray-400">...</div>
      ) : tab === "feedback" ? (
        feedback.length === 0 ? (
          <div className="py-16 text-center bg-white rounded-2xl border border-dashed border-gray-200 text-gray-400">{t("no_data")}</div>
        ) : (
          <div className="space-y-4" data-testid="admin-feedback-list">
            {feedback.map((item) => {
              const draft = drafts[item.id] || { status: item.status, admin_response: item.admin_response || "" };
              return (
                <div key={item.id} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 space-y-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                      <h3 className="font-semibold text-gray-900">{item.subject}</h3>
                      <p className="text-xs text-gray-500">
                        {item.beneficiary_name} {item.beneficiary_phone ? `(${item.beneficiary_phone})` : ""}
                        {item.food_title ? ` · #${item.request_id} ${item.food_title}` : ""}
                        {" · "}
                        {new Date(item.created_at).toLocaleString(lang === "ar" ? "ar-EG" : "en-US")}
                      </p>
                    </div>
                    <span className={`px-2.5 py-0.5 rounded-full text-xs font-medium ${
                      item.status === "resolved"
                        ? "bg-emerald-100 text-emerald-800"
                        : item.status === "reviewed"
                        ? "bg-blue-100 text-blue-800"
                        : "bg-amber-100 text-amber-800"
                    }`}>
                      {t("feedback_status_" + item.status)}
                    </span>
                  </div>
                  <p className="text-sm text-gray-700 whitespace-pre-line">{item.message}</p>
                  <div className="pt-3 border-t border-gray-100 grid sm:grid-cols-[180px_1fr_auto] gap-2 items-center">
                    <select
                      value={draft.status}
                      onChange={(e) => setDrafts((p) => ({ ...p, [item.id]: { ...draft, status: e.target.value } }))}
                      className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-xs"
                    >
                      {["open", "reviewed", "resolved"].map((s) => (
                        <option key={s} value={s}>{t("feedback_status_" + s)}</option>
                      ))}
                    </select>
                    <input
                      value={draft.admin_response}
                      onChange={(e) => setDrafts((p) => ({ ...p, [item.id]: { ...draft, admin_response: e.target.value } }))}
                      placeholder={t("feedback_admin_response")}
                      className="rounded-xl border border-gray-200 px-3 py-2 text-xs"
                    />
                    <button
                      type="button"
                      disabled={savingId === item.id}
                      onClick={() => updateFeedback(item)}
                      className="rounded-xl bg-rose-500 hover:bg-rose-600 text-white px-4 py-2 text-xs font-medium disabled:opacity-50"
                    >
                      {savingId === item.id ? "..." : t("save_response")}
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
        )
      ) : (
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-4 max-w-md">
            <div className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm">
              <div className="text-xs text-gray-500">{t("average_rating")}</div>
              <div className="text-2xl font-bold text-amber-600 mt-1">{avgRating !== null ? `${avgRating} / 5` : "—"}</div>
            </div>
            <div className="bg-white rounded-2xl border border-gray-100 p-4 shadow-sm">
              <div className="text-xs text-gray-500">{t("total_ratings")}</div>
              <div className="text-2xl font-bold text-gray-900 mt-1">{totalRatings}</div>
            </div>
          </div>

          {ratings.length === 0 ? (
            <div className="py-16 text-center bg-white rounded-2xl border border-dashed border-gray-200 text-gray-400">{t("no_data")}</div>
          ) : (
            <div className="bg-white rounded-2xl border border-gray-100 overflow-x-auto shadow-sm" data-testid="admin-ratings-table">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-gray-500 uppercase text-xs">
                  <tr>
                    <th className="p-3 text-start">#</th>
                    <th className="p-3 text-start">{t("title")}</th>
                    <th className="p-3 text-start">{t("users_role_beneficiary")}</th>
                    <th className="p-3 text-start">{t("users_role_donor")}</th>
                    <th className="p-3 text-start">{t("volunteer")}</th>
                    <th className="p-3 text-start">{t("rating_stars_label")}</th>
                    <th className="p-3 text-start">{t("notes")}</th>
                  </tr>
                </thead>
                <tbody>
                  {ratings.map((r) => (
                    <tr key={r.id} className="border-t border-gray-100">
                      <td className="p-3 tabular-nums">{r.request_id}</td>
                      <td className="p-3 font-medium text-gray-900">{r.food_title || "—"}</td>
                      <td className="p-3 text-gray-600">{r.beneficiary_name || "—"}</td>
                      <td className="p-3 text-gray-600">{r.donor_name || "—"}</td>
                      <td className="p-3 text-gray-600">{r.volunteer_name || "—"}</td>
                      <td className="p-3 font-semibold text-amber-600">{r.rating} / 5 ★</td>
                      <td className="p-3 text-xs text-gray-600">{r.comment || "—"}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}
    </DashboardLayout>
  );
}
