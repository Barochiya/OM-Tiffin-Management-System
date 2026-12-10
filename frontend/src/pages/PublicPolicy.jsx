import { Link } from "react-router-dom";
import seo from "../services/publicSeo.json";

export default function PublicPolicy({ policy }) {
  return (
    <article className="mx-auto max-w-3xl px-5 py-12 sm:px-8 sm:py-16" aria-labelledby="policy-title">
      <h1 id="policy-title" className="text-3xl font-extrabold tracking-tight text-slate-950 sm:text-4xl">
        {policy.heading}
      </h1>
      <div className="mt-8 space-y-8 text-base leading-7 text-slate-700">
        {policy.sections.map(({ heading, text, source, sourceLabel }) => (
          <section key={heading}>
            <h2 className="text-xl font-bold text-slate-950">{heading}</h2>
            <p className="mt-2">{text}</p>
            {source && <a className="mt-2 inline-block text-blue-800 underline" href={source}>{sourceLabel}</a>}
          </section>
        ))}
        <section>
          <h2 className="text-xl font-bold text-slate-950">Customer complaints and enquiries</h2>
          <p className="mt-2">
            We acknowledge customer complaints within 48 hours of receipt and resolve them within the timelines required by applicable law.
          </p>
          <address className="mt-2 not-italic">
            OM TIFFIN SERVICE<br />
            {seo.address}<br />
            <a className="text-blue-800 underline" href={`tel:${seo.phone}`}>+91 70162 97983</a>
          </address>
          <Link className="mt-2 inline-block text-blue-800 underline" to="/contact">Contact OM Tiffin Service</Link>
        </section>
      </div>
    </article>
  );
}
