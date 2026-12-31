---
description: Record how a change was made (an import, a console command, a Messenger message, a tool of an AI agent) in audit entries with BlameContextStack and the Messenger middleware.
---

# Blame Context

> **Record how a change was made: an import, a console command, a Messenger message, an AI agent…**

A blame context is written in the `via` key of the `blame` JSON of every audit entry, next to the user, and the
viewer shows it as a badge after the author (`via import · Import batch #42`). See the core
[Blame Context](https://damienharper.github.io/auditor-docs/auditor/configuration/blame-context) page for the model.

## 🧭 Pushing a context

The bundle exposes the stack of the auditor configuration as an autowirable service
(`DH\Auditor\Blame\BlameContextStack`, alias `dh_auditor.blame_context_stack`):

```php
use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;

final readonly class ProductImporter
{
    public function __construct(
        private BlameContextStack $blameContextStack,
        private EntityManagerInterface $entityManager,
    ) {}

    public function import(Batch $batch): void
    {
        $this->blameContextStack->run(
            new BlameContext('import', 'Import batch #'.$batch->id, ['file' => $batch->file]),
            function () use ($batch): void {
                // ... create or update products ...
                $this->entityManager->flush();
            },
        );
    }
}
```

The service is tagged `kernel.reset`: the stack is emptied between two messages of a Messenger worker and
between two requests of a FrankenPHP or RoadRunner worker, so a context left behind does not leak.

## 🖥️ Console commands

Every command runs in a `console` context labelled with the command name: its audit entries get
`"via": {"type": "console", "label": "app:import-users"}`. The [console user provider](user-provider.md#-console-commands)
is unchanged: the command name is still the blamed user.

## 📨 Messenger

The `dh_auditor.messenger.blame_context_middleware` middleware blames the changes made by a worker on the user who
dispatched the message. It is opt-in: add it to your buses.

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        buses:
            messenger.bus.default:
                middleware:
                    - dh_auditor.messenger.blame_context_middleware
```

- On dispatch, it adds a `DH\AuditorBundle\Messenger\BlameStamp` with the current user (the user of the current
  blame context, or else the one returned by the user provider): its identifier, name and class, and its impersonator,
  if any.
- When a worker handles the message, the handlers run in a `messenger` context labelled with the message class
  (`"via": {"type": "messenger", "label": "App\\Message\\ImportProducts", "data": {"transport": "async"}}`) and the
  stamped user is blamed instead of the worker command.

Messages handled synchronously are not affected: they keep the context and the user of the code that dispatched them.

## 🤖 AI agents

With [Symfony AI](https://symfony.com/doc/current/ai/index.html), the tools of an agent run in an `agent` context: a
change made by a tool is attributed to the agent, and the person it acts for stays the blamed user. Nothing to
configure: the bundle decorates the toolbox of each agent declared under `ai.agent`.

```json
{
  "username": "julie",
  "via": { "type": "agent", "label": "support", "data": { "tool": "refund_order", "call": "call_8f2", "run": "0197…" } }
}
```

| Key | Holds |
|---|---|
| `label` | Name of the agent (its key under `ai.agent`) |
| `data.tool`, `data.call` | Name of the tool, and identifier of the call given by the model |
| `data.run` | Identifier of the conversation (`MessageBag::getId()`), the same for all the changes its tools make, those of the subagents included. See the [limits](#limits) |

- Everything a run changed can be reverted at once, with
  `bin/console audit:revert --agent-run=<run>` ([`audit:revert`](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/commands#-auditrevert)).
- The viewer tells « Agent “support” (for julie) changed the status… », and the `agent` origin filters these actions.
- The arguments of the tools are not written: they may hold personal data. The changes are in the diff.
- An agent that runs in a worker blames the user who dispatched the message, with the
  [Messenger middleware](#-messenger).
- A toolbox you build yourself is not known to the bundle. Declare it as a service tagged `ai.toolbox`, with the name of
  its agent:

```yaml
# config/services.yaml
services:
    app.support_toolbox:
        class: Symfony\AI\Agent\Toolbox\Toolbox
        # …
        tags:
            - { name: ai.toolbox, name: support }
```

**Agents outside of your application** (Claude, ChatGPT, an IDE…) reach it through your own MCP server or API. Push the
context where the call comes in, with the name of the client your authentication tells:

```php
use DH\Auditor\Blame\BlameContext;

#[McpTool(name: 'refund_order')]
public function refund(string $orderId): string
{
    return $this->blameContextStack->run(
        BlameContext::agent($this->client->getName(), tool: 'refund_order'),
        fn (): string => $this->refunds->refund($orderId),
    );
}
```

### Limits

- **Symfony AI is not stable yet**: what the bundle reads of it may change before 1.0. With `symfony/ai-agent`
  1.0.0-BETA1, the run is written since auditor-bundle 8.5.1; the entries written before have none, and none is added to
  them.
- **The run is the conversation, not one question.** An application that goes on with the same `MessageBag` id (a message
  store) keeps the same run: `audit:revert --agent-run` then reverts what the agent changed for the previous questions
  too. Check the plan with `--dry-run`, or give the ids of the actions instead.
- **Some calls have no run**: those that a later request executes once a person approved them, and those of a platform
  that does not dispatch the events of Symfony AI, such as an answer read from its cache platform. The agent, the tool
  and the call are written.
- **A multi-agent starts a conversation of its own** for the agent it hands the question to: the changes made for one
  question share a run, which is not the id of the `MessageBag` you gave. Read it in the entry.
- **A tool must flush its own changes.** The context is the one in force at the flush: changes that a tool leaves for a
  flush made after it returned are attributed to the user alone. The other way round, what was waiting for a flush when
  the tool makes one is attributed to the agent.
- **What a message changes later is not attributed to the agent.** With the [Messenger middleware](#-messenger), a message
  dispatched by a tool blames the user, in the `messenger` context of the worker.
- **A toolbox that is not tagged is not known.** Its changes are told as made by the user alone (see above).
- **Agents outside of your application are not detected.** Without the context above, their changes are those of the user
  or of the API client.

The [limits of the attribution](https://damienharper.github.io/auditor-docs/auditor/configuration/blame-context#limits-of-the-attribution)
that do not depend on Symfony apply too: direct queries, approvals, no filter by agent.

## 📖 Reading it back

```php
$entry->via; // ['type' => 'import', 'label' => 'Import batch #42', 'data' => ['file' => 'products.csv']]
```

Exports (`/audit/export`, `audit:export`) carry it in the `blame_via` field.
