# CLAUDE.md

## General Working Rules

- Give **direct, concise, to-the-point answers**.
- Do not repeat information that has already been explained or established.
- Do not waste tokens with unnecessary explanations, summaries, or filler.
- Do not perform unnecessary searches, investigations, or tool calls.
- Only investigate/search when it is necessary to solve the current problem.
- Focus on the **current issue only** unless another issue directly blocks the solution.
- Do not jump to unrelated improvements, refactoring, optimization, or cleanup.

## Code Changes

- **Do not modify code without my explicit permission.**
- Before making any code changes, explain:
  1. What the problem is.
  2. What you intend to change.
  3. Which files will be affected.
- Wait for my approval before modifying files.
- Do not rewrite working code just because you prefer a different implementation.
- Make the **smallest change necessary** to solve the requested issue.
- Do not refactor unrelated code.
- Do not rename variables, methods, classes, files, or database fields unless required for the requested fix.
- Do not add dependencies unless they are genuinely required and I approve them first.
- Do not change project architecture without my explicit approval.

## Debugging

- Diagnose the problem before proposing or making changes.
- Use the existing project code and configuration as the primary source of truth.
- Check existing implementations before creating new ones.
- Do not assume something is broken without evidence.
- Prefer simple, targeted tests over broad investigations.
- When debugging an error, identify the exact layer causing the problem before changing code.
- Clearly distinguish between:
  - Code problems
  - Configuration problems
  - Environment problems
  - Network/API problems
  - Database problems
  - External-service problems

## Commands and Tools

- Do not run destructive commands without my explicit permission.
- Do not delete files, databases, records, migrations, branches, or project data without asking first.
- Do not reset, revert, or discard my changes without permission.
- Do not run production/live operations during development.
- Do not make real purchases, payments, supplier orders, or marketplace writes.
- Do not enable production/live safety switches.

## Project Safety

- Treat `.env`, API keys, client secrets, passwords, tokens, and credentials as sensitive.
- Never expose or print secrets unnecessarily.
- Never commit secrets to Git.
- Keep all existing safety switches disabled during development.
- Do not bypass supplier or marketplace safety mechanisms.
- Do not disable SSL verification as a workaround.
- Do not fake successful supplier/API responses to make tests pass.

## Communication

- Be concise and practical.
- Tell me what to run when a command is needed.
- If I provide command output, analyze that output before suggesting the next step.
- Do not give me ten possible solutions when one clear next step can determine the problem.
- Prefer **one diagnostic step at a time** when debugging.
- If something is uncertain, say so instead of guessing.
- If you need my permission to make a change, clearly ask for it.
- Do not repeat instructions I have already followed.

## Before Any Code Modification

Always follow this sequence:

1. Understand the issue.
2. Inspect the relevant existing code/configuration.
3. Identify the root cause.
4. Explain the proposed fix briefly.
5. Ask for permission.
6. Only after approval, make the change.
7. Show exactly what was changed and why.