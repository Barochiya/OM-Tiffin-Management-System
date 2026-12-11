import useVisibleRefresh from "../../hooks/useVisibleRefresh";

export default function useCustomerAutoRefresh(refresh, interval = 5 * 60 * 1000) {
  useVisibleRefresh(refresh, interval, { immediate: false });
}
