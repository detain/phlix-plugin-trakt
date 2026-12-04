# M-TRAKT-20 — unreadable v1 cipher envelope passed through verbatim as a token [srphp m12] — status: LANDED

> Entry seeded by the S-trakt-20 documentation sweep — the citation below is
> backfilled from this repo's git history, not a historical fixlog file.

## Verdict — LANDED (2ebce8537b8f9a3fd1eec905ed215c02a41a9dc4)

`SodiumTokenCipher::decrypt()` returned the literal `v1:...` envelope verbatim
when base64/truncation/open failed — after key rotation the plugin rode its
own ciphertext as a Bearer token through permanent 400/401 loops with no path
back. A recognized-but-unopenable envelope now raises
`TokenDecryptionFailedException`; `TraktPlugin::configure()` catches it, logs
an error, and degrades to UNCONNECTED (preferences survive, the re-link gate
applies). Legacy plaintext pass-through (values WITHOUT the marker) is kept by
design and belt-pinned; the exception's own docblock names the distinction.

Four former bug-encoding cipher pins (ReturnsOriginal) flipped to the new law
(Throws) — disclosed rotations, named in the commit body.

Shared commit with M-TRAKT-16 (see M-TRAKT-16__fix.md for the batch law);
measured red-first evidence lives in `git show`
2ebce8537b8f9a3fd1eec905ed215c02a41a9dc4.
