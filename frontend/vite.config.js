import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
  plugins: [
    react(),
    tailwindcss(),
  ],

  // Keep shared runtime and small icon imports off the per-route request waterfall.
  build: {
    manifest: true,
    rolldownOptions: {
      output: {
        codeSplitting: {
          groups: [
            // Keep the import helper out of the entry that owns the global CSS.
            // Otherwise nested imports request it again on inlined public pages.
            { name: "preload", test: /vite[\\/]preload-helper\.js$/, priority: 10 },
            { name: "orderTools", test: /src[\\/](?:components[\\/](?:GuestPayment|WebsiteOffers)|services[\\/]customerAuthService)\.jsx?$/, priority: 4, includeDependenciesRecursively: false },
            // Shared by both entry points. Do not pull in route or chart code.
            { name: "shell", test: /node_modules[\\/]lucide-react[\\/]|src[\\/](?:components[\\/](?:NotificationCenter|PageLoading|VisitorTracker|SearchMetadata)|context[\\/]CartContext|services[\\/]api)\.jsx?$/, priority: 3 },
            { name: "booking", test: /src[\\/](?:hooks[\\/]useBooking|components[\\/](?:MealAvailability|RecommendedExtras))\.jsx?$/, priority: 2 },
          ],
        },
      },
    },
  },

  resolve: {
    alias: {
      html2canvas: "html2canvas-pro",
    },
  },
});