import { useEffect, useState } from "react";
import { customerApi } from "../services/customerAuthService";
import { PencilLine, Star } from "lucide-react";
import { Stars, Reply, Status, MealTotals, RefreshNote } from "../components/ReviewDetails";

const path = "/customer-portal/reviews";
function Feedback({ review, meal, save, busy }) {
  const [shared,setShared] = useState(review?.shareTotal === true);
  const id = review?._id;
  function submit(event) {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);
    save({reviewId:id,meal,shareTotal:shared,customerName:fields.get("name"),
      reviewText:fields.get("text"),rating:Number(fields.get("rating"))});
  }
  const [stars,setStars]=useState(review?.rating || 0);
  return <section className="rv-card">
    <div className="rv-title"><h2>{meal || "Service"}</h2>{review ? <Status status={review.status}/> : <span className="rv-badge">Ready to review</span>}</div>
    {review && <>
      <Stars value={review.rating}/>
      <p className="rv-text">{review.reviewText}</p>
      <Reply text={review.reply}/>
    </>}
    <label className="rv-consent">
      <input type="checkbox" disabled={busy} checked={shared} onChange={e=>setShared(e.target.checked)}/>
      <span>Show my lifetime total publicly</span>
    </label>
    {review && shared !== (review.shareTotal === true) &&
      <button className="rv-btn rv-primary" disabled={busy} onClick={()=>save({reviewId:id,shareTotal:shared})}>Save visibility</button>}
    <details className="rv-detail">
      <summary><PencilLine size={16}/>{review ? "Edit review" : "Write a review"}</summary>
      <form onSubmit={submit}>
        {!review && <label>Public display name<input required maxLength={100} name="name"/></label>}
        <fieldset><legend>Your rating</legend>
          <div className="rv-picker">{[1,2,3,4,5].map(n=><label key={n}>
            <input type="radio" name="rating" aria-label={n+" out of 5"} value={n} required checked={stars===n} onChange={()=>setStars(n)}/>
            <Star size={25} fill={n<=stars?"currentColor":"none"}/>
          </label>)}</div>
        </fieldset>
        <label>Public review<textarea required name="text" maxLength={1000} defaultValue={review?.reviewText} placeholder="How was your meal?"/></label>
        <p>Published after approval. Leave out contact details.</p>
        <button disabled={busy} className="rv-btn rv-primary">{busy ? "Saving…" : "Submit for approval"}</button>
      </form>
    </details>
  </section>;
}

export default function CustomerReviews() {
  const [data,setData]=useState(null);
  const [message,setMessage]=useState("");
  const [busy,setBusy]=useState(false);
  const [reload,setReload]=useState(0);
  useEffect(()=>{
    let active=true;
    customerApi.get(path,{timeout:30000}).then(({data})=>{if(active)setData(data.data);})
      .catch(()=>{if(active)setMessage("Could not load reviews. Please retry.");});
    return ()=>{active=false;};
  },[reload]);
  async function save(body) {
    if (busy) return;
    setBusy(true);
    try {
      await customerApi.put(path,body,{timeout:30000});
      setData(null);
      setMessage("Saved.");
      setReload(n=>n+1);
    } catch (error) {
      setMessage(error.response?.data?.message || "Save not confirmed. Reload to check before trying again.");
    } finally { setBusy(false); }
  }
  return <main className="rv rv-customer">
    <div className="rv-wrap"><header className="rv-heading"><span className="rv-kicker">Meal feedback</span><h1>My reviews</h1></header>
    {message && <div role="status" className="my-3">{message} <button disabled={busy} className="font-bold text-blue-800" onClick={()=>{setMessage("");setData(null);setReload(n=>n+1);}}>Reload</button></div>}
    {!data && !message && <p>Loading reviews…</p>}
    {data && <>
      <MealTotals counts={data.counts}/><RefreshNote refresh={data.refresh}/>
      <div className="rv-grid">{data.reviews.map(r=><Feedback key={r._id} review={r} meal={r.meal} save={save} busy={busy}/>)}
      {data.refresh.state==="current" && Object.keys(data.counts).filter(meal=>!data.reviews.some(r=>r.meal===meal))
        .map(meal=><Feedback key={meal} meal={meal} save={save} busy={busy}/>)}
      </div>{!data.reviews.length && <p className="text-sm">No reviews submitted. Meal options appear after a qualifying daily update.</p>}
    </>}
  </div></main>;
}
