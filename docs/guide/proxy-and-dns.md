# Proxy and DNS

<!-- index: 47 | giving an app a web address through Nginx Proxy Manager and a local DNS name in Pi-hole, and what the DNS mark on the stack list means. -->

[StaXX guide](README.md) › Proxy and DNS

Give an app a domain name and StaXX creates its proxy entry in Nginx Proxy Manager. It can also add
the same name to Pi-hole, so devices on your network find the app by it. You need Nginx Proxy
Manager; Pi-hole is optional.

## The short version

1. Connect StaXX to Nginx Proxy Manager, and to Pi-hole if you use it, on the **Integrations** tab
   of Settings.
2. Open the app's stack, press its **Sections** button, and turn on **Proxy and DNS**.
3. Type a domain name, choose a certificate, and turn on **DNS name** if you want one.
4. Press **Save**. StaXX writes the entry into Nginx Proxy Manager and Pi-hole.

## Setting up the connection

![The Integrations tab showing the Proxy and DNS box: the Nginx Proxy Manager box with an example address and email and a greyed-out QUIC switch, the Pi-hole box with an example address, Allow insecure connections switched on and the Test connection button; below it the Error explanations, App icons in emails and Feedback board lines](../images/guide/settings-integrations-proxy.png)

Under **Settings**, on the **Integrations** tab, in the **Proxy and DNS** box, fill in the address of Nginx Proxy Manager's admin page
(the one on port 81) and the email and password you sign in with there. Fill in Pi-hole's address too if
you want local DNS names as well. Press **Save**, then **Test connection** to check both.

If either service only answers on plain http, or its certificate cannot be checked, turn on
**Allow insecure connections** first. Every setting on this tab is described in
[the Integrations tab](settings-integrations.md).

**Pi-hole passwords.** If your Pi-hole has no admin password set, leave the **App password** box
blank. That Pi-hole ignores app passwords and reports any you try as incorrect. If
your Pi-hole does have an admin password, make an app password for StaXX instead of using the admin
one: in Pi-hole, go to **Settings → Web interface / API**, switch to **Expert**, open **Configure
app password**, press **Enable new app password**, then **Save & Apply**. Paste the app password
Pi-hole shows you into StaXX's Integrations tab. Pi-hole may also need **Permit destructive actions
via API** turned on, in the same place, before StaXX can add or remove names. This needs Pi-hole 6;
an older Pi-hole cannot be connected.

## Adding the section to an app

![Close-up of the Sections menu, with an arrow pointing at Proxy and DNS](../images/guide/proxy-and-dns-sections-menu-closeup.png)

Open the stack, press the service's **Sections** button, and tick **Proxy and DNS**. The section
appears after **Updates**. Start the app at least once before you save a domain name for it.

## The Proxy and DNS section

![The Proxy and DNS section of a service in the stack editor: the domain web.example.com, Nginx Proxy Manager enabled with the address it will forward to, Certificate set to None (plain http), WebSockets on, HTTP/2 and QUIC greyed out, Pi-hole off, the Status line reading Not set up yet. Save to set it up., and the Remove from proxy and DNS button](../images/guide/proxy-and-dns-group.png)

| Row | What it does |
|---|---|
| **Domain name** | The address the app answers on, such as `sonarr.home.lan`. Typing one gives the app a proxy entry. |
| **Certificate** | Which certificate Nginx Proxy Manager uses for this domain, picked from the certificates already stored there. Leave it unset for a plain, unencrypted entry. |
| **WebSockets** | Whether the proxy allows WebSocket connections through to the app. On by default. |
| **HTTP/2** | With this on, the proxy entry uses HTTP/2. With it off, it does not. For an app already in Nginx Proxy Manager it shows what the entry has now, and a new entry starts off. Choose a certificate first. |
| **QUIC** | Not available yet. It stays off. |
| **DNS name** | Adds a matching name in Pi-hole, pointing at Nginx Proxy Manager. Only shown once Pi-hole is connected. |
| **Status** | Whether the entry in Nginx Proxy Manager and Pi-hole currently matches what is set here. |

The **Enabled** switch beside the heading switches the proxy entry on or off in Nginx Proxy Manager.
Its settings are kept while it is off.

## Saving and applying

Whatever the stack's file says about proxy and DNS is put into Nginx Proxy Manager and Pi-hole, however
the file was changed:

| The file changed by | StaXX applies it |
|---|---|
| **Save** in StaXX | Straight after the save. |
| A hand edit, or another program writing the file | Within about a minute. |
| Starting, restarting or updating the stack | Each time. |

![An app's Proxy and DNS section in the editor: the Pi-hole line pointing penpot.example.com at 192.168.1.52, Status with a green tick for Nginx Proxy Manager and for Pi-hole, both matching, and Recent changes listing two lines: at 14:14 a file changed outside StaXX that updated the proxy entry, and at 08:25 a save in StaXX that created the proxy entry and added the Pi-hole DNS name](../images/guide/proxy-and-dns-recent-changes.png)

Each change is listed under **Status**, in **Recent changes**, with the time and what caused it. When
a change cannot be made, the line is red, an Unraid notification says why, and the app's DNS mark on the
stack list stays red. Fix the cause, then press **Apply** under **Status** to try again.

## Taking over an entry you already have

If Nginx Proxy Manager or Pi-hole already has an entry for the domain you typed, StaXX takes it over
and changes it to match the file. **Recent changes** says what it changed.

- A proxy entry that answers for several domain names must be split in Nginx Proxy Manager first,
  one name per entry.
- Each app in StaXX needs a domain name of its own.

## Switching off and removing

Turn **Enabled** off to switch the proxy entry off. The Pi-hole name stays as it is.

![The Enabled switch at the right end of the Proxy and DNS heading, with an arrow pointing at it](../images/guide/proxy-and-dns-enabled.png)

Press **Remove from proxy and DNS** to take the app off both services. The proxy entry and the
Pi-hole name are deleted when you save.

Turn **DNS name** off and the Pi-hole name is deleted. Change the domain name and the entries for the
old name are deleted, and new ones made.

## The DNS mark on the stack list

An app with a domain name shows a small **DNS** mark beside its service name: green when its
entries match, red when one is missing or changed, grey when switched off. Press a red mark to open
the editor at this app's Proxy and DNS section. The [marks page](marks.md) has the full key.

![The plex service on the stack list with its green DNS mark, and the card that opens on hover showing the domain name and a tick for Nginx Proxy Manager and for Pi-hole](../images/guide/proxy-and-dns-dns-mark.png)

## Archiving a stack

Removing a stack that has proxy or Pi-hole entries asks what to do with each of them. See
[removing a stack](removing-a-stack.md).

## Terms used here

Any word you are not sure of is in the [glossary](../glossary.md).

Back to [the StaXX guide](README.md).
