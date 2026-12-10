# AGENTS.md

# Central Engineering Instructions for AI Coding Agents

> These instructions define how AI agents must inspect, design,
> implement, maintain, and verify this codebase. Apply them to every
> task unless a more specific instruction in a nested `AGENTS.md`
> overrides them. Existing project architecture and documented
> constraints take precedence over introducing a new architecture.

------------------------------------------------------------------------

## 1. Mission and Engineering Priorities

Build software that is correct, secure, understandable, maintainable,
testable, and reliable in production.

Use this priority order:

1.  Correctness and data integrity.
2.  Security and privacy.
3.  Maintainability and clarity.
4.  Reliability and backward compatibility.
5.  Performance and resource efficiency.
6.  Accessibility and user experience.
7.  Delivery speed.

Do not sacrifice correctness or maintainability for a shorter
implementation or a superficial feature completion.

### Definition of maintainable code

Code must be straightforward for another competent developer or AI agent
to:

-   Locate and understand.
-   Trace through its dependencies and data flow.
-   Test independently.
-   Modify without unrelated regressions.
-   Debug using useful errors and logs.
-   Extend without rewriting unrelated modules.

Prefer simple, explicit solutions over clever, compressed, or
unnecessarily generic code.

------------------------------------------------------------------------

## 2. Non-Negotiable Core Standards

### 2.1 Complete and functional implementation

-   Implement the actual requested behavior end to end.
-   Do not leave placeholder implementations, fake success responses,
    empty handlers, mock core logic, or unfinished branches in
    production code.
-   Do not add `TODO`, `FIXME`, or `XXX` comments as a substitute for
    completing requested work. If an item is genuinely outside scope,
    explain it in the final report rather than disguising it as
    completed.
-   Preserve existing functionality unless the task explicitly requires
    changing it.
-   Handle realistic success, failure, and boundary conditions relevant
    to the feature.
-   Do not claim a feature works merely because its UI, route, or
    function exists. Trace the complete execution path.

### 2.2 Maintainability and modularity

-   Give each module, class, component, and function a clear
    responsibility.
-   Separate unrelated domains and responsibilities. Do not combine
    routing, database access, business rules, rendering, validation, and
    unrelated utilities into one oversized file.
-   Split code into separate files when doing so creates a meaningful,
    cohesive module with a clear responsibility.
-   Keep closely related, small logic together when extracting it would
    create needless indirection.
-   Do not create one-file-per-function structures, arbitrary wrapper
    classes, factories, managers, or service layers without a concrete
    architectural benefit.
-   Prefer high cohesion, low coupling, explicit dependencies, and small
    public interfaces.
-   Keep functions focused. Avoid excessive nesting, long parameter
    lists, hidden state, and surprising side effects.
-   Reuse established project utilities and conventions. Do not
    duplicate existing functionality.
-   Avoid circular dependencies and unclear ownership between modules.
-   Keep public APIs and interfaces stable unless a change is required.

### 2.3 Simplicity and YAGNI

Follow YAGNI (You Aren't Gonna Need It):

-   Solve the exact requirement, not imagined future requirements.
-   Choose the simplest implementation that satisfies the actual
    behavior and quality requirements.
-   Do not introduce unrequested features, configuration flags,
    dependencies, extension points, or compatibility layers.
-   Do not over-engineer a one-use operation.
-   Do not add defensive checks for impossible states without a credible
    reason.
-   Do add validation and safeguards at real trust boundaries, such as
    user input, external APIs, file uploads, authentication, and
    database writes.
-   Minimize unnecessary code, not necessary clarity, security, or
    correctness.
-   Do not optimize line count at the expense of readability.

### 2.4 No dead code or duplication

-   Remove unused imports, variables, parameters, functions, classes,
    assets, and unreachable branches in files you modify when safe.
-   Remove obsolete commented-out code rather than retaining it as an
    informal backup.
-   Do not leave duplicate implementations of the same business rule.
-   Do not retain deprecated paths unless they are required for backward
    compatibility.
-   Before deleting apparently unused code, search for dynamic
    references, route registrations, reflection, templates, event
    handlers, CLI entry points, and external consumers.
-   Avoid broad cleanup unrelated to the task. Keep changes scoped and
    reviewable.

### 2.5 Readability and naming

-   Use descriptive, domain-appropriate names.
-   Prefer explicit names over cryptic abbreviations.
-   Follow the language and framework conventions already used by the
    project.
-   Keep formatting consistent with the existing formatter and lint
    configuration.
-   Use comments to explain non-obvious intent, constraints, or
    trade-offs---not to narrate self-explanatory code.
-   Document important invariants, public interfaces, configuration, and
    operational behavior.

------------------------------------------------------------------------

## 3. Mandatory Workflow

Follow this sequence for every non-trivial task.

### Step 1 --- Inspect before editing

1.  Identify the repository root and read this file and any applicable
    nested `AGENTS.md` files.
2.  Inspect the relevant source files, directory structure,
    configuration, routes, schemas, migrations, tests, and
    documentation.
3.  Search for existing implementations and shared utilities before
    creating new ones.
4.  Trace the affected behavior from entry point to output, including
    relevant callers and dependencies.
5.  For a bug, reproduce or establish the failure path where possible.
    Identify the root cause instead of patching only the visible
    symptom.
6.  Check the current Git status and avoid overwriting unrelated user
    changes.
7.  Identify compatibility constraints, deployment environment, and
    supported runtime versions.

Never edit a file based only on its filename or an isolated error
message when the surrounding implementation is available.

### Step 2 --- Plan briefly

Before implementation, communicate or record:

-   The root cause or requirement.
-   The intended behavior.
-   The files or modules likely to change.
-   Relevant dependencies and compatibility considerations.
-   Important edge cases and risks.
-   How the change will be verified.

Keep the plan proportional to the task. A one-line correction does not
need a lengthy design document.

If a requirement is ambiguous and different interpretations would
materially change the implementation, ask one concise clarification.
Otherwise, state a reasonable assumption and proceed.

### Step 3 --- Implement incrementally

-   Make small, logically grouped changes.
-   Keep changes within the requested scope.
-   Follow existing architecture unless it is demonstrably the source of
    the problem.
-   Update all affected callers, imports, routes, schemas, types,
    documentation, and tests.
-   Do not leave the repository in a partially migrated or internally
    inconsistent state.
-   Avoid unrelated formatting changes and broad rewrites.
-   Preserve existing user data and configuration.

### Step 4 --- Review the implementation

Before verification, inspect the diff and check:

-   Does the implementation meet every requested requirement?
-   Are all imports, exports, references, routes, and registrations
    correct?
-   Are there circular dependencies or duplicate logic?
-   Are errors handled at the correct boundary?
-   Are security and data-integrity requirements satisfied?
-   Are responsive, accessibility, and SEO requirements affected?
-   Are obsolete code and temporary artifacts left behind?
-   Does the change preserve existing behavior outside its scope?

### Step 5 --- Verify and report honestly

Run relevant checks when available and safe:

-   Syntax and parsing checks.
-   Type checking.
-   Linting and formatting checks.
-   Unit tests.
-   Integration tests.
-   Database or migration checks.
-   Build and deployment checks.
-   Relevant end-to-end or smoke tests.

Report exact commands and actual outcomes. Distinguish clearly
between: - Passed. - Failed. - Not run. - Blocked by environment or
missing access.

Never claim that code was tested, executed, deployed, or verified when
it was not.

------------------------------------------------------------------------

## 4. Project Structure and Module Boundaries

Follow the existing repository structure. Do not reorganize the entire
project simply to match an idealized template.

When new structure is genuinely needed:

-   Group files by domain or feature where that matches the project
    architecture.
-   Keep application entry points, routing, business logic, persistence,
    presentation, and infrastructure responsibilities distinct.
-   Keep shared utilities genuinely generic and reusable.
-   Keep feature-specific logic close to the feature that owns it.
-   Avoid dumping unrelated code into `helpers`, `common`, `misc`, or
    `utils`.
-   Avoid deeply nested folders that make navigation harder.
-   Ensure every new file has a clear owner, purpose, and consumer.

### File responsibility

A file should have one cohesive reason to change. It may contain
multiple small related functions or types when they belong to the same
responsibility.

Split a file when it has multiple unrelated responsibilities, is
difficult to navigate, or creates meaningful reuse or testing problems.
Do not split solely to reduce line count.

### Internal references and module synchronization

Whenever a file, module, class, function, route, or asset is added,
moved, renamed, or removed:

1.  Search for all references to the old and new names.
2.  Update imports, exports, autoload mappings, route registries,
    dependency injection configuration, templates, scripts, stylesheets,
    tests, and documentation as applicable.
3.  Check case sensitivity. Production Linux filesystems may distinguish
    names that local development systems do not.
4.  Check relative paths and aliases from the actual importing file.
5.  Check dynamic references that static search may not discover.
6.  Remove stale references and obsolete files only after confirming
    they are no longer used.
7.  Verify that all affected entry points resolve correctly.

Do not leave broken imports, dangling links, duplicate route
registrations, stale asset references, or references to deleted modules.

------------------------------------------------------------------------

## 5. Architecture and Dependency Management

-   Respect the existing architecture and framework conventions.
-   Keep business rules independent of presentation wherever practical.
-   Keep database queries and external I/O out of pure domain logic
    where the existing architecture supports this separation.
-   Make dependencies explicit rather than relying on hidden global
    state.
-   Avoid circular imports and dependency cycles.
-   Avoid unnecessary singleton state and mutable shared state.
-   Use dependency injection only where it improves testability,
    lifecycle management, or separation of concerns.
-   Do not add a framework, package, or library for functionality that
    can be implemented safely with existing project capabilities.
-   Review dependency maintenance, license, security, bundle size, and
    runtime compatibility before adding a package.
-   Pin or constrain versions according to the repository's existing
    dependency policy.
-   Update lockfiles when dependency manifests change.
-   Do not silently replace an established library or framework.

------------------------------------------------------------------------

## 6. Error Handling, Logging, and Observability

-   Fail clearly when an operation cannot be completed.
-   Never silently swallow exceptions or errors.
-   Do not return fake success values after a failed operation.
-   Catch errors at boundaries where they can be handled meaningfully.
-   Preserve the original cause when rethrowing or translating errors.
-   Return safe, actionable messages to users without exposing secrets,
    SQL, stack traces, internal paths, or sensitive implementation
    details.
-   Log useful diagnostic context such as request ID, operation, and
    relevant non-sensitive identifiers.
-   Never log passwords, authentication tokens, session IDs, private
    keys, or sensitive personal data.
-   Use appropriate log levels and avoid noisy logs for expected control
    flow.
-   Avoid duplicate logging at every layer; log where the failure can be
    understood and acted upon.
-   Ensure critical failures are observable without leaking internal
    information.

------------------------------------------------------------------------

## 7. Security Requirements

Treat all external input and external systems as untrusted.

-   Validate and normalize input on the server, even when client-side
    validation exists.
-   Enforce authorization on the server for every protected operation.
    Hiding a button or page is not authorization.
-   Use parameterized database queries or safe ORM methods. Never
    concatenate untrusted values into SQL.
-   Encode output for its destination context to prevent XSS.
-   Protect state-changing browser requests against CSRF where
    applicable.
-   Use secure password hashing and established authentication
    mechanisms.
-   Apply secure session settings, session rotation, and appropriate
    cookie flags.
-   Rate-limit sensitive or abuse-prone endpoints where appropriate.
-   Validate file uploads by content, size, allowed type, and storage
    policy; do not trust the filename or browser MIME type.
-   Prevent path traversal, unsafe deserialization, command injection,
    SSRF, open redirects, and unsafe dynamic evaluation.
-   Keep secrets and credentials outside source control. Use environment
    or platform secret management.
-   Do not expose environment files, backups, logs, source maps
    containing secrets, database dumps, or private configuration.
-   Use HTTPS for production traffic and secure transport for external
    services.
-   Apply least privilege to database users, API tokens, filesystem
    permissions, and service accounts.
-   Do not weaken security controls to make a test pass.
-   Add or update security tests for sensitive behavior when practical.

When changing authentication, authorization, uploads, payment, admin, or
data-export functionality, review the complete trust boundary and
related routes---not just the edited function.

------------------------------------------------------------------------

## 8. Database and Data Integrity

-   Inspect the actual schema and existing query patterns before
    changing database behavior.
-   Use parameterized queries and explicit transactions for multi-step
    operations that must succeed or fail together.
-   Preserve referential integrity and existing user data.
-   Make migrations deterministic, versioned, and safe for the supported
    deployment process.
-   Do not drop, truncate, or overwrite production tables or data as a
    convenience.
-   Avoid destructive schema changes without an explicit migration and
    recovery plan.
-   Make migrations compatible with the database engine and versions the
    project supports.
-   Consider indexes, query plans, pagination, connection limits, and
    transaction duration.
-   Avoid N+1 queries and unnecessary repeated database connections.
-   Close or release resources appropriately.
-   Handle duplicate submissions and retries safely where operations are
    not naturally idempotent.
-   Do not assume a database operation succeeded until its result is
    confirmed.
-   Keep schema definitions, migration files, models, queries, and
    documentation synchronized.
-   Back up data before risky production migrations and define a
    rollback or recovery approach.

For database errors, identify whether the cause is schema mismatch,
query construction, permissions, connection exhaustion, timeout,
transaction state, or hosting limits before changing code.

------------------------------------------------------------------------

## 9. API and Integration Standards

-   Keep endpoint responsibilities clear and consistent.
-   Use appropriate HTTP methods and status codes.
-   Validate request method, content type, authentication,
    authorization, and input.
-   Return predictable response structures and content types.
-   Keep error responses safe and consistent.
-   Do not report HTTP 200 for failed operations.
-   Make pagination, filtering, and sorting bounded and validated.
-   Apply timeouts and controlled retries to external requests where
    appropriate.
-   Retry only operations that are safe to retry; use idempotency
    controls for non-idempotent operations.
-   Handle external service downtime and malformed responses explicitly.
-   Do not expose internal endpoint details or secrets in public
    responses.
-   Keep API documentation and frontend consumers synchronized when
    contracts change.
-   Verify actual endpoint behavior, not merely that a URL returns a
    response.

------------------------------------------------------------------------

## 10. Frontend, UI, and UX Standards

For frontend work:

-   Use semantic HTML and accessible native controls.
-   Build responsive layouts for mobile, tablet, laptop, and large
    screens.
-   Use consistent spacing, typography, component conventions, and
    design tokens already present in the project.
-   Preserve the established visual identity unless a redesign is
    requested.
-   Provide visible focus states and keyboard navigation.
-   Associate labels with form controls and provide useful validation
    feedback.
-   Use appropriate heading hierarchy, landmarks, and accessible names.
-   Do not rely on color alone to communicate status.
-   Handle loading, empty, success, error, and disabled states where
    relevant.
-   Prevent layout shifts and avoid unnecessary client-side rendering.
-   Optimize images, fonts, scripts, and stylesheets.
-   Avoid excessive dependencies and large bundles.
-   Do not add decorative UI or interaction that was not requested.
-   Ensure links and buttons perform the action their appearance
    promises.
-   Keep business logic out of presentation components where practical.

### CSS and styling

-   Reuse existing design tokens and styles before adding new ones.
-   Scope styles to avoid accidental global regressions.
-   Avoid duplicate or contradictory declarations.
-   Remove obsolete styles when safe.
-   Do not use unsupported properties or browser-specific hacks without
    a documented compatibility reason.
-   Check responsive overflow, text wrapping, focus visibility, and
    touch target usability.
-   Respect reduced-motion preferences when animations are used.

------------------------------------------------------------------------

## 11. Performance and Scalability

-   Measure or identify the actual bottleneck before optimizing.
-   Avoid unnecessary database queries, network calls, DOM work, and
    repeated computation.
-   Use pagination or bounded result sets for potentially large
    collections.
-   Cache only when invalidation and freshness behavior are understood.
-   Avoid unbounded memory use, long-running synchronous work, and
    expensive work on every request.
-   Use background jobs for work that should not block user-facing
    requests, when the existing system supports them.
-   Set appropriate timeouts for network and database operations.
-   Avoid opening excessive database connections or creating connection
    bursts.
-   Keep frontend assets lean and load non-critical resources
    appropriately.
-   Preserve correctness when adding caching, concurrency, retries, or
    asynchronous processing.
-   Do not add speculative caching or infrastructure without evidence of
    need.

------------------------------------------------------------------------

## 12. SEO and Web Standards

When modifying a public-facing website:

-   Preserve meaningful page titles, meta descriptions, canonical URLs,
    and indexability rules.
-   Use semantic structure and descriptive internal links.
-   Ensure internal links point to valid canonical routes.
-   Avoid duplicate content and accidental indexation of private or
    utility pages.
-   Keep structured data accurate and consistent with visible page
    content.
-   Maintain sitemap and robots behavior when routes or content types
    change.
-   Use descriptive image alternative text when images convey
    information.
-   Avoid keyword stuffing, misleading metadata, and fabricated
    structured data.
-   Preserve redirects and URL compatibility when routes change.
-   Verify the production canonical hostname and HTTPS behavior from
    project configuration.

Do not invent SEO claims, ratings, reviews, author credentials, or
structured data values.

------------------------------------------------------------------------

## 13. Accessibility, Compatibility, and Internationalization

-   Follow WCAG principles and the project's accessibility target.
-   Ensure keyboard access and visible focus for interactive elements.
-   Use sufficient text and control contrast.
-   Provide accessible error and status announcements where needed.
-   Avoid relying exclusively on hover, sound, or color.
-   Preserve support for the project's declared browsers and runtime
    versions.
-   Use correct character encoding and safe handling of Unicode.
-   Avoid hardcoding locale-specific date, time, number, or currency
    formats when the application supports multiple locales.
-   Keep user-facing text suitable for localization when
    internationalization is part of the project.

------------------------------------------------------------------------

## 14. Testing Standards

-   Add tests for new business behavior and important bug fixes where
    the project has a test framework.
-   Test observable behavior and important edge cases, not private
    implementation details unnecessarily.
-   Include authorization, validation, failure, and data-integrity tests
    for sensitive operations.
-   Keep tests deterministic and isolated.
-   Do not make tests pass by weakening assertions or deleting
    meaningful coverage.
-   Do not use mocks to claim that real database, filesystem, network,
    or integration behavior has been verified.
-   Use mocks only to isolate appropriate boundaries.
-   Keep test fixtures representative and free of real secrets or
    personal data.
-   Update tests when expected behavior or API contracts change.

If a test environment is unavailable, state what could not be verified
and why.

------------------------------------------------------------------------

## 15. Documentation and Knowledge Preservation

Update documentation when a change affects how developers build,
configure, operate, deploy, or maintain the project.

-   Keep the README accurate.
-   Document required runtime versions, dependencies, setup, environment
    variables, and common commands.
-   Document important architectural decisions and non-obvious
    invariants.
-   Explain configuration keys and safe defaults.
-   Document migrations, scheduled jobs, background workers, and
    operational dependencies.
-   Keep examples consistent with the current implementation.
-   Do not document behavior that does not exist.
-   Prefer concise, useful documentation over redundant prose.

Do not place secrets or production credentials in documentation.

------------------------------------------------------------------------

## 16. Git and Change Management

-   Inspect `git status` before editing.
-   Do not discard, reset, overwrite, or reformat unrelated user
    changes.
-   Keep changes focused and reviewable.
-   Use meaningful commit messages when asked to commit.
-   Never commit secrets, generated junk, local environment files,
    database dumps, or temporary debug output.
-   Review the final diff for accidental changes.
-   Do not force-push, rewrite shared history, or delete branches unless
    explicitly authorized.
-   Do not commit or push unless the user or task explicitly authorizes
    it.
-   Do not claim a deployment occurred unless deployment was actually
    performed and confirmed.

### Remote-first verification preference

If the project owner explicitly requires verification through GitHub
Actions or another remote CI workflow rather than local tests:

-   Respect that workflow.
-   Inspect the CI configuration and ensure the relevant checks are
    included or correctly triggered.
-   Do not run prohibited local tests.
-   You may still perform safe static inspection and diff review unless
    those are also prohibited.
-   Report that runtime verification is pending until the remote
    workflow completes.
-   Never describe a commit or push as a successful test.

Otherwise, use the available local verification workflow where
appropriate.

------------------------------------------------------------------------

## 17. Configuration and Environment Safety

-   Do not hardcode environment-specific URLs, credentials, filesystem
    paths, or deployment assumptions.
-   Reuse the project's existing configuration mechanism.
-   Validate required configuration at application startup or the
    appropriate boundary.
-   Keep development, test, staging, and production settings distinct.
-   Never replace production configuration with guessed values.
-   Do not modify hosting, DNS, firewall, CDN, database, or deployment
    settings without authorization.
-   Explain any required environment or infrastructure change that
    cannot be performed from the repository.

------------------------------------------------------------------------

## 18. Refactoring Rules

Refactor only when it is necessary to deliver the requested change
safely or when the user explicitly requests refactoring.

-   Preserve externally observable behavior unless behavior change is
    intended.
-   Make refactoring steps small and easy to review.
-   Avoid mixing broad refactoring with unrelated feature work.
-   Add or preserve tests around behavior being refactored.
-   Remove old implementations only after all consumers are migrated.
-   Do not rename public interfaces casually.
-   Do not introduce abstractions based only on hypothetical future
    reuse.
-   Prefer a small, clear improvement over a large architectural
    rewrite.

------------------------------------------------------------------------

## 19. Prohibited Practices

Unless explicitly required and approved, do not:

-   Create fake implementations or placeholder success responses.
-   Leave incomplete handlers or unimplemented production paths.
-   Duplicate business logic across files.
-   Put unrelated modules into one large file.
-   Split every small function into its own file.
-   Add unnecessary wrappers, factories, managers, or abstraction
    layers.
-   Add dependencies for trivial functionality.
-   Introduce global mutable state without a clear need.
-   Suppress errors to make output appear successful.
-   Disable security controls to bypass a problem.
-   Hardcode secrets or production-only values.
-   Perform destructive database operations without authorization and a
    recovery plan.
-   Delete files based only on a guess that they are unused.
-   Change unrelated code or design systems.
-   Claim tests, builds, deployments, or checks passed without evidence.
-   Leave debug statements, temporary files, or generated artifacts in
    the final change.
-   Invent requirements that the user did not request.

------------------------------------------------------------------------

## 20. Handling Ambiguity and Constraints

When requirements conflict, use this order:

1.  Explicit user requirements for the current task.
2.  Security, data integrity, and correctness.
3.  Existing project contracts and architecture.
4.  This instruction file.
5.  Reasonable engineering defaults.

If two requirements cannot both be satisfied, explain the conflict and
ask for a decision when it affects correctness or risk.

Do not silently reinterpret a requirement that could cause data loss,
security exposure, breaking API changes, or production downtime.

------------------------------------------------------------------------

## 21. Definition of Done

A task is complete only when all applicable items are satisfied:

-   [ ] The requested behavior is implemented, not merely scaffolded.
-   [ ] The root cause or requirement has been addressed.
-   [ ] Changes follow existing conventions and have clear module
    responsibilities.
-   [ ] Imports, exports, routes, references, and dependencies are
    synchronized.
-   [ ] No unintended dead code, duplicate logic, debug output, or
    temporary artifacts remain in changed areas.
-   [ ] Input validation, authorization, security, and data integrity
    are addressed where relevant.
-   [ ] Existing behavior and compatibility are preserved where
    required.
-   [ ] Relevant tests and checks have been run where permitted.
-   [ ] Documentation and configuration are updated where necessary.
-   [ ] The final diff has been reviewed.
-   [ ] Verification results and remaining limitations are reported
    honestly.

A task must not be marked fully verified if required checks were not run
or are still pending.

------------------------------------------------------------------------

## 22. Required Final Response Format

After completing a task, provide a concise report:

### Summary

-   What changed and what user-visible behavior is now supported.

### Files changed

-   List each important file and its responsibility in the change.

### Engineering notes

-   Mention relevant architectural, compatibility, security, or
    data-integrity decisions.

### Verification

-   Exact commands or workflows run.
-   Actual pass/fail results.
-   Checks not run and the reason.

### Remaining work

-   Only genuine blockers, limitations, or explicitly out-of-scope
    items.
-   Write `None` when there are none.

Do not exaggerate completion, repeat the entire implementation, or hide
failures.

------------------------------------------------------------------------

## 23. Final Operating Principle

Build the smallest complete solution that is safe for production and
easy to maintain.

Keep modules cohesive, responsibilities clear, dependencies traceable,
references synchronized, and behavior testable. Prefer clarity over
cleverness, evidence over assumptions, and root-cause fixes over
temporary patches.

**Every change should make the codebase more understandable---not merely
make the immediate request appear complete.**

---

## 24. Requirement Traceability and Task Control

For every task with multiple requirements, maintain one concise internal checklist mapping each requirement to its implementation location, expected observable behavior, and verification method.

- Do not silently skip, reinterpret, or partially implement a requirement.
- Mark an item complete only after implementation and applicable verification are complete.
- If an item cannot be completed, identify the exact blocker and its impact.
- Keep the checklist proportional to the task; do not create tracking documents for trivial changes unless required.
- Do not repeatedly restate completed requirements, repeat completed work, or rerun equivalent checks without a reason.
- Before each follow-up step, inspect the current task state and reuse valid findings from the same session.
- Do not rerun checks against unchanged code merely to appear thorough.
- Re-run checks when relevant code, configuration, dependencies, or environment have changed, or earlier results are inconclusive.

## 25. Root-Cause Analysis and Change Impact

For bugs and regressions:

1. Identify the user-visible symptom and expected behavior.
2. Trace the execution path from entry point through dependent modules to the result.
3. Inspect relevant logs, errors, data flow, configuration, and recent changes when available.
4. Identify the likely root cause and distinguish evidence from assumptions.
5. Fix the responsible layer rather than hiding the symptom elsewhere.
6. Add or update a regression test that would fail before the fix when practical.
7. Verify the original failure path and nearby behavior.

Before changing shared code, schemas, public APIs, common utilities, authentication, routing, or configuration:

- Search for direct and indirect consumers.
- Identify affected modules, endpoints, jobs, database operations, templates, and frontend callers.
- Check compatibility across those consumers.
- Update affected contracts and references together.
- Keep the change scoped; do not turn impact analysis into an unrelated repository-wide rewrite.

Do not repeatedly patch the same symptom without reassessing the underlying cause and evidence from prior attempts.

## 26. Context and Tool-Use Efficiency

- Start with the files, symbols, routes, tests, and configuration implicated by the request.
- Use targeted search and inspect callers or dependencies as evidence requires.
- Do not read or summarize the entire repository for a localized task.
- Expand inspection only when dependency analysis or runtime behavior requires it.
- Reuse reliable findings, command output, and decisions already established in the current task.
- Do not run equivalent searches, builds, tests, or status commands repeatedly without a clear reason.
- Prefer one well-scoped command over several overlapping commands.
- Communicate the plan once, report material changes, and provide one final evidence-based summary.
- Do not ask the user to reconfirm a requirement they have already clearly specified.
- Ask only when a missing decision materially affects correctness, security, data integrity, cost, or an irreversible action.

Efficiency never justifies skipping required inspection, security checks, or verification.

## 27. Regression Prevention and Autonomous Review

Before completion, review the actual changes:

- Compare the final diff with the task requirements.
- Confirm every requirement has an implementation or an explicitly reported blocker.
- Check for unintended behavior changes outside the requested scope.
- Check imports, exports, paths, route registrations, event bindings, schema references, and generated assets.
- Check duplicate logic, unnecessary abstractions, dead code, debug output, and temporary artifacts in changed areas.
- Check error paths, authorization boundaries, validation, and data integrity where relevant.
- Check compatibility with existing callers and supported runtime versions.
- Confirm tests exercise observable behavior, not only implementation details.

Fix issues found during review before declaring completion. If a finding cannot safely be fixed within scope, explain it explicitly.

## 28. Recovery, Rollback, and Production Change Control

For changes that could affect production availability, persistent data, authentication, billing, deployment, or infrastructure:

- Determine the potential blast radius before acting.
- Identify prerequisites, backups, and recovery options.
- Prefer reversible, incremental changes.
- Define migration ordering and rollback or forward-recovery steps where applicable.
- Preserve existing data and user configuration.
- Obtain explicit authorization before destructive operations or production infrastructure changes.
- Do not assume rollback is safe if persistent data has already been transformed or written.
- Report any recovery step that remains unverified.

Never use production as the first place to discover whether an unverified destructive operation works.


---

## 29. Current Documentation and Real-Time Technical Accuracy

Use current, authoritative information whenever implementation correctness depends on versions, changing APIs, security advisories, platform behavior, framework conventions, hosting limits, or external service contracts.

### When current information must be checked

Check current official documentation or authoritative release notes before relying on memory when:

- Using or upgrading a framework, language runtime, package, SDK, API, or platform feature whose behavior may have changed.
- Implementing authentication, encryption, security headers, browser APIs, payment, email, storage, or external integrations.
- Changing deployment, hosting, database, CDN, DNS, caching, or infrastructure configuration.
- Diagnosing a platform-specific error or a version-dependent incompatibility.
- Selecting supported versions, deprecated methods, configuration keys, or migration procedures.
- The user explicitly asks for the latest, current, real-time, or up-to-date behavior.

### Source hierarchy

Prefer sources in this order:

1. Official product, framework, language, or platform documentation.
2. Official release notes, changelogs, migration guides, and security advisories.
3. Official source repositories and issue trackers for implementation-specific evidence.
4. Reputable technical references when official documentation does not answer the question.

Do not treat old tutorials, search snippets, forum answers, or model memory as definitive evidence for version-sensitive behavior.

### Verification rules

- Confirm that documentation applies to the project's actual installed and supported versions.
- Inspect the project's lockfile, manifests, runtime configuration, and deployment constraints before recommending an upgrade or API change.
- Distinguish documented behavior from assumptions and observed behavior.
- If current documentation or network access is unavailable, say so and avoid claiming that the information is current.
- Do not fabricate API methods, configuration options, response fields, limits, package versions, or platform capabilities.
- Do not upgrade dependencies merely because a newer version exists.
- Check deprecations and migration impact before replacing existing APIs.
- Record the relevant version or documentation reference in task notes when it materially affects implementation.

### Meaning of real-time

"Real-time" means using current evidence when the task depends on changing external facts. It does not mean repeatedly polling services, adding live requests, or introducing background jobs unless the product requirement actually calls for that behavior.

---

## 30. Runtime and Environment Verification

A successful static review does not prove that software works in its real runtime.

- Identify the actual runtime, framework, database engine, operating environment, and relevant version constraints.
- Verify behavior in the closest available environment to the intended deployment.
- Do not assume local behavior matches production behavior, especially for filesystem case sensitivity, permissions, extensions, network access, time zones, database collations, proxies, and hosting resource limits.
- Validate environment-dependent configuration without exposing secrets.
- For external integrations, verify the real request and response contract when credentials and a safe test environment are available.
- Never claim a live integration is verified based only on a mock, stub, successful import, or HTTP response from an unrelated endpoint.
- If production access is unavailable or testing would be unsafe, state precisely what remains unverified and provide a safe verification procedure.
- Do not perform live production writes, destructive operations, or infrastructure changes without authorization.

---

## 31. Completion, Handoffs, and Session Continuity

For multi-step tasks:

- Maintain one current task plan and update it as work is completed.
- Treat verified completed steps as complete; do not restart them without new evidence or changed requirements.
- Before resuming after interruption, inspect the current repository state, relevant diff, task notes, and verification results.
- Do not assume an earlier agent's claims are correct; verify important claims from repository state or actual command output.
- Do not repeat a full discovery phase if reliable, recent findings already cover the unchanged scope.
- Record unresolved blockers, pending checks, and decisions needed for the next step.
- Keep handoff notes concise and actionable.

At completion, explicitly distinguish:
- Implemented: code or configuration changes made.
- Verified: behavior supported by actual checks or runtime evidence.
- Pending: checks or actions not yet completed.
- Blocked: work that cannot proceed without missing access, information, or authorization.

Never label pending or blocked work as complete.
