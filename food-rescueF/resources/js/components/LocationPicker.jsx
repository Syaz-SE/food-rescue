import React, { useState } from "react";
import { MapPin, LocateFixed } from "lucide-react";
import { useLang } from "../context/LangContext";

const inputClass = "ikram-input px-3 py-2 text-sm";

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
    <div className="rounded-brand border border-ikram-sage/50 bg-ikram-ivory/75 p-3.5 space-y-3" data-testid="location-picker">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className="text-sm font-medium text-ikram-deep inline-flex items-center gap-1.5">
          <MapPin size={15} strokeWidth={1.75} className="text-ikram-olive" /> {t("geographic_location")}
        </span>
        <button
          type="button"
          disabled={disabled || locating}
          onClick={detectLocation}
          className="ikram-btn-secondary px-3 py-1.5 text-xs"
          data-testid="detect-location-btn"
        >
          <LocateFixed size={13} strokeWidth={1.75} /> {locating ? t("users_loading") : t("use_current_location")}
        </button>
      </div>

      <div className="grid grid-cols-2 gap-3">
        <label className="block space-y-1 text-xs font-medium text-ikram-earth">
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
        <label className="block space-y-1 text-xs font-medium text-ikram-earth">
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

      {geoError && <p className="text-xs text-status-danger">{geoError}</p>}

      {hasCoords && (
        <div className="space-y-1.5">
          <iframe
            title="Map preview"
            src={`https://www.openstreetmap.org/export/embed.html?bbox=${bbox}&layer=mapnik&marker=${latNum},${lngNum}`}
            className="h-44 w-full rounded-brand-sm border border-ikram-sage/50 bg-ikram-surface"
            loading="lazy"
          />
          <a
            href={`https://www.openstreetmap.org/?mlat=${latNum}&mlon=${lngNum}#map=16/${latNum}/${lngNum}`}
            target="_blank"
            rel="noopener noreferrer"
            className="ikram-link text-xs"
          >
            {t("open_on_map")} ({latNum.toFixed(5)}, {lngNum.toFixed(5)})
          </a>
        </div>
      )}
    </div>
  );
}
