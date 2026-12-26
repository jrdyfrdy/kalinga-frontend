import api from "./api";
import { getCurrentLocation } from "../utils/location";

const RETRY_DELAYS_MS = [1000, 3000];

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const isWorthRetrying = (error) => {
  const status = error?.response?.status;
  return !status || status >= 500 || status === 408 || status === 429;
};

const postSos = async (details) => {
  for (let attempt = 0; ; attempt += 1) {
    try {
      const response = await api.post("/sos", details, { timeout: 15000 });
      const receipt = response.data?.data;
      // A Wi-Fi sign-in page can answer "200 OK" too. Only our server returns a receipt.
      if (!receipt?.incident_id) {
        throw new Error("The server did not confirm the SOS.");
      }
      return receipt;
    } catch (error) {
      if (attempt >= RETRY_DELAYS_MS.length || !isWorthRetrying(error)) {
        throw error;
      }
      await wait(RETRY_DELAYS_MS[attempt]);
    }
  }
};

const presses = new Map();

/**
 * Sends an SOS straight away, then sends the location once the device finds it.
 *
 * Call it the moment the patient confirms, before navigating anywhere. Calling it again with the
 * same `triggeredAt` returns the SOS already being sent, so another screen can follow its progress.
 *
 * - `recorded`: resolves with the server's receipt { incident_id, status, responder }.
 * - `located`: resolves with { ok, coords | error }. Never rejects.
 * - `completed`: the latest receipt, once the location has been dealt with. Rejects only when
 *   the SOS never reached the server.
 */
export const startSos = (triggeredAt = new Date().toISOString()) => {
  const existing = presses.get(triggeredAt);
  if (existing) return existing;

  const recorded = postSos({ triggered_at: triggeredAt });
  const located = getCurrentLocation({ timeout: 12000 }).catch((error) => ({
    ok: false,
    error: error?.message || "Unable to retrieve location automatically.",
  }));

  const completed = recorded.then(async (receipt) => {
    const result = await located;
    // Sent even without a location, so that the server stops waiting for one.
    const { latitude, longitude, accuracy } = result.coords ?? {};
    return postSos({
      triggered_at: triggeredAt,
      ...(result.ok
        ? { latitude, longitude, accuracy }
        : { location_error: result.error }),
    }).catch(() => receipt);
  });

  // Whoever shows the result handles failures; this only stops "unhandled rejection" noise.
  recorded.catch(() => {});
  completed.catch(() => {});

  const sos = { triggeredAt, recorded, located, completed };
  presses.set(triggeredAt, sos);
  return sos;
};

/** "safe" or "false_alarm". Staff are told, but the SOS goes on until they close it. */
export const reportSafe = (incidentId, kind, note = null) =>
  api.post(`/incidents/${incidentId}/safe-report`, { kind, note });

/** Takes back a safe report. */
export const stillNeedHelp = (incidentId) =>
  api.delete(`/incidents/${incidentId}/safe-report`);
