import { useEffect, useRef } from "react";
import { toast } from "@/hooks/use-toast";
import { playAlertSound } from "@/lib/alertSound";
import { getActiveAssignment, isIncidentOpen } from "@/lib/incidentRules";
import { describeSafeReport } from "@/lib/safeReport";

/**
 * Tells a responder, on whatever page they are, when the patient of the incident they are on says
 * they are safe or takes that back. A report that was already there when they opened the app is
 * shown on the incident only.
 */
export const useSafeReportAlert = (incidents, userId) => {
  // Incident id to when its report was made, or null without one.
  const knownRef = useRef(new Map());

  useEffect(() => {
    const known = knownRef.current;
    const current = new Map();

    incidents
      .filter(
        (incident) =>
          isIncidentOpen(incident) && getActiveAssignment(incident, userId),
      )
      .forEach(({ id, safe_report: report }) => {
        const reportedAt = report?.reported_at ?? null;
        current.set(id, reportedAt);
        if (!known.has(id) || known.get(id) === reportedAt) return;

        playAlertSound();
        navigator.vibrate?.([300, 150, 300]);
        toast(
          report
            ? {
                title: describeSafeReport(report),
                description: "Check on them before you close the incident.",
              }
            : {
                title: "The patient still needs help",
                description: "They took back their message.",
              },
        );
      });

    knownRef.current = current;
  }, [incidents, userId]);
};
