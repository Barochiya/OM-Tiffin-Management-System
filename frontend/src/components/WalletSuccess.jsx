import {useEffect,useRef,useState} from 'react';
import logo from '../assets/logo.png';
import './wallet-success.css';

const preference='om-wallet-sound';
const spoken='Thank you for your payment. Your wallet has been recharged successfully with OM Tiffin Service.';
const money=n=>(n/100).toLocaleString('en-IN',{style:'currency',currency:'INR'});
function enabled(){try{return localStorage.getItem(preference)!=='off';}catch{return false;}}

// A single local notification tone with a delayed glass overtone.
function announce(fallback){
  let context,voice,stopped=false,timer;
  const stop=()=>{
    stopped=true;
    clearTimeout(timer);
    if(context && context.state!=='closed')context.close().catch(()=>{});
    if(voice && window.speechSynthesis?.speaking)window.speechSynthesis.cancel();
  };
  try{
    context=new (window.AudioContext||window.webkitAudioContext)();
    const start=context.currentTime;
    for(const [hz,delay,volume] of [[780,0,.095],[1564,.07,.035],[1170,.14,.055]]){
      const wave=context.createOscillator(),gain=context.createGain();
      wave.frequency.value=hz;
      const t=start+delay;
      gain.gain.setValueAtTime(0,t);
      gain.gain.linearRampToValueAtTime(volume,t+.018);
      gain.gain.exponentialRampToValueAtTime(.0001,t+.58);
      wave.connect(gain).connect(context.destination);
      wave.start(t);wave.stop(t+.6);
    }
    context.resume().catch(()=>{if(!stopped)fallback();});
    timer=setTimeout(()=>{
      if(stopped)return;
      if(context.state!=='running'){stop();fallback();return;}
      try{
        voice=new SpeechSynthesisUtterance(spoken);
        voice.lang='en-IN';voice.rate=.96;
        voice.onerror=()=>{if(!stopped)fallback();};
        window.speechSynthesis.speak(voice);
      }catch{fallback();}
    },780);
  }catch{fallback();}
  return stop;
}

export default function WalletSuccess({credit,back}){
  const [sound,setSound]=useState(enabled),[blocked,setBlocked]=useState(false);
  const stop=useRef(null),card=useRef(null);
  const {reference,amountPaise,balancePaise,verifiedAt}=credit;
  function play(){
    stop.current?.();
    setBlocked(false);
    stop.current=announce(()=>setBlocked(true));
  }
  useEffect(()=>{
    const node=card.current;
    node.focus({preventScroll:true});
    node.scrollIntoView({block:'nearest'});
    const timer=setTimeout(()=>{
      try{
        const key='om-wallet-celebrated:'+reference;
        if(localStorage.getItem(key))return;
        localStorage.setItem(key,'1');
        node.classList.add('celebrate');
        if(enabled())play();
      }catch{setBlocked(true);}
    },0);
    return ()=>{clearTimeout(timer);stop.current?.();};
  },[reference]);
  function toggle(){
    if(sound)stop.current?.();
    setSound(!sound);
    try{localStorage.setItem(preference,sound?'off':'on');}catch{ /* current session only */ }
  }
  const receipt=['OM TIFFIN SERVICE','Wallet recharge confirmation','Verified: '+verifiedAt,'Payment reference: '+reference,'Amount credited: INR '+(amountPaise/100).toFixed(2)].join('\n');
  return <section className="om-credit" ref={card} tabIndex={-1} aria-label="Verified wallet recharge">
    <div className="om-brand"><img src={logo} alt=""/> OM TIFFIN SERVICE</div>
    <svg viewBox="0 0 96 96" aria-hidden="true"><circle cx="48" cy="48" r="46" fill="#d9f8ec"/><circle cx="48" cy="48" r="35" fill="#087658"/><path d="M31 48l12 12 23-25" stroke="white" strokeWidth="6" strokeLinecap="round" strokeLinejoin="round" fill="none"/></svg>
    <div role="status"><h2>Payment Successful!</h2><strong>{money(amountPaise)}</strong><p>Credited to your wallet</p></div>
    <dl>{[['Wallet balance',money(balancePaise)],['Payment status','Verified'],['Payment reference',reference]].map(([k,v])=><div key={k}><dt>{k}</dt><dd>{v}</dd></div>)}</dl>
    <a download={'Wallet-'+reference+'.txt'} href={'data:text/plain;charset=utf-8,'+encodeURIComponent(receipt)}>Download recharge receipt (.txt)</a>
    <button type="button" className="om-return" onClick={back}>Back to Wallet</button>
    <div><button type="button" aria-pressed={sound} onClick={toggle}>Sound {sound?'ON':'OFF'}</button>
    <button type="button" disabled={!sound} onClick={play}>Replay Sound</button></div>
    {blocked&&sound&&<p>Tap Replay Sound. Voice availability depends on your browser.</p>}
  </section>;
}
