import { useEffect, useState } from "react";

const secondsUntil = (endsAt) =>
  endsAt ? Math.max(0, Math.ceil((endsAt - Date.now()) / 1000)) : 0;

/** Whole seconds left until a time in milliseconds. Stays at 0 once it has passed. */
export const useCountdown = (endsAt) => {
  const [seconds, setSeconds] = useState(() => secondsUntil(endsAt));

  useEffect(() => {
    setSeconds(secondsUntil(endsAt));
    if (!endsAt) return undefined;

    const timer = setInterval(() => setSeconds(secondsUntil(endsAt)), 250);
    return () => clearInterval(timer);
  }, [endsAt]);

  return seconds;
};
