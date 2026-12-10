import { renderToString } from "react-dom/server";
import { MemoryRouter, Routes, Route } from "react-router-dom";
import PublicApp from "./PublicApp";
import PublicWebsiteLayout from "./layouts/PublicWebsiteLayout";
import About from "./pages/About";
import PublicPolicy from "./pages/PublicPolicy";
import seo from "./services/publicSeo.json";
import { CartProvider } from "./context/CartContext";
export function renderHome() {
  return renderToString(<MemoryRouter initialEntries={["/"]}><PublicApp /></MemoryRouter>);
}
// Use the same About component/layout without a lazy boundary in the build-only entry.
// The first response contains visible content even when JavaScript is unavailable.
export function renderAbout() {
  return renderWithLayout("/about", <About />);
}

export function renderPolicy(path) {
  return renderWithLayout(path, <PublicPolicy policy={seo.pages[path]} />);
}

function renderWithLayout(path, element) {
  return renderToString(<MemoryRouter initialEntries={[path]}><CartProvider><Routes>
    <Route element={<PublicWebsiteLayout />}><Route path={path} element={element} /></Route>
  </Routes></CartProvider></MemoryRouter>);
}
