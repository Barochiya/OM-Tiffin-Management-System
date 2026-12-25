import { notify, confirmAction } from "../services/notifications";
import { useEffect, useRef, useState } from "react";
import { Image, Inbox, RefreshCw, Search, ArrowLeft, Send, Trash2, Paperclip, Check, MessageSquare } from "lucide-react";
import { deleteWhatsAppMessage, markWhatsAppMessageRead, getWhatsAppMedia } from "../services/whatsappInboxService";
import { messageTime } from "../utils/whatsappConversations";
import api from "../services/api";
import "../styles/whatsapp-inbox.css";
const WhatsAppMediaPreview = ({ message }) => {
  const [url, setUrl] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [showFullImage, setShowFullImage] = useState(false);



  useEffect(() => {
    let objectUrl = null;

    const loadMedia = async () => {
      try {
        setLoading(true);
        setError("");

        const blob =
          await getWhatsAppMedia(message._id);

        objectUrl =
          URL.createObjectURL(blob);

        setUrl(objectUrl);
      } catch (err) {
        console.error(
          "WhatsApp Media Preview Error:",
          err
        );

        setError(
          "Unable to load image."
        );
      } finally {
        setLoading(false);
      }
    };

    loadMedia();

    return () => {
      if (objectUrl) {
        URL.revokeObjectURL(objectUrl);
      }
    };
  }, [message._id]);

  if (loading) {
    return (
      <div className="mt-4 rounded-lg border border-yellow-200 bg-yellow-50 p-4 text-yellow-700">
        <Image className="inline-block mr-2" size={18} />Loading image...
      </div>
    );
  }

  if (error) {
    return (
      <div className="mt-4 rounded-lg border border-red-200 bg-red-50 p-4 text-red-700">
        {error}
      </div>
    );
  }

  return (
    <div className="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
      <p className="mb-3 font-semibold text-slate-700">
        <Image className="inline-block mr-2" size={18} />WhatsApp Image
      </p>

      <div
  onClick={() =>
    setShowFullImage(true)
  }
  className="inline-block cursor-pointer"
>
  <img
    src={url}
    alt={
      message.mediaCaption ||
      "WhatsApp image"
    }
    className="max-h-[500px] w-auto max-w-full rounded-lg border shadow-sm transition hover:opacity-90"
  />
</div>

  {showFullImage && (
    <div
      className="fixed inset-0 z-[9999] flex items-center justify-center bg-black/80 p-4"
      onClick={() =>
        setShowFullImage(false)
      }
    >
      <button
        type="button"
        onClick={() =>
          setShowFullImage(false)
        }
        className="absolute right-5 top-5 z-10 flex h-10 w-10 items-center justify-center rounded-full bg-white text-2xl font-bold text-slate-800 shadow-lg hover:bg-slate-200"
        aria-label="Close image"
      >
        ✕
      </button>

      <img
        src={url}
        alt={
          message.mediaCaption ||
          "WhatsApp image"
        }
        className="max-h-[90vh] max-w-[95vw] rounded-lg object-contain shadow-2xl"
        onClick={(event) =>
          event.stopPropagation()
        }
      />
    </div>
  )}


      {message.mediaCaption && (
        <p className="mt-3 text-sm text-slate-600">
          {message.mediaCaption}
        </p>
      )}
    </div>
  );
};

export default function WhatsAppInbox() {
  const [data,setData]=useState({rows:[],total:0}), [loading,setLoading]=useState(true), [error,setError]=useState("");
  const [search,setSearch]=useState(""), [filter,setFilter]=useState("All"), [offset,setOffset]=useState(0);
  const [selectedKey,setSelectedKey]=useState(""), [historyOffset,setHistoryOffset]=useState(0), [refresh,setRefresh]=useState(0);
  const [drafts,setDrafts]=useState({}), [sending,setSending]=useState(false);
  const thread=useRef(null), followMessages=useRef(true), lastChat=useRef(null), requests=useRef({}), pending=useRef(false);
  const selected=data.chat?.key===selectedKey?data.chat:null;
  const filtered=data.rows;
  const loadMessages=()=>setRefresh(v=>v+1);
  const openChat=key=>{setHistoryOffset(0);setSelectedKey(key);};
  const writable=["reply","service"].includes(selected?.mode);
  const time = message => messageTime(message) ? new Date(messageTime(message)).toLocaleTimeString('en-IN',{hour:'2-digit',minute:'2-digit'}) : '';
  const day = message => messageTime(message) ? new Date(messageTime(message)).toLocaleDateString('en-IN',{day:'numeric',month:'short',year:'numeric'}) : 'Date unavailable';
  useEffect(()=>{
    const controller=new AbortController();
    let timer;
    async function read(){
      try {
        const response=await api.get("/whatsapp-inbox",{params:{directory:1,search,filter,offset,historyOffset,chat:selectedKey},signal:controller.signal});
        if(controller.signal.aborted)return;
        setData(response.data.data);
        setError("");
      } catch(e) {
        if(!controller.signal.aborted)setError(e.response?.data?.message || "Could not refresh conversations.");
      } finally {
        if(!controller.signal.aborted){
          setLoading(false);
          timer=setTimeout(()=>document.hidden?timer=setTimeout(read,30000):read(),25000);
        }
      }
    }
    timer=setTimeout(read,250);
    return ()=>{clearTimeout(timer);controller.abort();};
  },[search,filter,offset,selectedKey,historyOffset,refresh]);
  useEffect(()=>{
    if(!selected || !thread.current)return;
    if(lastChat.current!==selected.key || followMessages.current)thread.current.scrollTop=thread.current.scrollHeight;
    lastChat.current=selected.key;
  },[selected]);
  async function removeMessage(id) {
    if(!await confirmAction('Delete this WhatsApp message?'))return;
    try{await deleteWhatsAppMessage(id);loadMessages();}
    catch{notify("Unable to delete message.");}
  }
  async function readMessage(id){
    try{await markWhatsAppMessageRead(id);loadMessages();} catch{notify("Could not mark as read.");}
  }
  async function sendReply(event){
    event.preventDefault();
    const key=selected.key, text=drafts[key]?.trim(), {mode,name,phone}=selected;
    if(!text || !writable || pending.current)return;
    pending.current=true;
    setSending(true);
    try {
      const preview=mode==="service"?"Utility · only for an existing service. Confirm this is a requested operational update. Charges may apply.\n\nHello "+name+", This is a service update from OM Tiffin Service: "+text+"\nOM TIFFIN SERVICE":text;
      if(!await confirmAction("Send to "+name+" ("+phone+")?\n\n"+preview))return;
      const requestId=requests.current[key]??=crypto.randomUUID();
      const response=await api.post("/whatsapp-inbox/"+key+"/reply",{name,mode,message:text,requestId,serviceConfirmed:mode==="service"});
      delete requests.current[key];
      setDrafts(old=>old[key]?.trim()===text?{...old,[key]:""}:old);
      notify(response.data.message);
      loadMessages();
    } catch(err){notify(err.response?.data?.message || "Unconfirmed. Retry the same draft to check without duplicating.");}
    finally{pending.current=false;setSending(false);}
  }
  return <div className="wa-workspace">
    <div className="wa-title"><div><h1><MessageSquare size={24}/> WhatsApp Inbox</h1><p>Conversations, replies and payment screenshots</p></div><button type="button" onClick={()=>loadMessages()} aria-label="Refresh conversations"><RefreshCw size={18}/> Refresh</button></div>
    {error && <div role="alert" className="wa-error">{error} <button type="button" onClick={()=>loadMessages()}>Retry</button></div>}
    <div className={'wa-shell '+(selected?'wa-chat-open':'')}>
      <section className="wa-contacts" aria-label="Conversations"><div className="wa-contacts-heading"><strong>Chats · {data.total}</strong><button className="wa-new" onClick={()=>{setFilter("New");setOffset(0);setSearch("");openChat("");}}>+ New Chat</button></div>
        <label className="wa-search"><Search size={17}/><input aria-label="Search conversations" placeholder="Name, ID, mobile or message" value={search} onChange={event=>{setSearch(event.target.value);setOffset(0);}}/></label>
        <div className="wa-filters">{["All","Unread","Active","Inactive"].map(v=><button key={v} aria-pressed={filter===v} onClick={()=>{setFilter(v);setOffset(0);}}>{v}</button>)}</div>
        {filter==="New"&&<p className="wa-hint">Choose a customer to start a chat</p>}
        <div className="wa-contact-list">{loading?<p role="status" className="wa-empty">Loading conversations…</p>:filtered.length===0?<p className="wa-empty">{search?'No matching conversations':'No messages yet'}</p>:filtered.map(group=><button key={group.key} type="button" className={'wa-contact '+(group.key===selectedKey?'wa-selected':'')} onClick={()=>openChat(group.key)} aria-pressed={group.key===selectedKey}>
          <span className="wa-avatar">{group.name.slice(0,1).toUpperCase()}</span><span className="wa-contact-info"><span className="wa-contact-top"><strong>{group.name}</strong><time>{time(group.latest)}</time></span><span className="wa-contact-phone">{group.match?'Message match':group.id?'Customer':'Contact'} · {group.code} · {group.phone}</span><span className="wa-contact-preview">{group.latest.direction==='outgoing'?'You: ':''}{group.latest.message || group.latest.mediaCaption || group.latest.mediaFilename || group.latest.type || 'No messages'}</span></span>{group.unread>0&&<span className="wa-unread" aria-label={group.unread+' unread messages'}>{group.unread}</span>}
        </button>)}</div>
        {data.total>30&&<div className="wa-filters"><button disabled={!offset} onClick={()=>setOffset(offset-30)}>Previous</button>{offset+1} to {Math.min(offset+30,data.total)}<button disabled={offset+30>=data.total} onClick={()=>setOffset(offset+30)}>Next</button></div>}
      </section>
      <section className="wa-chat" aria-label="Selected conversation">{!selected?<div className="wa-welcome"><span><Inbox size={44}/></span><h2>Your conversations, together</h2><p>Select a person to view their message history and reply.</p></div>:<>
        <div className="wa-chat-header"><button type="button" className="wa-back" aria-label="Back to conversations" onClick={()=>openChat("")}><ArrowLeft size={20}/></button><span className="wa-avatar">{selected.name.slice(0,1).toUpperCase()}</span><div><strong>{selected.name}</strong><p>{selected.phone} · {selected.status} {selected.meal} {selected.due!=null && " · Due INR "+(selected.due/100).toFixed(2)}</p></div></div>
        <div className="wa-thread" ref={thread} onScroll={event=>{const node=event.currentTarget;followMessages.current=node.scrollHeight-node.scrollTop-node.clientHeight<80;}}>{selected.older&&<button className="wa-new" onClick={()=>setHistoryOffset(v=>v+40)}>Earlier messages</button>}{historyOffset>0&&<button className="wa-new" onClick={()=>setHistoryOffset(v=>v-40)}>Newer messages</button>}{!selected.messages.length&&<p className="wa-empty">No messages yet. Opening a chat sends nothing.</p>}{selected.messages.map((message,index)=><div key={message._id}>
          {(index===0 || day(message)!==day(selected.messages[index-1]))&&<div className="wa-day">{day(message)}</div>}
          <article className={'wa-bubble '+(message.direction==='outgoing'?'wa-outgoing':'wa-incoming')}><p className="wa-message-text">{message.message || (!message.mediaId?message.type:'')}</p>
            {message.mediaId&&(message.type==='image'?<WhatsAppMediaPreview message={message}/>:<div className="wa-attachment"><Paperclip size={18}/><span>{message.mediaFilename || message.type}{message.mediaCaption&&<p>{message.mediaCaption}</p>}</span></div>)}
            {message.paymentStatus==='pending_review'&&<span className="wa-review">Payment review pending</span>}
            <div className="wa-message-footer"><time>{time(message)}</time>{message.direction==='outgoing'&&<span>{message.deliveryStatus || 'Status unavailable'}</span>}
              {message.direction!=='outgoing'&&message.inboxStatus==='unread'&&<button type="button" onClick={()=>readMessage(message._id)} aria-label={'Mark message '+message._id+' as read'}><Check size={14}/> Read</button>}
              <button type="button" onClick={()=>removeMessage(message._id)} aria-label={'Delete message '+message._id}><Trash2 size={14}/></button></div>
          </article></div>)}</div>
        <p className="wa-hint">{{reply:"Free-form reply · 24-hour window open",blocked:"Sending blocked. Check the number, shared identity or opt-out.",closed:"Approved template required. No verified template consent for this contact.",service:"Utility template required · service updates only. Charges may apply."}[selected.mode]}</p>
        <form className="wa-composer"  onSubmit={sendReply}><textarea aria-label="Reply message" disabled={!writable || sending} placeholder={selected.mode==="service"?"Requested service update":"Type a reply"} value={drafts[selected.key] || ''} rows={2} onChange={event=>{delete requests.current[selected.key];setDrafts(current=>({...current,[selected.key]:event.target.value}));}} onKeyDown={event=>{if(event.key==='Enter'&&!event.shiftKey&&!event.nativeEvent.isComposing){event.preventDefault();sendReply(event);}}}/><button type="submit" disabled={!writable || sending || !drafts[selected.key]?.trim()} aria-label="Send reply"><Send size={18}/><span>{sending?'Sending…':'Preview'}</span></button></form>
      </>}</section>
    </div>
  </div>;
}
