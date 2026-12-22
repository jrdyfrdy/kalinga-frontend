import { useState } from "react";
import { Check, Minus, Plus, X } from "lucide-react";
import { useModal } from "../../../hooks/useModal";

const MOST = 10;
const REASONS = [
  "More patients",
  "Medical backup",
  "Heavy lifting",
  "Equipment",
];

const stepButton =
  "flex h-[52px] w-[52px] items-center justify-center rounded-xl border border-gray-400 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-40";

/** How many more people are needed. The reason is optional, so that asking never waits for typing. */
export default function SupportSheet({ onAsk, onClose }) {
  const ref = useModal();
  const [count, setCount] = useState(1);
  const [reasons, setReasons] = useState([]);
  const [details, setDetails] = useState("");
  const [isSending, setIsSending] = useState(false);
  const [error, setError] = useState(null);

  const toggle = (reason) =>
    setReasons((previous) =>
      previous.includes(reason)
        ? previous.filter((item) => item !== reason)
        : [...previous, reason],
    );

  const ask = async () => {
    setIsSending(true);
    setError(null);
    try {
      const note = [...reasons, details.trim()].filter(Boolean).join(", ");
      await onAsk(count, note || null);
      onClose();
    } catch (failure) {
      setError(
        failure?.response?.data?.message ??
          "That did not go through. Check your connection and try again.",
      );
      setIsSending(false);
    }
  };

  return (
    <dialog
      ref={ref}
      aria-labelledby="support-title"
      onClose={(event) => !event.currentTarget.open && onClose()}
      onClick={(event) => event.target === event.currentTarget && onClose()}
      className="mx-auto mb-0 mt-auto max-h-[92dvh] w-full max-w-[520px] overflow-y-auto rounded-t-3xl bg-white p-0 text-left text-gray-900 backdrop:bg-black/50 md:my-auto md:rounded-3xl"
    >
      <div className="px-5 pb-[max(16px,env(safe-area-inset-bottom))] pt-5">
        <div className="flex items-start justify-between gap-3">
          <h2
            id="support-title"
            data-autofocus
            tabIndex={-1}
            className="text-[20px] font-semibold outline-none"
          >
            How many more people?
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

        <div className="mt-3 flex items-center justify-center gap-6">
          <button
            type="button"
            aria-label="One fewer"
            disabled={count === 1}
            onClick={() => setCount(count - 1)}
            className={stepButton}
          >
            <Minus className="h-[22px] w-[22px]" aria-hidden="true" />
          </button>
          <span
            aria-live="polite"
            className="w-[56px] text-center text-[40px] font-semibold leading-none"
          >
            {count}
          </span>
          <button
            type="button"
            aria-label="One more"
            disabled={count === MOST}
            onClick={() => setCount(count + 1)}
            className={stepButton}
          >
            <Plus className="h-[22px] w-[22px]" aria-hidden="true" />
          </button>
        </div>

        <p className="mt-5 text-[16px]">What for? (optional)</p>
        <div className="mt-2 flex flex-wrap gap-2">
          {REASONS.map((reason) => {
            const isPicked = reasons.includes(reason);
            return (
              <button
                key={reason}
                type="button"
                aria-pressed={isPicked}
                onClick={() => toggle(reason)}
                className={`flex h-[44px] items-center gap-2 rounded-xl border-2 px-4 text-[16px] ${isPicked ? "border-primary font-medium" : "border-gray-300"}`}
              >
                {isPicked && (
                  <Check className="h-[18px] w-[18px]" aria-hidden="true" />
                )}
                {reason}
              </button>
            );
          })}
        </div>
        <label htmlFor="support-details" className="mt-4 block text-[16px]">
          Anything else they should know
        </label>
        <input
          id="support-details"
          type="text"
          maxLength={300}
          value={details}
          onChange={(event) => setDetails(event.target.value)}
          className="mt-1 h-[48px] w-full rounded-xl border border-gray-400 px-3 text-[16px] focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/40"
        />

        {error && (
          <p role="alert" className="mt-3 text-[16px]">
            {error}
          </p>
        )}
        <button
          type="button"
          onClick={ask}
          disabled={isSending}
          className="mt-5 h-[56px] w-full rounded-2xl bg-[hsl(139_50%_15%)] text-[18px] font-semibold text-[hsl(50_100%_70%)] focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-70"
        >
          {isSending
            ? "Asking…"
            : `Ask for ${count} more ${count === 1 ? "person" : "people"}`}
        </button>
        <p className="mt-2 text-center text-[15px] text-gray-600">
          The nearest free responders are asked right away.
        </p>
      </div>
    </dialog>
  );
}
