import { useCallback, useEffect, useState } from "react";
import { Check, Phone, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { useIncidentPlace } from "@/hooks/useIncidentPlace";
import { useModal } from "@/hooks/useModal";
import { askResponder, fetchResponderChoices } from "@/services/dispatch";

const REFRESH_INTERVAL_MS = 10 * 1000;

const STATES = {
  free: "Free",
  asked: "Being asked now",
  asked_elsewhere: "Being asked about another incident",
  on_incident: "On another incident",
  on_delivery: "On a supply delivery",
  away: "Off duty or app closed",
};

const ANSWERS = {
  declined: "said no to this one",
  no_answer: "did not answer",
  left: "left this incident",
};

const describe = ({ state, answer, distance_km: distance }) =>
  [
    STATES[state],
    state === "free" &&
      (distance == null ? "location unknown" : `${distance.toFixed(1)} km away`),
    ANSWERS[answer],
  ]
    .filter(Boolean)
    .join(" · ");

const CallLink = ({ phone, name }) => (
  <a
    href={`tel:${phone}`}
    aria-label={`Call ${name}`}
    className="flex h-[48px] shrink-0 items-center gap-2 rounded-xl border border-foreground/50 px-4 text-[16px] font-medium"
  >
    <Phone className="h-[18px] w-[18px]" aria-hidden="true" />
    Call
  </a>
);

/** Where an admin picks who to ask. Those who can't be asked can still be phoned. */
export const ResponderChooser = ({ incident, onClose, onAsked }) => {
  const ref = useModal();
  const place = useIncidentPlace(incident);
  const [choices, setChoices] = useState(null);
  const [pickedId, setPickedId] = useState(null);
  const [isAsking, setIsAsking] = useState(false);
  const [error, setError] = useState(null);

  const load = useCallback(async () => {
    try {
      setChoices(await fetchResponderChoices(incident.id));
      setError((previous) => (previous?.isLoading ? null : previous));
    } catch {
      setError({
        isLoading: true,
        text: "The list of responders did not load. Trying again.",
      });
    }
  }, [incident.id]);

  useEffect(() => {
    load();
    const timer = setInterval(load, REFRESH_INTERVAL_MS);
    return () => clearInterval(timer);
  }, [load]);

  const responders = choices?.responders ?? [];
  const free = responders.filter(({ state }) => state === "free");
  const others = responders.filter(({ state }) => state !== "free");
  const picked = free.find(({ id }) => id === pickedId) ?? free[0];
  const patient = choices?.patient;

  const ask = async () => {
    setIsAsking(true);
    setError(null);
    try {
      onAsked(await askResponder(incident.id, picked.id));
    } catch (failure) {
      setError({
        text:
          failure?.response?.data?.message ??
          "That did not go through. Check your connection and try again.",
      });
      setIsAsking(false);
      load();
    }
  };

  return (
    <dialog
      ref={ref}
      aria-labelledby="chooser-title"
      onClose={(event) => !event.currentTarget.open && onClose()}
      onClick={(event) => event.target === event.currentTarget && onClose()}
      className="mx-auto mb-0 mt-auto max-h-[88dvh] w-full max-w-[520px] overflow-hidden rounded-t-3xl bg-card p-0 text-left text-foreground backdrop:bg-black/50 md:my-auto md:rounded-3xl"
    >
      <div className="flex max-h-[88dvh] flex-col">
        <div className="flex items-start justify-between gap-3 px-5 pt-5">
          <div>
            <h2
              id="chooser-title"
              data-autofocus
              tabIndex={-1}
              className="text-[20px] font-semibold outline-none"
            >
              Who should go?
            </h2>
            <p className="text-[16px] text-foreground/75">{place}</p>
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="-mr-2 -mt-1 flex h-[44px] w-[44px] items-center justify-center rounded-full"
          >
            <X className="h-[22px] w-[22px]" aria-hidden="true" />
          </button>
        </div>

        <div className="min-h-0 flex-1 space-y-3 overflow-y-auto px-5 py-4">
          {incident.lat == null && patient?.phone && (
            <div className="flex items-center justify-between gap-3 rounded-2xl border border-border p-4">
              <p className="text-[16px]">
                Ask {patient.name} where they are.
              </p>
              <CallLink phone={patient.phone} name={patient.name} />
            </div>
          )}

          {!choices && !error && (
            <p className="text-[16px] text-foreground/75">
              Loading responders…
            </p>
          )}
          {choices && free.length === 0 && (
            <p className="text-[16px]">
              {others.length > 0
                ? "Nobody is free to ask right now. You can phone someone."
                : "There are no responders yet."}
            </p>
          )}

          {free.length > 0 && (
            <div role="radiogroup" aria-label="Free responders" className="space-y-3">
              {free.map((responder) => {
                const isPicked = responder.id === picked.id;
                return (
                  <label
                    key={responder.id}
                    className={cn(
                      "flex min-h-[64px] cursor-pointer items-center justify-between gap-3 rounded-2xl border-2 p-4 has-focus-visible:outline-3 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary",
                      isPicked ? "border-primary" : "border-border",
                    )}
                  >
                    <input
                      type="radio"
                      name="responder"
                      className="sr-only"
                      checked={isPicked}
                      onChange={() => setPickedId(responder.id)}
                    />
                    <span>
                      <span className="block text-[18px] font-medium">
                        {responder.name}
                      </span>
                      <span className="block text-[15px] text-foreground/75">
                        {describe(responder)}
                      </span>
                    </span>
                    {isPicked && (
                      <Check
                        className="h-[24px] w-[24px] shrink-0 text-primary"
                        aria-hidden="true"
                      />
                    )}
                  </label>
                );
              })}
            </div>
          )}

          {others.map((responder) => (
            <div
              key={responder.id}
              className="flex min-h-[64px] items-center justify-between gap-3 rounded-2xl bg-foreground/5 p-4"
            >
              <span>
                <span className="block text-[18px] font-medium">
                  {responder.name}
                </span>
                <span className="block text-[15px] text-foreground/75">
                  {describe(responder)}
                </span>
              </span>
              {responder.phone && (
                <CallLink phone={responder.phone} name={responder.name} />
              )}
            </div>
          ))}
        </div>

        <div className="border-t border-border px-5 pb-[max(16px,env(safe-area-inset-bottom))] pt-4">
          {error && (
            <p role="alert" className="mb-3 text-[16px]">
              {error.text}
            </p>
          )}
          {picked ? (
            <>
              <button
                type="button"
                onClick={ask}
                disabled={isAsking}
                className="h-[52px] w-full rounded-2xl bg-[hsl(139_50%_15%)] text-[18px] font-semibold text-[hsl(50_100%_70%)] focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-70 [.dark_&]:bg-[hsl(50_100%_70%)] [.dark_&]:text-[hsl(139_50%_15%)]"
              >
                {isAsking ? "Asking…" : `Ask ${picked.name}`}
              </button>
              <p className="mt-2 text-center text-[15px] text-foreground/75">
                {picked.name.split(" ")[0]} has 60 seconds to accept
              </p>
            </>
          ) : (
            <button
              type="button"
              onClick={onClose}
              className="h-[52px] w-full rounded-2xl border border-foreground/50 text-[18px] font-semibold"
            >
              Close
            </button>
          )}
        </div>
      </div>
    </dialog>
  );
};
