import { useState } from "react";
import { emergencyButton } from "@images";
import { EmergencyPopup } from "/src/components/emergency-sos/PopUp";
import { useSendSos } from "../../hooks/useSendSos";

export const EmergencyReport = () => {
  const [showPopup, setShowPopup] = useState(false);
  const sendSos = useSendSos();

  const handleSendNow = () => {
    setShowPopup(false);
    sendSos();
  };

  return (
    <div className="h-screen w-screen bg-background flex items-center justify-center">
      <section className="flex flex-col items-center justify-center w-full h-full box-border px-4">
        <div className="text-center max-w-3xl w-full text-primary">
          <h4 className="text-[1.3rem] font-bold m-0">REPORT</h4>
          <h1 className="text-5xl font-extrabold my-2">EMERGENCY</h1>
          <p className="text-sm mb-3">
            Tap the button to report your emergency and get the assistance you
            need right away.
          </p>
          <img
            src={emergencyButton}
            alt="Emergency Button"
            className="w-1/2 h-auto mb-3 mx-auto cursor-pointer"
            onClick={() => setShowPopup(true)}
          />
          <p className="text-sm text-primary max-w-[90%] mx-auto">
            This <strong>EMERGENCY</strong> feature is intended for emergency
            situations only. Please use it responsibly to ensure timely
            assistance during critical moments.
          </p>
        </div>
        {showPopup && (
          <EmergencyPopup
            onSendNow={handleSendNow}
            onCancel={() => setShowPopup(false)}
          />
        )}
      </section>
    </div>
  );
};
