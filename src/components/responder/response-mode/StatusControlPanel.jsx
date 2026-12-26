import { useMemo, useState } from "react";
import { AlertCircle, Route } from "lucide-react";
import {
  getActiveAssignment,
  getResponderTeam,
  getStage,
  isIncidentOpen,
} from "../../../lib/incidentRules";
import MyProgress from "./MyProgress";
import SafeReportCard from "./SafeReportCard";
import TeamCard from "./TeamCard";

const formatDistance = (value) =>
  typeof value === "number" ? `${value.toFixed(2)} km` : "—";

const formatScore = (value, digits = 2) =>
  typeof value === "number" ? value.toFixed(digits) : "—";

const formatQuantity = (value) =>
  typeof value === "number"
    ? value.toLocaleString(undefined, { maximumFractionDigits: 1 })
    : "—";

const whyNoControls = (incident, userId) => {
  if (incident?.status === "resolved") return "This incident is resolved.";
  if (incident?.status === "cancelled") return "This incident is cancelled.";
  const own = incident?.assignments?.find(
    (assignment) => assignment.responder?.id === userId,
  );
  return own?.status === "completed"
    ? "Your part is finished. Others are still on this incident."
    : "You are not on this incident.";
};

export default function StatusControlPanel({
  incident,
  userId,
  patient = null,
  hospitals = [],
  nearestHospital = null,
  selectedHospitalId = null,
  selectedHospital = null,
  onHospitalChange,
  onStatusChange,
  onFinish,
  onWithdraw,
  onAskSupport,
  onCancelSupport,
  onExit,
  statusUpdating = false,
  statusError = null,
}) {
  const [noteDraft, setNoteDraft] = useState("");
  const [withdrawReason, setWithdrawReason] = useState(null); // null: not leaving

  const own = isIncidentOpen(incident)
    ? getActiveAssignment(incident, userId)
    : null;

  const hospitalOptions = useMemo(() => {
    return hospitals.map((hospital) => ({
      id: hospital.id,
      label: hospital.name,
      distance: hospital.distance_km,
      priority: hospital.priority_score,
    }));
  }, [hospitals]);

  const handleMove = async (status) => {
    if (
      status === "transporting" &&
      !selectedHospitalId &&
      nearestHospital &&
      onHospitalChange
    ) {
      onHospitalChange(nearestHospital.id);
    }

    const note = noteDraft.trim();
    if ((await onStatusChange(status, note || undefined)) && note) {
      setNoteDraft("");
    }
  };

  const handleHospitalSelect = (event) => {
    const value = event.target.value;
    if (!onHospitalChange) return;
    if (!value) {
      onHospitalChange(null);
      return;
    }
    const numeric = Number(value);
    onHospitalChange(Number.isFinite(numeric) ? numeric : null);
  };

  const handleAssignNearest = () => {
    if (!nearestHospital || !onHospitalChange) return;
    onHospitalChange(nearestHospital.id);
  };

  const resourceProfile = selectedHospital?.resource_profile;
  const topResources = Array.isArray(resourceProfile?.top_resources)
    ? resourceProfile.top_resources
    : [];

  if (!own) {
    return (
      <section className="p-5 text-left">
        <p className="text-[18px] text-gray-900">
          {whyNoControls(incident, userId)}
        </p>
        <button
          type="button"
          onClick={onExit}
          className="mt-4 h-[52px] w-full rounded-2xl bg-[hsl(139_50%_15%)] text-[18px] font-semibold text-[hsl(50_100%_70%)]"
        >
          Back to the dashboard
        </button>
      </section>
    );
  }

  const teammates = getResponderTeam(incident).filter(
    ({ id }) => id !== own.id,
  );

  return (
    <section className="bg-white text-left">
      <div className="space-y-6 px-5 py-5">
        {incident.safe_report && (
          <SafeReportCard
            report={incident.safe_report}
            patient={patient}
            hasTeam={teammates.length > 0}
            isSaving={statusUpdating}
            onClose={({ status, notes, ...options }) =>
              onStatusChange(status, notes, options)
            }
          />
        )}

        <MyProgress
          stage={getStage(own)}
          teammates={teammates}
          isSaving={statusUpdating}
          error={statusError}
          onMove={handleMove}
          onFinish={onFinish}
        />

        <TeamCard
          incident={incident}
          userId={userId}
          isSaving={statusUpdating}
          onAskSupport={onAskSupport}
          onCancelSupport={onCancelSupport}
        />

        <div className="space-y-3">
          <div className="flex items-center justify-between">
            <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">
              Destination hospital
            </p>
            {nearestHospital &&
              (selectedHospitalId === null ||
                String(selectedHospitalId) !== String(nearestHospital.id)) && (
                <button
                  type="button"
                  onClick={handleAssignNearest}
                  className="text-xs font-semibold text-primary hover:underline"
                >
                  Auto-select nearest
                </button>
              )}
          </div>

          <div className="rounded-xl border border-gray-200 bg-gray-50 p-3 text-sm">
            {selectedHospital ? (
              <div className="space-y-2">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="font-semibold text-gray-900">
                      {selectedHospital.name}
                    </p>
                    <p className="text-xs text-gray-500">
                      {selectedHospital.address || "No address provided"}
                    </p>
                  </div>
                  {selectedHospital.distance_km !== undefined && (
                    <span className="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-gray-500">
                      {formatDistance(selectedHospital.distance_km)}
                    </span>
                  )}
                </div>
                {Array.isArray(selectedHospital.capabilities) &&
                  selectedHospital.capabilities.length > 0 && (
                    <p className="text-[11px] text-gray-500">
                      Capabilities: {selectedHospital.capabilities.join(", ")}
                    </p>
                  )}
                {selectedHospital.contact_number && (
                  <p className="text-[11px] text-gray-500">
                    Contact: {selectedHospital.contact_number}
                  </p>
                )}
                {(selectedHospital.priority_score !== undefined ||
                  resourceProfile) && (
                  <div className="mt-3 grid grid-cols-3 gap-2 text-[11px] text-gray-500">
                    <div className="rounded-lg bg-white/70 p-2 text-center">
                      <p className="font-semibold text-gray-900">
                        {formatScore(selectedHospital.priority_score ?? null)}
                      </p>
                      <p className="uppercase tracking-wide">Priority</p>
                    </div>
                    <div className="rounded-lg bg-white/70 p-2 text-center">
                      <p className="font-semibold text-gray-900">
                        {formatScore(selectedHospital.capability_score ?? null)}
                      </p>
                      <p className="uppercase tracking-wide">Capability</p>
                    </div>
                    <div className="rounded-lg bg-white/70 p-2 text-center">
                      <p className="font-semibold text-gray-900">
                        {formatScore(selectedHospital.distance_score ?? null)}
                      </p>
                      <p className="uppercase tracking-wide">Distance</p>
                    </div>
                  </div>
                )}
                {topResources.length > 0 && (
                  <div className="mt-3 rounded-lg border border-gray-200 bg-white/80 p-2">
                    <p className="text-[10px] font-semibold uppercase tracking-wide text-gray-500">
                      Key resources on-hand
                    </p>
                    <ul className="mt-1 space-y-1 text-[11px]">
                      {topResources.map((resource) => (
                        <li
                          key={
                            resource.id ??
                            `${resource.name}-${resource.category}`
                          }
                          className="flex items-center justify-between gap-2"
                        >
                          <span className="text-gray-600">
                            {resource.name}
                            {resource.category ? ` · ${resource.category}` : ""}
                          </span>
                          <span
                            className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                              resource.is_critical
                                ? "bg-red-100 text-red-700"
                                : "bg-gray-100 text-gray-600"
                            }`}
                          >
                            {formatQuantity(resource.quantity)}
                          </span>
                        </li>
                      ))}
                    </ul>
                  </div>
                )}
              </div>
            ) : nearestHospital ? (
              <div className="flex items-center gap-2 text-gray-500">
                <Route className="h-4 w-4 flex-shrink-0" />
                <span>
                  No hospital locked. Nearest suggestion is{" "}
                  <strong className="text-gray-700">
                    {nearestHospital.name}
                  </strong>
                  .
                </span>
              </div>
            ) : (
              <div className="flex items-center gap-2 text-gray-500">
                <AlertCircle className="h-4 w-4 flex-shrink-0" />
                <span>No hospitals available near this incident.</span>
              </div>
            )}
          </div>

          <label className="block text-xs font-semibold uppercase tracking-wide text-gray-500">
            Choose facility
            <select
              value={selectedHospitalId ?? ""}
              onChange={handleHospitalSelect}
              className="mt-2 w-full rounded-lg border border-gray-300 bg-white p-2 text-sm focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/40"
            >
              <option value="">-- No hospital selected --</option>
              {hospitalOptions.map((hospital) => (
                <option key={hospital.id} value={hospital.id}>
                  {hospital.label}
                  {typeof hospital.priority === "number"
                    ? ` · score ${hospital.priority.toFixed(2)}`
                    : ""}
                  {hospital.distance !== undefined
                    ? ` (${hospital.distance.toFixed(2)} km)`
                    : ""}
                </option>
              ))}
            </select>
          </label>
        </div>

        <div>
          <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500">
            Optional note
          </p>
          <textarea
            value={noteDraft}
            onChange={(event) => setNoteDraft(event.target.value)}
            placeholder="Include quick context for the timeline (e.g., scene details, blockers)."
            rows={3}
            className="w-full resize-none rounded-lg border border-gray-300 p-3 text-sm shadow-sm focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/40"
          />
          <p className="mt-1 text-[11px] text-gray-400">
            The note goes on the timeline with your next step.
          </p>
        </div>

        {onWithdraw && (
          <div className="rounded-xl border border-gray-200 p-3">
            {withdrawReason === null ? (
              <button
                type="button"
                onClick={() => setWithdrawReason("")}
                className="min-h-[44px] w-full text-[16px] font-medium text-gray-900"
              >
                I can't continue
              </button>
            ) : (
              <div className="space-y-3">
                <label
                  htmlFor="withdraw-reason"
                  className="block text-[16px] font-semibold text-gray-900"
                >
                  Why are you leaving?
                </label>
                <textarea
                  id="withdraw-reason"
                  value={withdrawReason}
                  onChange={(event) => setWithdrawReason(event.target.value)}
                  maxLength={450}
                  rows={2}
                  placeholder="For example: vehicle broke down"
                  className="w-full resize-none rounded-lg border border-gray-400 p-3 text-[16px] focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/40"
                />
                <p className="text-[15px] text-gray-600">
                  We look for someone to replace you right away, and they see
                  this reason.
                </p>
                <div className="flex gap-2">
                  <button
                    type="button"
                    onClick={() => setWithdrawReason(null)}
                    disabled={statusUpdating}
                    className="h-[48px] flex-1 rounded-xl border border-gray-400 text-[16px] font-semibold text-gray-900 disabled:opacity-50"
                  >
                    Stay
                  </button>
                  <button
                    type="button"
                    onClick={() => onWithdraw(withdrawReason.trim())}
                    disabled={statusUpdating || !withdrawReason.trim()}
                    className="h-[48px] flex-1 rounded-xl bg-[hsl(139_50%_15%)] text-[16px] font-semibold text-[hsl(50_100%_70%)] disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    Leave incident
                  </button>
                </div>
              </div>
            )}
          </div>
        )}
      </div>
    </section>
  );
}
