import { useCallback, useEffect, useRef, useState } from 'react';

import WalletSuccess from './WalletSuccess';
import api from '../services/api';
import customerApi from '../services/customerAuthService';
import { getWhatsAppMedia } from '../services/whatsappInboxService';

const razorpayPath = '/customer-portal/wallet/razorpay';
const closedGatewayOutcomes = ['failed', 'refunded', 'cancelled', 'expired'];
const presets = [100, 500, 1000, 2000];
const statusLabels = {
  awaiting: 'Awaiting payment', verifying: 'Payment verification pending',
  failed: 'Payment failed', cancelled: 'Payment cancelled', expired: 'Payment expired',
  refund_pending: 'Refund verification pending', refunded: 'Refund verified',
  approved: 'Payment verified', rejected: 'Request rejected', pending: 'Pending review',
};
const formatAmount = value => new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 }).format(value);
const pendingMessage = 'Payment verification pending. Your wallet updates automatically if Razorpay confirms the payment.';
const failedMessage = 'Razorpay reported a failed payment. Use Check Payment Status to check this recharge.';
let checkoutScript;

function loadCheckout() {
  if (window.Razorpay) return Promise.resolve(window.Razorpay);
  checkoutScript ??= new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = 'https://checkout.razorpay.com/v1/checkout.js';
    script.onload = () => window.Razorpay ? resolve(window.Razorpay) : reject(new Error('Razorpay Checkout is unavailable.'));
    script.onerror = () => reject(new Error('Razorpay Checkout could not be loaded.'));
    document.head.appendChild(script);
  }).catch(error => {
    checkoutScript = null;
    throw error;
  });
  return checkoutScript;
}

export default function WalletTopUps({ admin = false, onCredit }) {
  const client = admin ? api : customerApi;
  const path = admin ? '/wallet-top-ups' : '/customer-portal/wallet/top-ups';
  const [rows, setRows] = useState([]);
  const [amount, setAmount] = useState('');
  const [details, setDetails] = useState({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState(false);
  const [mode, setMode] = useState(null);
  const [pilotAmount, setPilotAmount] = useState(null);
  const [pilotRequestId, setPilotRequestId] = useState(undefined);
  const [gatewayNotice, setGatewayNotice] = useState('');
  const [activeOrder, setActiveOrder] = useState(null);
  const [checking, setChecking] = useState(false);
  const checkoutActive = useRef(false);
  const statusActive = useRef(false);
  const [success,setSuccess]=useState(null);
  const [confirmed,setConfirmed]=useState(null);
  const creditReads=useRef(0);
  const credited = useRef(new Set());
  const gatewayRequest = useRef(null);
  const request = useRef(null);
  const [proof, setProof] = useState(null);
  const [selectedProof, setSelectedProof] = useState({});
  useEffect(() => () => { if (proof) URL.revokeObjectURL(proof.url); }, [proof]);
  async function openProof(row, screenshot) {
    try {
      const blob = await getWhatsAppMedia(screenshot._id);
      if (!['image/jpeg', 'image/png', 'image/webp'].includes(blob.type)) throw new Error('Unsupported screenshot');
      setProof({ id: row._id, url: URL.createObjectURL(blob) });
      setSelectedProof(previous => ({ ...previous, [row._id]: screenshot._id }));
    } catch {
      setError('Could not load the WhatsApp screenshot.');
    }
  }
  const refresh = useCallback(async () => {
    const { data } = await client.get(path);
    setRows(data.data);
  }, [client, path]);
  useEffect(() => {
    refresh().catch(() => setError('Unable to load top-up requests.'));
    if (!admin) client.get(`${razorpayPath}/status`).then(({ data }) => {
      setMode(data.data.mode);
      setPilotRequestId(data.data.pilotRequestId);
      if (data.data.pilotAmountPaise != null) {
        const value = data.data.pilotAmountPaise / 100;
        setPilotAmount(value);
        setAmount(current => current || String(value));
      }
    }).catch(() => {
      // Customers on a previous API release still have access to manual recharge.
      setMode('manual');
    });
  }, [admin, client, refresh]);
  const checkoutAmount = Number(amount);
  const validAmount = /^\d{1,5}(?:\.\d{1,2})?$/.test(amount) && checkoutAmount >= 1 && checkoutAmount <= 50000;
  const pendingOrder = rows.find(row => mode === 'gateway' ? row.isCurrentPendingOrder
    : row.gateway === 'razorpay' && row.status === 'gateway_pending' && !closedGatewayOutcomes.includes(row.gatewayOutcome));
  const unresolved = activeOrder || (mode === 'pilot' && pilotRequestId !== undefined ? pilotRequestId : pendingOrder?._id);
  const selectedPending = mode === 'gateway' && validAmount
    ? rows.find(row => row.isCurrentPendingOrder && row.amountPaise === Math.round(checkoutAmount * 100)) : null;
  const resumeOrder = selectedPending?.canResumeCheckout ? selectedPending : null;
  const checkoutBlocked = mode === 'pilot' ? Boolean(unresolved) : Boolean(selectedPending && !resumeOrder);
  const markCredited = useCallback(id => {
    if (credited.current.has(id)) return;
    credited.current.add(id);
    setActiveOrder(previous => previous === id ? null : previous);
    setPilotRequestId(previous => previous === id ? null : previous);
    if (gatewayRequest.current?.order === id) gatewayRequest.current = null;
    setGatewayNotice('Your wallet recharge was verified.');
    onCredit?.();
    if (!admin) {creditReads.current=0;setConfirmed(id);}
  }, [onCredit,admin]);
  useEffect(()=>{
    if(!confirmed || admin)return;
    let stopped=false,timer;
    const row=rows.find(v=>v._id===confirmed && v.gateway==='razorpay' && v.status==='approved' && v.gatewayStatus==='captured');
    if(!row?.gatewayVerifiedAt || !row.gatewayPaymentId || !Number.isSafeInteger(row.amountPaise) || row.amountPaise<=0){
      timer=setTimeout(()=>{
        if(stopped)return;
        if(++creditReads.current<=3)refresh().catch(()=>setConfirmed(null));
        else setConfirmed(null);
      },1800);
    }else{
      client.get('/customer-portal/wallet').then(({data})=>{
        const balancePaise=data.data.balancePaise;
        if(!stopped && Number.isSafeInteger(balancePaise)){
          setSuccess({reference:row.gatewayPaymentId,verifiedAt:row.gatewayVerifiedAt,amountPaise:row.amountPaise,balancePaise});
          setConfirmed(null);
        }
      }).catch(()=>{if(!stopped)setGatewayNotice('Recharge verified. Refresh your wallet to see the updated balance.');});
    }
    return ()=>{stopped=true;clearTimeout(timer);};
  },[confirmed,rows,admin,client,refresh]);
  const checkPayment = useCallback(async (id, announce = false) => {
    if (statusActive.current) return;
    statusActive.current = true;
    if (announce) {
      setChecking(true);
      setError('');
    }
    try {
      const { data } = await client.post(razorpayPath + '/orders/' + id + '/status-check', {});
      const status = data.data.status;
      if (status === 'credited') markCredited(id);
      else if (closedGatewayOutcomes.includes(status)) {
        setActiveOrder(previous => previous === id ? null : previous);
        setPilotRequestId(previous => previous === id ? null : previous);
        if (gatewayRequest.current?.order === id) gatewayRequest.current = null;
        setGatewayNotice(statusLabels[status]);
      } else if (announce) setGatewayNotice(statusLabels[status] || pendingMessage);
      await refresh();
      return status;
    } catch {
      if (announce) setGatewayNotice(pendingMessage);
    } finally {
      statusActive.current = false;
      if (announce) setChecking(false);
    }
  }, [client, markCredited, refresh]);
  useEffect(() => {
    if (admin || !unresolved) return;
    let timer;
    let stopped = false;
    let attempts = 0;
    async function poll() {
      const status = await checkPayment(unresolved);
      if (!stopped && status !== 'credited' && !closedGatewayOutcomes.includes(status) && ++attempts < 8) {
        timer = window.setTimeout(poll, 16000);
      }
    }
    timer = window.setTimeout(poll, 16000);
    return () => {
      stopped = true;
      window.clearTimeout(timer);
    };
  }, [admin, checkPayment, unresolved]);
  async function submit(url, body, onSuccess) {
    setBusy(true);
    setError('');
    try {
      const { data } = await client.post(url, body);
      onSuccess?.(data.data);
      await refresh();
    } catch (e) {
      setError(e.response?.data?.message || 'Unable to update top-ups. Please retry.');
    } finally {
      setBusy(false);
    }
  }
  async function sendPaymentDetails(row) {
    await client.post(path + '/' + row._id + '/whatsapp', {});
    const { data } = await client.get(path);
    setRows(data.data);
    const updated = data.data.find(item => item._id === row._id);
    if (['accepted', 'sent', 'delivered', 'read'].includes(updated?.whatsappStatus)) {
      setNotice(true);
    } else if (updated?.whatsappStatus === 'failed') {
      throw new Error(updated.failureReason || 'WhatsApp delivery failed. Please retry.');
    }
  }
  async function sendRequest(loadRow) {
    setBusy(true);
    setError('');
    try {
      await sendPaymentDetails(await loadRow());
    } catch (e) {
      setError(e.response?.data?.message || e.message || 'Unable to send payment details.');
      await refresh().catch(() => {});
    } finally {
      setBusy(false);
    }
  }
  function create(event) {
    event.preventDefault();
    if (request.current?.amount !== amount) request.current = { amount, requestId: crypto.randomUUID() };
    sendRequest(async () => {
      const { data } = await client.post(path, request.current);
      request.current = null;
      return data.data;
    });
  }
  async function recharge(event, existing = resumeOrder) {
    event.preventDefault();
    if (checkoutActive.current || (!existing && (checkoutBlocked || !validAmount))) return;
    checkoutActive.current = true;
    const dialog = event.currentTarget.closest('dialog');
    const finish = () => {
      if (dialog?.isConnected && !dialog.open) dialog.showModal();
      checkoutActive.current = false;
      setBusy(false);
    };
    if (!existing && gatewayRequest.current?.amount !== amount) gatewayRequest.current = { amount, requestId: crypto.randomUUID() };
    const submittedRequest = existing ? null : gatewayRequest.current;
    setBusy(true);
    setError('');
    setGatewayNotice('');
    try {
      const Checkout = await loadCheckout();
      const { data } = existing
        ? await client.post(`${razorpayPath}/orders/${existing._id}/resume`, {})
        : await client.post(`${razorpayPath}/orders`, { amount, requestId: submittedRequest.requestId });
      const order = data.data;
      if (submittedRequest && gatewayRequest.current === submittedRequest) submittedRequest.order = order.requestId;
      if (order.status === 'credited') {
        markCredited(order.requestId);
        finish();
        await refresh();
        return;
      }
      setActiveOrder(order.requestId);
      if (!order.keyId) {
        setGatewayNotice(pendingMessage);
        finish();
        await refresh();
        return;
      }
      let failed = false;
      const checkout = new Checkout({
        key: order.keyId, order_id: order.orderId, amount: order.amount, currency: order.currency,
        name: 'OM Tiffin Service', description: 'Wallet recharge',
        handler: async (payment) => {
          try {
            const verification = await client.post(`${razorpayPath}/orders/${order.requestId}/verify`, payment);
            if (verification.data.data.status === 'credited') markCredited(order.requestId);
            else setGatewayNotice(pendingMessage);
            await refresh();
          } catch {
            setGatewayNotice(pendingMessage);
          } finally {
            finish();
          }
        },
        retry: { enabled: false },
        modal: { ondismiss: () => {
          if (!failed && !credited.current.has(order.requestId)) setGatewayNotice(pendingMessage);
          finish();
          void refresh().catch(() => {});
        } },
      });
      checkout.on('payment.failed', () => {
        failed = true;
        setGatewayNotice(failedMessage);
        checkout.close();
        finish();
        void checkPayment(order.requestId);
      });
      setGatewayNotice('Checkout opened. Awaiting payment.');
      if (dialog?.open) dialog.close();
      checkout.open();
    } catch (reason) {
      setError(reason.response?.data?.message || reason.message || 'Unable to open Razorpay Checkout.');
      finish();
      await refresh().catch(() => {});
    }
  }
  const money = (paise) => (paise / 100).toLocaleString('en-IN', { style: 'currency', currency: 'INR' });
  const refreshRequests = () => refresh().catch(() => setError('Unable to refresh top-ups.'));
  const pendingCount = rows.filter(row => row.status === 'pending').length;
  const stats = [
    { label: 'Total requests', value: rows.length, color: 'border-blue-100 bg-blue-50 text-blue-900' },
    { label: 'Pending review', value: pendingCount, color: 'border-amber-100 bg-amber-50 text-amber-900' },
    { label: 'Rejected', value: rows.filter(row => row.status === 'rejected').length, color: 'border-rose-100 bg-rose-50 text-rose-900' },
    { label: 'Approved amount', value: money(rows.reduce((total, row) => total + (row.status === 'approved' ? row.amountPaise : 0), 0)), color: 'border-emerald-100 bg-emerald-50 text-emerald-900' },
  ];
  if(!admin && success)return <WalletSuccess key={success.reference} credit={success} back={()=>setSuccess(null)}/>;
  return <section className={`${admin ? "" : "cp-recharge "}my-4 space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-6`}>
    {admin ? <header className="space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-xl font-semibold text-slate-900">Wallet Payment Approvals</h2>
          <p className="mt-1 max-w-2xl text-sm leading-relaxed text-slate-600">Pending requests appear after a WhatsApp image is received. Verify the payment in your bank or UPI account before approving.</p>
        </div>
        <button type="button" className="rounded-lg border border-blue-200 bg-white px-4 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-50" onClick={refreshRequests}>Refresh requests</button>
      </div>
      <dl className="grid grid-cols-1 gap-3 min-[420px]:grid-cols-2 xl:grid-cols-4">
        {stats.map(({ label, value, color }) => <div key={label} className={`min-w-0 rounded-xl border p-4 ${color}`}>
          <dt className="text-sm font-medium">{label}</dt>
          <dd className="mt-2 break-words text-2xl font-semibold tabular-nums">{value}</dd>
        </div>)}
      </dl>
    </header> : <h2 className="text-xl font-semibold text-slate-900">Add money</h2>}
    {notice && <div role="status" className="rounded-lg bg-green-50 p-3 text-green-800">Payment details sent to your WhatsApp. <button type="button" className="underline" onClick={() => setNotice(false)}>Dismiss</button></div>}
    {gatewayNotice && <p role="status" className="rounded-lg bg-blue-50 p-3 text-blue-900">{gatewayNotice}</p>}
    {error && <p role="alert" className="text-red-700">{error}</p>}
    {!admin &&
      <form onSubmit={mode === 'gateway' ? recharge : create} className="space-y-4">
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4" aria-label="Quick recharge amounts">
          {presets.map(value => <button key={value} type="button" aria-pressed={checkoutAmount === value} className="min-h-11 rounded-xl border border-slate-200 px-2 text-sm font-semibold text-slate-700 hover:border-blue-500 aria-pressed:border-blue-600 aria-pressed:bg-blue-50 aria-pressed:text-blue-800" onClick={() => setAmount(String(value))}>₹{formatAmount(value)}</button>)}
        </div>
        <label className="block text-sm font-semibold text-slate-800">Recharge amount
          <span className="mt-1.5 flex items-center gap-3 rounded-xl border border-slate-300 px-4 focus-within:border-blue-700">
            <span aria-hidden="true" className="text-lg text-slate-500">₹</span>
            <input className="min-w-0 flex-1 bg-transparent py-3 text-lg font-semibold outline-none" type="number" inputMode="decimal" min="1" max="50000" step="0.01" required value={amount} onChange={e => setAmount(e.target.value)} />
          </span>
        </label>
        {['pilot', 'gateway'].includes(mode) && <>
          <button type={mode === 'gateway' ? 'submit' : 'button'} onClick={mode === 'pilot' ? recharge : undefined}
            disabled={busy || checkoutBlocked || !validAmount || (pilotAmount !== null && checkoutAmount !== pilotAmount)}
            className="min-h-12 w-full rounded-xl bg-blue-700 px-4 py-3 text-sm font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-600">
            {busy ? 'Processing…' : checkoutAmount > 0 ? `${resumeOrder ? 'Continue' : 'Pay'} ₹${formatAmount(checkoutAmount)} with Razorpay` : 'Pay with Razorpay'}
          </button>
          {selectedPending && !resumeOrder && <p role="status" className="text-sm text-slate-600">A recharge for this amount already exists. Check its status in Recharge history.</p>}
          <p className="text-center text-xs font-medium text-slate-600">Secure Payment · Powered by Razorpay</p>
        </>}
        {mode !== 'gateway' && <button disabled={busy || mode === null} className="min-h-11 w-full rounded-xl border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-800 hover:bg-blue-50 disabled:opacity-50">Request Payment Details</button>}
      </form>}
    {!admin && <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-4">
      <h3 className="font-semibold text-slate-900">Recharge history</h3>
      {mode === 'pilot' && unresolved && <button type="button" disabled={checking} className="min-h-10 rounded-lg border border-blue-200 px-3 text-sm font-semibold text-blue-800 disabled:opacity-50" onClick={() => checkPayment(unresolved, true)}>{checking ? 'Checking…' : 'Check Payment Status'}</button>}
    </div>}
    {admin && pendingCount === 0 && <p className="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">No wallet payments awaiting review.</p>}
    {rows.map(row => <article key={row._id} className="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-base font-semibold tabular-nums">{money(row.amountPaise)}</p>
        <span className={[
          'rounded-full px-2.5 py-1 text-xs font-semibold',
          row.status === 'approved' ? 'bg-emerald-100 text-emerald-900'
            : ['failed', 'refunded', 'cancelled', 'expired', 'rejected'].includes(row.gatewayOutcome || row.status)
              ? 'bg-rose-100 text-rose-900' : 'bg-amber-100 text-amber-900',
        ].join(' ')}>{statusLabels[row.status === 'approved' ? row.status : row.gatewayOutcome || (row.gateway === 'razorpay' ? 'awaiting' : row.status)] || row.status}</span>
      </div>
      <p className="text-xs text-slate-600">{new Date(row.createdAt).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kolkata' })} IST</p>
      {!admin && <p className="break-all text-xs text-slate-600">Recharge reference {row._id}</p>}
      {(row.gatewayPaymentId || row.gatewayLatestAttemptId) && <p className="break-all text-xs text-slate-600">Razorpay payment ID {row.gatewayPaymentId || row.gatewayLatestAttemptId}</p>}
      {!admin && mode === 'gateway' && row.isCurrentPendingOrder && <div className="flex flex-wrap gap-2">
        {row.canResumeCheckout && <button type="button" disabled={busy} className="min-h-10 rounded-lg border border-blue-200 px-3 text-sm font-semibold text-blue-800 disabled:opacity-50" onClick={event => recharge(event, row)}>Continue {money(row.amountPaise)} with Razorpay</button>}
        <button type="button" disabled={checking} className="min-h-10 rounded-lg border border-blue-200 px-3 text-sm font-semibold text-blue-800 disabled:opacity-50" onClick={() => checkPayment(row._id, true)}>{checking ? 'Checking…' : 'Check Payment Status'}</button>
      </div>}
      {admin && <p>{row.name} · {row.userId} · {row.phone}</p>}
      {admin && row.status === 'pending' && <div className="space-y-2">
        <p className="text-sm font-semibold">Recent WhatsApp images from this customer</p>
        {(row.screenshots || []).map(screenshot => <button key={screenshot._id} type="button" className="mr-2 rounded border p-2 text-sm" onClick={() => openProof(row, screenshot)}>
          View image · {new Date(screenshot.whatsappTimestamp).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata' })}
        </button>)}
        {!row.screenshots?.length && <p className="text-sm text-slate-500">No images received since this request.</p>}
        {proof?.id === row._id && <><img src={proof.url} alt="Customer WhatsApp screenshot" className="max-h-96 max-w-full object-contain" /><button type="button" onClick={() => setProof(null)}>Close image</button></>}
      </div>}
      {row.reference && <p className="break-words">Payment reference {row.reference}</p>}
      {admin && row.gatewayOrderId && <p className="break-words">Razorpay order {row.gatewayOrderId}</p>}
      {admin && row.gatewayEvents?.length > 0 && <details className="text-sm">
        <summary className="cursor-pointer">Razorpay payment events</summary>
        <ul className="mt-2 space-y-1">{row.gatewayEvents.map(event => <li key={event._id} className="break-words">
          {event.event} · {event.paymentId} {event.exceptionId && `· ${event.exceptionId}`}
        </li>)}</ul>
      </details>}
      {row.rejectionReason && <p className="break-words">{row.rejectionReason}</p>}
      {row.whatsappStatus && <p className="text-sm">WhatsApp · {row.whatsappStatus}</p>}
      {!admin && mode !== 'gateway' && row.status === 'pending' && (!row.whatsappStatus || row.whatsappStatus === 'failed') &&
        <button type="button" disabled={busy} className="mr-3 rounded border p-2" onClick={() => sendRequest(() => row)}>Retry WhatsApp</button>}
      {admin && row.status === 'pending' && <div className="flex flex-wrap gap-2">
        <input aria-label="Reference (optional) or reason for rejection" placeholder="Reference (optional) or reason for rejection" className="rounded border p-2" value={details[row._id] || ''} onChange={e => setDetails(previous => ({ ...previous, [row._id]: e.target.value }))} />
        {[['approved', 'Approve verified payment'], ['rejected', 'Reject']].map(([action, label]) =>
          <button key={action} disabled={busy || (action === 'rejected' && !(details[row._id] || '').trim()) || (action === 'approved' && !selectedProof[row._id])} className="rounded border p-2 disabled:opacity-50" onClick={() => submit(`${path}/${row._id}/decision`, { action, detail: details[row._id], proofMessageId: selectedProof[row._id] })}>{label}</button>)}
      </div>}
    </article>)}
  </section>;
}
