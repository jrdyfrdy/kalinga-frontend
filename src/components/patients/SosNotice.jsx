import { Loader2, Zap } from "lucide-react";

const STYLES = {
  loading: {
    title: "Sending your SOS...",
    box: "border-amber-200 bg-amber-50 text-amber-800",
  },
  waiting: {
    title: "SOS received, waiting for a responder",
    box: "border-amber-200 bg-amber-50 text-amber-800",
  },
  success: {
    title: "A responder is assigned to you",
    box: "border-green-200 bg-green-50 text-green-700",
  },
  error: {
    title: "Your SOS was not sent",
    box: "border-red-200 bg-red-50 text-red-700",
  },
};

/** Tells the patient what has really happened to their SOS. */
export default function SosNotice({ status, message, onRetry }) {
  const style = STYLES[status];
  if (!style) return null;

  return (
    <div
      role={status === "error" ? "alert" : "status"}
      className={`flex items-start gap-3 rounded-xl border p-3 text-sm text-left ${style.box}`}
    >
      {status === "loading" ? (
        <Loader2 size={18} className="mt-1 shrink-0 animate-spin" />
      ) : (
        <Zap size={18} className="mt-1 shrink-0" />
      )}
      <div>
        <p className="font-semibold mb-0.5">{style.title}</p>
        {message && <p className="leading-snug">{message}</p>}
        {(status === "waiting" || status === "error") && (
          <p className="mt-1 leading-snug">
            {status === "waiting"
              ? "Staff can see your request, but nobody is on the way yet. If you are in danger, "
              : "Please "}
            <a href="tel:911" className="font-bold underline">
              call 911 now
            </a>
            .
          </p>
        )}
        {status === "error" && onRetry && (
          <button
            type="button"
            onClick={onRetry}
            className="mt-2 rounded-md bg-red-600 px-3 py-1.5 font-semibold text-white hover:bg-red-700"
          >
            Send again
          </button>
        )}
      </div>
    </div>
  );
}
