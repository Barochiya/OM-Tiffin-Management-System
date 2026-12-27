import api from "./api";
export const getReviews = async () => {
  const response = await api.get("/website-reviews");
  return response.data;
};
const pending = new Map();
export const getPublicReviews = (params = {}) => {
  const key = JSON.stringify(params);
  if (!pending.has(key)) {
    pending.set(key, api.get("/website-reviews/public", {params})
      .then(response => response.data).finally(() => pending.delete(key)));
  }
  return pending.get(key);
};
export const createPublicReview = async (review) => {
  const response = await api.post("/website-reviews/public", review);
  return response.data;
};
export const updateReview = async (id, review) => {
  const response = await api.put(`/website-reviews/${id}`, review);
  return response.data;
};
export const deleteReview = async (id) => {
  const response = await api.delete(`/website-reviews/${id}`);
  return response.data;
};
export default {
  getReviews,
  getPublicReviews,
  createPublicReview,
  updateReview,
  deleteReview,
};