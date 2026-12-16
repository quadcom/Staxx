# Webhooks

<!-- index: 21 | calling a web address of your own when an app updates, stops, starts or is recreated, so another machine can react. -->

[StaXX guide](README.md) › Webhooks

A webhook calls a web address you choose when something happens to an app: an update installed, the
app stopping, a new container taking its place. Use it to let another machine react, such as a
worker that has to run the same version as the server.

Each app has a **Webhooks** box in the editor, under its update settings. The **Stack** section has
one more for every app in the stack, and [the Integrations tab](settings-integrations.md#webhooks)
has one for the server itself.

## The short version

1. Open the stack in the editor and find **Webhooks** under the app, or inside the **Stack** section
   for every app in the stack.
2. Press **+ Add a webhook**, choose the event and type the address.
3. Press **Make a secret**, then **Copy**, and paste it into the program that receives the calls.
4. Press the paper plane to send a test call, then press **Save**.

## A webhook line

![One app's Webhooks box in the editor: the Secret line reading ******** with Replace and Remove, two lines, both ticked on, one set to Installed and one to Failed, each with an address on 192.168.1.20 ending ?reason=installed and ?reason=failed, a green tick after the first address, a paper plane and a cross at the end of each line, and the + Add a webhook button](../images/guide/webhooks-editor.png)

Each webhook is one line, and calls one address for one event.

| Part | What it does |
|---|---|
| Tick | On, the address is called when the event happens. Off, the line is kept but never called. |
| Event | The event that calls this address. The list is under [Events](#events). |
| Address | The web address called, starting with `http://` or `https://`. Anything after a `?` is sent as you typed it, so each line can tell the receiver why it was called, as in `?reason=installed`. |
| ✓ or ⚠ | How the last call went. Point at it to see when it was and what the receiver answered. |
| Paper plane | Sends a test call to the address now. |
| **×** | Removes the line. |

To call one address for two events, add two lines with the same address.

The lines are saved in the stack's file, under the app's `x-unraid` block, so the file and the form
always agree:

```yaml
x-unraid:
  webhooks:
    - event: installed
      url: http://192.168.1.20:9123/worker?reason=installed
    - event: failed
      url: http://192.168.1.20:9123/worker?reason=failed
      enabled: false
```

## Events

| Event | Called when |
|---|---|
| **Installed** | An update has been installed and the app is running again. |
| **Failed** | An update could not be installed. |
| **Found** | A newer version of the app is available. |
| **Pinned** | The weekly reminder that the app is pinned to one version and is not being updated. |
| **Stopped** | The app stops, whether a person stopped it or it stopped by itself. |
| **Started** | The app starts. |
| **Restarted** | The app restarts. |
| **Recreated** | The app is replaced by a new container, after an update, a saved change or a rebuild. |
| **Unhealthy** | The app's health check starts failing. |
| **Healthy again** | The app's health check passes again. |
| **Stuck restarting** | The app keeps restarting on its own. |

**Stopped**, **Started**, **Restarted**, **Recreated** and the health events can arrive up to a minute
after the change. A stop and a start inside the same minute arrive as **Restarted**. Nothing is sent
while the Appdata Backup plugin is running.

## The secret

Each **Webhooks** box has one secret. Press **Make a secret**, then **Copy**, and paste it into the
program that receives the calls. The secret is shown only until the editor closes; after that the
line reads `********`. **Replace** makes a new secret, and **Remove** stops signing the calls. StaXX
keeps the secret itself, never in the stack's file.

## What StaXX sends

Each call is a `POST` with a JSON body. Every key is always there; one with nothing to say is empty.

| Key | Holds |
|---|---|
| `event` | The event, or `test` for a test call. |
| `stack`, `service`, `container` | Which stack and app it is about. |
| `image` | The app's image. |
| `version`, `previousVersion` | The version the image gives itself, after and before an update. |
| `digest`, `previousDigest` | The exact image build, after and before an update. |
| `by` | For **Stopped**: `person` or `itself`. |
| `reason` | A sentence saying what went wrong, for **Failed** and for an app that stopped by itself. |
| `time` | When it happened, in UTC. |
| `staxx` | The StaXX version that sent it. |

Two headers come with it: `X-StaXX-Event`, the event again, and, when the box has a secret,
`X-StaXX-Signature`. The signature is `sha256=` followed by the HMAC-SHA256 of the body, made with the
secret. The receiver makes the same value from the body and its copy of the secret, and accepts the
call only when the two match.

StaXX tries each call three times over about a minute. When all three fail, it tells you in an Unraid
notification, and the line shows ⚠.

## Terms used here

Any word you are not sure of is in the [glossary](../glossary.md).

Back to [the StaXX guide](README.md).
