import '../styles/order-mobile.css';
import { useEffect, useState } from "react";
import { confirmAction } from "../services/notifications";
import {
  Edit,
  Plus,
  Utensils,
  X,
} from "lucide-react";
import {
  getMenuItems,
  createMenuItem,
  updateMenuItem,
  deleteMenuItem,
} from "../services/websiteMenuService";
const emptyForm = {
  category: "", servingQty: 1,
  name: "",
  description: "",
  active:true, price: "", unit:"",photo:"",validFrom:"",validUntil:"",minQty:"",maxQty:"",revision:0,
  recommended:false, itemKind: "tiffin", mealType: "Lunch",
  isAvailable: true,
  sortOrder: 0,
};
export default function WebsiteMenu() {
  const [uploading,setUploading]=useState(false);
  async function upload(file){
    if(!file)return;
    setUploading(true);setError('');
    try{
      if(!['image/jpeg','image/png','image/webp'].includes(file.type)||file.size>8*1024*1024)throw Error();
      const bitmap=await createImageBitmap(file);
      const canvas=document.createElement('canvas');
      const scale=Math.min(1,720/Math.max(bitmap.width,bitmap.height));
      canvas.width=Math.max(1,Math.round(bitmap.width*scale));canvas.height=Math.max(1,Math.round(bitmap.height*scale));
      const ctx=canvas.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,canvas.width,canvas.height);
      ctx.drawImage(bitmap,0,0,canvas.width,canvas.height);bitmap.close();
      let photo=canvas.toDataURL('image/jpeg',0.82);
      if(photo.length>210000)photo=canvas.toDataURL('image/jpeg',0.55);
      if(photo.length>210000)throw Error();
      setForm(old=>({...old,photo}));
    }catch{setError('Choose a smaller JPEG, PNG or WebP image up to 8 MB.');}
    finally{setUploading(false);}
  }
  const [items, setItems] = useState([]);
  const [form, setForm] = useState(emptyForm);
  const [editingId, setEditingId] = useState(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [importText, setImportText] = useState("");
  const loadItems = async () => {
    try {
      setLoading(true);
      setError("");
      const response = await getMenuItems();
      if (response?.success) {
        setItems(response.data || []);
      } else {
        setItems([]);
      }
    } catch (err) {
      console.error("Website Menu Load Error:", err);
      setError(
        err?.response?.data?.message ||
          "Failed to load website menu."
      );
    } finally {
      setLoading(false);
    }
  };
  useEffect(() => {
    loadItems();
  }, []);
  const handleChange = (e) => {
    const { name, value, type, checked } = e.target;
    setForm((prev) => ({
      ...prev,
      [name]: type === "checkbox" ? checked : value,
    }));
  };
  const resetForm = () => {
    setForm(emptyForm);
    setEditingId(null);
  };
  const removeItem = async (item) => {
    if (saving || uploading || !await confirmAction(
      `Delete ${item.name}? Items used in orders will be archived. Unused items will be permanently deleted.`,
      {title:"Delete menu item?"}
    )) return;
    setSaving(true);
    setSuccess("");
    try {
      const result = await deleteMenuItem(item._id, item.revision ?? 0);
      if (editingId === item._id) resetForm();
      await loadItems();
      setSuccess(result.message);
    } catch (err) {
      setError(err.response?.data?.message || "Unable to delete this item. Reload the menu.");
    } finally { setSaving(false); }
  };
  const importItems = async () => {
    if (loading || saving || uploading || editingId) return;
    setError(""); setSuccess("");
    try {
      const rows = JSON.parse(importText);
      if (!Array.isArray(rows) || !rows.length || rows.length > 30) throw Error();
      const normalize = value => value.trim().toLowerCase().replace(/\s+/g, " ");
      const changes = rows.map(row => {
        const {previousName, ...entry} = row;
        if (!entry.name?.trim() || !Number.isFinite(entry.price) || entry.price <= 0 || entry._id || entry.revision) throw Error();
        const keys = [entry.name, previousName].filter(Boolean).map(normalize);
        const matches = items.filter(item => keys.includes(normalize(item.name)));
        if (matches.length > 1 || (previousName && !matches.length)) throw Error();
        const old = matches[0];
        if (!old) return {...emptyForm,...entry,minQty:null,maxQty:null};
        return {...old,...entry,revision:old.revision??0,active:old.active??true,isAvailable:old.isAvailable,
          mealType:old.mealType,photo:old.photo||entry.photo||"",sortOrder:old.sortOrder??entry.sortOrder};
      });
      const review = changes.map(row => `${row._id?"Update":"Add"} · ${row.name} · ₹${row.price} · ${row.mealType}`);
      if (!await confirmAction(review.join("\n"),{title:"Review website menu changes",confirmLabel:"Save menu"})) return;
      setSaving(true);
      const result = await createMenuItem({items:changes});
      const readback = await getMenuItems();
      if (!result.success || !readback.success || Object.keys(result.data).length !== rows.length ||
        !Object.entries(result.data).every(([id,rev])=>readback.data.some(item=>item._id===id && item.revision===rev))) {
        setError("Reload to verify the saved menu before trying again."); return;
      }
      setItems(readback.data); setImportText("");
      setSuccess(`Saved and verified ${rows.length} website menu items.`);
    } catch (err) {
      setError(err.response?.data?.message || "Check the menu data and existing item names. Reload before retrying.");
    } finally { setSaving(false); }
  };
  const handleSubmit = async (e) => {
    e.preventDefault();
    if(uploading||saving)return;
    setError("");
    setSuccess("");
    const name = form.name.trim();
    const price = Number(form.price);
    const sortOrder = Number(form.sortOrder);
    if (!name) {
      setError("Menu item name is required.");
      return;
    }
    if (
      form.price === "" ||
      Number.isNaN(price) ||
      price <= 0
    ) {
      setError("Please enter a valid price.");
      return;
    }
    if (Number.isNaN(sortOrder)) {
      setError("Please enter a valid sort order.");
      return;
    }
    const payload = {
      category: form.category.trim(), servingQty: Number(form.servingQty),
      name,
      description: form.description.trim(),
      price, active:form.active, unit:form.unit, photo:form.photo, validFrom:form.validFrom, validUntil:form.validUntil,
      minQty:form.minQty?Number(form.minQty):null, maxQty:form.maxQty?Number(form.maxQty):null,revision:form.revision,
      recommended:form.recommended, itemKind: form.itemKind, mealType: form.mealType,
      isAvailable: Boolean(form.isAvailable),
      sortOrder,
    };
    try {
      setSaving(true);
      if (editingId) {
        await updateMenuItem(editingId, payload);
        setSuccess("Menu item updated successfully.");
      } else {
        await createMenuItem(payload);
        setSuccess("Menu item added successfully.");
      }
      resetForm();
      await loadItems();
    } catch (err) {
      console.error("Website Menu Save Error:", err);
      setError(
        err?.response?.data?.message ||
          "Failed to save menu item."
      );
    } finally {
      setSaving(false);
    }
  };
  const handleEdit = (item) => {
    setError("");
    setSuccess("");
    setEditingId(item._id);
    setForm({
      category:item.category||"", servingQty:item.servingQty??1,
      name: item.name || "",
      active:item.active??true, unit:item.unit||"",photo:item.photo||"",validFrom:item.validFrom||"",validUntil:item.validUntil||"",
      minQty:item.minQty??"",maxQty:item.maxQty??"",revision:item.revision??0,
      description: item.description || "",
      price:
        item.price !== undefined && item.price !== null
          ? String(item.price)
          : "",
      recommended:item.recommended===true, itemKind: item.itemKind || "tiffin", mealType: item.mealType || "Lunch",
      isAvailable: Boolean(item.isAvailable),
      sortOrder:
        item.sortOrder !== undefined && item.sortOrder !== null
          ? item.sortOrder
          : 0,
    });
    document.getElementById("menu-editor")?.scrollIntoView();
  };
  return (
    <div className="om-order-form min-h-screen bg-slate-50 p-4 sm:p-6 lg:p-8">
      <div className="mx-auto max-w-7xl">
        {/* Header */}
        <div className="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <div className="flex items-center gap-3">
              <div className="rounded-2xl bg-blue-100 p-3 text-blue-700">
                <Utensils size={24} />
              </div>
              <div>
                <h1 className="text-2xl font-black text-slate-900 sm:text-3xl">
                  Website Menu
                </h1>
                <p className="mt-1 text-sm text-slate-500">
                  Edit prices and availability. Deactivate to remove an item from sale while keeping order history.
                </p>
              </div>
            </div>
          </div>
          <button
            type="button"
            onClick={() => {
              resetForm();
              document.getElementById("menu-editor")?.scrollIntoView();
            }}
            className="inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-3 font-bold text-white shadow-sm transition hover:bg-blue-700"
          >
            <Plus size={18} />
            Add Menu Item
          </button>
        </div>
        {/* Messages */}
        {error && (
          <div className="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">
            {error}
          </div>
        )}
        {success && (
          <div className="mb-5 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700">
            {success}
          </div>
        )}
        <details className="mb-5 rounded-xl border border-slate-200 bg-white p-4">
          <summary className="cursor-pointer text-sm font-bold">Import menu items</summary>
          <label className="mt-3 block text-sm">Menu data (JSON)
            <textarea className="mt-2 block w-full rounded-lg border p-2" rows="3" value={importText} onChange={e=>setImportText(e.target.value)}
              placeholder='[{"name":"Item name","price":10,"mealType":"Both","itemKind":"extra"}]'/>
          </label>
          <p className="my-2 text-sm text-slate-600">Match by name or previousName. Existing photos and availability are kept. Review up to 30 items before saving.</p>
          <button type="button" disabled={!!editingId||saving||loading||uploading||!importText.trim()} onClick={importItems}
            className="rounded-xl bg-blue-600 px-4 py-2 font-semibold text-white disabled:opacity-50">Review import</button>
        </details>
        {/* Form */}
        <div className="mb-8 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200 sm:p-6">
          <div className="mb-5 flex flex-col items-start justify-between gap-3 sm:flex-row sm:items-center sm:gap-0">
            <div>
              <h2 className="text-lg font-black text-slate-900">
                {editingId ? "Edit Menu Item" : "Add Menu Item"}
              </h2>
              <p className="mt-1 text-sm text-slate-500">
                Configure the item for your public website menu.
              </p>
            </div>
            {editingId && (
              <button
                type="button"
                onClick={resetForm}
                className="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50"
              >
                <X size={16} />
                Cancel
              </button>
            )}
          </div>
          <form id="menu-editor"
            onSubmit={handleSubmit}
            className="grid min-w-0 grid-cols-1 gap-5 md:grid-cols-2"
          >
            {/* Name */}
            <div>
              <label htmlFor="menu-name" className="mb-2 block text-sm font-bold text-slate-700">
                Item name *
              </label>
              <input
                type="text"
                id="menu-name" name="name"
                value={form.name}
                onChange={handleChange}
                placeholder="e.g. Gujarati Special Tiffin"
                className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
              />
            </div>
            <label className="flex items-center gap-2 font-semibold"><input name="active" type="checkbox" checked={form.active} onChange={handleChange}/> Active item</label>
            <div className="flex flex-wrap items-center gap-3 md:col-span-2">
              {form.itemKind==='extra'&&<label className="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" name="recommended" checked={form.recommended} onChange={handleChange}/>Recommend for {form.mealType==='Both'?'Lunch and Dinner':form.mealType}</label>}
              {form.photo&&<img className="h-20 w-24 rounded-xl object-cover" src={form.photo} alt="Product preview"/>}
              <label className="min-w-0 text-sm font-bold">Product photo
                <input className="mt-2 block w-full font-normal file:rounded-lg file:border-0 file:bg-blue-50 file:p-2 file:text-blue-800" type="file" accept="image/jpeg,image/png,image/webp" disabled={uploading||saving} onChange={e=>{upload(e.target.files[0]);e.target.value='';}}/>
              </label>
              {form.photo&&<button type="button" onClick={()=>setForm({...form,photo:''})}>Remove photo</button>}
            </div>
            {/* Price */}
            <div>
              <label htmlFor="menu-price" className="mb-2 block text-sm font-bold text-slate-700">
                Price *
              </label>
              <input
                type="number"
                id="menu-price" name="price"
                value={form.price}
                onChange={handleChange}
                min="0.01"
                step="0.01"
                placeholder="e.g. 90"
                className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
              />
            </div>
            <label className="text-sm font-bold">Item type
              <select name="itemKind" value={form.itemKind} onChange={handleChange} className="block w-full rounded-xl border px-4 py-3">
                <option value="tiffin">Tiffin</option><option value="extra">Extra Item</option>
              </select>
            </label>
            <label className="text-sm font-bold">Category
              <input name="category" list="menu-categories" maxLength={50} value={form.category} onChange={handleChange} className="block w-full rounded-xl border px-4 py-3"/>
              <datalist id="menu-categories">{["Full Tiffin","Roti","Sabji","Dal & Rice","Special Items","Beverages","Extras"].map(name=><option key={name} value={name}/>)}</datalist>
            </label>
            <div className="grid grid-cols-2 gap-3">
              <label className="text-sm font-bold">Serving quantity
                <input required name="servingQty" type="number" min="1" max="9999" value={form.servingQty} onChange={handleChange} className="block w-full rounded-xl border px-4 py-3"/>
              </label>
              <label className="text-sm font-bold">Serving unit
                <input name="unit" value={form.unit} onChange={handleChange} placeholder="Piece" className="block w-full rounded-xl border px-4 py-3"/>
              </label>
            </div>
            <details className="col-span-full rounded-xl border p-3"><summary className="cursor-pointer text-sm font-bold">Quantity limits and dates</summary>
            <div className="mt-3 grid gap-3 sm:grid-cols-2">
            {Object.entries({minQty:"Minimum quantity",maxQty:"Maximum quantity",validFrom:"Available from",validUntil:"Available through"}).map(([key,label])=>(
              <label key={key} className="text-sm font-bold">{label} (optional)
                <input name={key} type={key.startsWith("valid")?"date":key.endsWith("Qty")?"number":"text"}
                  min={key.endsWith("Qty")?1:undefined} value={form[key]} onChange={handleChange} className="block w-full rounded-xl border px-4 py-3"/>
              </label>
            ))}
            </div></details>
            {/* Meal Type */}
            <div>
              <label className="mb-2 block text-sm font-bold text-slate-700">
                Meal Type *
              </label>
              <select
                name="mealType"
                value={form.mealType}
                onChange={handleChange}
                className="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
              >
                <option value="Lunch">Lunch</option>
                <option value="Dinner">Dinner</option>
                <option value="Both">Both</option>
              </select>
            </div>
            {/* Sort Order */}
            <div>
              <label className="mb-2 block text-sm font-bold text-slate-700">
                Sort Order
              </label>
              <input
                type="number"
                name="sortOrder"
                value={form.sortOrder}
                onChange={handleChange}
                min="0"
                step="1"
                className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
              />
            </div>
            {/* Description */}
            <div className="md:col-span-2">
              <label className="mb-2 block text-sm font-bold text-slate-700">
                Description
              </label>
              <textarea
                name="description"
                value={form.description}
                onChange={handleChange}
                rows="3"
                placeholder="Short description of the menu item..."
                className="w-full resize-none rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
              />
            </div>
            {/* Availability */}
            <div className="md:col-span-2">
              <label className="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4">
                <input
                  type="checkbox"
                  name="isAvailable"
                  checked={form.isAvailable}
                  onChange={handleChange}
                  className="h-5 w-5 rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                />
                <span>
                  <span className="block font-bold text-slate-800">
                    Available on Website
                  </span>
                  <span className="block text-sm text-slate-500">
                    Show this item in the public menu.
                  </span>
                </span>
              </label>
            </div>
            {/* Submit */}
            <div className="md:col-span-2">
              <button
                type="submit"
                disabled={saving||uploading}
                className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-3 font-bold text-white shadow-sm transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
              >
                {editingId ? (
                  <Edit size={18} />
                ) : (
                  <Plus size={18} />
                )}
                {saving
                  ? "Saving..."
                  : editingId
                    ? "Update Menu Item"
                    : "Add Menu Item"}
              </button>
            </div>
          </form>
        </div>
        {/* Menu List */}
        <div className="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200">
          <div className="border-b border-slate-200 px-5 py-4 sm:px-6">
            <h2 className="font-black text-slate-900">
              Menu Items
            </h2>
            <p className="mt-1 text-sm text-slate-500">
              {items.length} item{items.length === 1 ? "" : "s"} configured.
            </p>
          </div>
          {loading ? (
            <div className="px-6 py-12 text-center text-sm font-medium text-slate-500">
              Loading menu items...
            </div>
          ) : items.length === 0 ? (
            <div className="px-6 py-12 text-center">
              <Utensils
                size={38}
                className="mx-auto text-slate-300"
              />
              <p className="mt-3 font-bold text-slate-700">
                No menu items yet.
              </p>
              <p className="mt-1 text-sm text-slate-500">
                Add your first website menu item above.
              </p>
            </div>
          ) : (
            <div className="divide-y divide-slate-100">
              {items.map((item) => (
                <div
                  key={item._id}
                  className="flex flex-col gap-4 px-5 py-5 sm:px-6 lg:flex-row lg:items-center lg:justify-between"
                >
                  {item.photo&&<img src={item.photo} alt="" className="h-20 w-24 rounded-xl object-cover"/>}
                  <div className="min-w-0">
                    <p className="text-sm">{[item.category||(item.itemKind==='extra'?'Extra item':'Tiffin'),item.unit&&[item.servingQty,item.unit].filter(Boolean).join(' '),item.active===false?'Inactive':'Active'].filter(Boolean).join(' · ')}</p>
                    <div className="flex flex-wrap items-center gap-2">
                      <h3 className="font-black text-slate-900">
                        {item.name}
                      </h3>
                      <span className="rounded-full bg-blue-50 px-2.5 py-1 text-xs font-bold text-blue-700">
                        {item.mealType}
                      </span>
                      <span
                        className={`rounded-full px-2.5 py-1 text-xs font-bold ${
                          item.active!==false && item.isAvailable
                            ? "bg-green-50 text-green-700"
                            : "bg-slate-100 text-slate-500"
                        }`}
                      >
                        {item.active!==false && item.isAvailable
                          ? "Available"
                          : "Hidden"}
                      </span>
                    </div>
                    {item.description && (
                      <p className="mt-2 text-sm text-slate-500">
                        {item.description}
                      </p>
                    )}
                    <div className="mt-2 flex flex-wrap gap-4 text-sm">
                      <span className="font-black text-slate-800">
                        ₹{Number(item.price || 0).toFixed(2)}
                      </span>
                      <span className="text-slate-500">
                        Sort: {item.sortOrder ?? 0}
                      </span>
                    </div>
                  </div>
                  <div className="flex shrink-0 gap-2">
                    <button
                      type="button"
                      onClick={() => handleEdit(item)}
                      className="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-4 py-2 text-sm font-bold text-slate-700 hover:bg-slate-50"
                    >
                      <Edit size={16} />
                      Edit
                    </button>
                    <button type="button" disabled={saving||uploading} onClick={()=>removeItem(item)}
                      className="rounded-lg border border-red-200 px-4 py-2 text-sm font-bold text-red-700 hover:bg-red-50">Delete</button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
