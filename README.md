# Top10EA agent team: setup

1. Create a workspace folder holding the three repos side by side, then copy
   `.claude/` (agents and settings.json), `docs/`, and `CLAUDE.md` into its root
   (make it a git repo of its own so docs and agents are versioned; add the three
   code repos to its `.gitignore` or use submodules).
2. Edit the repo table in `CLAUDE.md` (folder names, ports, commands).
3. Start Claude Code from the workspace root:
   `claude --agent orchestrator`
   The startup header should show `@orchestrator`.
4. Describe what you need using the kickoff prompts in `docs/WORKFLOW.md`.

## Checking that the agents loaded
`/agents` no longer opens a wizard in current Claude Code versions (it only
prints a reminder). Instead:
- Type `@` in the prompt: the 7 specialist agents appear in the typeahead.
- Ask: "Delegate a one-line 'say hello and list your tools' task to each
  specialist agent." Then run `/tasks` to see them and their models.
- Validate the files: `claude plugin validate .claude/agents`
- Run `/doctor` to catch duplicate agent names.
- A file is skipped if it has no `name` or `description`, its YAML does not
  parse, or the opening `---` is not the first line. `claude --debug` logs why.
- Agent files are picked up within seconds of editing; no restart needed.

## Notes
- Subagents cannot ask you questions and (by design here) do not call each
  other. The orchestrator is the main session and delegates; agents hand back
  results through files in `docs/work/<slug>/`.
- `.claude/settings.json` sets `CLAUDE_CODE_FORK_SUBAGENT=0` so the orchestrator
  can wait for each agent to finish before the next pipeline step. Without it,
  subagents run in the background and report back later.
- The `Task` tool was renamed `Agent` in Claude Code 2.1.63; orchestrator.md
  already uses `Agent(...)` with an allowlist of the 7 specialists.
