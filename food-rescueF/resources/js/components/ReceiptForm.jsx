import React, { useState } from "react";
import { useLang } from "../context/LangContext";

export default function ReceiptForm({ benefit, action, onSave }) {
  const { t } = useLang();
  const [quantity, setQuantity] = useState(benefit.requested_quantity ?? "");
  const [finish, setFinish] = useState(false);
  const [busy, setBusy] = useState(false);
  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    try {
      await onSave(benefit.requested_quantity == null ? {} : { received_quantity: quantity, final: finish });
    } finally {
      setBusy(false);
    }
  }
  return (
    <form onSubmit={submit} className="flex flex-wrap items-end gap-3 text-sm">
      {benefit.requested_quantity != null && (
        <>
          <label className="space-y-1">
            <span className="block text-ikram-deep font-medium">
              {t("receive_total")} · {t("donation_unit_" + benefit.unit)}
            </span>
            <input
              type="number"
              required
              step={benefit.unit === "meal" ? "1" : "0.001"}
              min={Number(benefit.received_quantity) || (benefit.unit === "meal" ? 1 : 0.001)}
              max={benefit.requested_quantity}
              value={quantity}
              onChange={(event) => setQuantity(event.target.value)}
              className="ikram-input px-3 py-2 text-sm"
            />
          </label>
          <label className="flex items-center gap-2 py-2 text-ikram-deep">
            <input
              type="checkbox"
              checked={finish}
              onChange={(event) => setFinish(event.target.checked)}
              className="h-4 w-4 rounded border-ikram-sage"
            />
            <span>{t("receive_and_close")}</span>
          </label>
        </>
      )}
      <button type="submit" disabled={busy} className="ikram-btn-primary px-4 py-2 text-sm">
        {action}
      </button>
    </form>
  );
}
