# M-TRAKT-19 — periodic pull timer runs uncoordinated beside the host's own history sweep [srphp m11] — status: LANDED

> Entry seeded by the S-trakt-20 documentation sweep — the citation below is
> backfilled from this repo's git history, not a historical fixlog file.

## Verdict — LANDED

(35c9344ff63369b451b78850d0b31570c3315675 documented the reality;
ccf5310febfd2fb1496564294909a7eb575f48a8 [S-trakt-02] gated arming and ticks
on the shared trakt.sync_last_run_at ledger)

A linked account could see both cadences: the plugin's periodic pull timer and
the host's own history sweep, neither aware of the other. The first landing
(35c9344) made the dual-scheduler reality readable — README "Rate Limits and
Scheduling" plus the schedulePeriodicSync() docblock spell out the behavior
and that deduplication ownership sits at the host layer; that commit carried
no behavior change by design. The follow-up (ccf5310) closed the coordination
gap itself by gating periodic pull arming and ticks on the shared
`trakt.sync_last_run_at` ledger.

Shared commit with M-TRAKT-13 (same review cluster, same batch); the
documented-deliberate disclosure for the first half is carried verbatim in the
35c9344 body.
