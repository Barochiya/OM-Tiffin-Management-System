import { Component } from "react";
import { useLocation } from "react-router-dom";

class Boundary extends Component {
  state = { failed: false };
  static getDerivedStateFromError() { return { failed: true }; }
  static getDerivedStateFromProps({ path }, state) {
    return path === state.path ? null : { path, failed: false };
  }
  render() {
    return this.state.failed ? <section className="mx-auto max-w-lg p-6" role="alert">
      <h2 className="text-xl font-bold">This screen could not load</h2>
      <p className="my-3">Check any recent order or payment before trying again.</p>
      <button className="rounded-lg bg-blue-700 px-4 py-3 text-white" onClick={()=>window.location.reload()}>Reload screen</button>
    </section> : this.props.children;
  }
}
export default function ScreenBoundary({ children }) {
  const { pathname } = useLocation();
  return <Boundary path={pathname}>{children}</Boundary>;
}
