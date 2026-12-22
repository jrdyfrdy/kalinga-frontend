import { useEffect, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import { ROUTES } from "@/config/routes";
import { useAuth } from "@/context/AuthContext";
import { useDispatch } from "@/context/DispatchContext";
import { useIncidents } from "@/context/IncidentContext";
import { useCountdown } from "@/hooks/useCountdown";
import { useIncidentPlace } from "@/hooks/useIncidentPlace";
import { useModal } from "@/hooks/useModal";
import { playAlertSound } from "@/lib/alertSound";
import {
  getActiveAssignment,
  getResponderTeam,
  getStage,
  STAGE_LABELS,
} from "@/lib/incidentRules";
import { describeSafeReport } from "@/lib/safeReport";

const SECONDS_TO_ANSWER = 60;
const RING_LENGTH = 2 * Math.PI * 60;
const SOUND_INTERVAL_MS = 4000;

const TIME_RAN_OUT = {
  title: "Time ran out",
  detail: "We are asking another responder. You are still on duty.",
};

const mainButton =
  "h-[56px] w-full rounded-2xl bg-[hsl(50_100%_70%)] text-[18px] font-semibold text-[hsl(139_50%_15%)] focus-visible:outline-3 focus-visible:outline-offset-3 focus-visible:outline-white disabled:opacity-70";

const FullScreen = ({ labelledBy, children }) => {
  const ref = useModal();

  return (
    <dialog
      ref={ref}
      aria-labelledby={labelledBy}
      // Escape or the back gesture must not hide this. Browsers may close it without asking first.
      onCancel={(event) => event.preventDefault()}
      onClose={({ currentTarget: dialog }) => {
        if (dialog.isConnected && !dialog.open) dialog.showModal();
      }}
      className="m-0 h-dvh max-h-none w-screen max-w-none overflow-y-auto bg-[hsl(139_50%_15%)] text-center text-white"
    >
      <div className="mx-auto flex min-h-full max-w-[420px] flex-col px-6 pb-[max(20px,env(safe-area-inset-bottom))] pt-8">
        {children}
      </div>
    </dialog>
  );
};

const CountdownRing = ({ seconds }) => (
  <svg
    viewBox="0 0 138 138"
    className="mx-auto my-6 w-[190px]"
    role="img"
    aria-label={`${seconds} seconds left to answer`}
  >
    <circle
      cx="69"
      cy="69"
      r="60"
      fill="none"
      stroke="hsl(139 33% 27%)"
      strokeWidth="8"
    />
    <circle
      cx="69"
      cy="69"
      r="60"
      fill="none"
      stroke="hsl(50 100% 70%)"
      strokeWidth="8"
      strokeLinecap="round"
      strokeDasharray={RING_LENGTH}
      strokeDashoffset={
        RING_LENGTH * (1 - Math.min(1, seconds / SECONDS_TO_ANSWER))
      }
      transform="rotate(-90 69 69)"
      className="transition-[stroke-dashoffset] duration-300 ease-linear motion-reduce:transition-none"
    />
    <text
      x="69"
      y="72"
      textAnchor="middle"
      fill="white"
      fontSize="38"
      fontWeight="600"
    >
      {seconds}
    </text>
    <path
      d="M36 92h18l5-9 7 18 6-13 4 4h26"
      fill="none"
      stroke="hsl(50 100% 70%)"
      strokeWidth="2.5"
      strokeLinejoin="round"
    />
  </svg>
);

const reasonAsked = (offer) => {
  if (offer.chosen_by_admin) return "An admin is asking you";
  if (offer.incident.support) return "Backup is needed";
  if (offer.distance_km != null) return "You are the nearest free responder";
  return "Someone needs help";
};

/** Who is there already. Only for backup, where the patient is not alone. */
const describeTeam = (incident) => {
  const team = incident.support ? getResponderTeam(incident) : [];
  if (team.length === 0) return null;
  const [first] = team;
  return team.length === 1
    ? `${first.responder.name}: ${STAGE_LABELS[getStage(first)].toLowerCase()}`
    : `${team.length} responders are on it already`;
};

const describeTrip = (offer) =>
  [
    offer.distance_km != null && `${offer.distance_km.toFixed(1)} km away`,
    offer.incident.reported_at_human &&
      `sent ${offer.incident.reported_at_human}`,
  ]
    .filter(Boolean)
    .join(" · ");

const Request = ({ offer, onAccept, onDecline }) => {
  const seconds = useCountdown(offer.endsAt);
  const [isAccepting, setIsAccepting] = useState(false);
  const [error, setError] = useState(null);
  const { incident } = offer;
  const place = useIncidentPlace(incident);
  const hasPosition = incident.lat != null && incident.lng != null;

  useEffect(() => {
    const alert = () => {
      playAlertSound();
      navigator.vibrate?.([300, 150, 300]);
    };

    alert();
    const timer = setInterval(alert, SOUND_INTERVAL_MS);
    return () => {
      clearInterval(timer);
      navigator.vibrate?.(0);
    };
  }, []);

  const accept = async () => {
    setIsAccepting(true);
    setError(null);
    try {
      await onAccept();
    } catch {
      setError("That did not go through. Check your connection and try again.");
      setIsAccepting(false);
    }
  };

  return (
    <FullScreen labelledBy="offer-title">
      <p className="text-[18px] text-[hsl(50_100%_70%)]">
        {reasonAsked(offer)}
      </p>
      <CountdownRing seconds={seconds} />
      <h1
        id="offer-title"
        data-autofocus
        tabIndex={-1}
        className="text-[26px] font-semibold leading-tight outline-none"
      >
        {incident.type}
      </h1>
      <p className="mt-2 text-[18px] leading-snug">{place}</p>
      <p className="mt-2 text-[16px] text-[hsl(139_20%_82%)]">
        {describeTrip(offer)}
      </p>
      {incident.support && (
        <div className="mt-4 rounded-2xl bg-[hsl(139_33%_22%)] p-4 text-[16px] leading-snug">
          {incident.support.note && (
            <p className="font-semibold">{incident.support.note}</p>
          )}
          <p>{describeTeam(incident)}</p>
        </div>
      )}
      {incident.safe_report && (
        <div className="mt-4 rounded-2xl bg-[hsl(139_33%_22%)] p-4 text-[16px] leading-snug">
          <p className="font-semibold">
            {describeSafeReport(incident.safe_report)}
          </p>
          {incident.safe_report.note && <p>“{incident.safe_report.note}”</p>}
          <p>Someone still needs to check on them.</p>
        </div>
      )}
      {!hasPosition && (
        <p className="mt-2 text-[16px] text-[hsl(139_20%_82%)]">
          You can message the patient once you accept.
        </p>
      )}

      <div className="mt-auto pt-6">
        {error && (
          <p role="alert" className="mb-3 text-[16px]">
            {error}
          </p>
        )}
        <button
          type="button"
          onClick={accept}
          disabled={isAccepting}
          className={mainButton}
        >
          {isAccepting ? "Accepting…" : "Accept and go"}
        </button>
        <button
          type="button"
          onClick={onDecline}
          disabled={isAccepting}
          className="mt-2 h-[48px] w-full rounded-2xl text-[16px] focus-visible:outline-3 focus-visible:outline-white disabled:opacity-70"
        >
          I can&apos;t take this
        </button>
      </div>
    </FullScreen>
  );
};

const Ended = ({ title, detail, onClose }) => (
  <FullScreen labelledBy="offer-title">
    <div className="my-auto">
      <h1
        id="offer-title"
        data-autofocus
        tabIndex={-1}
        className="text-[26px] font-semibold leading-tight outline-none"
      >
        {title}
      </h1>
      <p className="mt-3 text-[18px] leading-snug text-[hsl(139_20%_88%)]">
        {detail}
      </p>
    </div>
    <button type="button" onClick={onClose} className={mainButton}>
      OK
    </button>
  </FullScreen>
);

/**
 * Fills the screen, on whatever page the responder is, while they are being asked to take an
 * incident. When the request ends without their answer, it says why instead of just vanishing.
 */
export const OfferScreen = () => {
  const { user } = useAuth();
  const { incidents } = useIncidents();
  const { offer, accept, decline } = useDispatch();
  const navigate = useNavigate();
  const [ended, setEnded] = useState(null);
  const lastOfferRef = useRef(null);
  const answeredIdRef = useRef(null);

  useEffect(() => {
    if (offer) {
      lastOfferRef.current = offer;
      setEnded(null);
      return;
    }

    const last = lastOfferRef.current;
    lastOfferRef.current = null;
    if (!user) {
      setEnded(null);
      return;
    }
    if (!last || last.id === answeredIdRef.current) return;

    // Accepted in another tab.
    const incident = incidents.find((item) => item.id === last.incident.id);
    if (getActiveAssignment(incident, user.id)) return;

    setEnded(
      Date.now() >= last.endsAt
        ? TIME_RAN_OUT
        : {
            title: "You're no longer needed",
            detail: "This request has ended. You are still on duty.",
          },
    );
  }, [offer, user, incidents]);

  const handleAccept = async () => {
    answeredIdRef.current = offer.id;
    try {
      const incident = await accept();
      navigate(
        ROUTES.RESPONDER.RESPONSE_MODE.replace(":incidentId", incident.id),
      );
    } catch (error) {
      if (!error?.response) {
        answeredIdRef.current = null;
        if (Date.now() < offer.endsAt) throw error;
        setEnded(TIME_RAN_OUT);
        return;
      }
      setEnded({
        title: "You can't take this one",
        detail:
          error.response.data?.message ?? "This request has already ended.",
      });
    }
  };

  const handleDecline = () => {
    answeredIdRef.current = offer.id;
    decline();
  };

  if (offer) {
    return (
      <Request
        key={offer.id}
        offer={offer}
        onAccept={handleAccept}
        onDecline={handleDecline}
      />
    );
  }

  return ended && <Ended {...ended} onClose={() => setEnded(null)} />;
};
