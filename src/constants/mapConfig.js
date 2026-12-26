// Global constants for the mapping and pathfinding system
export const KALINGA_CONFIG = {
  // Default fallback location (Rodriguez, Rizal Command Center)
  DEFAULT_LOCATION: {
    lat: 14.730623573302255,
    lng: 121.13648677451842,
    zoom: 16,
  },

  // Philippines bounds for map restriction
  PHILIPPINES_BOUNDS: [
    [4.5, 116.0], // Southwest
    [21.0, 127.0], // Northeast
  ],

  // Default map settings
  DEFAULT_ZOOM: 13,
  FALLBACK_ZOOM: 13,
  USER_LOCATION_ZOOM: 15,

  // Location storage settings
  LOCATION_STORAGE_KEY: "responder_lastLocation",
  LOCATION_EXPIRY_HOURS: 24,

  // API endpoints
  API_BASE_URL: import.meta.env.VITE_API_URL || "http://localhost:8000",
  OSRM_SERVER:
    import.meta.env.VITE_OSRM_SERVER || "https://router.project-osrm.org",
};

/**
 * The background of every map. To change provider, change it here.
 * OpenStreetMap's rules: use exactly this address, keep the credit visible, and never download areas
 * ahead of time. It is run by volunteers and may block an app, so it is meant for testing.
 */
export const MAP_TILES = {
  url: "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
  attribution:
    '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
  maxZoom: 19,
};

export default KALINGA_CONFIG;
