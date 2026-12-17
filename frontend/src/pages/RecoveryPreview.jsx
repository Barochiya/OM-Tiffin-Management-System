import {createPortal} from 'react-dom'
import logo from '../assets/logo.png'
import './recovery.css'

const copy={
  en:['FINAL PAYMENT RECOVERY NOTICE','Draft','Date','Customer','Invoice','Period','Billed','Paid / credited','Balance','Due date','Total outstanding','Please pay the outstanding balance by','If you have paid or dispute the balance, please contact us with the details so we can check our records. We reserve the right to pursue lawful recovery.','Proprietor','Carried forward','Unverified','For'],
  hi:['बकाया राशि की वसूली हेतु अंतिम नोटिस','मसौदा','दिनांक','ग्राहक','बिल','अवधि','कुल राशि','भुगतान / जमा','बकाया','देय तिथि','कुल बकाया','कृपया इस तारीख तक बकाया राशि का भुगतान करें','यदि आप भुगतान कर चुके हैं या राशि से असहमत हैं, तो कृपया जाँच के लिए विवरण सहित हमसे संपर्क करें। हम कानून के अनुसार वसूली करने का अधिकार सुरक्षित रखते हैं।','स्वामिनी','पिछला बकाया','अपुष्ट','की ओर से'],
  gu:['બાકી રકમની વસૂલાત અંગે અંતિમ નોટિસ','મુસદ્દો','તારીખ','ગ્રાહક','બિલ','સમયગાળો','કુલ રકમ','ચૂકવેલ / જમા','બાકી','નિયત તારીખ','કુલ બાકી રકમ','કૃપા કરીને આ તારીખ સુધીમાં બાકી રકમ ચૂકવો','જો તમે ચુકવણી કરી હોય અથવા રકમ અંગે વાંધો હોય તો ચકાસણી માટે વિગતો સાથે અમારો સંપર્ક કરો. અમે કાયદા મુજબ વસૂલાત કરવાનો અધિકાર અનામત રાખીએ છીએ.','માલિક','અગાઉની બાકી','અચકાસેલ','વતી']
}
const numbers={
  en:'zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen twenty thirty forty fifty sixty seventy eighty ninety hundred thousand lakh crore rupees paise and',
  hi:'शून्य एक दो तीन चार पाँच छह सात आठ नौ दस ग्यारह बारह तेरह चौदह पंद्रह सोलह सत्रह अठारह उन्नीस बीस इक्कीस बाईस तेईस चौबीस पच्चीस छब्बीस सत्ताईस अट्ठाईस उनतीस तीस इकतीस बत्तीस तैंतीस चौंतीस पैंतीस छत्तीस सैंतीस अड़तीस उनतालीस चालीस इकतालीस बयालीस तैंतालीस चवालीस पैंतालीस छियालीस सैंतालीस अड़तालीस उनचास पचास इक्यावन बावन तिरपन चौवन पचपन छप्पन सत्तावन अट्ठावन उनसठ साठ इकसठ बासठ तिरसठ चौंसठ पैंसठ छियासठ सड़सठ अड़सठ उनहत्तर सत्तर इकहत्तर बहत्तर तिहत्तर चौहत्तर पचहत्तर छिहत्तर सतहत्तर अठहत्तर उनासी अस्सी इक्यासी बयासी तिरासी चौरासी पचासी छियासी सतासी अट्ठासी नवासी नब्बे इक्यानवे बानवे तिरानवे चौरानवे पचानवे छियानवे सत्तानवे अट्ठानवे निन्यानवे सौ हज़ार लाख करोड़ रुपये पैसे और',
  gu:'શૂન્ય એક બે ત્રણ ચાર પાંચ છ સાત આઠ નવ દસ અગિયાર બાર તેર ચૌદ પંદર સોળ સત્તર અઢાર ઓગણીસ વીસ એકવીસ બાવીસ ત્રેવીસ ચોવીસ પચ્ચીસ છવ્વીસ સત્તાવીસ અઠ્ઠાવીસ ઓગણત્રીસ ત્રીસ એકત્રીસ બત્રીસ તેત્રીસ ચોત્રીસ પાંત્રીસ છત્રીસ સાડત્રીસ અડત્રીસ ઓગણચાલીસ ચાલીસ એકતાલીસ બેતાલીસ ત્રેતાલીસ ચુમ્માલીસ પિસ્તાલીસ છેતાલીસ સુડતાલીસ અડતાલીસ ઓગણપચાસ પચાસ એકાવન બાવન ત્રેપન ચોપન પંચાવન છપ્પન સત્તાવન અઠ્ઠાવન ઓગણસાઠ સાઠ એકસઠ બાસઠ ત્રેસઠ ચોસઠ પાંસઠ છાસઠ સડસઠ અડસઠ ઓગણસિત્તેર સિત્તેર એકોતેર બોતેર તોતેર ચુમોતેર પંચોતેર છોતેર સિત્યોતેર ઈઠ્યોતેર ઓગણાએંસી એંસી એક્યાસી બ્યાસી ત્ર્યાસી ચોર્યાસી પંચ્યાસી છ્યાસી સિત્યાસી ઈઠ્યાસી નેવ્યાસી નેવું એકાણું બાણું ત્રાણું ચોરાણું પંચાણું છન્નું સત્તાણું અઠ્ઠાણું નવ્વાણું સો હજાર લાખ કરોડ રૂપિયા પૈસા અને'
}
function words(amount,language){
  const list=numbers[language].split(' ')
  const [hundred,thousand,lakh,crore,rupee,paisa,and]=list.splice(-7)
  function say(n){
    for(const [size,label] of [[10000000,crore],[100000,lakh],[1000,thousand],[100,hundred]]){
      if(n>=size)return say(Math.floor(n/size))+' '+label+(n%size?' '+say(n%size):'')
    }
    if(language==='en'&&n>=20)return list[18+Math.floor(n/10)]+(n%10?' '+list[n%10]:'')
    return list[n]
  }
  return say(Math.floor(amount/100))+' '+rupee+(amount%100?' '+and+' '+say(amount%100)+' '+paisa:'')
}
const money=n=>'₹'+(n/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2})
export default function RecoveryPreview({draft,close,print}){
  const {snapshot:p,language,amount,date,deadline}=draft
  const t=copy[language]
  return createPortal(<div className="notice-preview fixed inset-0 z-[9999] overflow-auto bg-slate-100 p-2">
    <div className="mx-auto flex max-w-3xl flex-wrap justify-between gap-2 p-3 font-semibold text-blue-800">
      <button onClick={close}>Close preview</button><button onClick={print}>Print / Save draft PDF</button>
    </div>
    <article lang={language}>
      <header><img src={logo} alt="" width="70"/><div><strong>OM TIFFIN SERVICE</strong><br/>Gandhinagar, Gujarat · +91 9409380470<br/>www.omtiffinservices.com</div></header>
      <b>DRAFT · {t[1]} · v{draft.version}</b> · {t[2]} {date}
      <h2>{t[0]}</h2>
      <p>{t[3]} · <strong>{p.name}</strong> · {p.id}<br/>{p.phone} · {p.address}</p>
      <table><thead><tr>{[4,5,6,7,8].map(i=><th key={i}>{t[i]}</th>)}</tr></thead>
        <tbody>{p.bills.map(b=><tr key={b.id}>
          <td data-label={t[4]}>{b.invoice}<br/>{b.issued?.slice(0,10)||t[15]}</td><td data-label={t[5]}>{b.period}<br/>{t[9]} · {b.due||t[15]}</td>
          <td data-label={t[6]}>{money(b.total)}{b.carry>0&&<small className="block">{t[14]} {money(b.carry)}</small>}</td>
          <td data-label={t[7]}>{money(b.paid)}</td><td data-label={t[8]}>{money(b.balance)}</td>
        </tr>)}</tbody></table>
      <section><strong>{t[10]} · {money(amount)}</strong><br/>{words(amount,language)}</section>
      <p>{t[11]} <b>{deadline}</b></p><p>{t[12]}</p>
      <footer>{language==='en'?'For OM TIFFIN SERVICE':'OM TIFFIN SERVICE '+t[16]}<br/><strong>Barochiya Daxaben Sanjaybhai</strong><br/>{t[13]}</footer>
    </article>
  </div>,document.body)
}
