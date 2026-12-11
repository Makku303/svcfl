# Project Quick Start

This guide covers setup for the new application and a practical multi-agent workflow for starting a development task. `svcl_backup_20261106` is a legacy/reference snapshot only: do not run, modify, or treat it as the new application's implementation. Consult it only when a task explicitly calls for reference to the old system. The architecture and planning documents at the repository root describe the intended new LIS.

## 1. Configure the project

### Prerequisites

- PHP 8.2 or newer and Composer (the target architecture is Laravel 11)
- Node.js and npm
- A database supported by Laravel, selected for the new application
- Git

Open the repository root in VS Code. The application already exists: `backend/` is the Laravel 11 API and `frontend/` is the React/Vite SPA. Do not scaffold a new application, and do not run or modify `svcl_backup_20261106` (legacy reference only). For the full setup, required checks, CI, and secrets handling, see [A2-T2-DELIVERY-AND-ENVIRONMENT-CHECKS.md](./A2-T2-DELIVERY-AND-ENVIRONMENT-CHECKS.md). In brief, from the repository root:

```powershell
Set-Location .\backend
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
php artisan jwt:secret
php artisan migrate
```

Create a local environment file only if it does not already exist; do not overwrite an existing `.env`. Configure `.env` for the chosen local database and other environment-specific settings. Keep credentials and other secrets in `.env`, never in tracked files.

If migration fails, keep the full error, check the selected database and migration state, and resolve it before proceeding; do not use a destructive reset on a database with data you need.

### Run the app

From `backend/`, in one terminal start Laravel:

```powershell
php artisan serve
```

In another terminal, from `frontend/` (after `npm ci` and copying `.env.example` to `.env.local`), start Vite:

```powershell
npm run dev
```

Open the URL printed by Vite. To run the automated tests or create a production asset build, run:

```powershell
Set-Location .\backend; php artisan test --no-coverage
Set-Location ..\frontend; npm run build
```

Run the checks relevant to your change before handing it off; see the A2-T2 document above for the exact commands CI runs.

## 2. Start a task with multiple agents

The role-specific skills are in `.github/skills/`. Read these project references before splitting work:

- [Architecture](./ARCHITECTURE.md) - target boundaries and workflow invariants
- [Development plan](./DEVELOPMENT_PLAN.md) - delivery sequence, task packages, and acceptance criteria
- [Multi-agent skills](./MULTI_AGENT_SKILLS.md) - role responsibilities and shared expectations

Use the following workflow when starting a task:

1. **Establish the baseline.** From the repository root, check `git status --short` and the current branch. Identify the new application's root, then inspect its relevant implementation and tests; architecture and plan documents describe the target, not proof that a feature already exists. Treat `svcl_backup_20261106` as read-only reference material, not the implementation baseline. Do not overwrite or discard existing work.
2. **Have a lead define the task.** State the user outcome, current behavior, scope, constraints, and acceptance criteria. The lead checks the architecture and development plan, identifies dependencies, and decides whether parallel work is worthwhile.
3. **Split only independent work.** Give each agent a bounded deliverable, an owner/role, allowed files or modules, dependencies, interface assumptions, and testable acceptance criteria. Name shared models, workflow states, authorization rules, and service interfaces that must be agreed with the lead first.
4. **Choose roles that match the work.** Use only the roles needed: lead/architecture for decomposition and integration; data-model, workflow/backend, security/authorization, frontend/workflow UX, QA/test, operations/integration, or clinical workflow reviewer. The role references are guidance, not a requirement to launch every role for every task.
5. **Avoid overlapping edits.** Assign separate files or clearly separated responsibilities. Coordinate shared contracts before parallel implementation; route conflicts and cross-cutting changes through the lead. For a small or tightly coupled change, keep implementation with one agent and use other roles for focused review.
6. **Integrate and verify.** Review each result against its acceptance criteria, inspect the combined diff, resolve contract mismatches, and run relevant tests/builds. Ask QA or another reviewer to focus on high-risk behavior such as authorization, audit history, retries, or result-release rules.
7. **Close the handoff.** Summarize changed areas, validation results, remaining risks, and unresolved clinic-policy questions. Do not invent clinical thresholds, retention periods, or authorization rules; record the question and its decision owner.

### Task handoff template

Use a separate copy for each agent:

```text
Outcome:
Scope and allowed files/modules:
Out of scope:
Dependencies and agreed interfaces:
Acceptance criteria:
Tests/checks to run:
Report back with:
```

For example, a lead might assign an independent form update to the frontend/workflow UX role and a related validation test to QA, while reserving changes to shared order states or authorization rules for explicit coordination before implementation.
