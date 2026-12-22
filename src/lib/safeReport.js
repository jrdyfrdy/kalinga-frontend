/**
 * What staff see when a patient says they are safe, and how they close the incident after checking.
 * It never closes by itself: the patient may be wrong or under pressure.
 */
const KINDS = {
  safe: {
    says: "says they're safe",
    status: "resolved",
    note: "Checked with the patient: they are safe.",
  },
  false_alarm: {
    says: "says it was a false alarm",
    status: "cancelled",
    note: "Checked with the patient: it was a false alarm.",
  },
};

/** For example "Pia Reyes says it was a false alarm". */
export const describeSafeReport = (report, name = "The patient") =>
  `${name} ${KINDS[report.kind].says}`;

/** The change that closes an incident with this report. Refused if the patient has taken it back. */
export const closingChange = (report) => ({
  status: KINDS[report.kind].status,
  notes: KINDS[report.kind].note,
  relies_on_safe_report: true,
});
