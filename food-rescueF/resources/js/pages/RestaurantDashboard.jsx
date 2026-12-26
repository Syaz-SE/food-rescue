import React, { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Link } from "react-router-dom";
import { toast } from "sonner";
import { Plus, Edit2, Trash2, Package, Check, X, Truck, Lock, Inbox, Clock, MapPin, ShieldCheck, AlertCircle, Upload, Image as ImageIcon, Loader2, RefreshCw } from "lucide-react";
import { DashboardLayout } from "../components/Layout";
import { ExpirationBadge, FourStageTracker, StatusBadge } from "../components/Status";
import { DonorStatus, donorOrganizationUrl, donorRegistrationPath } from "../components/DonorRegistrationDetails";
import { EmptyState } from "./Browse";
import { useLang } from "../context/LangContext";
import { useAuth } from "../context/AuthContext";
import { api, formatApiError, resolveMediaUrl } from "../lib/api";

const EMPTY_FORM = {
  title: "",
  description: "",
  quantity: "",
  price: 0,
  location: "",
  category_id: "",
  original_quantity: "",
  unit: "",
  meal_equivalent: "",
  prep_datetime: "",
  expiry_datetime: "",
};

const ALLOWED_IMAGE_TYPES = ["image/jpeg", "image/png", "image/webp"];
const ALLOWED_IMAGE_EXT = /\.(jpe?g|png|webp)$/i;
const MAX_IMAGE_BYTES = 5 * 1024 * 1024; // 5 MB

function normalizeAddressText(value) {
  return typeof value === "string" ? value.replace(/\r?\n+/g, ", ").replace(/\s{2,}/g, " ").trim() : "";
}

function sameRegistration(a, b) {
  if (a === b) return true;
  if (!a || !b) return false;
  return a.review_status === b.review_status
    && Boolean(a.is_active) === Boolean(b.is_active)
    && a.version === b.version
    && a.reason === b.reason
    && Boolean(a.can_submit) === Boolean(b.can_submit);
}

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
  const [orgAddress, setOrgAddress] = useState("");
  const [failed, setFailed] = useState(false);
  const [syncWarning, setSyncWarning] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const formOpenRef = useRef(false);
  const hasRegistrationRef = useRef(false);
  const reload = useCallback(() => setAttempt((current) => current + 1), []);
  const handleFormOpenChange = useCallback((isOpen) => {
    formOpenRef.current = Boolean(isOpen);
  }, []);
  const handleAccessDenied = useCallback(() => {
    hasRegistrationRef.current = false;
    setRegistration(null);
    setAttempt((current) => current + 1);
  }, []);

  useEffect(() => {
    let request;
    const load = (force = false) => {
      // Do not poll in the background while the donor is actively filling the Add/Edit Food form.
      if (!force && formOpenRef.current) return;
      request?.abort();
      const current = new AbortController();
      request = current;
      api.get(`${donorOrganizationUrl}/status`, { signal: current.signal }).then(({ data }) => {
        if (!current.signal.aborted) {
          hasRegistrationRef.current = true;
          setRegistration((prev) => (sameRegistration(prev, data) ? prev : data));
          setFailed(false);
          setSyncWarning(false);
        }
      }).catch((err) => {
        if (current.signal.aborted) return;
        const status = err.response?.status;
        const code = err.response?.data?.code;
        if (status === 401 || code === "DONOR_INACTIVE") {
          hasRegistrationRef.current = false;
          setRegistration(null);
          setFailed(true);
          setSyncWarning(false);
        } else if (!hasRegistrationRef.current) {
          setRegistration(null);
          setFailed(true);
        } else {
          // Preserve existing registration state on transient polling failures so active UI/forms never unmount.
          setSyncWarning(true);
        }
      });
    };

    load(true);
    api.get(donorOrganizationUrl).then(({ data }) => {
      if (data?.organization) {
        setOrgAddress(normalizeAddressText(data.organization.address ?? ""));
      }
    }).catch(() => {});

    const timer = window.setInterval(() => { if (!document.hidden) load(false); }, 15000);
    const onFocus = () => load(false);
    window.addEventListener("focus", onFocus);
    return () => {
      request?.abort();
      window.clearInterval(timer);
      window.removeEventListener("focus", onFocus);
    };
  }, [attempt, user.id]);

  const canDonate = !!registration?.is_active && !user.needs_terms_acceptance;
  const statusMessage = registration?.review_status === "approved"
    ? (registration.is_active ? "donor_approved_notice" : "donor_deactivated_notice")
    : `donor_${registration?.review_status}_notice`;

  return (
    <DashboardLayout role="restaurant" donorOperations={canDonate}>
      {!canDonate && <h1 className="mb-5 text-3xl font-bold text-gray-900">{t("dashboard")}</h1>}
      {failed && !registration && (
        <p role="alert" className="text-rose-700">
          {t("donor_load_failed")} <button type="button" onClick={reload} className="underline">{t("donor_retry")}</button>
        </p>
      )}
      {syncWarning && registration && (
        <p role="status" className="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900">
          {t("food_status_sync_warning")}{" "}
          <button type="button" onClick={reload} className="font-medium underline">{t("donor_retry")}</button>
        </p>
      )}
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
          orgAddress={orgAddress}
          onAccessDenied={handleAccessDenied}
          onFormOpenChange={handleFormOpenChange}
        />
      )}
    </DashboardLayout>
  );
}

function RestaurantOperations({ tab, orgAddress, onAccessDenied, onFormOpenChange }) {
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

  // Add/Edit form upload, validation, submission, and dirty-state tracking
  const [imageFile, setImageFile] = useState(null);
  const [imagePreviewUrl, setImagePreviewUrl] = useState(null);
  const [existingImageUrl, setExistingImageUrl] = useState(null);
  const [removeExistingImage, setRemoveExistingImage] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [fieldErrors, setFieldErrors] = useState({});
  const [formError, setFormError] = useState("");
  const [confirmDiscard, setConfirmDiscard] = useState(false);
  const submittingRef = useRef(false);
  const fileInputRef = useRef(null);
  const formBodyRef = useRef(null);
  const initialFormSnapshotRef = useRef(EMPTY_FORM);
  const originalDatesRef = useRef({ prepLocal: "", prepIso: null, expiryLocal: "", expiryIso: null });

  // Notify parent when modal opens/closes so background status polling pauses during editing
  useEffect(() => {
    onFormOpenChange?.(showForm);
    return () => onFormOpenChange?.(false);
  }, [showForm, onFormOpenChange]);

  // Manage object URL lifecycle for local image preview
  useEffect(() => {
    if (!imageFile) {
      setImagePreviewUrl(null);
      return;
    }
    const url = URL.createObjectURL(imageFile);
    setImagePreviewUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [imageFile]);

  const isFormDirty = useMemo(() => {
    if (!showForm) return false;
    if (imageFile !== null || removeExistingImage) return true;
    const base = initialFormSnapshotRef.current;
    return Object.keys(EMPTY_FORM).some((key) => String(form[key] ?? "") !== String(base[key] ?? ""));
  }, [showForm, form, imageFile, removeExistingImage]);

  const updateField = (key, value) => {
    setForm((prev) => ({ ...prev, [key]: value }));
    setConfirmDiscard(false);
    setFieldErrors((prev) => {
      if (!prev[key]) return prev;
      const next = { ...prev };
      delete next[key];
      return next;
    });
    if (formError) setFormError("");
  };

  const resetFormState = () => {
    setShowForm(false);
    setEditingId(null);
    setForm(EMPTY_FORM);
    initialFormSnapshotRef.current = EMPTY_FORM;
    originalDatesRef.current = { prepLocal: "", prepIso: null, expiryLocal: "", expiryIso: null };
    setImageFile(null);
    setExistingImageUrl(null);
    setRemoveExistingImage(false);
    setFieldErrors({});
    setFormError("");
    setConfirmDiscard(false);
    if (fileInputRef.current) fileInputRef.current.value = "";
  };

  const requestCloseForm = () => {
    if (submittingRef.current) return;
    if (isFormDirty && !confirmDiscard) {
      setConfirmDiscard(true);
      return;
    }
    resetFormState();
  };

  const handleImageSelect = (event) => {
    const file = event.target.files?.[0];
    if (!file) return;

    const validType = file.type
      ? ALLOWED_IMAGE_TYPES.includes(file.type)
      : ALLOWED_IMAGE_EXT.test(file.name);
    if (!validType) {
      setFieldErrors((prev) => ({ ...prev, image: t("food_image_invalid_type") }));
      event.target.value = "";
      return;
    }
    if (file.size > MAX_IMAGE_BYTES) {
      setFieldErrors((prev) => ({ ...prev, image: t("food_image_too_large") }));
      event.target.value = "";
      return;
    }

    setFieldErrors((prev) => {
      if (!prev.image) return prev;
      const next = { ...prev };
      delete next.image;
      return next;
    });
    setFormError("");
    setConfirmDiscard(false);
    setImageFile(file);
    setRemoveExistingImage(false);
  };

  const handleRemoveImage = () => {
    setImageFile(null);
    if (existingImageUrl) setRemoveExistingImage(true);
    setFieldErrors((prev) => {
      if (!prev.image) return prev;
      const next = { ...prev };
      delete next.image;
      return next;
    });
    setConfirmDiscard(false);
    if (fileInputRef.current) fileInputRef.current.value = "";
  };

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

  const validateClientForm = () => {
    const errors = {};
    const title = String(form.title ?? "").trim();
    const description = String(form.description ?? "").trim();
    const location = String(form.location ?? "").trim();

    if (!title) errors.title = t("food_validation_required");
    else if (title.length > 255) errors.title = t("food_validation_max_length");

    if (!description) errors.description = t("food_validation_required");

    if (!editingId && !form.category_id) {
      errors.category_id = t("food_validation_required");
    }

    const selectedCat = catalog?.categories?.find((item) => String(item.category_id) === String(form.category_id));
    if (structuredQuantity) {
      const qtyRaw = String(form.original_quantity ?? "").trim();
      const qtyNum = Number(qtyRaw);
      if (!qtyRaw || Number.isNaN(qtyNum) || qtyNum <= 0 || qtyNum > 999999999.999) {
        errors.original_quantity = t("food_validation_quantity_positive");
      } else if ((form.unit === "meal" || selectedCat?.meal_based) && !Number.isInteger(qtyNum)) {
        errors.original_quantity = t("food_validation_whole_meals");
      }

      if (!form.unit) {
        errors.unit = t("food_validation_required");
      }

      if (form.unit && form.unit !== "meal" && String(form.meal_equivalent ?? "").trim() !== "") {
        const eqNum = Number(form.meal_equivalent);
        if (Number.isNaN(eqNum) || eqNum <= 0 || eqNum > 999999999.999) {
          errors.meal_equivalent = t("food_validation_meal_equivalent");
        }
      }
    } else {
      const qtyText = String(form.quantity ?? "").trim();
      if (!qtyText) errors.quantity = t("food_validation_required");
      else if (qtyText.length > 255) errors.quantity = t("food_validation_max_length");
    }

    const prepDate = form.prep_datetime ? new Date(form.prep_datetime) : null;
    if (form.prep_datetime && Number.isNaN(prepDate.getTime())) {
      errors.prep_datetime = t("food_validation_required");
    }

    const expiryRaw = String(form.expiry_datetime ?? "").trim();
    if (!editingId && !expiryRaw) {
      errors.expiry_datetime = t("food_validation_required");
    } else if (expiryRaw) {
      const expiryDate = new Date(expiryRaw);
      if (Number.isNaN(expiryDate.getTime())) {
        errors.expiry_datetime = t("food_validation_required");
      } else {
        if (prepDate && !Number.isNaN(prepDate.getTime()) && expiryDate.getTime() < prepDate.getTime()) {
          errors.expiry_datetime = t("food_validation_expiry_after_prep");
        } else {
          const unchangedOnEdit = Boolean(editingId) && expiryRaw === originalDatesRef.current.expiryLocal;
          if (!unchangedOnEdit && expiryDate.getTime() <= Date.now()) {
            errors.expiry_datetime = t("food_validation_expiry_future");
          }
        }
      }
    }

    if (form.price !== "" && form.price !== null && form.price !== undefined) {
      const priceNum = Number(form.price);
      if (Number.isNaN(priceNum) || priceNum < 0) {
        errors.price = t("food_validation_price");
      }
    }

    if (!location) errors.location = t("food_validation_required");
    else if (location.length > 255) errors.location = t("food_validation_max_length");

    if (imageFile) {
      const validType = imageFile.type
        ? ALLOWED_IMAGE_TYPES.includes(imageFile.type)
        : ALLOWED_IMAGE_EXT.test(imageFile.name);
      if (!validType) errors.image = t("food_image_invalid_type");
      else if (imageFile.size > MAX_IMAGE_BYTES) errors.image = t("food_image_too_large");
    }

    return errors;
  };

  const submit = async (e) => {
    e.preventDefault();
    if (submittingRef.current) return;

    const clientErrors = validateClientForm();
    if (Object.keys(clientErrors).length > 0) {
      setFieldErrors(clientErrors);
      setFormError(t("food_fix_errors"));
      formBodyRef.current?.scrollTo({ top: 0, behavior: "smooth" });
      return;
    }

    submittingRef.current = true;
    setSubmitting(true);
    setFieldErrors({});
    setFormError("");
    setConfirmDiscard(false);

    const formData = new FormData();
    formData.append("title", String(form.title).trim());
    formData.append("description", String(form.description).trim());
    formData.append("location", String(form.location).trim());
    formData.append("price", form.price === "" || form.price === null ? "0" : String(Number(form.price) || 0));

    if (form.category_id !== "" && form.category_id !== null) {
      formData.append("category_id", String(form.category_id));
    }
    if (structuredQuantity) {
      formData.append("original_quantity", String(form.original_quantity).trim());
      formData.append("unit", String(form.unit));
      if (form.unit !== "meal" && String(form.meal_equivalent ?? "").trim() !== "") {
        formData.append("meal_equivalent", String(form.meal_equivalent).trim());
      }
    } else {
      formData.append("quantity", String(form.quantity).trim());
    }

    if (form.prep_datetime) {
      const prepIso = editingId && form.prep_datetime === originalDatesRef.current.prepLocal && originalDatesRef.current.prepIso
        ? originalDatesRef.current.prepIso
        : new Date(form.prep_datetime).toISOString();
      formData.append("prep_datetime", prepIso);
    }
    if (form.expiry_datetime) {
      const expiryIso = editingId && form.expiry_datetime === originalDatesRef.current.expiryLocal && originalDatesRef.current.expiryIso
        ? originalDatesRef.current.expiryIso
        : new Date(form.expiry_datetime).toISOString();
      formData.append("expiry_datetime", expiryIso);
    }

    if (imageFile) {
      formData.append("image", imageFile);
    } else if (editingId && removeExistingImage) {
      formData.append("remove_image", "1");
    }

    try {
      if (editingId) {
        formData.append("_method", "PUT");
        await api.post(`/food/${editingId}`, formData);
        toast.success(t("food_updated_success"));
      } else {
        await api.post("/food", formData);
        toast.success(t("food_added_success"));
      }
      resetFormState();
      await load();
    } catch (err) {
      if (err.response?.data?.code === "DONOR_INACTIVE") {
        onAccessDenied();
        return;
      }
      if (err.response?.status === 413) {
        const msg = t("donor_upload_too_large");
        setFieldErrors({ image: msg });
        setFormError(msg);
        toast.error(msg);
      } else if (err.response?.status === 422 && err.response?.data?.errors) {
        const rawErrors = err.response.data.errors;
        const mapped = {};
        Object.entries(rawErrors).forEach(([field, messages]) => {
          mapped[field] = Array.isArray(messages) ? messages.join(" ") : String(messages);
        });
        setFieldErrors(mapped);
        const summary = formatApiError(rawErrors);
        setFormError(summary);
        toast.error(summary);
      } else {
        const msg = formatApiError(
          err.response?.data?.errors ?? err.response?.data?.detail ?? err.response?.data?.message
        ) || err.message || t("donor_save_failed");
        setFormError(msg);
        toast.error(msg);
      }
      formBodyRef.current?.scrollTo({ top: 0, behavior: "smooth" });
    } finally {
      submittingRef.current = false;
      setSubmitting(false);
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
    const initial = {
      ...EMPTY_FORM,
      location: orgAddress || "",
    };
    setEditingId(null);
    setStructuredQuantity(true);
    setForm(initial);
    initialFormSnapshotRef.current = initial;
    originalDatesRef.current = { prepLocal: "", prepIso: null, expiryLocal: "", expiryIso: null };
    setImageFile(null);
    setExistingImageUrl(null);
    setRemoveExistingImage(false);
    setFieldErrors({});
    setFormError("");
    setConfirmDiscard(false);
    if (fileInputRef.current) fileInputRef.current.value = "";
    setShowForm(true);
  };

  const edit = (f) => {
    const prepLocal = localDateTime(f.prep_datetime);
    const expiryLocal = localDateTime(f.expiry_datetime);
    const initial = {
      title: f.title ?? "",
      description: f.description ?? "",
      quantity: f.quantity ?? "",
      price: f.price ?? 0,
      location: f.location ?? "",
      category_id: f.category_id ?? "",
      original_quantity: f.original_quantity != null ? Number(f.original_quantity).toString() : "",
      unit: f.unit ?? "",
      meal_equivalent: f.meal_equivalent != null && f.unit !== "meal" ? Number(f.meal_equivalent).toString() : "",
      prep_datetime: prepLocal,
      expiry_datetime: expiryLocal,
    };
    setEditingId(f.id);
    setStructuredQuantity(f.original_quantity != null && Boolean(f.unit));
    setForm(initial);
    initialFormSnapshotRef.current = initial;
    originalDatesRef.current = {
      prepLocal,
      prepIso: f.prep_datetime || null,
      expiryLocal,
      expiryIso: f.expiry_datetime || null,
    };
    setImageFile(null);
    setExistingImageUrl(f.image_url || null);
    setRemoveExistingImage(false);
    setFieldErrors({});
    setFormError("");
    setConfirmDiscard(false);
    if (fileInputRef.current) fileInputRef.current.value = "";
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
          type="button"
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
                          <div className="flex items-start gap-3">
                            <FoodThumb src={f.image_url} alt={f.title} />
                            <div className="min-w-0">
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
                            </div>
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
        <Modal
          title={editingId ? t("edit") : t("add_food")}
          onRequestClose={requestCloseForm}
          closeLabel={t("close")}
          disabledClose={submitting}
        >
          <form onSubmit={submit} noValidate className="flex flex-col flex-1 min-h-0" data-testid="food-form">
            <div ref={formBodyRef} className="overflow-y-auto px-6 py-4 space-y-4 flex-1">
              {confirmDiscard && (
                <div
                  role="alert"
                  className="rounded-xl border border-amber-300 bg-amber-50 p-3.5 space-y-2.5"
                  data-testid="food-discard-confirm"
                >
                  <div className="text-sm font-semibold text-amber-950">{t("food_unsaved_changes_title")}</div>
                  <p className="text-xs text-amber-900">{t("food_unsaved_changes_desc")}</p>
                  <div className="flex flex-wrap gap-2">
                    <button
                      type="button"
                      onClick={() => setConfirmDiscard(false)}
                      className="px-3 py-1.5 rounded-lg border border-amber-300 bg-white text-xs font-medium text-amber-950 hover:bg-amber-100"
                      data-testid="food-keep-editing"
                    >
                      {t("food_keep_editing")}
                    </button>
                    <button
                      type="button"
                      onClick={resetFormState}
                      className="px-3 py-1.5 rounded-lg bg-rose-600 text-xs font-medium text-white hover:bg-rose-700"
                      data-testid="food-discard-close"
                    >
                      {t("food_discard_close")}
                    </button>
                  </div>
                </div>
              )}

              {formError && (
                <div
                  role="alert"
                  className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 flex items-start gap-2"
                  data-testid="food-form-error"
                >
                  <AlertCircle size={16} className="shrink-0 mt-0.5 text-rose-600" />
                  <span>{formError}</span>
                </div>
              )}

              <Input
                label={t("title")}
                required
                maxLength={255}
                value={form.title}
                onChange={(v) => updateField("title", v)}
                error={fieldErrors.title}
                testid="food-title"
              />
              <Input
                label={t("description")}
                required
                value={form.description}
                onChange={(v) => updateField("description", v)}
                error={fieldErrors.description}
                textarea
                testid="food-desc"
              />

              {catalogError && (
                <p role="alert" className="text-sm text-rose-700">
                  {t("donor_load_failed")}{" "}
                  <button type="button" className="underline" onClick={() => setCatalogAttempt((a) => a + 1)}>
                    {t("donor_retry")}
                  </button>
                </p>
              )}

              <Select
                label={t("donation_category")}
                value={form.category_id}
                required={!editingId}
                error={fieldErrors.category_id}
                testid="food-category"
                onChange={(v) => {
                  const mealBased = catalog?.categories.find((item) => String(item.category_id) === v)?.meal_based;
                  if (mealBased) setStructuredQuantity(true);
                  setConfirmDiscard(false);
                  setFormError("");
                  setFieldErrors((prev) => {
                    const next = { ...prev };
                    delete next.category_id;
                    delete next.unit;
                    delete next.original_quantity;
                    return next;
                  });
                  setForm((prev) => ({
                    ...prev,
                    category_id: v,
                    unit: mealBased ? "meal" : prev.unit,
                    original_quantity: mealBased && prev.unit !== "meal" && prev.original_quantity !== "" && !Number.isInteger(Number(prev.original_quantity))
                      ? ""
                      : prev.original_quantity,
                  }));
                }}
              >
                <option value="">{t("donation_choose_category")}</option>
                {catalog?.categories.map((category) => (
                  <option key={category.category_id} value={category.category_id}>
                    {lang === "ar" ? category.category_name_ar : category.category_name}
                  </option>
                ))}
              </Select>

              {structuredQuantity ? (
                <div className="grid grid-cols-2 gap-3">
                  <Input
                    label={t("donation_original_quantity")}
                    type="number"
                    min={form.unit === "meal" ? "1" : "0.001"}
                    max="999999999.999"
                    step={form.unit === "meal" ? "1" : "any"}
                    required
                    value={form.original_quantity}
                    onChange={(v) => updateField("original_quantity", v)}
                    error={fieldErrors.original_quantity}
                    testid="food-qty"
                  />
                  <Select
                    label={t("donation_unit")}
                    required
                    value={form.unit}
                    error={fieldErrors.unit}
                    testid="food-unit"
                    onChange={(v) => updateField("unit", v)}
                  >
                    <option value="">{t("donation_choose_unit")}</option>
                    {catalog?.units
                      .filter((unit) => unit === "meal" || !catalog.categories.find((item) => String(item.category_id) === String(form.category_id))?.meal_based)
                      .map((unit) => (
                        <option key={unit} value={unit}>{t("donation_unit_" + unit)}</option>
                      ))}
                  </Select>
                </div>
              ) : (
                <div className="space-y-2">
                  <Input
                    label={t("quantity")}
                    required
                    maxLength={255}
                    value={form.quantity}
                    onChange={(v) => updateField("quantity", v)}
                    error={fieldErrors.quantity}
                    testid="food-qty"
                  />
                  <button type="button" onClick={() => setStructuredQuantity(true)} className="text-sm text-rose-700 underline">
                    {t("donation_define_quantity")}
                  </button>
                </div>
              )}

              {form.unit === "meal" && <p className="text-sm text-gray-600">{t("meal_capacity")}</p>}
              {structuredQuantity && form.unit && form.unit !== "meal" && (
                <Input
                  label={t("uncooked_meal_equivalent_label")}
                  type="number"
                  min="0.001"
                  step="any"
                  value={form.meal_equivalent}
                  onChange={(v) => updateField("meal_equivalent", v)}
                  error={fieldErrors.meal_equivalent}
                  testid="food-meal-equivalent"
                />
              )}

              <div className="grid gap-3 sm:grid-cols-2">
                <Input
                  label={t("donation_prep_datetime")}
                  type="datetime-local"
                  value={form.prep_datetime}
                  onChange={(v) => updateField("prep_datetime", v)}
                  error={fieldErrors.prep_datetime}
                  testid="food-prep"
                />
                <Input
                  label={t("donation_expiry_datetime")}
                  type="datetime-local"
                  required={!editingId}
                  value={form.expiry_datetime}
                  onChange={(v) => updateField("expiry_datetime", v)}
                  error={fieldErrors.expiry_datetime}
                  testid="food-expiry"
                />
              </div>

              <Input
                label={t("price")}
                type="number"
                min="0"
                step="0.01"
                value={form.price}
                onChange={(v) => updateField("price", v)}
                error={fieldErrors.price}
                testid="food-price"
              />

              <div className="space-y-1.5">
                <Input
                  label={t("donation_pickup_address")}
                  required
                  textarea
                  rows={2}
                  maxLength={255}
                  placeholder={t("donation_pickup_address_placeholder")}
                  value={form.location}
                  onChange={(v) => updateField("location", v)}
                  error={fieldErrors.location}
                  testid="food-loc"
                />
                <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500">
                  <span>{t("donation_pickup_address_help")}</span>
                  <span className="tabular-nums">{form.location.length}/255</span>
                </div>
                {orgAddress && (
                  <button
                    type="button"
                    onClick={() => updateField("location", orgAddress)}
                    className="text-xs text-rose-700 underline"
                    data-testid="food-use-org-address"
                  >
                    {t("donor_use_org_address")}: {orgAddress}
                  </button>
                )}
              </div>

              <div className="space-y-2" data-testid="food-image-field">
                <span className="text-sm font-medium text-gray-700 block">{t("food_image")}</span>
                <input
                  ref={fileInputRef}
                  type="file"
                  accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
                  onChange={handleImageSelect}
                  disabled={submitting}
                  className="sr-only"
                  data-testid="food-image-input"
                />
                {(() => {
                  const activePreview = imagePreviewUrl || (!removeExistingImage ? resolveMediaUrl(existingImageUrl) : null);
                  if (activePreview) {
                    return (
                      <div className="rounded-xl border border-gray-200 bg-gray-50 p-3 space-y-2.5" data-testid="food-image-preview-box">
                        <div className="relative h-44 w-full overflow-hidden rounded-lg bg-white border border-gray-100">
                          <img
                            src={activePreview}
                            alt={form.title || t("food_image")}
                            className="h-full w-full object-cover"
                            data-testid="food-image-preview"
                          />
                        </div>
                        {imageFile && (
                          <p className="text-xs text-gray-600 truncate" data-testid="food-image-filename">
                            {imageFile.name} ({(imageFile.size / (1024 * 1024)).toFixed(2)} MB)
                          </p>
                        )}
                        <div className="flex flex-wrap gap-2">
                          <button
                            type="button"
                            disabled={submitting}
                            onClick={() => fileInputRef.current?.click()}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:border-rose-300 hover:text-rose-600 disabled:opacity-50"
                            data-testid="food-image-replace"
                          >
                            <RefreshCw size={13} /> {t("food_image_replace")}
                          </button>
                          <button
                            type="button"
                            disabled={submitting}
                            onClick={handleRemoveImage}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-rose-200 bg-white px-3 py-1.5 text-xs font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                            data-testid="food-image-remove"
                          >
                            <Trash2 size={13} /> {t("food_image_remove")}
                          </button>
                        </div>
                      </div>
                    );
                  }
                  return (
                    <button
                      type="button"
                      disabled={submitting}
                      onClick={() => fileInputRef.current?.click()}
                      className={`w-full rounded-xl border-2 border-dashed px-4 py-6 text-center transition-colors flex flex-col items-center gap-2 ${
                        fieldErrors.image
                          ? "border-rose-300 bg-rose-50/40 text-rose-700"
                          : "border-gray-200 bg-gray-50/70 text-gray-600 hover:border-rose-300 hover:bg-rose-50/30"
                      }`}
                      data-testid="food-image-choose"
                    >
                      <Upload size={20} className="text-rose-500" />
                      <span className="text-sm font-medium text-gray-800">{t("food_image_choose")}</span>
                      <span className="text-xs text-gray-500">{t("food_image_hint")}</span>
                    </button>
                  );
                })()}
                {fieldErrors.image && (
                  <p role="alert" className="text-xs text-rose-600" data-testid="food-image-error">
                    {fieldErrors.image}
                  </p>
                )}
              </div>
            </div>

            <div className="flex gap-2 px-6 py-4 border-t border-gray-100 bg-gray-50/70 shrink-0">
              <button
                type="submit"
                disabled={submitting || (!catalog && structuredQuantity)}
                className="flex-1 inline-flex items-center justify-center gap-2 py-3 px-4 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-medium transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                data-testid="food-save"
              >
                {submitting && <Loader2 size={16} className="animate-spin" />}
                {submitting ? (editingId ? t("food_saving") : t("food_adding")) : (editingId ? t("save") : t("add_food"))}
              </button>
              <button
                type="button"
                disabled={submitting}
                onClick={requestCloseForm}
                className="px-5 py-3 rounded-xl border border-gray-200 bg-white hover:border-rose-300 text-gray-700 hover:text-rose-600 disabled:opacity-50"
                data-testid="food-cancel"
              >
                {t("cancel")}
              </button>
            </div>
          </form>
        </Modal>
      )}
    </>
  );
}

function FoodThumb({ src, alt }) {
  const [broken, setBroken] = useState(false);
  const resolved = resolveMediaUrl(src);
  useEffect(() => {
    setBroken(false);
  }, [resolved]);

  if (!resolved || broken) {
    return (
      <div className="w-11 h-11 rounded-xl bg-gray-100 border border-gray-200/70 flex items-center justify-center text-gray-400 shrink-0">
        <ImageIcon size={16} />
      </div>
    );
  }
  return (
    <img
      src={resolved}
      alt={alt}
      onError={() => setBroken(true)}
      className="w-11 h-11 rounded-xl object-cover border border-gray-200/70 shrink-0 bg-gray-100"
    />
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

function Input({ label, value, onChange, type = "text", textarea, rows = 3, required, step, min, max, maxLength, placeholder, error, testid }) {
  const cls = `w-full border rounded-xl px-4 py-2.5 bg-white focus:ring-2 outline-none text-sm ${
    error
      ? "border-rose-400 focus:ring-rose-200 focus:border-rose-500"
      : "border-gray-200 focus:ring-rose-200 focus:border-rose-400"
  }`;
  return (
    <label className="block">
      <span className="text-sm font-medium text-gray-700 mb-1.5 block">
        {label}
        {required && <span className="text-rose-500 ms-0.5">*</span>}
      </span>
      {textarea ? (
        <textarea
          rows={rows}
          required={required}
          maxLength={maxLength}
          placeholder={placeholder}
          value={value}
          onChange={(e) => onChange(e.target.value)}
          aria-invalid={Boolean(error)}
          className={`${cls} resize-none`}
          data-testid={testid}
        />
      ) : (
        <input
          type={type}
          step={step}
          min={min}
          max={max}
          maxLength={maxLength}
          placeholder={placeholder}
          required={required}
          value={value}
          onChange={(e) => onChange(e.target.value)}
          aria-invalid={Boolean(error)}
          className={cls}
          data-testid={testid}
        />
      )}
      {error && (
        <span role="alert" className="mt-1 block text-xs text-rose-600" data-testid={testid ? `${testid}-error` : undefined}>
          {error}
        </span>
      )}
    </label>
  );
}

function Select({ label, value, onChange, children, required, error, testid }) {
  return (
    <label className="block">
      <span className="mb-1.5 block text-sm font-medium text-gray-700">
        {label}
        {required && <span className="text-rose-500 ms-0.5">*</span>}
      </span>
      <select
        className={`w-full rounded-xl border bg-white px-4 py-2.5 text-sm outline-none focus:ring-2 ${
          error
            ? "border-rose-400 focus:ring-rose-200 focus:border-rose-500"
            : "border-gray-200 focus:ring-rose-200 focus:border-rose-400"
        }`}
        value={value}
        onChange={(event) => onChange(event.target.value)}
        required={required}
        aria-invalid={Boolean(error)}
        data-testid={testid}
      >
        {children}
      </select>
      {error && (
        <span role="alert" className="mt-1 block text-xs text-rose-600" data-testid={testid ? `${testid}-error` : undefined}>
          {error}
        </span>
      )}
    </label>
  );
}

function localDateTime(value) {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";
  return new Date(date.getTime() - date.getTimezoneOffset() * 60_000).toISOString().slice(0, 16);
}

function Modal({ title, children, onRequestClose, closeLabel, disabledClose = false }) {
  const closeRef = useRef(onRequestClose);
  closeRef.current = onRequestClose;

  useEffect(() => {
    const handleKeyDown = (event) => {
      if (event.key === "Escape") {
        event.preventDefault();
        closeRef.current?.();
      }
    };
    window.addEventListener("keydown", handleKeyDown);
    return () => window.removeEventListener("keydown", handleKeyDown);
  }, []);

  return (
    <div
      className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="food-modal-title"
      data-testid="food-modal-backdrop"
    >
      <div className="bg-white rounded-2xl w-full max-w-xl shadow-xl flex flex-col max-h-[90vh] overflow-hidden">
        <div className="flex items-center justify-between gap-3 px-6 py-4 border-b border-gray-100 shrink-0">
          <h3 id="food-modal-title" className="text-xl font-semibold text-gray-900">
            {title}
          </h3>
          <button
            type="button"
            disabled={disabledClose}
            onClick={onRequestClose}
            aria-label={closeLabel}
            className="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100 disabled:opacity-50"
            data-testid="food-modal-close"
          >
            <X size={18} />
          </button>
        </div>
        {children}
      </div>
    </div>
  );
}
