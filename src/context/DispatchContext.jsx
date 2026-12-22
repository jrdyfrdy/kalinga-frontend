/* eslint-disable react-refresh/only-export-components */
import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
} from "react";
import { useAuth } from "./AuthContext";
import { useIncidents } from "./IncidentContext";
import { useRealtime } from "./RealtimeContext";
import { useSafeReportAlert } from "../hooks/useSafeReportAlert";
import { getEchoInstance } from "../services/echo";
import { acceptOffer, checkIn, declineOffer } from "../services/dispatch";

const CHECK_IN_INTERVAL_MS = 30 * 1000;

const DispatchContext = createContext(null);

export const useDispatch = () => {
  const context = useContext(DispatchContext);
  if (!context) {
    throw new Error("useDispatch must be used within a DispatchProvider");
  }
  return context;
};

/**
 * Checks in while the app is open, shares an on-duty responder's location, and holds the incident
 * they are being asked to take.
 *
 * Offers arrive over the live connection, and also with every check-in in case that is down.
 */
export const DispatchProvider = ({ children }) => {
  const { isAuthenticated, user } = useAuth();
  const { ensureConnected } = useRealtime();
  const { incidents, mergeIncident } = useIncidents();
  const isResponder = isAuthenticated && user?.role === "responder";

  useSafeReportAlert(incidents, isResponder ? user.id : null);

  const [offer, setOffer] = useState(null);
  const [sharesLocation, setSharesLocation] = useState(false);
  const positionRef = useRef(null);
  // Goes up with every newer piece of news, so that a slow check-in cannot overwrite it.
  const newsRef = useRef(0);

  const receive = useCallback((next) => {
    newsRef.current += 1;
    // Counted from now, because phones' clocks differ from the server's.
    setOffer(next && { ...next, endsAt: Date.now() + next.seconds_left * 1000 });
  }, []);

  const sendCheckIn = useCallback(async () => {
    const news = newsRef.current;
    try {
      const result = await checkIn(positionRef.current);
      setSharesLocation(Boolean(result.share_location));
      if (news === newsRef.current) {
        receive(result.offer ?? null);
      }
    } catch (error) {
      console.warn("Check-in failed", error);
    }
  }, [receive]);

  useEffect(() => {
    if (!isAuthenticated) {
      receive(null);
      setSharesLocation(false);
      return undefined;
    }

    sendCheckIn();
    const timer = setInterval(sendCheckIn, CHECK_IN_INTERVAL_MS);
    return () => clearInterval(timer);
  }, [isAuthenticated, user?.id, receive, sendCheckIn]);

  // The server says whether this person is on duty. Nobody else's location is read.
  useEffect(() => {
    positionRef.current = null;
    if (!isResponder || !sharesLocation || !navigator.geolocation) {
      return undefined;
    }

    const watchId = navigator.geolocation.watchPosition(
      ({ coords }) => {
        const isFirst = !positionRef.current;
        positionRef.current = {
          latitude: coords.latitude,
          longitude: coords.longitude,
        };
        if (isFirst) sendCheckIn();
      },
      (error) => console.warn("Geolocation error:", error.message),
      { enableHighAccuracy: true, maximumAge: 30000, timeout: 10000 },
    );

    return () => navigator.geolocation.clearWatch(watchId);
  }, [isResponder, sharesLocation, sendCheckIn]);

  useEffect(() => {
    if (!isResponder) return undefined;

    const channel = `responder.${user.id}.offers`;
    let isMounted = true;

    ensureConnected().then((result) => {
      if (!isMounted || !result?.ok) return;
      getEchoInstance?.()
        ?.private(channel)
        .listen(".OfferChanged", (payload) => receive(payload.offer));
    });

    return () => {
      isMounted = false;
      getEchoInstance?.()?.leave(channel);
    };
  }, [isResponder, user?.id, ensureConnected, receive]);

  // Time is up: checking in is what makes the server ask the next responder.
  useEffect(() => {
    if (!offer) return undefined;

    const timer = setTimeout(() => {
      receive(null);
      sendCheckIn();
    }, Math.max(0, offer.endsAt - Date.now()) + 500);
    return () => clearTimeout(timer);
  }, [offer, receive, sendCheckIn]);

  /** Resolves with the incident. Rejects with the server's reason when somebody else has it. */
  const accept = useCallback(async () => {
    try {
      const incident = await acceptOffer(offer.id);
      receive(null);
      mergeIncident(incident);
      return incident;
    } catch (error) {
      // A refusal is final. After a lost connection they can try again.
      if (error?.response) receive(null);
      throw error;
    }
  }, [offer, mergeIncident, receive]);

  const decline = useCallback(async () => {
    receive(null);
    // If this is lost, the offer runs out by itself.
    await declineOffer(offer.id).catch((error) =>
      console.warn("Unable to decline the offer", error),
    );
  }, [offer, receive]);

  const value = useMemo(
    () => ({ offer, accept, decline, sharesLocation }),
    [offer, accept, decline, sharesLocation],
  );

  return (
    <DispatchContext.Provider value={value}>
      {children}
    </DispatchContext.Provider>
  );
};
