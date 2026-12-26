const METRES_PER_DEGREE = 111320;
const OFF_ROUTE_METRES = 50;
const JUMP_METRES = 200;
export const ROUTE_REFRESH_MS = 10000;

/**
 * Metres from a position to the nearest place on a route, not just to its nearest point: on a
 * straight road the points can be far apart.
 *
 * @param {[number, number]} position latitude, longitude
 * @param {[number, number][]} route
 */
export const distanceToRoute = ([lat, lng], route) => {
  const scale = Math.cos((lat * Math.PI) / 180);
  // Flat metres around the position, which is precise enough over the length of a road.
  const flat = route.map(([pointLat, pointLng]) => [
    (pointLng - lng) * METRES_PER_DEGREE * scale,
    (pointLat - lat) * METRES_PER_DEGREE,
  ]);

  let nearest = Infinity;
  flat.forEach(([x, y], i) => {
    const [fromX, fromY] = flat[Math.max(0, i - 1)];
    const [dx, dy] = [x - fromX, y - fromY];
    const length = dx * dx + dy * dy;
    const along = length
      ? Math.min(1, Math.max(0, -(fromX * dx + fromY * dy) / length))
      : 0;
    nearest = Math.min(
      nearest,
      Math.hypot(fromX + along * dx, fromY + along * dy),
    );
  });
  return nearest;
};

export const isOffRoute = (position, route) =>
  distanceToRoute(position, route) > OFF_ROUTE_METRES;

/**
 * Milliseconds to wait before asking for the same route again. While someone drives that is every
 * 10 seconds, which keeps the app within the route service's limit; after a jump, such as the first
 * real position replacing a guess, it is at once.
 *
 * @param {{ start: [number, number], at: number } | null} last the last request, null when it was
 *   for another route
 */
export const routeWait = (last, start) =>
  !last || distanceToRoute(start, [last.start]) > JUMP_METRES
    ? 0
    : Math.max(0, last.at + ROUTE_REFRESH_MS - Date.now());
