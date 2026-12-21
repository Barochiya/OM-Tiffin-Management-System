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
    rolldownOptions: {
      output: {
        codeSplitting: {
          groups: [
            // Shared by both entry points. Do not pull in route or chart code.
            { name: "shell", test: /src[\\/](?:components[\\/](?:NotificationCenter|PageLoading|VisitorTracker|SearchMetadata)|context[\\/]CartContext|services[\\/]api)\.jsx?$/, priority: 3 },
            { name: "booking", test: /src[\\/](?:hooks[\\/]useBooking|components[\\/](?:MealAvailability|RecommendedExtras))\.jsx?$/, priority: 2 },
            { name: "icons", test: /node_modules[\\/]lucide-react[\\/]/, priority: 1 },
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