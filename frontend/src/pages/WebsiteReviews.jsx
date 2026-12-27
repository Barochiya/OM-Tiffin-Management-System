import { ReviewCard, ReviewFilters, ReviewSummary } from "../components/ReviewDetails";
import { confirmAction } from "../services/notifications";
import { useEffect, useMemo, useState } from "react";
import { Check, EyeOff, History, MessageSquareText, RefreshCw, X } from "lucide-react";
import { getReviews, updateReview } from "../services/websiteReviewService";
export default function WebsiteReviews() {
  const [filters,setFilters]=useState({});
  const [summary,setSummary]=useState(null);
  const [reviews, setReviews] = useState([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [actionId, setActionId] = useState(null);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const loadReviews = async ({ silent = false } = {}) => {
    try {
      if (silent) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setError("");
      const response = await getReviews();
      if (response?.success) {
        setReviews(response.data || []);
        setSummary(response.summary);
      } else {
        setReviews([]);
        setError("Failed to load website reviews.");
      }
    } catch (err) {
      setError(
        err?.response?.data?.message ||
          "Failed to load website reviews."
      );
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  };
  useEffect(() => {
    loadReviews();
  }, []);
  const visible = reviews.filter(r=>(!filters.meal || r.meal===filters.meal)
    && (!filters.status || r.status===filters.status) && (!filters.rating || String(r.rating)===filters.rating)
    && (!filters.name || [r.customerName,r.customer].some(value=>value?.toLowerCase().includes(filters.name.toLowerCase()))));
  const currentVersion=id=>reviews.find(r=>r._id===id)?.updatedAt;
  const reply = async (event,id) => {
    event.preventDefault();
    if (actionId) return;
    setActionId(id);
    setError("");
    setSuccess("");
    try {
      await updateReview(id,{updatedAt:currentVersion(id),reply:new FormData(event.currentTarget).get("reply").trim()});
      setSuccess("Reply saved.");
      await loadReviews({silent:true});
    } catch { setError("Could not confirm reply. Refresh before retrying."); }
    finally { setActionId(null); }
  };
  const counts = useMemo(() => {
    return {
      total: reviews.length,
      pending: reviews.filter((review) => review.status === "Pending").length,
      approved: reviews.filter((review) => review.status === "Approved").length,
      rejected: reviews.filter((review) => review.status === "Rejected").length,
    };
  }, [reviews]);
  const handleStatusChange = async (id, status) => {
    try {
      setActionId(id);
      setError("");
      setSuccess("");
      await updateReview(id, { status, updatedAt:currentVersion(id) });
      setSuccess(
        status === "Approved"
          ? "Review approved successfully."
          : "Review rejected successfully."
      );
      await loadReviews({ silent: true });
    } catch (err) {
      setError(
        err?.response?.data?.message ||
          "Failed to update review status."
      );
    } finally {
      setActionId(null);
    }
  };
  const handleDelete = async (id) => {
    const confirmed = await confirmAction(
      "Are you sure you want to hide this review from the website?"
    );
    if (!confirmed) return;
    try {
      setActionId(id);
      setError("");
      setSuccess("");
      await updateReview(id,{status:"Hidden",updatedAt:currentVersion(id)});
      setSuccess("Review hidden.");
      await loadReviews({ silent: true });
    } catch (err) {
      setError(
        err?.response?.data?.message ||
          "Failed to hide review."
      );
    } finally {
      setActionId(null);
    }
  };
  if (filters.sort==="highest") visible.sort((a,b)=>b.rating-a.rating);
  return <div className="rv rv-admin">
    <div className="rv-wrap">
      <header className="rv-heading">
        <div><span className="rv-kicker">Customer feedback</span><h1>Website Reviews</h1></div>
        <button className="rv-btn" onClick={()=>loadReviews({silent:true})} disabled={refreshing || loading || !!actionId}>
          <RefreshCw size={15}/>{refreshing?"Updating":"Refresh"}
        </button>
      </header>
      {error && <p className="rv-note" role="alert">{error}</p>}
      {success && <p className="rv-note" role="status">{success}</p>}
      <ReviewSummary summary={summary} counts={counts}/>
      <ReviewFilters filters={filters} onChange={setFilters} admin/>
      {loading ? <p>Loading reviews…</p> : !visible.length ? <p className="rv-note">No matching reviews</p> :
        <div className="rv-grid">
          {visible.map(review=>{
            const id=review._id;
            const busy=Boolean(actionId) || refreshing;
            return <ReviewCard review={review} key={id}>
              <details className="rv-detail">
                <summary><MessageSquareText size={15}/>{review.reply?"Edit business reply":"Write a reply"}</summary>
                <form onSubmit={e=>reply(e,id)}>
                  <textarea name="reply" aria-label="Business reply" placeholder="Your public reply" maxLength={600} defaultValue={review.reply}/>
                  <button disabled={busy} className="rv-btn rv-primary">Save reply</button>
                </form>
              </details>
              {review.history?.length>0 && <details className="rv-detail">
                <summary><History size={15}/>Review history</summary>
                {review.history.map((h,i)=><p key={i}>{new Date(h.at).toLocaleString("en-IN",{timeZone:"Asia/Kolkata"})} IST · {h.action || h.change?.status || "Reply updated"}</p>)}
              </details>}
              <div className="rv-actions">
                {actionId===id ? <span role="status">Saving…</span> : <>
                  {review.status!=="Approved" && <button disabled={busy} className="rv-btn rv-primary" onClick={()=>handleStatusChange(id,"Approved")}><Check size={15}/>Publish</button>}
                  {review.status==="Approved" && <button disabled={busy} className="rv-btn" onClick={()=>handleDelete(id)}><EyeOff size={15}/>Hide</button>}
                  {review.status!=="Rejected" && <button disabled={busy} className="rv-btn rv-danger" onClick={()=>handleStatusChange(id,"Rejected")}><X size={15}/>Reject</button>}
                </>}
              </div>
            </ReviewCard>;
          })}
        </div>}
    </div>
  </div>;
}
