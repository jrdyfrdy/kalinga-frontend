import api from "./api";
import { clearIncidentCache } from "./incidents";

/**
 * Tells the server this app is open. The server uses every check-in to move unanswered offers on.
 *
 * @param {{latitude: number, longitude: number}|null} position
 * @returns {Promise<{offer: Object|null, share_location: boolean}>}
 */
export const checkIn = async (position) => {
  const response = await api.post("/presence/heartbeat", position ?? {});
  return response.data;
};

/** @returns {Promise<Object>} the incident this responder is now on */
export const acceptOffer = async (offerId) => {
  const response = await api.post(`/offers/${offerId}/accept`);
  clearIncidentCache();
  return response.data.incident;
};

/**
 * For admins: everyone who could be asked or phoned about an incident, most useful first.
 *
 * @returns {Promise<{responders: Object[], patient: {name: string, phone: string|null}|null}>}
 */
export const fetchResponderChoices = async (incidentId) => {
  const response = await api.get(`/incidents/${incidentId}/responders`);
  return response.data;
};

/** For admins: asks one responder to take an incident. They still have to accept. */
export const askResponder = async (incidentId, responderId) => {
  const response = await api.post(`/incidents/${incidentId}/assign`, {
    responder_id: responderId,
  });
  clearIncidentCache();
  return response.data.offer;
};

export const declineOffer = (offerId) => api.post(`/offers/${offerId}/decline`);
