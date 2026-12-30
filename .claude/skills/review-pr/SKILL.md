---
name: review-pr
description: Review a pull request in this repo, including security fixes under private disclosure - what to distrust, how to reproduce and mutate, drive the real UI with claude-in-chrome, prove findings, cross-check with Codex and Fable, merge a batch, and split public PR text from the private issue. Use when reviewing a PR, a branch or a batch, and when reviewing or writing up a security fix.
---

# Reviewing PRs here

A review is an independent attempt to make the change fail. CI commands: `AGENTS.md`. Area traps live in `references/`: read `local-stack.md` first, then each file the PR touches.

- `local-stack.md`: commands, worktrees, containers, logins, cleanup
- `browser.md`: claude-in-chrome, layout, PDFs and QR, XSS probes, Customizer
- `wordpress.md`: core and multisite, tests that lie, translations, camps and trackers
- `security.md`: raw requests, input, gated content (every security review)
- `camptix.md`; `groups.md` (GatherPress, Meetup, groups-site theme; also the `groups-gatherpress-compat-test` skill); `events-list.md` (`wporg_events`)

**Keep it current.** When a review hits a trap the next one would hit too, add it before the session ends (a rule here, an area trap in its file), in as few words as carry it. Current practice, not a changelog.

## Claims

- The PR body is a hypothesis. "Covered by tests": find the test. An external API claim: check the query, then the live API.
- Re-run every quoted suite. "Fails the same on `production`" can be the author's stale stack (#2336).
- An old PR may be superseded: `git log origin/production` its files; a rebase can revert the newer fix.
- Green CI isn't coverage, or even a finished run (`wordpress.md`).

## Reproducing

- Reproduce the symptom by the path a person takes, and assert on the surface that broke. Right data isn't a right page.
- A rule on who may do something must hold on every writer (REST routes, importers, CLI, cron): drive each.
- Test the edges the PR claims in prose; they're wrong most often.
- Local multisite only, never production.
- Drive the real UI with claude-in-chrome as every actor the change touches, anonymous included, logging out between. Read the raw response too: cookies, headers and markup come off the response, not the source; malformed input goes in the request. Screenshot what you assert.

## Tests

- Break the code, watch the test fail. Mutate the exact line it pins and confirm in `git diff` (`sed`/`perl` quoting fails silently: use Python `str.replace`, asserting one match). Undo from a copy, not `git checkout`.
- Distrust tests that do the work themselves, or inject the source through a test-only filter: run the real path once.
- A test registering the callback it asserts removed proves nothing: read the vendor's `add_action`. Calling a callback directly misses a wrong hook name or priority: unhook and rerun, assert on results.
- Clock tests pass by luck: stamps land in one second, fixtures pinned to a UTC hour flip. Backdate; run date tests in the afternoon UTC.
- A new branch with no test is a finding.
- CI runs suites in one order. Run each changed test class alone too: a fixture that relies on an earlier test's teardown passes in CI and fails alone (#2593).

## Fixtures

- Suspect fixtures before code. Make them tell the cases apart, and seed the data the edge needs.
- Seed through the real API and read it back.
- A path that can't run locally isn't a pass (`local-stack.md`): say so.

## Second opinions

- Every review: Codex and a Fable subagent, started together once the branch is checked out. Wait for the notices; don't poll.
- Give them the code, not your suspicion. Fable gets the PR body as a claim to test; `codex review --base` takes no prompt.
- Codex dies on its content filter: rerun once as `codex exec` with the Fable prompt. Usage limit (exit 1): say which PRs went without.
- Their findings are leads: read, reproduce, mutate. Check their core/GatherPress claims against the shipping version.
- One finding per defect. Report who raised each and what you killed. Only proved findings reach the PR; raw output stays outside the worktree.
- After a fix round, rerun both on the new head; two rounds at most. Don't mutate the worktree while they read: mutate a `cp -cR` copy mounted in PHPUnit, JS in place afterwards (Jest needs the root). Batch: one pair per branch, each in its own worktree.

```bash
# From the worktree, run_in_background, output to the scratchpad. Backgrounded
# `codex exec` needs `< /dev/null`; outside a git repo add --skip-git-repo-check.
# Fallback: codex exec -C <worktree> -s read-only -c model_reasoning_effort="max" -o <out> "<Fable prompt>"
codex review --base origin/production -c model_reasoning_effort="max" > <scratchpad>/codex-<pr>.md 2>&1
```

Fable: Agent tool, `subagent_type: "general-purpose"`, `model: "fable"`, `effort: "max"`. If rejected: `claude -p --model fable --permission-mode plan "<prompt>"` in the background. Prompt:

> Review PR #<n> in `<worktree>`, checked out at its head. Read only: no edits, commits, pushes or posts; no containers, database or browser. `gh pr view <n>` is the author's claim: test it. Read `git diff origin/production...HEAD` and the code around it; `.claude/skills/review-pr/` lists this repo's known traps. Report correctness bugs, regressions, missed edges, security issues, and claims the code doesn't meet. For each: file:line, the defect in one sentence, a concrete failure (inputs or state, then the wrong result). Only what you confirmed, no style nits. If nothing, say so.

## Findings

- Test doubts before reporting. Rank by user impact; mark blockers. Withdraw a wrong nit and say why; a cleanup that worsens code isn't a finding. Say what you didn't check.

## Security reviews

Read `references/security.md` first.

- Attack the sentence saying what the fix closes, not the diff.
- Re-review the whole branch each round; "addressed" is a claim.
- Ask what the fix leaves behind: dormant data doesn't self-heal. Size it against the real population.
- Removing a bad control removes its side effects: name the one doing real work.
- Diff the failure mode: the branch can fatal where trunk degraded.
- `add_option_*`/`update_option_*` guards police transitions, not state: sites already bad need a sweep, judged with the fix.
- Superglobals are attacker-typed: `isset`/`! empty` don't make a string.
- A network cookie domain makes a per-site bug network-wide.
- Fix the class, not the instance, without opening a new false-positive class.
- Residual risk is accepted out loud or not at all.

## Proving it

- Prove bypasses in the container, at the shipping version.
- Query the real schema (collation, charset, casts). Read core before reporting core behaviour; local core lags too.
- Before crediting a fix, turn it off and reload.
- Bot reviewers read our comments, not the plugin.
- Your two best findings will die: kill them yourself and note it. Report the side effect that helps, too.

## Disclosure

- Detail goes in the private issue. Never name or link the security repo publicly.
- Public text is an ordinary defect report: enough to fix, not to reproduce; no payloads, framing or reporter.
- Judge exposure against deployed code, not trunk. Write down what the branch closes and what it leaves open.

## Batches

- Check every pair for conflicts and how far behind `production` each is. A fix needing another PR: merge locally, re-repro, ship as a pair.
- Conflict resolution is review: "keep both" can break syntax, and either side of a whole-line conflict can revert a shipped feature.
- Lint and test the merge result.
- Once A is squashed, B (which merged A's branch) conflicts again or auto-merges a stale copy of A (#2338): simulate `git merge --squash` A, `production` into B, then B.
- Grep each PR's writes for keys the other reads (#2336/#2338). After the last merge, check the features compose.
- Squash only, `(#NNNN)` in the subject. The squash message is the branch's commits, so "Fixes #N" in any of them closes the issue: grep `git log origin/production..<head> --format=%B`, or pass `--body`.
- Never force push. Follow-up commits only.

## Afterwards

- Record what you touch and restore it; delete seeds by recorded ID. Each reference file lists its area's leftovers.
