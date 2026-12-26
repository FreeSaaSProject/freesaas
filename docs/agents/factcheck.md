# Fact check (`factcheck`)

`FactCheck::check()` compares up to 5 statements with independent sites. Used by the assistant (`factcheck.check`, button «Check facts» under an answer) and by the page `/factcheck` (own history, `base_fact_checks`, no `SUPERADMIN_ACCESS` bypass).

1. Statements come ready (`claims[{text, query}]`) or are taken from `text` by the model.
2. `op=research` of the `web` plugin: search per statement, then up to 4 different sites, only the passages about it.
3. One model call (profile of the current chat) marks every source `supports` / `contradicts` / `unrelated` with an exact quote.
4. Code decides: a quote that is not on the page drops the source; one site, encyclopedia mirrors and nearly equal long quotes count as one source.

| Verdict | Rule (independent groups) |
|---|---|
| `confirmed` | ≥2 for, none against (or ≥3 for and 1 against) |
| `refuted` | the mirror of it |
| `disputed` | both sides |
| `weak` | one source only |
| `not_found` | nothing with a verified quote |

When search falls back to Wikipedia, the best possible verdict is `weak`. Rules are covered by `bin/check-factcheck.php`.
