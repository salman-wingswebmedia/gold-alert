import type { Config } from "tailwindcss";

const config: Config = {
  darkMode: "class",
  content: [
    "./src/pages/**/*.{js,ts,jsx,tsx,mdx}",
    "./src/components/**/*.{js,ts,jsx,tsx,mdx}",
    "./src/app/**/*.{js,ts,jsx,tsx,mdx}",
  ],
  theme: {
    extend: {
      colors: {
        gold: {
          primary: "#E7B452",
          deep: "#C9A227",
          light: "#E6C988",
          cream: "#F6E3AD",
          ivory: "#FFF8EA",
        },
      },
      fontFamily: {
        sans: ["Urbanist", "Inter", "-apple-system", "BlinkMacSystemFont", "Segoe UI", "sans-serif"],
        display: ["Cardo", "Georgia", "serif"],
      },
    },
  },
  plugins: [],
};

export default config;
