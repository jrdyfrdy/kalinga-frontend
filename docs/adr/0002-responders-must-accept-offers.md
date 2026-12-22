# Responders must accept an offer before they are assigned

Dispatch sends a responder an offer, and an assignment exists only once they accept it. An offer that is declined, or unanswered for 60 seconds, goes to the next nearest responder. This costs some time, but it means "acknowledged" always reflects a real person, and a patient is told help is coming only when that is true.

## Considered Options

- **Assign immediately**: we did this, and dropped it, because an incident could count as acknowledged when the responder had never seen it.

## Consequences

- Expired offers are noticed through the check-in that open apps send every 30 seconds, so moving on takes roughly 60 to 90 seconds. Nothing moves while no one has the app open. A background worker would close that gap, but may add hosting cost.
