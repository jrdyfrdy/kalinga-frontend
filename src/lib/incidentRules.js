/**
 * What the server will accept, so that screens offer only that.
 * The rules themselves are enforced in backend/app/Services/DispatchService.php.
 */

const STAGES = [
  "reported",
  "acknowledged",
  "en_route",
  "on_scene",
  "transporting",
  "resolved",
];

/** Each stage as said about one person. */
export const STAGE_LABELS = {
  acknowledged: "Getting ready",
  en_route: "On the way",
  on_scene: "On scene",
  transporting: "Heading to the hospital",
};

export const isIncidentOpen = (incident) =>
  !["resolved", "cancelled"].includes(incident?.status);

const isActiveAssignment = (assignment) =>
  !["completed", "cancelled"].includes(String(assignment?.status || ""));

/** This person's assignment, while they are still on the incident. */
export const getActiveAssignment = (incident, userId) => {
  if (!userId || !Array.isArray(incident?.assignments)) return null;

  return (
    incident.assignments.find(
      (assignment) =>
        (assignment?.responder?.id ?? assignment?.responder_id) === userId &&
        isActiveAssignment(assignment),
    ) || null
  );
};

/** How far one person has got, named like the incident's stages. */
export const getStage = (assignment) =>
  assignment?.status === "assigned" ? "acknowledged" : assignment?.status;

/** This person's own stage, or the incident's when they are not on it. */
export const getMyStage = (incident, userId) =>
  getStage(getActiveAssignment(incident, userId)) ?? incident?.status;

export const getNextStage = (stage) => STAGES[STAGES.indexOf(stage) + 1];

/**
 * Everyone on the incident, without those who withdrew. Cancelling an incident cancels every
 * assignment, so there the two cannot be told apart and everyone is included.
 */
export const getResponderTeam = (incident) => {
  const assignments = Array.isArray(incident?.assignments)
    ? incident.assignments
    : [];

  if (isIncidentOpen(incident)) return assignments.filter(isActiveAssignment);
  if (incident?.status === "cancelled") return assignments;
  return assignments.filter((assignment) => assignment?.status !== "cancelled");
};

/** Whether this person is on the incident or saw it through. Someone who withdrew is not. */
export const isOnIncidentTeam = (incident, userId) =>
  getResponderTeam(incident).some(
    (assignment) =>
      (assignment?.responder?.id ?? assignment?.responder_id) === userId,
  );

/**
 * Whether a responder may move from one stage to another. Compare with their own stage, not the
 * incident's: that is the furthest anyone on it has got.
 */
export const canChangeStatus = (from, to) => {
  if (from === to || !isIncidentOpen({ status: from }) || to === "reported") {
    return false;
  }

  const fromStep = STAGES.indexOf(from);
  const toStep = STAGES.indexOf(to);

  return toStep === -1 || toStep >= fromStep - 1;
};
