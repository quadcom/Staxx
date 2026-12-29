# AI assistants

<!-- index: 23 | letting an AI assistant such as Claude look at, run, create and change your stacks through MCP, and what it can never do. -->

[StaXX guide](README.md) › AI assistants

An AI assistant on your home network can look at your stacks, start and stop them, and create or change
them for you. It connects through MCP, the common way assistants use outside tools. You turn it on and
choose what it may do on the [Integrations tab](settings-integrations.md#ai-assistants-mcp) in **Settings**.

## The short version

1. Open **Settings**, then **Integrations**, and find **AI assistants (MCP)**.
2. Turn on **Let an AI assistant on my home network use StaXX**, tick what it may do, and press **Save**.
3. Give your assistant the **Address** and the **Token**. For Claude Code, press **Copy** beside
   **Connect Claude Code** and paste the line into a terminal.
4. Ask the assistant something, such as "which of my stacks need an update?"

## Turning it on

![The Settings window on the Integrations tab, scrolled to the bottom: the end of the Let other programs call StaXX box, the AI assistants (MCP) box switched on under it, and the Feedback board box last](../images/guide/settings-integrations-calling.png)

![The AI assistants (MCP) box: the switch turned on, Look ticked with Start, stop and update and Create and change stacks also ticked, the Address ending in /mcp, the Token with Copy and Replace, and the Connect Claude Code line with its own Copy button](../images/guide/settings-integrations-assistants.png)

| Tick | The assistant can |
|---|---|
| **Look** | List your stacks and apps with their state, health and waiting updates. Read compose files, logs and History. Search Community Applications. See which ports and networks are in use. |
| **Start, stop and update** | Start, stop, restart, recreate and update a stack or one app in it, and ask for an update check. |
| **Create and change stacks** | Create a stack, edit its compose or override file, set a value in its `.env`, put a History version back, move, rename or remove a stack, make a folder, and choose what starts at boot. |

Tick only what you want it to do. Unticking one takes effect as soon as you press **Save**.

The assistant has to run on a device on your home network. One that runs on a website cannot reach it.

## Asking for things

Ask in your own words. The assistant picks the steps.

- "Why did my photo app stop last night?"
- "Create a stack for a recipe manager in the Home folder. Use a free port."
- "Set the time zone to Europe/London in every app in the Media folder."
- "Undo the last change to the photos stack."

Read what the assistant proposes before you agree to it. A changed stack takes on its new settings the
next time it is started or restarted.

## What it can never do

An assistant cannot add a setting that reaches the server itself. StaXX refuses the change and names the
setting. Add it yourself in [the editor](the-stack-editor.md) if you want it.

| Setting | Examples |
|---|---|
| Control of Docker or the server | The Docker socket, privileged mode, extra system powers, sharing the server's processes |
| Folders outside your shares | Anything outside `/mnt`, the whole of `/mnt`, a whole pool, or StaXX's own data store |
| Hardware | Any device except a graphics card |
| Files from outside the stack | An `env_file`, `include` or `extends` naming a file in another folder |

If you have given an app one of these settings yourself, an assistant can move that app to another
version, or change its ports, labels and networks. It cannot change what the app runs.

It also cannot open a terminal in a container, change StaXX's settings, see your tokens, or delete
images, volumes or app data.

## Undoing a change

Each change to a compose file is a version in [History](editor-history.md), named **By an AI assistant**.
Put an earlier one back from there. A removed stack is kept as a zip in the archive; see
[removing a stack](removing-a-stack.md). A change to a `.env` value has no version, so
keep a note of the old one.

## Passwords and privacy

What the assistant reads goes to the company that runs it. Values in `.env` are never sent. In a
compose file, a value whose name looks like a password, token or key is sent as `[hidden]`. StaXX can
miss one with an unusual name, and it does not check logs. Leave **Look** unticked if your logs hold
something you would not share.

The token crosses your network unencrypted. If someone else may have it, press **Replace** and give your
assistant the new one.

## Recent calls

Everything an assistant does is listed under **Recent calls**, in the **Let other programs call StaXX**
box, with the time, the device, the tool, the stack and how it went.

## Terms used here

Any word you are not sure of is in the [glossary](../glossary.md).

Back to [the StaXX guide](README.md).
