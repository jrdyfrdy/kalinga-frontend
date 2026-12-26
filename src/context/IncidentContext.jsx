import {
  createContext,
  useContext,
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
} from "react";
import {
  fetchResponderIncidents,
  getCachedIncidents,
  mergeIncidentToCache,
  recordIncidentSocketReceipt,
} from "../services/incidents";
import { useRealtime } from "./RealtimeContext";
import { getEchoInstance } from "../services/echo";
import { INCIDENT_STATUS_PRIORITIES } from "../constants/incidentStatus";
import { playAlertSound } from "../lib/alertSound";
import { getActiveAssignment } from "../lib/incidentRules";
import { useAuth } from "./AuthContext";

const IncidentContext = createContext(null);

export const useIncidents = () => {
  const context = useContext(IncidentContext);
  if (!context) {
    throw new Error("useIncidents must be used within an IncidentProvider");
  }
  return context;
};

// The live channel carries every incident, so the server only lets these roles join.
const LIVE_CHANNEL_ROLES = ["admin", "responder", "logistics"];

const INITIAL_REFRESH_INTERVAL_MS = 30 * 1000; // 30 seconds fallback refresh

const sortIncidents = (list) => {
  return [...list].sort((a, b) => {
    const priorityA = INCIDENT_STATUS_PRIORITIES[a.status] ?? 99;
    const priorityB = INCIDENT_STATUS_PRIORITIES[b.status] ?? 99;
    if (priorityA !== priorityB) {
      return priorityA - priorityB;
    }

    const createdA = a.reported_at ? new Date(a.reported_at).getTime() : 0;
    const createdB = b.reported_at ? new Date(b.reported_at).getTime() : 0;
    return createdB - createdA;
  });
};

const getAssignmentAlertKey = (incident, responderId) => {
  const assignment = getActiveAssignment(incident, responderId);
  if (!assignment || !incident?.id) {
    return null;
  }

  return [
    incident.id,
    assignment.id ?? responderId,
    assignment.assigned_at ?? assignment.updated_at ?? incident.updated_at ?? "unknown",
  ].join(":");
};

export const IncidentProvider = ({ children }) => {
  const { ensureConnected } = useRealtime();
  const { isAuthenticated, loading: authLoading, user } = useAuth();

  const [incidents, setIncidents] = useState([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState(null);
  const [lastFetchedAt, setLastFetchedAt] = useState(null);

  const subscriptionRef = useRef(null);
  const refreshTimerRef = useRef(null);
  const incidentsRef = useRef([]);
  const lastFetchedRef = useRef(null);
  const knownIncidentIdsRef = useRef(new Set());
  const assignmentAlertedRef = useRef(new Set());

  const playAssignmentAlertOnce = useCallback(
    (incident) => {
      const responderId = user?.id;
      if (!responderId) {
        return;
      }

      const alertKey = getAssignmentAlertKey(incident, responderId);
      if (!alertKey || assignmentAlertedRef.current.has(alertKey)) {
        return;
      }

      assignmentAlertedRef.current.add(alertKey);

      if (assignmentAlertedRef.current.size > 500) {
        const firstKey = assignmentAlertedRef.current.values().next().value;
        if (firstKey) {
          assignmentAlertedRef.current.delete(firstKey);
        }
      }

      playAlertSound();
    },
    [user?.id],
  );

  const mergeIncident = useCallback((incoming) => {
    if (!incoming) {
      return;
    }

    // Update cache as well as local state
    mergeIncidentToCache(incoming);

    setIncidents((prev) => {
      const next = [...prev];
      const index = next.findIndex((item) => item.id === incoming.id);
      if (index >= 0) {
        next[index] = { ...next[index], ...incoming };
      } else {
        next.unshift(incoming);
      }
      const sorted = sortIncidents(next);
      incidentsRef.current = sorted;
      return sorted;
    });
  }, []);

  const loadIncidents = useCallback(
    async ({ force = false, silent = false } = {}) => {
      if (authLoading || !isAuthenticated) {
        if (!authLoading) {
          setIncidents([]);
          incidentsRef.current = [];
        }
        setLoading(false);
        setRefreshing(false);
        return;
      }

      // Try to use cached data first for instant display
      if (!force && incidentsRef.current.length === 0) {
        const cached = getCachedIncidents();
        if (cached) {
          const normalized = sortIncidents(cached);
          incidentsRef.current = normalized;
          setIncidents(normalized);
        }
      }

      if (!force && lastFetchedRef.current) {
        const elapsed = Date.now() - new Date(lastFetchedRef.current).getTime();
        if (
          elapsed < INITIAL_REFRESH_INTERVAL_MS &&
          incidentsRef.current.length > 0
        ) {
          return;
        }
      }

      const shouldShowSpinner = !silent && incidentsRef.current.length === 0;
      if (shouldShowSpinner) {
        setLoading(true);
      } else {
        setRefreshing(true);
      }
      setError(null);

      try {
        const response = await fetchResponderIncidents({
          include_resolved: true,
        });
        const data = Array.isArray(response.data?.data)
          ? response.data.data
          : response.data;
        const normalized = sortIncidents(data ?? []);
        incidentsRef.current = normalized;
        setIncidents(normalized);
        const timestamp = new Date().toISOString();
        lastFetchedRef.current = timestamp;
        setLastFetchedAt(timestamp);
      } catch (err) {
        console.error("Failed to load incidents", err);
        setError(
          err?.response?.data?.message ||
            err?.message ||
            "Unable to load incidents right now.",
        );
      } finally {
        setLoading(false);
        setRefreshing(false);

        if (refreshTimerRef.current) {
          clearTimeout(refreshTimerRef.current);
        }
        refreshTimerRef.current = setTimeout(() => {
          loadIncidents({ silent: true });
        }, INITIAL_REFRESH_INTERVAL_MS);
      }
    },
    [authLoading, isAuthenticated],
  );

  useEffect(() => {
    if (authLoading || !isAuthenticated) {
      setLoading(false);
      if (refreshTimerRef.current) {
        clearTimeout(refreshTimerRef.current);
      }
      return;
    }

    loadIncidents({ force: true });
    return () => {
      if (refreshTimerRef.current) {
        clearTimeout(refreshTimerRef.current);
      }
    };
  }, [authLoading, isAuthenticated, loadIncidents]);

  useEffect(() => {
    let isMounted = true;

    if (
      authLoading ||
      !isAuthenticated ||
      !LIVE_CHANNEL_ROLES.includes(user?.role)
    ) {
      return;
    }

    const subscribe = async () => {
      try {
        const result = await ensureConnected();
        if (!result?.ok || !isMounted) return;

        const echo = getEchoInstance?.();
        if (!echo) return;

        try {
          echo.leave("incidents");
        } catch (leaveError) {
          console.warn(
            "Unable to leave incidents channel before subscribing",
            leaveError,
          );
        }

        subscriptionRef.current = echo
          .join("incidents")
          .listen(".IncidentUpdated", (payload) => {
            if (!payload?.incident) return;

            const incomingIncident = payload.incident;
            const existingIncident = incidentsRef.current.find(
              (incident) => incident.id === incomingIncident.id,
            );

            const wasAssignedToCurrentResponder = Boolean(
              getActiveAssignment(existingIncident, user?.id),
            );

            const isAssignedToCurrentResponder = Boolean(
              getActiveAssignment(incomingIncident, user?.id),
            );

            const isNewIncident = !knownIncidentIdsRef.current.has(
              incomingIncident.id,
            );

            // Track known incidents
            knownIncidentIdsRef.current.add(incomingIncident.id);

            mergeIncident(incomingIncident);

            if (!wasAssignedToCurrentResponder && isAssignedToCurrentResponder) {
              playAssignmentAlertOnce(incomingIncident);
            }

            const canRecordSocketTelemetry = [
              "admin",
              "responder",
              "logistics",
            ].includes(String(user?.role || "").toLowerCase());

            if (
              canRecordSocketTelemetry &&
              isNewIncident &&
              incomingIncident.status === "reported"
            ) {
              const incidentReportedAtMs = incomingIncident.reported_at
                ? Date.parse(incomingIncident.reported_at)
                : null;

              // Fire-and-forget telemetry write; do not block UX on analytics.
              recordIncidentSocketReceipt(incomingIncident.id, {
                event_name: "IncidentUpdated",
                client_received_at_ms: Date.now(),
                incident_reported_at_ms: Number.isFinite(incidentReportedAtMs)
                  ? incidentReportedAtMs
                  : undefined,
                metadata: {
                  channel: "incidents",
                  source: "IncidentContext",
                  status: incomingIncident.status,
                },
              }).catch((telemetryError) => {
                console.warn(
                  "Failed to record incident websocket telemetry",
                  telemetryError,
                );
              });
            }

            if (refreshTimerRef.current) {
              clearTimeout(refreshTimerRef.current);
            }
            refreshTimerRef.current = setTimeout(() => {
              loadIncidents({ silent: true });
            }, INITIAL_REFRESH_INTERVAL_MS);
          });
      } catch (error) {
        console.error("Failed to subscribe to incidents channel", error);
      }
    };

    subscribe();

    return () => {
      isMounted = false;
      if (subscriptionRef.current) {
        try {
          const echo = getEchoInstance?.();
          echo?.leave("incidents");
        } catch (cleanupError) {
          console.warn("Unable to cleanup incidents channel", cleanupError);
        }
        subscriptionRef.current = null;
      }
    };
  }, [
    authLoading,
    ensureConnected,
    isAuthenticated,
    mergeIncident,
    loadIncidents,
    playAssignmentAlertOnce,
    user?.id,
    user?.role,
  ]);

  // Initialize known incident IDs from initial load
  useEffect(() => {
    incidentsRef.current.forEach((incident) => {
      knownIncidentIdsRef.current.add(incident.id);
    });
  }, [incidents]);

  const value = useMemo(
    () => ({
      incidents,
      loading,
      refreshing,
      error,
      lastFetchedAt,
      refresh: (options) => loadIncidents({ force: true, ...(options ?? {}) }),
      mergeIncident,
    }),
    [
      incidents,
      loading,
      refreshing,
      error,
      lastFetchedAt,
      loadIncidents,
      mergeIncident,
    ],
  );

  return (
    <IncidentContext.Provider value={value}>
      {children}
    </IncidentContext.Provider>
  );
};
