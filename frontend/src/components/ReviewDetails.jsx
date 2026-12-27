import { useEffect, useId, useRef, useState } from "react";
import { BadgeCheck, Check, Clock3, MessageSquareText, Search, Star, Utensils, UsersRound } from "lucide-react";
import "../styles/reviews.css";

const plural = (n, word) => n === 1 ? word : word + "s";
export function RefreshNote({ refresh }) {
  const stamp = refresh?.updated && new Date(refresh.updated * 1000).toLocaleString("en-IN", {
    timeZone: "Asia/Kolkata", day:"numeric",month:"short",year:"numeric",hour:"numeric",minute:"2-digit",
  });
  return <div className="rv-time">
    <span><Clock3 size={14}/>{stamp ? `${refresh.state === "stale" ? "Overdue · " : "Updated "}${stamp} IST` : "Totals unavailable"}</span>
    <span>Daily refresh at midnight IST</span>
  </div>;
}

export function ReviewFilters({ filters, onChange, admin = false }) {
  const change=(key,value)=>onChange({...filters,[key]:value,page:1});
  const field = (key,label,options) => <select aria-label={label} value={filters[key] || ""} onChange={e=>change(key,e.target.value)}>
    <option value="">{label}</option>
    {options.map(item=><option key={item} value={item}>{key==="rating"?item+" ★":String(item).replace(/^./,c=>c.toUpperCase())}</option>)}
  </select>;
  return <div className={admin?"rv-filters rv-admin-filters":"rv-filters"}>
    {admin && <label className="rv-search"><Search size={16}/><input type="search" aria-label="Customer name or ID" placeholder="Find a customer" value={filters.name || ""} onChange={e=>change("name",e.target.value)}/></label>}
    {field("meal","All meals",["breakfast","lunch","dinner"])}
    {field("rating","All ratings",[5,4,3,2,1])}
    {admin && field("status","All statuses",["Pending","Approved","Hidden","Rejected"])}
    <select aria-label="Sort reviews" value={filters.sort || "latest"} onChange={e=>change("sort",e.target.value)}>
      <option value="latest">Latest</option><option value="highest">Highest rating</option>
    </select>
  </div>;
}

export function Stars({ value }) {
  return <span className="rv-stars" role="img" aria-label={value+" out of 5 stars"}>
    {[1,2,3,4,5].map(n=><span key={n} className="rv-star">
      <Star size={16} fill="currentColor" className="rv-empty"/>
      <Star size={16} fill="currentColor" style={{clipPath:"inset(0 "+Math.min(100,Math.max(0,100*(n-value)))+"% 0 0)"}}/>
    </span>)}
  </span>;
}

export function ReviewSummary({ summary, counts }) {
  if (!summary) return null;
  const {total,average,distribution,verified}=summary;
  const meals=Object.entries(summary.products || {});
  const stats=counts ? [[MessageSquareText,total,"Received"],[Check,counts.approved,"Published"],[Clock3,counts.pending,"Pending"],[UsersRound,verified,"Verified reviewers"]]
    : [[BadgeCheck,verified,plural(verified,"verified reviewer")],[Utensils,meals.length,plural(meals.length,"meal")+" reviewed"]];
  return <>
    <div className="rv-panel">
      <div className="rv-score"><div><strong>{average ?? "—"}</strong> / 5</div>
        {average!=null && <Stars value={average}/>}
        <span>{total} {counts?"":"published "}{plural(total,"review")}</span>
      </div>
      <div className="rv-bars" aria-label="Rating distribution">
        {[5,4,3,2,1].map(n=><div key={n}><span>{n} ★</span>
          <div><i style={{width:(total?100*distribution[n]/total:0)+"%"}}/></div>
          <b>{distribution[n]}</b></div>)}
      </div>
      <div className="rv-stats">
        {stats.map(([Icon,n,label])=><div key={label}><Icon size={17}/><b>{n}</b><span>{label}</span></div>)}
      </div>
    </div>
    {counts && meals.length>0 && <div className="rv-breakdown">{meals.map(([meal,n])=><span key={meal}>{meal} · {n} {plural(n,"review")}</span>)}</div>}
    <RefreshNote refresh={summary.refresh}/>
  </>;
}

export function MealTotals({ counts }) {
  const entries=Object.entries(counts || {});
  return <div className="rv-totals">
    <div><Utensils size={21}/><strong>{entries.length?entries.reduce((sum,[,n])=>sum+n,0):"—"}</strong><span>Lifetime tiffins recorded</span></div>
    {entries.length>0 && <div className="rv-meals"><span>{entries.length} {plural(entries.length,"meal type")}</span>
      {entries.map(([meal,n])=><span key={meal}>{meal} <b>{n}</b></span>)}</div>}
  </div>;
}

export function Status({ status }) {
  return <span className={"rv-badge rv-"+status}>{status==="Approved"?<Check size={13}/>:<Clock3 size={13}/>}{status}</span>;
}

export function Reply({ text }) {
  return text && <div className="rv-reply"><b>OM Tiffin Service</b><p>{text}</p></div>;
}

function ReviewText({ text }) {
  const id = useId();
  const paragraph = useRef(null);
  const [expanded, setExpanded] = useState(false);
  const [long, setLong] = useState(false);

  useEffect(() => {
    const node = paragraph.current;
    const measure = () => {
      const limit = 4 * parseFloat(getComputedStyle(node).lineHeight);
      if (node.clientWidth) setLong(node.scrollHeight > limit + 1);
    };
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(node);
    return () => observer.disconnect();
  }, [text]);

  return <div className="rv-copy">
    <p id={id} ref={paragraph} className={expanded ? "rv-text" : "rv-text rv-preview"}>{text}</p>
    {(long || expanded) && <button type="button" className="rv-toggle"
      aria-controls={id} aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
      {expanded ? "Read Less" : "Read More"}
    </button>}
  </div>;
}

export function ReviewCard({ review:r, children }) {
  return <article className="rv-card">
    <div className="rv-author">
      <span aria-hidden="true">{Array.from(r.customerName.trim())[0]?.toUpperCase()}</span>
      <div><h3>{r.customerName}</h3>
        {r.verified && <span className="rv-badge"><BadgeCheck size={14}/>Verified customer</span>}</div>
      {r.status && <Status status={r.status}/>}
    </div>
    <div className="rv-meta"><Stars value={r.rating}/><span>{r.meal || "Service"}</span>
      {r.createdAt && <time>{new Date(r.createdAt).toLocaleDateString("en-IN",{day:"numeric",month:"short",year:"numeric",timeZone:"Asia/Kolkata"})}</time>}
    </div>
    <ReviewText key={r.reviewText} text={r.reviewText}/>
    {r.counts ? <MealTotals counts={r.counts}/> : r.total>0 && <div className="rv-total"><Utensils size={15}/>Lifetime tiffins recorded <b>{r.total}</b></div>}
    <Reply text={r.reply}/>
    {children && <div className="rv-moderation">{children}</div>}
  </article>;
}
