/** @type {import('tailwindcss').Config} */
export default {
  content: [
    "./resources/**/*.blade.php",
    "./resources/**/*.{js,jsx,ts,tsx}",
  ],
  theme: {
    extend: {
      colors: {
        ikram: {
          olive: "#596B42",
          "olive-hover": "#4B5B37",
          "olive-active": "#3E4C2D",
          "olive-soft": "#EEF2E8",
          deep: "#35432D",
          ivory: "#F7F4EC",
          surface: "#FCFBF7",
          beige: "#EDE2CC",
          "beige-soft": "#F4EDE0",
          earth: "#795548",
          "earth-light": "#967468",
          sage: "#A8B18F",
          "sage-light": "#D7DEC7",
        },
        status: {
          success: "#2F6B46",
          "success-bg": "#EBF4EE",
          warning: "#9A6520",
          "warning-bg": "#FBF4E6",
          danger: "#9E3B33",
          "danger-bg": "#FBECEB",
          info: "#4B614C",
          "info-bg": "#EEF3EC",
        },
      },
      fontFamily: {
        sans: ["'IBM Plex Sans Arabic'", "'Noto Sans Arabic'", "system-ui", "sans-serif"],
        heading: ["'Tajawal'", "'IBM Plex Sans Arabic'", "sans-serif"],
        display: ["'Noto Kufi Arabic'", "'IBM Plex Sans Arabic'", "sans-serif"],
      },
      borderRadius: {
        "brand-sm": "10px",
        brand: "12px",
        "brand-lg": "14px",
      },
      boxShadow: {
        "brand-sm": "0 1px 2px rgba(53, 67, 45, 0.06), 0 1px 3px rgba(53, 67, 45, 0.04)",
        "brand-md": "0 6px 18px -4px rgba(53, 67, 45, 0.09), 0 2px 6px -2px rgba(53, 67, 45, 0.05)",
        "brand-lg": "0 16px 32px -8px rgba(53, 67, 45, 0.12), 0 4px 12px -4px rgba(53, 67, 45, 0.06)",
      },
    },
  },
  plugins: [],
};
