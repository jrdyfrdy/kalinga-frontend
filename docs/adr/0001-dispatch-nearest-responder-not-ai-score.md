# Automatic dispatch picks the nearest responder, not the best AI score

When an incident needs a responder, the server offers it to the nearest available one. The weighted score, which Gemini can influence, only advises admins who assign by hand. Nearest is predictable, can be tested, and keeps an emergency from waiting on an outside AI service.

## Considered Options

- **Each responder's browser asks for an incident**: we did this, and dropped it, because the first request to arrive won, whatever the distance.
- **The weighted AI score**: rejected for automatic dispatch because results are hard to predict and depend on a service that can be slow or down.

## Consequences

- Responders share their location while they are on duty with the app open. Only the latest position is kept, and it expires after a few minutes.
- A responder with no known location ranks last but can still be chosen.
