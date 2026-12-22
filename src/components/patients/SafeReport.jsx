import { useState } from "react";
import { Check, X } from "lucide-react";
import { useModal } from "../../hooks/useModal";
import { reportSafe, stillNeedHelp } from "../../services/sosService";

// Once a responder is with the patient, they can simply tell them.
const STAGES = ["reported", "acknowledged", "en_route"];

const CHOICES = [
  {
    kind: "safe",
    title: "I'm safe now",
    detail: "I don't need help any more.",
    told: "You told us you're safe",
  },
  {
    kind: "false_alarm",
    title: "It was a false alarm",
    detail: "I sent the SOS by mistake.",
    told: "You told us it was a false alarm",
  },
];

const mainButton =
  "min-h-[56px] w-full rounded-2xl bg-[hsl(139_50%_15%)] px-4 text-[18px] font-semibold text-[hsl(50_100%_70%)] focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-70";

const explain = (error) =>
  error?.response?.data?.message ??
  "That did not go through. Check your connection and try again.";

const Sheet = ({ incidentId, onSent, onClose }) => {
  const ref = useModal();
  const [kind, setKind] = useState(null);
  const [note, setNote] = useState("");
  const [isSending, setIsSending] = useState(false);
  const [error, setError] = useState(null);

  const send = async () => {
    if (!kind) {
      setError("Choose one of the two first.");
      return;
    }
    setIsSending(true);
    setError(null);
    try {
      await reportSafe(incidentId, kind, note.trim() || null);
      await onSent();
      onClose();
    } catch (failure) {
      setError(explain(failure));
      setIsSending(false);
    }
  };

  return (
    <dialog
      ref={ref}
      aria-labelledby="safe-title"
      onClose={(event) => !event.currentTarget.open && onClose()}
      onClick={(event) => event.target === event.currentTarget && onClose()}
      className="mx-auto mb-0 mt-auto max-h-[92dvh] w-full max-w-[520px] overflow-y-auto rounded-t-3xl bg-white p-0 text-left text-gray-900 backdrop:bg-black/50 md:my-auto md:rounded-3xl"
    >
      <div className="px-5 pb-[max(16px,env(safe-area-inset-bottom))] pt-5">
        <div className="flex items-start justify-between gap-3">
          <h2
            id="safe-title"
            data-autofocus
            tabIndex={-1}
            className="text-[22px] font-semibold outline-none"
          >
            Are you safe?
          </h2>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="-mr-2 -mt-2 flex h-[44px] w-[44px] items-center justify-center rounded-full"
          >
            <X className="h-[22px] w-[22px]" aria-hidden="true" />
          </button>
        </div>

        <div role="group" aria-labelledby="safe-title" className="mt-3 space-y-2">
          {CHOICES.map((choice) => {
            const isPicked = choice.kind === kind;
            return (
              <button
                key={choice.kind}
                type="button"
                aria-pressed={isPicked}
                onClick={() => {
                  setKind(choice.kind);
                  setError(null);
                }}
                className={`flex w-full items-center justify-between gap-3 rounded-2xl border-2 p-4 text-left focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary ${isPicked ? "border-primary" : "border-gray-300"}`}
              >
                <span>
                  <span className="block text-[18px] font-semibold">
                    {choice.title}
                  </span>
                  <span className="block text-[16px] text-gray-600">
                    {choice.detail}
                  </span>
                </span>
                {isPicked && (
                  <Check className="h-[22px] w-[22px] shrink-0" aria-hidden="true" />
                )}
              </button>
            );
          })}
        </div>

        <label htmlFor="safe-note" className="mt-4 block text-[16px]">
          Anything we should know? (optional)
        </label>
        <input
          id="safe-note"
          type="text"
          maxLength={400}
          value={note}
          onChange={(event) => setNote(event.target.value)}
          className="mt-1 h-[48px] w-full rounded-xl border border-gray-400 px-3 text-[16px] focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/40"
        />

        {error && (
          <p role="alert" className="mt-3 text-[16px]">
            {error}
          </p>
        )}
        <button
          type="button"
          onClick={send}
          disabled={isSending}
          className={`mt-4 ${mainButton}`}
        >
          {isSending ? "Sending…" : "Tell the response team"}
        </button>
        <p className="mt-2 text-center text-[15px] text-gray-600">
          This doesn&apos;t cancel your SOS. Someone may still call or come to
          check on you.
        </p>
      </div>
    </dialog>
  );
};

const Reported = ({ incidentId, report, onChanged }) => {
  const [isSending, setIsSending] = useState(false);
  const [error, setError] = useState(null);

  const takeBack = async () => {
    setIsSending(true);
    setError(null);
    try {
      await stillNeedHelp(incidentId);
      await onChanged();
    } catch (failure) {
      setError(explain(failure));
      setIsSending(false);
    }
  };

  return (
    <section
      role="status"
      className="rounded-2xl border border-gray-300 bg-white p-4 text-left text-gray-900"
    >
      <p className="text-[18px] font-semibold">
        {CHOICES.find(({ kind }) => kind === report.kind)?.told}
      </p>
      <p className="mt-1 text-[16px] text-gray-600">
        Keep your phone near. Someone may still call or come to check on you.
      </p>
      {error && (
        <p role="alert" className="mt-2 text-[16px]">
          {error}
        </p>
      )}
      <button
        type="button"
        onClick={takeBack}
        disabled={isSending}
        className={`mt-3 ${mainButton}`}
      >
        {isSending ? "Sending…" : "I still need help"}
      </button>
    </section>
  );
};

/**
 * Lets a patient say they are safe, and take it back with one tap.
 *
 * @param {string} stage the incident's status
 * @param {Object|null} report what they have said so far
 * @param {Function} onChanged reloads the patient's SOS, and resolves once it is up to date
 */
export default function SafeReport({ incidentId, stage, report, onChanged }) {
  const [isOpen, setIsOpen] = useState(false);

  if (!incidentId) return null;
  if (report) {
    return (
      <Reported incidentId={incidentId} report={report} onChanged={onChanged} />
    );
  }
  if (!STAGES.includes(stage)) return null;

  return (
    <>
      <button
        type="button"
        onClick={() => setIsOpen(true)}
        className="h-[48px] w-full rounded-xl border border-gray-400 bg-white text-[16px] font-semibold text-gray-900 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary"
      >
        I&apos;m safe, or it was a false alarm
      </button>
      {isOpen && (
        <Sheet
          incidentId={incidentId}
          onSent={onChanged}
          onClose={() => setIsOpen(false)}
        />
      )}
    </>
  );
}
