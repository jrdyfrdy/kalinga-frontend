import { useCallback } from "react";
import { useNavigate } from "react-router-dom";
import { startSos } from "../services/sosService";

/** What every SOS button does once the patient confirms: send it, then open the messages screen. */
export function useSendSos() {
  const navigate = useNavigate();

  return useCallback(() => {
    const { triggeredAt } = startSos();

    navigate("/patient/messages", {
      state: {
        filterCategory: "Emergency",
        startEmergencyChat: { triggeredAt },
      },
    });
  }, [navigate]);
}
