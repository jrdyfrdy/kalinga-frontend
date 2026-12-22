import { useState } from "react";
import { Phone, UserPlus } from "lucide-react";
import {
  getResponderTeam,
  getStage,
  STAGE_LABELS,
} from "../../../lib/incidentRules";
import SupportSheet from "./SupportSheet";

const Member = ({ assignment, isMe }) => {
  const { name, phone } = assignment.responder;

  return (
    <li className="flex min-h-[52px] items-center justify-between gap-3 py-1">
      <span>
        <span className="block text-[16px] font-medium text-gray-900">
          {isMe ? "You" : name}
        </span>
        <span className="block text-[15px] text-gray-600">
          {STAGE_LABELS[getStage(assignment)]}
          {assignment.out_of_contact && !isMe && " · no contact right now"}
        </span>
      </span>
      {!isMe && phone && (
        <a
          href={`tel:${phone}`}
          aria-label={`Call ${name}`}
          className="flex h-[44px] shrink-0 items-center gap-2 rounded-xl border border-gray-400 px-4 text-[16px] font-medium text-gray-900"
        >
          <Phone className="h-[18px] w-[18px]" aria-hidden="true" />
          Call
        </a>
      )}
    </li>
  );
};

/** Who is on the incident and how far each of them is, with the search for more people. */
export default function TeamCard({
  incident,
  userId,
  isSaving,
  onAskSupport,
  onCancelSupport,
}) {
  const [isAsking, setIsAsking] = useState(false);
  const team = getResponderTeam(incident);
  const { support } = incident;

  return (
    <section
      aria-label="Team"
      className="rounded-2xl border border-gray-300 px-4 py-3"
    >
      <div className="flex items-baseline justify-between">
        <h3 className="text-[18px] font-semibold text-gray-900">Team</h3>
        {support && (
          <span className="text-[15px] text-gray-600">
            {team.length} of {team.length + support.needed}
          </span>
        )}
      </div>
      <ul className="mt-1 divide-y divide-gray-200">
        {team.map((assignment) => (
          <Member
            key={assignment.id}
            assignment={assignment}
            isMe={assignment.responder.id === userId}
          />
        ))}
      </ul>

      {support ? (
        <div className="mt-2 rounded-xl bg-[hsl(50_100%_90%)] p-3 text-[hsl(139_50%_15%)]">
          <p className="text-[16px] font-semibold">
            Looking for {support.needed} more
          </p>
          {support.note && <p className="text-[15px]">{support.note}</p>}
          {incident.needs_dispatcher && (
            <p className="mt-1 text-[15px]">
              Nobody else is free right now. Admins have been told, and we keep
              looking.
            </p>
          )}
          <div className="mt-1 flex flex-wrap gap-x-5">
            <button
              type="button"
              onClick={() => setIsAsking(true)}
              disabled={isSaving}
              className="min-h-[44px] text-[16px] font-medium underline underline-offset-4"
            >
              Change
            </button>
            <button
              type="button"
              onClick={onCancelSupport}
              disabled={isSaving}
              className="min-h-[44px] text-[16px] font-medium underline underline-offset-4"
            >
              We have enough people
            </button>
          </div>
        </div>
      ) : (
        <button
          type="button"
          onClick={() => setIsAsking(true)}
          disabled={isSaving}
          className="mt-2 flex h-[48px] w-full items-center justify-center gap-2 rounded-xl border border-gray-400 text-[16px] font-semibold text-gray-900 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary"
        >
          <UserPlus className="h-[18px] w-[18px]" aria-hidden="true" />
          Ask for more people
        </button>
      )}

      {isAsking && (
        <SupportSheet onAsk={onAskSupport} onClose={() => setIsAsking(false)} />
      )}
    </section>
  );
}
