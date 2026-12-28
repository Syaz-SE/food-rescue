import React, { useState } from "react";
import { useLang } from "../context/LangContext";
import { formatQuantity } from "../lib/format";

export default function ReceiptForm({ benefit, action, label, onSave }) {
  const { t } = useLang();
  const [quantity, setQuantity] = useState(formatQuantity(benefit.requested_quantity));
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
  const minQty = Number(benefit.received_quantity) || (benefit.unit === "meal" ? 1 : 0.001);
  const maxQty = Number(benefit.requested_quantity);

  return <form onSubmit={submit} className="flex flex-wrap items-end gap-3 text-sm">
    {benefit.requested_quantity != null && <>
      <label className="space-y-1"><span className="block">{label || t("receive_total")} · {t("donation_unit_" + benefit.unit)}</span>
        <input type="number" required step={benefit.unit === "meal" ? "1" : "0.001"}
          min={minQty} max={maxQty}
          value={quantity} onChange={(event) => setQuantity(event.target.value)} className="w-full rounded-xl border border-gray-200 px-3 py-2" />
      </label>
      <label className="flex items-center gap-2 py-2"><input type="checkbox" checked={finish} onChange={(event) => setFinish(event.target.checked)} />
        <span>{t("receive_and_close")}</span>
      </label>
    </>}
    <button type="submit" disabled={busy} className="rounded-xl bg-rose-500 px-4 py-2 font-medium text-white disabled:opacity-50">{action}</button>
  </form>;
}
