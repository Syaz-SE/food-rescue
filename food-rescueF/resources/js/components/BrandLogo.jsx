import React from "react";

import primaryFullColor from "../assets/brand/01_Primary_Logo/ikram_primary_full_color.svg";
import primaryLight from "../assets/brand/01_Primary_Logo/ikram_primary_light.svg";
import compactFullColor from "../assets/brand/02_Secondary_Logo/ikram_secondary_compact.svg";
import compactLight from "../assets/brand/02_Secondary_Logo/ikram_secondary_compact_light.svg";
import appIconOlive from "../assets/brand/03_App_Icon/ikram_app_icon_olive_bg.svg";
import appIconIvory from "../assets/brand/03_App_Icon/ikram_app_icon_ivory_bg.svg";

const LOGO_ASSETS = {
  primary: {
    light: primaryFullColor,
    dark: primaryLight,
  },
  compact: {
    light: compactFullColor,
    dark: compactLight,
  },
  icon: {
    light: appIconOlive,
    dark: appIconIvory,
  },
};

const DEFAULT_SIZE_CLASSES = {
  primary: "h-14 w-auto",
  compact: "h-9 w-auto",
  icon: "h-10 w-10",
};

/**
 * Official IKRAM (إكرام) Brand Logo component.
 * Uses approved SVG assets with natural aspect ratio preserved (`object-contain`).
 */
export default function BrandLogo({
  variant = "primary",
  theme = "light",
  width,
  height,
  className = "",
  alt = "إكرام — IKRAM",
  ...rest
}) {
  const safeVariant = LOGO_ASSETS[variant] ? variant : "primary";
  const safeTheme = theme === "dark" ? "dark" : "light";
  const src = LOGO_ASSETS[safeVariant][safeTheme];
  const sizeClass = width || height ? "" : DEFAULT_SIZE_CLASSES[safeVariant];

  return (
    <img
      src={src}
      alt={alt}
      width={width}
      height={height}
      decoding="async"
      draggable={false}
      className={`object-contain select-none shrink-0 ${sizeClass} ${className}`.trim()}
      data-brand-variant={safeVariant}
      data-brand-theme={safeTheme}
      {...rest}
    />
  );
}
