import { useEffect, useState } from "react";
import { Phone } from "lucide-react";
import { closingChange, describeSafeReport } from "../../../lib/safeReport";

const button =
  "flex min-h-[48px] w-full items-center justify-center gap-2 rounded-xl px-4 text-[16px] font-semibold focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-[hsl(139_50%_15%)] disabled:opacity-70";

/** The patient says they are safe. Closing ends it for the whole team, so that takes a second tap. */
export default function SafeReportCard({
  report,
  patient,
  hasTeam,
  isSaving,
  onClose,
}) {
  const [isConfirming, setIsConfirming] = useState(false);

  useEffect(() => setIsConfirming(false), [report.reported_at]);

  const close = () => {
    if (!isConfirming) {
      setIsConfirming(true);
      return;
    }
    setIsConfirming(false);
    onClose(closingChange(report));
  };

  return (
    <section
      aria-label="Message from the patient"
      className="rounded-2xl bg-[hsl(50_100%_70%)] p-4 text-[hsl(139_50%_15%)]"
    >
      <p className="text-[20px] font-semibold leading-tight">
        {describeSafeReport(report, patient?.name)}
      </p>
      {report.note && <p className="mt-1 text-[16px]">“{report.note}”</p>}
      <p className="mt-1 text-[16px]">Check on them before you close this.</p>
      <div className="mt-3 space-y-2">
        {patient?.phone && (
          <a
            href={`tel:${patient.phone}`}
            className={`${button} bg-[hsl(139_50%_15%)] text-[hsl(50_100%_70%)]`}
          >
            <Phone className="h-[18px] w-[18px]" aria-hidden="true" />
            Call {patient.name.split(" ")[0]}
          </a>
        )}
        <button
          type="button"
          onClick={close}
          disabled={isSaving}
          className={`${button} border border-[hsl(139_50%_15%)]`}
        >
          {isConfirming
            ? `Tap again to close it${hasTeam ? " for everyone" : ""}`
            : "I checked, close it"}
        </button>
      </div>
    </section>
  );
}
