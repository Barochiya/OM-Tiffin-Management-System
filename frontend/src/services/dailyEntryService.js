import api from "./api";
import {confirmAction} from "./notifications";

// Get Customers
export const getCustomersForEntry = async (dailyEntry = false) => {
  const token = sessionStorage.getItem("token");

  const response = await api.get("/tiffins", {
  params: {
    page: 1,
    limit: 1000,
    ...(dailyEntry === true ? { dailyEntry: 1, status: "Active" } : {}),
  },
  headers: {
    Authorization: `Bearer ${token}`,
  },
});

  return response.data;
};

// Save Daily Entry
export const saveDailyEntry = async (entryData) => {
  const token = sessionStorage.getItem("token");

  let response;
  try{response = await api.post(
    "/daily-entry",
    (window.OMAdminNative || document.body.dataset.omNative === 'true') ? {...entryData,deliveryCheck:true} : entryData,
    {
      headers: {
        Authorization: `Bearer ${token}`,
      },
    }
  );

  }catch(error){
    if(error.response?.data?.code!=='DELIVERY_NOT_CONFIRMED')throw error;
    const proceed=await confirmAction(error.response.data.message+' Save the entry anyway?',{confirmLabel:'Save anyway'});
    if(!proceed)throw new Error('Entry not saved. Verify tiffin delivery first.');
    response=await api.post('/daily-entry',{...entryData,deliveryCheck:true,confirmUndelivered:true});
  }
  return response.data;
};

// Get Entries By Date
export const getEntriesByDate = async (date) => {
  const token = sessionStorage.getItem("token");

  const response = await api.get(
    `/daily-entry/${date}`,
    {
      headers: {
        Authorization: `Bearer ${token}`,
      },
    }
  );

  return response.data;
};

// =======================================
// Get Customer Entries By Billing Cycle
// =======================================
export const getCustomerEntries = async (
  customerId,
  month,
  year,
  cycle
) => {
  const token = sessionStorage.getItem("token");

  const response = await api.get(
    `/daily-entry/customer/${customerId}`,
    {
      params: {
        month,
        year,
        cycle,
      },
      headers: {
        Authorization: `Bearer ${token}`,
      },
    }
  );

  return response.data;
};
