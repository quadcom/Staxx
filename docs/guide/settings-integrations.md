# Integrations tab

<!-- index: 85 | Docker Hub sign-in, your own registries, StaXXCrypt, connecting to Nginx Proxy Manager and Pi-hole, error explanations, webhooks, calls from other programs and AI assistants, and the feedback board. | parent: settings.md -->

[StaXX guide](README.md) › [Settings](settings.md) › Integrations tab

This tab, in **Settings**, holds sign-in details for Docker Hub, your own image registries, the
StaXXCrypt hashing container, and the Proxy and DNS connection to Nginx Proxy Manager and Pi-hole. It
also holds the Error explanations switch, the server's own webhooks, the two boxes that let other programs
and AI assistants use StaXX, and your connection to the feedback board.

![The Integrations tab in full: the Docker Hub access box with its Username and Access token fields, the Registries you run yourself box with its address field and Add button, and the StaXXCrypt hashing container box with its dropdown, its state line, the four password formats each marked passes, the What is inside it list and the Show the recipe link](../images/guide/settings-registries-tab.png)
![The lower part of the Integrations tab: the Proxy and DNS box holding the Nginx Proxy Manager box with a greyed-out QUIC switch, the Pi-hole box, the Allow insecure connections switch and the Test connection button, then the Error explanations switch, the Webhooks box, the Let other programs call StaXX box, the AI assistants (MCP) box, and the Feedback board box reading Connected as Alex with a Disconnect button](../images/guide/settings-integrations-proxy.png)

## Docker Hub access

| Setting | What it does |
|---|---|
| Docker Hub username | Signs StaXX in to Docker Hub when it checks your images for updates. Signed out, Docker Hub allows this server about ten checks an hour; signed in, about a hundred. Leave it blank to stay signed out. |
| Docker Hub access token | The second half of signing in. Make one in Docker Hub's own account settings, under Security → Personal access tokens, choosing the **read-only, public repositories** permission. Even a leaked token could only look, never change or delete anything. It is stored in StaXX's settings inside the data store, where only the server's administrator can read it. Leave both boxes blank to sign out. |

## Registries you run yourself

If you run your own image registry at home, add its address here so StaXX can check it for
updates even though it has no public security certificate, or none at all. Only ever add a
machine you control. Type its address the way it appears in an image name and press **Add**;
remove one with its cross. A password is never sent to a registry reached without encryption.

## StaXXCrypt hashing container

| Setting | What it does |
|---|---|
| StaXXCrypt hashing container | With **Keep it running**, making a password hash is instant. With **Only while hashing**, the container starts when you need it and stops after; each hash then takes a couple of seconds longer. |

Under the dropdown you can see whether the container is built and running, which password
formats it has proved it can make, the recipe number, a plain list of what is inside it, and a
**Show the recipe** link that reveals exactly how it is built. The recipe number changes if the
recipe itself changes, so matching numbers tell you the running container matches the recipe
StaXX ships today. When an update to StaXX brings a new recipe, the number changes, the container
is rebuilt from it, and the old one is removed. See [making a password hash](passwords-and-hashes.md).

## Proxy and DNS

These four settings connect StaXX to Nginx Proxy Manager and Pi-hole. See
[Proxy and DNS](proxy-and-dns.md) for using them with your stacks.

### Nginx Proxy Manager

| Setting | What it does |
|---|---|
| Nginx Proxy Manager address | The address of Nginx Proxy Manager's admin page, the one on port 81. With it filled in, you can give an app a domain name in the editor and StaXX adds its proxy entry. |
| Nginx Proxy Manager email | The email you sign in to Nginx Proxy Manager with. |
| Nginx Proxy Manager password | The password you sign in to Nginx Proxy Manager with. |
| QUIC | Not available yet. It stays off. |

### Pi-hole

| Setting | What it does |
|---|---|
| Pi-hole address | The address of your Pi-hole. With it filled in, StaXX can add a local DNS name for an app, pointing at Nginx Proxy Manager. |
| Pi-hole app password | An app password made in Pi-hole's own Settings → Web interface / API, under Enable new app password. Leave this blank if your Pi-hole has no admin password. |

### Allow insecure connections

With this on, StaXX is allowed to reach Nginx Proxy Manager and Pi-hole over a plain,
unencrypted connection, or over an encrypted one without checking that the address really
belongs to them. Anyone able to watch your network traffic could then read their passwords, and
another device could pretend to be one of them. With it off, StaXX only connects to them when the
connection is both encrypted and verified.

### Check the connection

Press **Test connection** to sign in to Nginx Proxy Manager and Pi-hole with the addresses and
passwords you have saved, and see what each one says. Save your changes first.

## Error explanations

![The Error explanations box on the Integrations tab: the Send Docker errors StaXX cannot explain switch turned on, with its two-sentence explanation under it](../images/guide/settings-integrations-error-explanations.png)

| Setting | What it does |
|---|---|
| Send Docker errors StaXX cannot explain | With this on, StaXX sends Docker Compose's message, with names, paths and addresses taken out, the first time it meets one it cannot explain, so an explanation can be written. With it off, nothing is sent. |

New explanations reach StaXX once a day, whichever way this is set.

## Webhooks

![The Webhooks box on the Integrations tab, under the foot of the Error explanations box: the Secret line with a Make a secret button, one line ticked on and set to Docker stopped with an address on 192.168.1.20 ending ?reason=dockerdown, a paper plane and a cross, the + Add a webhook button, and the box's explanation underneath](../images/guide/settings-integrations-webhooks.png)

| Event | Called when |
|---|---|
| **Docker stopped** | Docker on the server stops. |
| **Docker back** | Docker is running again. |
| **Storage clutter** | The storage warning first appears. |

The lines, the secret and the test call work as they do for an app; see [Webhooks](webhooks.md).
Press **Save** to keep your changes.

## Let other programs call StaXX

![The Let other programs call StaXX box: the switch turned on, Read status and Restart containers ticked and Read logs not, the Port reading 7830 with Listening beside it, the Address, the Token with Copy and Replace, and three recent calls](../images/guide/settings-integrations-calls.png)

| Setting | What it does |
|---|---|
| Answer calls from my home network | With this on, a program holding the token can call StaXX. With it off, calls are not answered. |
| Read status | Callers can see whether each container is running, its health and its version. |
| Restart containers | Callers can restart a container, once an hour at most. |
| Read logs | Callers can read a container's logs. Logs can contain passwords. |
| Port | The port StaXX listens on, for this box and the next one. Choose another if something else uses it. |
| Address | What to type into your program. |
| Token | The password your program sends. **Replace** makes a new one, and the old one stops working. |
| Recent calls | Who called, when, what they asked for and how it went. The list is emptied when the server restarts. |

The token covers every container, so give it only to programs you trust. See
[Calls to StaXX](webhooks.md#calls-to-staxx) for what to send.

## AI assistants (MCP)

![The AI assistants (MCP) box: the switch turned on, Look ticked with Start, stop and update and Create and change stacks also ticked, the Address ending in /mcp, the Token with Copy and Replace, and the Connect Claude Code line with its own Copy button](../images/guide/settings-integrations-assistants.png)

| Setting | What it does |
|---|---|
| Let an AI assistant on my home network use StaXX | With this on, an assistant holding the token can use StaXX. With it off, it cannot reach StaXX at all. |
| Look | The assistant can read your stacks, their state, logs and History. |
| Start, stop and update | The assistant can start, stop, restart, recreate and update stacks. |
| Create and change stacks | The assistant can create, edit, move, rename and remove stacks. |
| Address, Token | What to give the assistant. The token is a different one from the box above. |
| Connect Claude Code | The line to paste into a terminal to connect Claude Code. |

See [AI assistants](ai-assistants.md).

## Feedback board

![The Feedback board box on the Integrations tab before connecting: the line Not connected with a Connect button, and its explanation underneath](../images/guide/settings-integrations-feedback.png)

| Setting | What it does |
|---|---|
| Feedback board | Press **Connect** and sign in with Google or GitHub to send bug reports and ideas from the speech-bubble button. Once you are connected, the box shows your account name, and **Disconnect** ends the connection. See [sending feedback](sending-feedback.md). |

## Terms used here

Any word you are not sure of is in the [glossary](../glossary.md).

Back to [the StaXX guide](README.md).
