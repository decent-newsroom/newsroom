# Event workspace agent workflows

The optional Copilot CLI extension coordinates a change to one event preview or one place where previews appear. For an example involving repeated references in a reading list, see [Reviewing a change to an event preview](../Magazine/Foundations/event-workspace-workflows.md).

## Workflows

| Registered name | Choose it when | Procedure |
|---|---|---|
| `event-workspace-migrate-surface` | An existing page, embed or inventory should use shared previews | [Migrate an event surface](../../.agents/skills/migrate-event-surface/SKILL.md) |
| `event-workspace-add-viewer` | One event type or group of children needs a display mode | [Add an event viewer](../../.agents/skills/add-event-viewer/SKILL.md) |

Supply a single non-empty line in `target` (maximum 200 characters) and optional `notes` (maximum 4,000 characters). The [workflow implementation](../../.github/extensions/event-workspace/workflows.mjs) rejects other fields. For example, a request for one hypothetical viewer could use this input.

```json
{
  "target": "Compact title view for the children of a reading list",
  "notes": "Retain the original sequence, duplicate occurrences and missing entries."
}
```

Check whether the requested display already exists before starting. Avoid overlapping changes in the same worktree. Review each result before selecting another target.

## Activation

The [repository extension](../../.github/extensions/event-workspace/extension.mjs) registers both workflows through the Copilot SDK. It runs in the agent host with local permissions. Review the extension and trust the checkout before enabling it.

In Copilot CLI, enable experimental features with `copilot --experimental` or `/experimental on`. Start a fresh session with repository extensions enabled and ask which dynamic workflows are available. Confirm that both names above appear before requesting a run. If they are absent, check the host's extension and repository configuration discovery settings. A session with extensions disabled cannot register these workflows from the checkout alone.

See GitHub's [dynamic workflow instructions](https://docs.github.com/en/copilot/how-tos/use-copilot-agents/use-dynamic-workflows) and the [SDK extension guide](https://github.com/github/copilot-sdk/blob/main/nodejs/docs/extensions.md) for host setup.

## Gates and results

The [reviewer](../../.github/agents/event-workspace-reviewer.agent.md) starts with a read-only preflight. It must supply evidence for seven checks. Read the [contract](../../.agents/skills/event-workspace-contract/SKILL.md) and [design proposal](../Reader/event-workspace-iteration-plan.md) alongside the implementation.

| Check | Evidence to collect |
|---|---|
| `one_target` | A single named surface or viewer with a clear boundary |
| `shared_contract` | The [identity and source records](../../src/Dto/EventWorkspace/) can represent the requested input |
| `generic_preview` | [EventPreview](../../src/Twig/Components/Molecules/EventPreview.php) can present readable event data without generated article HTML |
| `references` | Ordered, repeated and missing references retain their positions. An exact revision stays distinct from a request for the latest version. |
| `source_adapter` | The [source adapter](../../src/Service/EventWorkspace/EventWorkspaceSourceAdapter.php) provides the required shared operations. Check the actual source type and call site. |
| `access_policy` | The caller authorises the source and the [target resolver](../../src/Service/EventWorkspace/TargetPreviewResolver.php) or applicable specialist checks each target before exposing metadata. |
| `worktree` | Existing staged, unstaged and untracked changes can be distinguished and preserved. |

The adapter is a concrete read-only class. It assumes the caller has already checked source access. The resolver handles a bounded set of kinds and returns [typed results](../../src/Dto/EventWorkspace/EventWorkspaceResolutionResult.php). Its public kind list excludes long-form articles. Inspect the target's own authorisation path. If a prerequisite cannot be demonstrated, preflight blocks the run before implementation.

The [implementer](../../.github/agents/event-workspace-implementer.agent.md) reports changed paths and runs relevant Docker checks. The reviewer independently inspects the change and repeats validation. Actionable findings allow one fix and one fresh review of the same target. Neither agent should commit the change or start another target.

| Result | Interpretation |
|---|---|
| `verified` | Implementation and final review reports satisfy the checks, with no outstanding findings. Inspect the diff and evidence before accepting the change. |
| `blocked` | A prerequisite or required report could not be established. Check the phase and working tree, since a later block can leave edits in place. |
| `changes_requested` | Findings remain after the allowed correction and re-review. Address them before expanding the scope. |

Each successful validation report needs a relevant passing test and evidence for every command, all run through Docker. Reported application asset changes also require a passing `asset-map:compile` in the implementation and review checks. Missing, failed or skipped checks cannot establish a pass.

The reviewer has execution tools. Its read-only role depends on following the instructions. A resumed run can reuse earlier reports. If the files change while a run is paused, cancel it and begin again with current evidence.

## Extension checks

With the Node image available, run the [orchestration tests](../../.github/extensions/event-workspace/workflows.test.mjs) from the repository root in PowerShell.

```powershell
docker run --rm --network none --mount "type=bind,source=${PWD},target=/workspace,readonly" --workdir /workspace node:22-alpine node --test .github/extensions/event-workspace/workflows.test.mjs
```

These tests simulate agent reports and registration. Check live discovery separately. For target behaviour, start with the [resolver tests](../../tests/Unit/Service/EventWorkspace/TargetPreviewResolverTest.php) and run the relevant application tests in the PHP container as described in the [development guide](development.md#validation).
