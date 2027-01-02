# 291361 speaker-ID notes (2026-11-19)

Record: `/audio/291361` (badge wearer A / admin 127).

## What went wrong

| Cluster | Talk | Soft match (old) | Human | Why |
|---------|------|------------------|-------|-----|
| S1 | 52s | A 0.70 | A | OK |
| S2 | 41s | **B** 0.46 | **C** | C profile = **1 sample / 5s**; B (8/52s) won. Soft rematch after save made it worse. |
| S0 | 20s | **D** 0.51 | mixed / line2=A | Below honest thr; `saveForRecord` → `matchRecordAgainstProfiles` re-attached with cue threshold 0.50 + sample boost. Also dia merged early turns. |
| S3 | 25s | E 0.57 | ? | Borderline |

## Fixes applied

1. asr_dia: thr≥0.58, margin≥0.05, skip profiles with `<3` samples and `<15s` talk (drops C until enriched).
2. `SpeakerService::saveForRecord(..., rematch=false)` for `engine=asr_dia` — **no soft rematch overwrite**.
3. Re-applied 291361: only **A** labeled; S0/S2/S3 anonymous (no fake B/D).

## Rebuild?

- **C (85): yes — enroll more manual samples** (now 1×5s). Without that, vectors cannot pick C over B.
- **A/D/B centroids:** not the root bug; false IDs were threshold + rematch + weak C.
- Optional later: rebuild from dia concatenations **only after** human-confirmed turns.

## Recheck UI

Reload `/audio/291361` — lines 1–9 should be `S0` (not D), 40–59 `S2` (not B), badge blocks A.
