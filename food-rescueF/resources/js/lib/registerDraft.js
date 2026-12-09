const STORAGE_KEY = "register_form_draft";

let memoryDraft = null;

export function saveRegisterDraft(form) {
  memoryDraft = { ...form, terms_accepted: false };
  try {
    const safeFields = {
      name: form.name || "",
      email: form.email || "",
      phone: form.phone || "",
      role: form.role || "beneficiary",
    };
    sessionStorage.setItem(STORAGE_KEY, JSON.stringify(safeFields));
  } catch {
    // Ignore storage errors in restricted environments
  }
}

export function getRegisterDraft() {
  if (memoryDraft) {
    return memoryDraft;
  }
  try {
    const raw = sessionStorage.getItem(STORAGE_KEY);
    if (raw) {
      const parsed = JSON.parse(raw);
      return {
        name: parsed.name || "",
        email: parsed.email || "",
        password: "",
        password_confirmation: "",
        role: parsed.role || "beneficiary",
        phone: parsed.phone || "",
      };
    }
  } catch {
    // Ignore parse errors
  }
  return null;
}

export function clearRegisterDraft() {
  memoryDraft = null;
  try {
    sessionStorage.removeItem(STORAGE_KEY);
  } catch {
    // Ignore storage errors
  }
}
