import { useEffect, useState } from "react";
import { ChevronDown, Loader2 } from "lucide-react";
import {
  canChangeStatus,
  getNextStage,
  STAGE_LABELS,
} from "../../../lib/incidentRules";

const ACTIONS = {
  acknowledged: "Back to accepted",
  en_route: "I'm on my way",
  on_scene: "I've arrived",
  transporting: "Leave for the hospital",
  resolved: "Mark as resolved",
  cancelled: "Cancel this incident",
};

const ENDINGS = ["resolved", "cancelled"];

const rowButton =
  "flex min-h-[48px] w-full items-center px-4 text-left text-[16px] text-gray-900 focus-visible:outline-3 focus-visible:-outline-offset-3 focus-visible:outline-primary disabled:opacity-60";

/**
 * Where this responder is, and the one step that comes next. The rest is folded away.
 * Steps move only this person. Endings take a second tap: they replace the button that was just pressed.
 */
export default function MyProgress({
  stage,
  teammates,
  isSaving,
  error,
  onMove,
  onFinish,
}) {
  const [isOpen, setIsOpen] = useState(false);
  const [confirming, setConfirming] = useState(null);
  const hasTeam = teammates.length > 0;
  const next = getNextStage(stage);
  // With colleagues still working, handing over the patient ends only this person's part.
  const finishesPart = next === "resolved" && hasTeam;

  useEffect(() => {
    setConfirming(null);
    setIsOpen(false);
  }, [stage]);

  const choose = (status) => {
    if (ENDINGS.includes(status) && confirming !== status) {
      setConfirming(status);
      return;
    }
    setConfirming(null);
    onMove(status);
  };

  const finish = () => {
    if (confirming !== "finish") {
      setConfirming("finish");
      return;
    }
    setConfirming(null);
    onFinish();
  };

  const label = (status) => {
    if (confirming !== status) return ACTIONS[status];
    const verb = status === "resolved" ? "resolve" : "cancel";
    return `Tap again to ${verb} it${hasTeam ? " for everyone" : ""}`;
  };

  const finishLabel =
    confirming === "finish" ? "Tap again to finish" : "Finish my part";

  const others = [
    "acknowledged",
    "en_route",
    "on_scene",
    "transporting",
    ...ENDINGS,
  ].filter(
    (status) =>
      canChangeStatus(stage, status) && (status !== next || finishesPart),
  );

  return (
    <div>
      <p className="text-[14px] text-gray-600">You are</p>
      <p className="text-[24px] font-semibold leading-tight text-gray-900">
        {STAGE_LABELS[stage]}
      </p>

      <button
        type="button"
        onClick={() => (finishesPart ? finish() : choose(next))}
        disabled={isSaving}
        className="mt-3 flex min-h-[56px] w-full items-center justify-center gap-2 rounded-2xl bg-[hsl(139_50%_15%)] px-4 text-[18px] font-semibold text-[hsl(50_100%_70%)] focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-70"
      >
        {isSaving && (
          <Loader2 className="h-[20px] w-[20px] animate-spin" aria-hidden="true" />
        )}
        {finishesPart ? finishLabel : label(next)}
      </button>
      {finishesPart && (
        <p className="mt-2 text-center text-[15px] text-gray-600">
          {teammates.length === 1
            ? `${teammates[0].responder.name} carries on.`
            : "The rest of the team carries on."}
        </p>
      )}

      {error && (
        <p role="alert" className="mt-3 text-[16px] text-gray-900">
          {error}
        </p>
      )}

      <div className="mt-3 rounded-2xl border border-gray-300">
        <button
          type="button"
          aria-expanded={isOpen}
          onClick={() => setIsOpen((previous) => !previous)}
          className={`${rowButton} justify-between rounded-2xl`}
        >
          Other steps
          <ChevronDown
            className={`h-[20px] w-[20px] transition-transform motion-reduce:transition-none ${isOpen ? "rotate-180" : ""}`}
            aria-hidden="true"
          />
        </button>
        {isOpen &&
          others.map((status) => (
            <button
              key={status}
              type="button"
              onClick={() => choose(status)}
              disabled={isSaving}
              className={`${rowButton} border-t border-gray-200 ${confirming === status ? "font-semibold" : ""}`}
            >
              {label(status)}
            </button>
          ))}
      </div>
    </div>
  );
}
