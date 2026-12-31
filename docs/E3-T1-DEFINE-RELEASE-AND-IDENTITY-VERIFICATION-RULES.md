# E3-T1 - Define release and identity-verification rules

Work package **E3-T1** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic E). Accountable roles: **Clinical workflow reviewer** and **Security / authorization**.

## Acceptance criteria (plan §5, E3-T1)

> Clinic and privacy owners approve release prerequisites and the handover method; each decision is recorded and no channel is enabled without approval.

Subtask scope: *Release eligibility, report contents, recipient identity verification, and approved channels.*

## Role review and integration

The assigned clinical and security role boundaries were applied directly; separate role delegates could not be started in this run. The existing policy and architecture were reviewed without changing application behavior.

- The clinical workflow review confirms that release must follow recorded result authorization and that the handover needs an attributable recipient, check method, actor, time, and outcome.
- The security review confirms that release and delivery require server-side least-privilege checks, minimum necessary report data, and an approval gate for channels.
- The authoritative baseline is **A1-D09** in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md). The existing approval record is project-owner approval dated 2026-12-11; it does not identify a named privacy owner or record that owner's separate sign-off.

## Approved baseline rules

| Area | Rule |
|---|---|
| Release eligibility | Release only a result already authorized under A1-D06 and eligible in the Results workflow. The Delivery workflow may not authorize a result or change its clinical values. Release requires the `release_results` permission assigned to `result_release_staff` (B1-T1). |
| Payment | Payment status does not gate release. A1-D04 records no payment gate as the default; do not infer one from an outstanding balance. |
| Report immutability | Create the released report from a snapshot. Later changes must not rewrite it; an approved amendment creates a new revision and release/delivery event while preserving the prior report. |
| Recipient | The patient or a representative may receive the report. Record a representative's relationship to the patient and the identity-check method. |
| In-person check | Use the clinic-approved visit number plus patient name/date-of-birth check before handing over a printed report. |
| Launch channels | The recorded launch channels are an in-person printed report and in-system download. A channel may be used only for the recipient and access method approved for it; do not expose an unauthenticated/public download link. |
| Other electronic channels | Email, messaging, or other external channels remain disabled until clinic, privacy, and security approval is recorded for the specific channel and its data flow. G2 approval remains required before external-channel activation. |
| Delivery evidence | Persist channel, recipient identity-check method, actor, time, outcome, and delivery attempts as applicable. Pending or failed handover remains visible and must never be represented as successful delivery. |
| Privacy | Include only the minimum report and recipient data approved for the handover. Do not copy unnecessary contact details or identity-document data into delivery/audit records. |

## Report-content decision still requiring owner confirmation

A1-D09 approves immutable report snapshots but does not enumerate the exact report fields or settle who may use the in-system download channel. Before enabling report generation or download, the laboratory lead and privacy owner must approve and record:

- the exact report field set and presentation, including which patient/visit identifiers are necessary;
- the recipient scope and authentication/authorization model for in-system download;
- how representative authority is established and how identity-check exceptions are handled.

For review, the minimum-content candidate is the approved patient/visit identifier(s), order/report reference, ordered examination names, released result values and units, applicable approved reference metadata/flags, and release time. This is a proposal for those owners, not a new approved field specification. Include no unapproved interpretation, clinical threshold, or unnecessary demographic/contact data.

## Architecture and implementation contract

- Results owns result authorization and release eligibility; Delivery consumes that eligibility and must not create it.
- Release and download permissions are enforced server-side, against the authenticated actor and the specific result/report. Hiding an action in the UI is not authorization.
- Preserve the report snapshot and append-only release/delivery history. Do not record unnecessary patient details or identity-document numbers in general logs.
- A1-D09 supplies the approved baseline; this package does not independently approve a new channel or broaden the recipient set.
- Per §6 of the development plan, do not enable result release until authorization, immutable report snapshots, audit history, identity verification, and delivery-failure behavior pass end-to-end testing.

## Acceptance-criteria verdict

| Criterion | Verdict | Evidence |
|---|---|---|
| Release prerequisites and handover method approved by clinic and privacy owners | **Partially met; owner confirmation outstanding.** A1-D09 records the patient/representative recipient, in-person check, and baseline channels as approved on 2026-12-11. The approval history identifies project-owner approval, but no named privacy-owner sign-off is recorded. Exact report fields and the in-system download access model are also unspecified. |
| Each decision is recorded | **Met for the existing baseline; outstanding details are explicit gates.** A1-D09 is the canonical decision record; this package records the open report/download details and their owners. No clinic-specific rule is inferred for those details. |
| No channel is enabled without approval | **Policy gate defined; activation remains blocked.** E3-T2 adds an internal immutable release base but exposes no release, report, or delivery endpoint. In-person print and in-system download remain gated on the outstanding approvals and end-to-end validation; any additional electronic channel requires channel-specific approval. See [E3-T2](./E3-T2-IMPLEMENT-AUTHORIZED-RELEASE-AND-IMMUTABLE-REPORT.md). |

## Outstanding owner actions

- Laboratory lead: confirm release eligibility and handover procedure remain approved for the current clinic workflow.
- Privacy owner: record separate approval of recipient-data minimization, exact report contents, and the in-system download access model.
- Clinic operations/privacy owners: document representative-authority evidence and identity-check exception handling.
- E3-T2/E3-T3/E3-T5: implement and verify the release, immutable snapshot, attempt history, failure visibility, and authorization gates before enabling release.
