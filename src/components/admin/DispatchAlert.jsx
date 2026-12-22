import { useEffect, useMemo, useState } from "react";
import { Phone, TriangleAlert } from "lucide-react";
import { useIncidents } from "@/context/IncidentContext";
import { useCountdown } from "@/hooks/useCountdown";
import { useIncidentPlace } from "@/hooks/useIncidentPlace";
import { getStage, STAGE_LABELS } from "@/lib/incidentRules";
import { closingChange, describeSafeReport } from "@/lib/safeReport";
import {
  cancelSupport,
  markReached,
  requestSupport,
  updateIncidentStatus,
} from "@/services/incidents";
import { ResponderChooser } from "./ResponderChooser";

const minutesSince = (time) =>
  Math.max(0, Math.floor((Date.now() - Date.parse(time)) / 60000));

const describeMinutes = (minutes) => {
  if (minutes < 1) return "less than a minute";
  if (minutes < 60) return `${minutes} ${minutes === 1 ? "minute" : "minutes"}`;
  const hours = Math.floor(minutes / 60);
  return `${hours} ${hours === 1 ? "hour" : "hours"}`;
};

const whyNobody = ({ declined_by: declined }) => {
  if (!declined) return "Nobody else on duty is free.";
  return `${declined} ${declined === 1 ? "person" : "people"} declined, nobody else is free.`;
};

const mainButton =
  "flex h-[48px] items-center justify-center gap-2 rounded-xl bg-[hsl(139_50%_15%)] px-5 text-[16px] font-semibold text-[hsl(50_100%_70%)] focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-[hsl(139_50%_15%)] disabled:opacity-70";
const otherButton =
  "h-[48px] rounded-xl border border-[hsl(139_50%_15%)] px-5 text-[16px] font-semibold focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-[hsl(139_50%_15%)] disabled:opacity-70";

const Row = ({ label, title, children, actions }) => (
  <div className="flex flex-col gap-3 py-4 first:pt-0 last:pb-0 md:flex-row md:items-center md:justify-between md:gap-6">
    <div>
      <p className="flex items-center gap-2 text-[14px]">
        <TriangleAlert className="h-[18px] w-[18px]" aria-hidden="true" />
        {label}
      </p>
      <p className="mt-1 text-[20px] font-semibold leading-tight">{title}</p>
      <p className="mt-1 text-[16px]">{children}</p>
    </div>
    {actions && (
      <div className="flex shrink-0 flex-col gap-2 md:flex-row">{actions}</div>
    )}
  </div>
);

/** Saves a change to an incident and shows the result everywhere. */
const useIncidentChange = () => {
  const { mergeIncident } = useIncidents();
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState(null);

  const run = async (change) => {
    setIsSaving(true);
    setError(null);
    try {
      mergeIncident(await change());
    } catch (failure) {
      setError(
        failure?.response?.data?.message ??
          "That did not go through. Check your connection and try again.",
      );
    } finally {
      setIsSaving(false);
    }
  };

  return { run, isSaving, error };
};

/** Who is being asked to take an incident right now, and how long they have left. */
const useAsking = (incident) => {
  const offer = incident.pending_offers?.[0];
  // Counted from when this answer arrived, because clocks differ from the server's.
  const endsAt = useMemo(
    () => (offer ? Date.now() + offer.seconds_left * 1000 : null),
    [offer],
  );
  const seconds = useCountdown(endsAt);

  return offer && seconds > 0
    ? { name: offer.responder.name, seconds }
    : null;
};

/** More people are needed, for a new incident or as backup, and nobody could be found. */
const PeopleNeeded = ({ kind, incident, onChoose }) => {
  const place = useIncidentPlace(incident);
  const asking = useAsking(incident);
  const { run, isSaving, error } = useIncidentChange();
  const { support } = incident;
  const noun = incident.type === "Emergency SOS" ? "SOS" : "incident";

  const label =
    kind === "backup"
      ? `Team needs ${support?.needed ?? 1} more`
      : `Waiting ${describeMinutes(minutesSince(incident.reported_at))}`;
  const title =
    kind === "backup"
      ? "Nobody else is free to help"
      : `No responder can take this ${noun}`;

  return (
    <Row
      label={label}
      title={asking ? `Asking ${asking.name}` : title}
      actions={
        !asking && (
          <>
            <button type="button" onClick={onChoose} className={mainButton}>
              Find someone
            </button>
            {kind === "backup" && (
              <button
                type="button"
                disabled={isSaving}
                onClick={() => run(() => cancelSupport(incident.id))}
                className={otherButton}
              >
                Not needed any more
              </button>
            )}
          </>
        )
      }
    >
      {place}.{" "}
      {asking ? `${asking.seconds} s left to accept.` : whyNobody(incident)}
      {kind === "backup" && support?.note && (
        <span className="block">{support.note}</span>
      )}
      {error && (
        <span role="alert" className="block">
          {error}
        </span>
      )}
    </Row>
  );
};

/** The patient says they are safe, and nobody is on it who could check on them. */
const SafePatient = ({ incident, onChoose }) => {
  const place = useIncidentPlace(incident);
  const asking = useAsking(incident);
  const { run, isSaving, error } = useIncidentChange();
  const [isConfirming, setIsConfirming] = useState(false);
  const { patient, safe_report: report } = incident;

  const close = () => {
    if (!isConfirming) {
      setIsConfirming(true);
      return;
    }
    setIsConfirming(false);
    run(async () => {
      const response = await updateIncidentStatus(
        incident.id,
        closingChange(report),
      );
      return response.data;
    });
  };

  return (
    <Row
      label={`Sent an SOS ${describeMinutes(minutesSince(incident.reported_at))} ago`}
      title={describeSafeReport(report, patient?.name)}
      actions={
        <>
          {patient?.phone && (
            <a href={`tel:${patient.phone}`} className={mainButton}>
              <Phone className="h-[18px] w-[18px]" aria-hidden="true" />
              Call {patient.name.split(" ")[0]}
            </a>
          )}
          {!asking && (
            <button type="button" onClick={onChoose} className={otherButton}>
              Find someone
            </button>
          )}
          <button
            type="button"
            disabled={isSaving}
            onClick={close}
            className={otherButton}
          >
            {isConfirming ? "Tap again to close it" : "I checked, close it"}
          </button>
        </>
      }
    >
      {report.note && <span className="block">“{report.note}”</span>}
      {place}.{" "}
      {asking
        ? `Asking ${asking.name}, ${asking.seconds} s left.`
        : "Nobody is on the way yet."}
      {error && (
        <span role="alert" className="block">
          {error}
        </span>
      )}
    </Row>
  );
};

/** A responder nobody has heard from. They stay on the incident: losing signal is normal. */
const SilentResponder = ({ incident, assignment }) => {
  const place = useIncidentPlace(incident);
  const { run, isSaving, error } = useIncidentChange();
  const { name, phone } = assignment.responder;

  return (
    <Row
      label={`No contact for ${describeMinutes(minutesSince(assignment.last_contact_at ?? assignment.assigned_at))}`}
      title={`${name} has gone silent`}
      actions={
        <>
          {phone && (
            <a href={`tel:${phone}`} className={mainButton}>
              <Phone className="h-[18px] w-[18px]" aria-hidden="true" />
              Call {name.split(" ")[0]}
            </a>
          )}
          <button
            type="button"
            disabled={isSaving}
            onClick={() => run(() => markReached(incident.id, assignment.id))}
            className={otherButton}
          >
            I reached them
          </button>
          {!incident.support && (
            <button
              type="button"
              disabled={isSaving}
              onClick={() =>
                run(() =>
                  requestSupport(incident.id, 1, `${name} can't be reached`),
                )
              }
              className={otherButton}
            >
              Send someone else too
            </button>
          )}
        </>
      }
    >
      {STAGE_LABELS[getStage(assignment)]}, {place}.
      {error && (
        <span role="alert" className="block">
          {error}
        </span>
      )}
    </Row>
  );
};

/** On every admin page while dispatch needs a person: see useDispatchAlerts. */
export const DispatchAlert = ({ alerts }) => {
  const { mergeIncident } = useIncidents();
  const [choosingId, setChoosingId] = useState(null);
  const [, redraw] = useState(0);
  const choosing = alerts.find(
    ({ kind, incident }) => kind !== "silent" && incident.id === choosingId,
  )?.incident;

  // Keeps "Waiting 4 minutes" true.
  useEffect(() => {
    const timer = setInterval(() => redraw((count) => count + 1), 30 * 1000);
    return () => clearInterval(timer);
  }, []);

  return (
    <>
      <section
        aria-label="Needs your attention"
        className="divide-y divide-[hsl(139_50%_15%/0.2)] rounded-3xl bg-[hsl(50_100%_70%)] p-5 text-left text-[hsl(139_50%_15%)]"
      >
        {alerts.map(({ key, kind, incident, assignment }) => {
          const onChoose = () => setChoosingId(incident.id);

          if (kind === "silent") {
            return (
              <SilentResponder
                key={key}
                incident={incident}
                assignment={assignment}
              />
            );
          }
          if (kind === "safe") {
            return (
              <SafePatient key={key} incident={incident} onChoose={onChoose} />
            );
          }
          return (
            <PeopleNeeded
              key={key}
              kind={kind}
              incident={incident}
              onChoose={onChoose}
            />
          );
        })}
      </section>
      {choosing && (
        <ResponderChooser
          incident={choosing}
          onClose={() => setChoosingId(null)}
          onAsked={(offer) => {
            mergeIncident({ id: choosing.id, pending_offers: [offer] });
            setChoosingId(null);
          }}
        />
      )}
    </>
  );
};
