import { useEffect, useMemo, useRef } from "react";
import { useIncidents } from "@/context/IncidentContext";
import { toast } from "@/hooks/use-toast";
import { playAlertSound } from "@/lib/alertSound";
import { getResponderTeam, isIncidentOpen } from "@/lib/incidentRules";
import { clearIncidentCache } from "@/services/incidents";

const REFRESH_INTERVAL_MS = 10 * 1000;

const reportedFirst = (a, b) =>
  Date.parse(a.reported_at) - Date.parse(b.reported_at);

const teamIds = (incident) =>
  getResponderTeam(incident).map((assignment) => assignment.responder?.id);

/** Why an incident needs people. Undefined when it does not, or when somebody is being asked. */
const getKind = ({ status, needs_dispatcher: isUnfilled, safe_report: report }) => {
  // Without a responder on it, only an admin can check on the patient and close it.
  if (status === "reported" && report) return "safe";
  if (!isUnfilled) return undefined;
  return status === "reported" ? "waiting" : "backup";
};

/**
 * For admins: what dispatch cannot solve by itself, most urgent first.
 *
 * - waiting: nobody is on the incident and nobody could be found
 * - safe: nobody is on the incident and the patient says they are safe
 * - backup: more people are needed and nobody else is free
 * - silent: a responder has not been in contact for 5 minutes
 *
 * Plays a sound for each new one, and says who joined once somebody has.
 *
 * @returns {{key: string, kind: "waiting"|"safe"|"backup"|"silent", incident: Object, assignment?: Object}[]}
 */
export const useDispatchAlerts = () => {
  const { incidents, refresh } = useIncidents();
  const knownKeysRef = useRef(new Set());
  const teamsRef = useRef(new Map());
  const refreshRef = useRef(refresh);
  refreshRef.current = refresh;

  const alerts = useMemo(() => {
    const open = incidents.filter(isIncidentOpen).sort(reportedFirst);
    const unfilled = open
      .map((incident) => ({ kind: getKind(incident), incident }))
      .filter(({ kind }) => kind)
      .map((alert) => ({
        ...alert,
        // A new key is a new alert, with a sound.
        key: `${alert.kind === "safe" ? "safe" : "people"}-${alert.incident.id}`,
      }));
    const silent = open.flatMap((incident) =>
      getResponderTeam(incident)
        .filter((assignment) => assignment.out_of_contact)
        .map((assignment) => ({
          key: `silent-${assignment.id}`,
          kind: "silent",
          incident,
          assignment,
        })),
    );

    return [
      ...unfilled.filter(({ kind }) => kind === "waiting"),
      ...unfilled.filter(({ kind }) => kind === "backup"),
      ...unfilled.filter(({ kind }) => kind === "safe"),
      ...silent,
    ];
  }, [incidents]);

  useEffect(() => {
    const known = knownKeysRef.current;
    if (alerts.some(({ key }) => !known.has(key))) playAlertSound();
    knownKeysRef.current = new Set(alerts.map(({ key }) => key));

    const teams = teamsRef.current;
    alerts.forEach(({ kind, incident }) => {
      if (kind !== "silent" && !teams.has(incident.id)) {
        teams.set(incident.id, teamIds(incident));
      }
    });
    teams.forEach((before, id) => {
      const incident = incidents.find((item) => item.id === id);
      if (!incident || !isIncidentOpen(incident)) {
        teams.delete(id);
        return;
      }

      const joined = getResponderTeam(incident).filter(
        ({ responder }) => !before.includes(responder?.id),
      );
      joined.forEach(({ responder }) =>
        toast({
          title: `${responder.name} is taking it`,
          description: `${incident.type}, ${incident.location}`,
        }),
      );
      if (joined.length > 0) teams.delete(id);
    });
  }, [alerts, incidents]);

  // Answers from the responders an admin asked are not sent over the live connection.
  const hasAlerts = alerts.length > 0;
  useEffect(() => {
    if (!hasAlerts) return undefined;

    const timer = setInterval(() => {
      clearIncidentCache();
      refreshRef.current({ silent: true });
    }, REFRESH_INTERVAL_MS);
    return () => clearInterval(timer);
  }, [hasAlerts]);

  return alerts;
};
