# M-TRAKT-16 — fieldless 2xx OAuth responses coerced to empty tokens and accepted as custody [srphp m8] — status: LANDED

> Entry seeded by the S-trakt-20 documentation sweep — the citation below is
> backfilled from this repo's git history, not a historical fixlog file.

## Verdict — LANDED (2ebce8537b8f9a3fd1eec905ed215c02a41a9dc4)

`TraktApi::exchangeCode()` / `refreshAccessToken()` coerced missing token
fields of a 2xx response to `''`, and callers treated `''` as custody
(`TraktSettings::hasTokens()` null-checked only). After the cure a fieldless
2xx throws `TraktApiException` at the boundary; `hasTokens()` demands
non-empty strings; a successful refresh carrying no usable `expires_in` keeps
the previous expiry but warns loudly. The pre-fix behavior was unpinned (the
commit names this honestly); the boundary law is pinned in the suite shipped
with the commit.

Shared commit with M-TRAKT-20 deliberately: both touch `TraktPlugin.php` and
`TraktSettingsTest.php`, and both are custody-boundary failures
(present-but-empty vs unreadable). Full measured evidence (red-first runs,
pin rotations) lives in that commit body: `git show`
2ebce8537b8f9a3fd1eec905ed215c02a41a9dc4.
