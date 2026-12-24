import React, { useState } from "react";
import { MapPin, LocateFixed } from "lucide-react";
import { useLang } from "../context/LangContext";

const inputClass =
  "w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm focus:border-rose-400 focus:ring-2 focus:ring-rose-200 outline-none";

export default function LocationPicker({ latitude, longitude, onChange, disabled = false }) {
  const { t } = useLang();
  const [locating, setLocating] = useState(false);
  const [geoError, setGeoError] = useState("");

  const hasCoords = latitude !== "" && latitude !== null && latitude !== undefined
    && longitude !== "" && longitude !== null && longitude !== undefined
    && !Number.isNaN(Number(latitude)) && !Number.isNaN(Number(longitude));

  const detectLocation = () => {
    setGeoError("");
    if (!navigator.geolocation) {
      setGeoError(t("geo_unsupported"));
      return;
    }
    setLocating(true);
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        onChange({
          latitude: Number(pos.coords.latitude.toFixed(6)),
          longitude: Number(pos.coords.longitude.toFixed(6)),
        });
        setLocating(false);
      },
      () => {
        setGeoError(t("geo_failed"));
        setLocating(false);
      },
      { enableHighAccuracy: true, timeout: 10000 }
    );
  };

  const latNum = hasCoords ? Number(latitude) : null;
  const lngNum = hasCoords ? Number(longitude) : null;
  const bbox = hasCoords
    ? `${(lngNum - 0.01).toFixed(5)},${(latNum - 0.01).toFixed(5)},${(lngNum + 0.01).toFixed(5)},${(latNum + 0.01).toFixed(5)}`
    : null;

  return (
    <div className="rounded-xl border border-gray-200 bg-gray-50/70 p-3.5 space-y-3" data-testid="location-picker">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className="text-sm font-medium text-gray-800 inline-flex items-center gap-1.5">
          <MapPin size={15} className="text-rose-500" /> {t("geographic_location")}
        </span>
        <button
          type="button"
          disabled={disabled || locating}
          onClick={detectLocation}
          className="inline-flex items-center gap-1.5 rounded-lg border border-rose-200 bg-white px-3 py-1.5 text-xs font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-50"
          data-testid="detect-location-btn"
        >
          <LocateFixed size={13} /> {locating ? t("users_loading") : t("use_current_location")}
        </button>
      </div>

      <div className="grid grid-cols-2 gap-3">
        <label className="block space-y-1 text-xs font-medium text-gray-600">
          <span>{t("donor_latitude")}</span>
          <input
            type="number"
            step="0.000001"
            min="-90"
            max="90"
            dir="ltr"
            disabled={disabled}
            placeholder="15.369445"
            value={latitude ?? ""}
            onChange={(e) => onChange({ latitude: e.target.value, longitude: longitude ?? "" })}
            className={inputClass}
            data-testid="location-latitude"
          />
        </label>
        <label className="block space-y-1 text-xs font-medium text-gray-600">
          <span>{t("donor_longitude")}</span>
          <input
            type="number"
            step="0.000001"
            min="-180"
            max="180"
            dir="ltr"
            disabled={disabled}
            placeholder="44.191006"
            value={longitude ?? ""}
            onChange={(e) => onChange({ latitude: latitude ?? "", longitude: e.target.value })}
            className={inputClass}
            data-testid="location-longitude"
          />
        </label>
      </div>

      {geoError && <p className="text-xs text-rose-600">{geoError}</p>}

      {hasCoords && (
        <div className="space-y-1.5">
          <iframe
            title="Map preview"
            src={`https://www.openstreetmap.org/export/embed.html?bbox=${bbox}&layer=mapnik&marker=${latNum},${lngNum}`}
            className="h-44 w-full rounded-lg border border-gray-200 bg-white"
            loading="lazy"
          />
          <a
            href={`https://www.openstreetmap.org/?mlat=${latNum}&mlon=${lngNum}#map=16/${latNum}/${lngNum}`}
            target="_blank"
            rel="noopener noreferrer"
            className="text-xs font-medium text-rose-700 underline"
          >
            {t("open_on_map")} ({latNum.toFixed(5)}, {lngNum.toFixed(5)})
          </a>
        </div>
      )}
    </div>
  );
}
