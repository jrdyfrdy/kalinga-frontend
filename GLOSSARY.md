# Kalinga

Kalinga is an emergency response platform that connects patients, responders, hospitals and logistics staff. This glossary fixes the words used for its core concepts.

## Language

### Incident dispatch

**SOS**:
A patient's call for emergency help. Every SOS belongs to an **Incident**, whether or not any **Responder** is available.
_Avoid_: Alert, emergency message

**Incident**:
A single emergency that needs a response, from the moment it is reported until it is resolved or cancelled.
_Avoid_: Case, alert, rescue

**Dispatch**:
The decision about which **Responder** goes to which **Incident**.
_Avoid_: Routing (that is the path on the map), matching

**Responder**:
A person who can be sent to an **Incident**.
_Avoid_: Rescuer, driver

**Offer**:
A request for one **Responder** to take an **Incident**, which they can accept, decline or leave unanswered. Accepting it creates an **Assignment**.
_Avoid_: Assignment (that exists only after acceptance), notification

**Assignment**:
One **Responder**'s commitment to one **Incident**. It is active until that responder's part ends, and a responder has at most one active assignment.
_Avoid_: Allocation (that is for supplies), claim

**Stage**:
How far the response to an **Incident** has got, such as on scene or transporting. It matches the furthest **Progress** among the **Responders** still on it.
_Avoid_: Phase, step

**Progress**:
How far one **Responder** has got within their own **Assignment**.
_Avoid_: Stage (that belongs to the whole **Incident**)

**Acknowledged**:
The **Stage** in which at least one **Responder** has accepted an **Offer** for the **Incident**.
_Avoid_: Assigned, received

**Safe Report**:
A patient's message that they are safe or that their **SOS** was a false alarm. It informs the **Responders** but does not cancel the **Incident**.
_Avoid_: Cancellation

**Withdrawal**:
A **Responder** leaving an **Incident** after accepting it, with a reason and before their part is finished.
_Avoid_: Decline (that is refusing an **Offer**), cancellation

**Support Request**:
A call for more **Responders** on an **Incident** that is already being handled. It exists alongside the **Stage** and does not replace it.
_Avoid_: Needs support status, backup status

**On Duty**:
A **Responder** who is working the current shift. It says nothing about whether they are busy.
_Avoid_: Assigned, active

**Busy**:
A **Responder** who has an active **Assignment** or is carrying out a supply delivery.
_Avoid_: On duty, unavailable
