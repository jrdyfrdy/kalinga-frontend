import { useState, useEffect } from "react";
import { AlertCircle } from "lucide-react";
import { EmergencyPopup } from "../emergency-sos/PopUp";
import { useToast } from "@/hooks/use-toast";
import RescueChatFab from "./rescue/RescueChatFab";
import { useActiveRescue } from "../../hooks/useActiveRescue";
import { useSendSos } from "../../hooks/useSendSos";

/**
 * EmergencyFab — global floating action button for patient pages.
 *
 * Behaviour:
 *  • Default: shows the red "Emergency SOS" button.
 *  • When the patient has an active emergency response (is being rescued),
 *    automatically swaps to a blue "Chat with Responder" button that deep-links
 *    to the patient ↔ responder conversation thread.
 *
 * @param {string} [activeIncidentId] — If the parent already knows the active
 *        incident id, pass it to skip the extra API call.
 */
export default function EmergencyFab({
  activeIncidentId: propIncidentId,
} = {}) {
  const [showPopup, setShowPopup] = useState(false);
  const { toast } = useToast();
  const sendSos = useSendSos();

  // --- Active-rescue detection (auto-switch to Chat FAB) ---
  // The SOS button stays until someone is actually assigned: pressing it again updates the same
  // incident, and it must still be there if the first attempt failed.
  const { incident } = useActiveRescue({
    enabled: !propIncidentId,
    refreshInterval: 10000,
  });
  const activeIncidentId = propIncidentId ?? incident?.id ?? null;

  const targetMode = activeIncidentId ? "chat" : "sos";
  const [renderMode, setRenderMode] = useState(targetMode);
  const [isAnimatingOut, setIsAnimatingOut] = useState(false);

  useEffect(() => {
    if (targetMode === renderMode) return;

    setIsAnimatingOut(true);
    const timer = window.setTimeout(() => {
      setRenderMode(targetMode);
      setIsAnimatingOut(false);
    }, 140);

    return () => window.clearTimeout(timer);
  }, [targetMode, renderMode]);

  const swapAnimationClass = isAnimatingOut
    ? "opacity-0 scale-95"
    : "opacity-100 scale-100";

  const handleEmergencySend = () => {
    setShowPopup(false);
    sendSos();
  };

  const handleEmergencyCancel = () => {
    setShowPopup(false);
    toast({
      title: "Cancelled",
      description: "Emergency alert cancelled.",
    });
  };

  return (
    <>
      {renderMode === "chat" ? (
        <RescueChatFab
          incidentId={activeIncidentId}
          className={`duration-200 ease-out ${swapAnimationClass}`}
          style={{ transitionProperty: "opacity, transform" }}
        />
      ) : (
        <button
          onClick={() => setShowPopup(true)}
          className={`fixed bottom-6 right-6 z-50 bg-red-600 hover:bg-red-700 text-white p-4 rounded-full shadow-lg transition-transform transform hover:scale-110 flex items-center justify-center group duration-200 ease-out ${swapAnimationClass}`}
          style={{ transitionProperty: "opacity, transform" }}
          title="Emergency SOS"
        >
          <AlertCircle size={32} className="animate-pulse" />
          <span className="absolute right-full mr-3 bg-gray-800 text-white text-xs font-bold px-2 py-1 rounded opacity-0 group-hover:opacity-100 transition-opacity whitespace-nowrap pointer-events-none">
            Emergency SOS
          </span>
        </button>
      )}

      {/* Popup Modal */}
      {showPopup && renderMode === "sos" && (
        <EmergencyPopup
          onSendNow={handleEmergencySend}
          onCancel={handleEmergencyCancel}
        />
      )}
    </>
  );
}
