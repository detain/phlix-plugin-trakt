# M-TRAKT-13 — Retry-After parsed but never consumed; no auto-retry path [secaudit #6] — status: LANDED

> Entry seeded by the S-trakt-20 documentation sweep — the citation below is
> backfilled from this repo's git history, not a historical fixlog file.

## Verdict — LANDED

(35c9344ff63369b451b78850d0b31570c3315675, documented-deliberate disposition;
timer half coordinated later by ccf5310febfd2fb1496564294909a7eb575f48a8
[S-trakt-02])

`TraktRateLimitException` carries the parsed `Retry-After` hint and no plugin
code consumes it. The commit adjudicates this as the ratified S254-era posture:
a blind deferred retry against a sustained limiter queues load rather than
relieving it, and a budgeter + host contract that would consume the hint does
not exist in this repo. The honest disposition is DOCUMENT: the README "Rate
Limits and Scheduling" section and the 429 throw-site docblock state that the
hint is informational and failed calls are logged-and-dropped.

Original cure prescription (review trakt__secaudit #6) was the non-retry
discovery; shipped evidence, wording, and disclosure live verbatim in the
commit body of 35c9344 (shared with M-TRAKT-19 — same commit, same batch).
No behavior change by design; the disclosure that these items close as
documented-deliberate rather than code-consumed is carried in that body.

See M-TRAKT-19__fix.md for the dual-scheduler half of the same review cluster.
