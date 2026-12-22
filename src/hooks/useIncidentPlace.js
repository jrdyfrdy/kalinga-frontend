import formatEmergencyAddress from "@/lib/formatEmergencyAddress";
import { useReverseGeocode } from "./useReverseGeocode";

/** Where an incident is, in words. An SOS often has only coordinates, so its address is looked up. */
export const useIncidentPlace = (incident) => {
  const hasOnlyCoordinates = incident.location?.startsWith("Coordinates:");
  const { address } = useReverseGeocode(
    hasOnlyCoordinates ? incident.lat : null,
    hasOnlyCoordinates ? incident.lng : null,
  );

  return (
    (hasOnlyCoordinates && formatEmergencyAddress(address)) || incident.location
  );
};
