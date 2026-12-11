import { useCallback, useEffect, useRef, useState } from 'react';
import { Copy, Send, Star, RefreshCw, CheckCircle2 } from 'lucide-react';
import api from '../services/api';
import useVisibleRefresh from '../hooks/useVisibleRefresh';
import '../styles/review-invitations.css';
export default function ReviewInvitations(){
 const [rows,setRows]=useState([]),[thanks,setThanks]=useState('CHECKING'),[template,setTemplate]=useState('CHECKING'),[loading,setLoading]=useState(true),[busy,setBusy]=useState(false),[query,setQuery]=useState(''),[filter,setFilter]=useState('all'),[selected,setSelected]=useState([]),[notice,setNotice]=useState(''),[error,setError]=useState(''),[mark,setMark]=useState(null),[note,setNote]=useState('');const request=useRef(null);
 const activeLoad = useRef(null);
 const load = useCallback(async (refreshTemplate = true) => {
   if (activeLoad.current && !refreshTemplate) return;
   activeLoad.current?.abort();
   const controller = new AbortController();
   activeLoad.current = controller;
   const options = { signal: controller.signal };
   if (refreshTemplate) setLoading(true);
   const [list, status] = await Promise.allSettled([
     api.get('/review-invitations', options),
     refreshTemplate ? api.get('/review-invitations/template', options) : undefined,
   ]);
   if (controller.signal.aborted) return;
   activeLoad.current = null;
   setLoading(false);
   if (list.status === 'fulfilled') {
     setRows(list.value.data.data.customers);
     setError('');
   } else setError(list.reason.response?.data?.message || 'Unable to load invitations.');
   if (refreshTemplate) {
     setTemplate(status.status === 'fulfilled' ? status.value.data.data.status : 'UNKNOWN');
     setThanks(status.status === 'fulfilled' ? status.value.data.data.thankYouStatus : 'UNKNOWN');
   }
 }, []);
 useEffect(() => {
   void load();
   return () => {
     activeLoad.current?.abort();
     activeLoad.current = null;
   };
 }, [load]);
 const hasPendingDeliveries = rows.some(row => row.deliveryStatus === 'pending');
 useVisibleRefresh(() => load(false), hasPendingDeliveries ? 3000 : 30000, { immediate: false });
 const visible=rows.filter(r=>(r.customerName+' '+r.phone).toLowerCase().includes(query.toLowerCase())&&(filter==='all'||(filter==='received'?r.reviewReceived:!r.reviewReceived)));
 const selectedReady=rows.filter(r=>selected.includes(r.customerId)&&!r.reviewReceived);
 function toggle(id){request.current=null;setSelected(s=>s.includes(id)?s.filter(x=>x!==id):[...s,id]);}
 async function copy(r){setBusy(true);setError('');try{const {data}=await api.post(`/review-invitations/${r.customerId}/link`);await navigator.clipboard.writeText(data.data.link);setNotice(`Personal link copied for ${r.customerName}.`);await load();}catch(e){setError(e.response?.data?.message||'Unable to copy link.');}finally{setBusy(false);}}
 async function send(){if(!selectedReady.length||busy)return;if(!window.confirm(`Send review invitations to ${selectedReady.length} selected customer(s)?`))return;setBusy(true);setError('');request.current??=crypto.randomUUID();try{const {data}=await api.post('/review-invitations/send',{customerIds:selectedReady.map(r=>r.customerId),requestId:request.current});const results=data.data.results;setNotice(`${results.filter(r=>r.status==='queued').length} invitation(s) submitted for immediate sending. See delivery status below. ${results.filter(r=>r.status!=='queued').map(r=>r.status.replaceAll('_',' ')).join(', ')}`);request.current=null;setSelected([]);await load();}catch(e){setError(e.response?.data?.message||'Unable to send invitations.');}finally{setBusy(false);}}
 async function markReceived(e){e.preventDefault();setBusy(true);try{await api.post(`/review-invitations/${mark.customerId}/received`,{note});setNotice(`${mark.customerName} marked as already reviewed. Invitations are blocked.`);setMark(null);setNote('');await load();}catch(e){setError(e.response?.data?.message||'Unable to save.');}finally{setBusy(false);}}
 const done=rows.filter(r=>r.reviewReceived).length;
 return <div className="review-admin"><header className="review-admin-hero"><div><p className="review-eyebrow">CUSTOMER FEEDBACK</p><h1><Star/>Review Invitations</h1><p>Personal links. Honest feedback. One review per customer.</p></div><button onClick={() => load()} disabled={loading||busy}><RefreshCw size={17}/>{loading?'Refreshing…':'Refresh'}</button></header>
 <div className="review-stat-grid"><article><span>Customers</span><strong>{rows.length}</strong></article><article><span>Review received</span><strong>{done}</strong></article><article><span>Awaiting review</span><strong>{rows.length-done}</strong></article></div>
 <div className="review-template"><strong>WhatsApp template: {template.replaceAll('_',' ')}</strong><p>Thank-you card template: {thanks}. Messages use the dedicated Utility templates after Meta approval. If Meta changes the category, sending stops. Copy personal links while approval is pending. No mobile number appears in a link or on the public form.</p></div>
 {notice&&<p role="status" className="review-notice">{notice}</p>}{error&&<p role="alert" className="review-error">{error}</p>}
 <section className="review-admin-panel"><div className="review-toolbar"><input aria-label="Search customers" placeholder="Search name or mobile" value={query} onChange={e=>setQuery(e.target.value)}/><select aria-label="Review filter" value={filter} onChange={e=>setFilter(e.target.value)}><option value="all">All customers</option><option value="pending">Awaiting review</option><option value="received">Review received</option></select><button onClick={()=>{request.current=null;setSelected(visible.filter(r=>!r.reviewReceived).slice(0,50).map(r=>r.customerId));}}>Select eligible</button></div>
 <div className="review-send-row"><span>{selectedReady.length} selected · maximum 50 per send</span><button className="review-primary" onClick={send} disabled={busy||template!=='APPROVED'||!selectedReady.length||selectedReady.length>50}><Send size={17}/>Send WhatsApp invitations</button></div>
 {loading&&!rows.length?<p>Loading customers…</p>:!visible.length?<p>No matching customers.</p>:<div className="review-customer-list">{visible.map(r=><article key={r.customerId} className="review-customer"><div className="review-customer-main"><input type="checkbox" aria-label={`Select ${r.customerName}`} checked={selected.includes(r.customerId)&&!r.reviewReceived} disabled={busy||r.reviewReceived} onChange={()=>toggle(r.customerId)}/><div><strong>{r.customerName}</strong><p>{r.phone} · {r.customerStatus}</p><span className={r.reviewReceived?'review-pill done':'review-pill'}>{r.reviewReceived?'Review received':(r.deliveryStatus==='pending'?'Sending…':r.deliveryStatus.replaceAll('_',' '))}</span>{r.failureReason&&r.deliveryStatus!=='pending'&&<p className="review-muted">{r.failureReason.includes('healthy ecosystem')?'Meta blocked this marketing message for this recipient. Delivery is not guaranteed; do not resend immediately.':r.failureReason}</p>}</div></div><div className="review-row-actions">{r.reviewReceived?<span className="review-muted"><CheckCircle2 size={16}/>No further invitations</span>:<><button disabled={busy} onClick={()=>copy(r)}><Copy size={16}/>Copy personal link</button><button disabled={busy} onClick={()=>{setMark(r);setNote('Review already received before personal invitations.');}}>Already reviewed</button></>}</div></article>)}</div>}
 </section>{mark&&<div className="review-modal-backdrop"><form className="review-card" onSubmit={markReceived} role="dialog" aria-modal="true" aria-label="Mark review received"><h2>Already received a review?</h2><p>Mark {mark.customerName} as already reviewed. This blocks further invitations and does not publish a review.</p><label htmlFor="review-mark-note">Note</label><textarea id="review-mark-note" value={note} onChange={e=>setNote(e.target.value)} minLength={3} maxLength={300} required/><div className="review-row-actions"><button type="button" disabled={busy} onClick={()=>setMark(null)}>Cancel</button><button className="review-primary" disabled={busy}>Mark review received</button></div></form></div>}
 </div>;
}
