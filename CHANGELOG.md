# Changelog

What changed in StaXX, newest first.

---

## Unreleased

- An AI assistant on your home network can now use StaXX, through MCP, the common way assistants use outside tools. In Settings, Integrations, turn it on and choose what it may do: look; start, stop and update; create and change stacks. It has a token of its own, every change it makes to a compose file is a version in History, and it can never add a setting that reaches the server itself, such as the Docker socket or privileged mode. Off until you turn it on.
- Webhook support now works both ways: StaXX could already call an address of yours, and it now answers calls too. A call can read the status of every container or of one, restart a container (once an hour at most), or read a container's logs. Turn it on in Settings, Integrations, where one token and three ticks cover every container. StaXX answers on a port of its own, so Unraid's login is not changed. Off until you turn it on.
- Unraid's own Docker page and Dashboard now show an app's icon even when the app was started outside StaXX, for example by typing `docker compose up` yourself. StaXX fills in the missing picture within about a minute, and nothing has to be restarted. An icon Unraid already shows is left alone.

## 00.08.01 — released 2026-12-19

- Stop now only stops a stack. Before, Stop on a whole stack removed its containers, so a stack set to start at boot did not come back after the next restart, with no message. Single apps, folders, the Dashboard tile and the Manage tab all stop the same way now.
- At boot, StaXX now starts every stack set to start at boot even when its containers are missing: it creates them again and sends a notification naming them. Until then, such a stack shows an amber mark on its row.
- Removing a stack now also takes it off Unraid's start-at-boot list.
- Scan stored images no longer lists an image as used by no stack when the stack names it without a version tag, or with docker.io/ in front.
- Proxy and DNS settings now always take effect, however the stack's file was changed: saving in StaXX, editing the file by hand, or another tool writing it. StaXX applies them within about a minute, and again whenever the stack starts, without asking first. Removing an app's proxy and DNS settings from the file removes the entries StaXX made for it, and changing the domain or turning DNS off removes the old ones. Each change, with when and why it happened, is listed under Recent changes in the app's Proxy and DNS section, and a failure also sends an Unraid notification.
- In a stack with several apps, the app that carries the proxy and DNS now shows the DNS mark on its own row too, not only in the stack's list of apps.
- In the editor, the Nginx Proxy Manager line no longer says "Not set" for an app on a network its own stack creates. It now shows the address the proxy forwards to.

## 00.08.00 — released 2026-12-16

- The Scan stored images window now shows how much room Docker's build cache takes, the copies Docker keeps each time it builds an app, and has a Clear build cache button that clears either the parts older than 7 days or everything not in use. StaXX also clears build cache older than 7 days by itself every Sunday morning, and after a Rebuild the log says how to clear it straight away.
- The Is StaXX in your backup? window now also lists app folders the Appdata Backup plugin skips because they are written by their drive's own path, such as /mnt/cache/appdata/app instead of /mnt/user/appdata/app. A Fix and apply button changes the path in the stack's file and restarts the stack, and the change can be undone from the stack's history. A notice on the stack list says when there are any.
- Each stack and each app can now call web addresses (webhooks) when something happens: an update installed, failed, found or held back, or the app stopping, starting, restarting, being recreated, turning unhealthy or healthy again, or getting stuck restarting. Each webhook is one line in the new Webhooks part of the editor: an event, an address and an on/off tick. The call carries the stack, app, image, old and new version and a signature made from a secret StaXX keeps for you. Settings › Integrations has the same list for Docker stopping or coming back and for storage clutter. Nothing is sent while Appdata Backup is running.
- The storage warning and the summary email now count build cache as clutter. On a server that has build cache, the clutter figure is higher after this update even though nothing on disk changed.

## 00.07.00 — released 2026-11-20

- Each exposed app now has an HTTP/2 switch in Proxy and DNS. An app already in Nginx Proxy Manager shows what Proxy Manager has, a new entry starts with it off, and StaXX changes it only when you flip the switch.
- A picture link dragged from a GitHub page onto an app's icon now shows straight away, without waiting for Save.
- The download and unpack bars shown while an app is pulled or recreated no longer cover the CPU figure on wide screens. They now stop at the end of the Address column.
- The Scan stored images window now always opens on top of Settings. Before, after following the storage warning's link, it could open hidden behind Settings, and the button seemed to do nothing until Settings was closed.
- On a phone, the feedback window now always shows the Bug Report / Feature Requests / Improvements choice, so a report can be sent. Before, the choice could be hidden, and it could scroll out of sight when the keyboard opened.
- The feedback window now opens in the middle of the screen, has a thin orange edge so it stands out from the page, and grows with what you write instead of scrolling inside itself.
- The stack editor has much more room on a phone. Sanitise, Password, Fill in details and Outline sit behind one ⋯ button beside Close; the messages under the compose file fold into one line you tap to open; and a minimised feedback window shrinks to its round button, with an orange dot while your draft waits.
- A note on a setting is now a small line of text right under its value, on every screen size. Empty notes stay out of the way until you click into the setting, where "+ add a note" appears.
- On narrow screens the "When to update" box no longer leaves a large empty gap under its last line.

## 00.06.00 — released 2026-11-02

- A new Network map button beside the legend opens a window listing every address and port your apps use. Apps with their own address on a MACVLAN or IPVLAN network are listed by address. Ports on the server's own address are in one list, sorted by number, with each app's network marked by colour. At the top it shows the next free address on each of those networks and the first eight free ports from any number you type.
- The network map's list of ports on the server now includes every port Unraid itself and host-network apps are using, sorted in with the bridge apps' ports, so all of them can be checked in one place. A stopped host-network app shows the ports it expects to use. When two apps want the same port, both rows turn red and say which other app uses it.
- When an app cannot start because another app already has its fixed address, StaXX says which address and which app has it, and offers the next free address. One click puts that address in the file, which can be undone from the stack's history, and starts the app. The editor also warns about a taken address before you start.
- An app on more than one network now opens its web page on its own address on your LAN, not on the private address it uses to talk to the rest of its stack, which nothing outside could reach. The Address column lists the LAN address first and names the private network instead of showing its address. To pick the network yourself, tick "Web page opens here" on one of the app's networks in the editor; this adds a `webui-network` line to the app's `x-unraid` section, which Docker ignores.
- When an app starts and then stops again straight away, or keeps restarting, the start now shows as failed, and its output ends with the app's own last error message, so you can see why without digging through its log.

## 00.05.03 — released 2026-10-27

- An update no longer fails because a registry such as lscr.io or ghcr.io was busy for a split second. StaXX waits a minute and tries the download once more. If it still fails, the email says the registry was too busy rather than that a download limit was reached. Scheduled updates now start a few minutes past the hour, such as 3:07 instead of 3:00, when registries are less crowded.
- The copies on the flash drive now keep each app's icon too, so bringing your stacks back after losing the data store brings their icons back with them.
- An app whose icon picture has gone missing gets a new one found and downloaded on its own, the same way an app with no icon does. An icon that is still there is never replaced.

## 00.05.02 — released 2026-10-22

- While apps update, a bubble at the end of the toolbar says how far along it is, and a window opens beside it showing each app in turn: Download and Unpack bars for the one updating now, then a short check that it really started and stays running. The window can be dragged aside, closed and reopened from the bubble. When every app comes up, everything turns green and the window closes by itself; if one does not, its line turns red and says why, and the window stays open until you close it. This covers Update all, a folder's Update, a few stacks picked with Select, and a single app's Update, which now wait their turn in the same line-up. It replaces the progress line that used to sit under the toolbar.
- The summary email no longer lists an app as failed when a later try the same night updated it, and an app whose update failed shows its own icon instead of a letter.
- The red "Unraid templates to move" button now opens StaXX's own Settings window on the Storage tab and scrolls to the list. Before, it opened Unraid's settings page, which has no way to move them. The templates list now sits above the "Left behind by Unraid Docker and Compose Manager" box.
- The stack editor stays quick on bigger stacks. Typing or moving the cursor in the compose text no longer freezes the page for a moment each time, so the form beside it keeps up instead of jumping.
- The StaXX tile on the Dashboard appears at the size you saved straight away, instead of starting empty and then jumping into place.

## 00.05.01 — released 2026-10-15

- The summary email opens with an Urgent section for apps that crashed, keep restarting or failed their health check. The tidy-up items move to a Worth a look section at the end: stacks waiting for your review, listed by name, and apps whose image now lives at a new address, one row each showing the old and new address. A stack with several apps shows the same tiled icon as in StaXX, an app with no picture gets the same coloured letters as in StaXX, and an app whose icon is an .ico file now shows it in emails instead of a letter.
- Proxy and DNS works with Nginx Proxy Manager, Pi-hole or both. Each has its own Enabled switch under the domain name. With Pi-hole on its own, the name points at the server, or at the app's own address when it has one, and you open the app with its port, such as `http://app.home.lan:8080`. The app's WebUI button opens that address.
- The Proxy and DNS section now shows where each name points: the address the proxy sends people to, and the address Pi-hole gives out for the name.
- Proxy and DNS can be set up for an app that is not running, and a Pi-hole name no longer needs a web page port, so a background service that only answers on a port can have one. An app whose address Docker hands out shows the known part of it, such as `192.168.1.x`, and its proxy and Pi-hole entries are set up, or corrected, each time StaXX starts or updates it.
- A "new home for this image" warning no longer stays behind after the stack has switched to the new address or stopped using that image.
- The stack list on a phone has a new card. The icon and name are bigger and sit at the left edge, with the four buttons, now finger-sized, directly under the name, so a long name is always shown in full. The chips sit just above the buttons as icons; tap them to open a small window that says what each one means, with a button for anything a chip can do. A tap there never starts an update by itself. A card shows only the address of the app's web page, its charts split evenly across the card, and an orange line runs down the left from an open folder to its last stack.
- On a phone, the page no longer slides sideways a little when you swipe.
- In the stack list, a stack with several addresses shows each on its own line instead of running them together.
- Opening the old Docker address (a bookmark or typed /Docker) while StaXX has taken over the Docker menu now goes to StaXX instead of a blank page.
- Rename, Delete and Download on a stack's extra files work again; they had stopped doing anything (Download gave the compose file instead).

## 00.05.00 — released 2026-10-09

- Unraid's own Docker page and Dashboard now show each StaXX app's icon and a WebUI link, and call it "Compose" instead of "3rd Party". Each app picks this up the next time it is started or updated. Nothing is written into your compose file.
- A web page address that names its own site, such as `http://app.example.com`, now lights the WebUI button. It used to stay grey unless the address carried a port number.
- In the stack list, each figure sits inside its graph, so the columns no longer shift when a number changes, and a stack's ports sit under its network name instead of one per line.
- The CPU column shows each stack's share of the whole processor, from 0 to 100%, and the graphs in the CPU, Memory, Network and GPU columns each have their own colour.
- An app built on your own server shows as built here, instead of a "could not check" warning that never went away.
- Settings has a new Integrations tab (it used to be called Registries and security). Enter the address and login for Nginx Proxy Manager and Pi-hole and test that StaXX can reach them. Those two sit in one Proxy and DNS box with Allow insecure connections and Check the connection now. The Feedback board has its own box with a short explanation, and Error explanations come after.
- Integrations also has a switch, Send Docker errors StaXX cannot explain, on by default. With it on, StaXX sends Docker's message, with names, paths and addresses taken out, the first time it meets one it has no explanation for, so one can be written. New explanations reach StaXX once a day.
- StaXX advanced email notifications, off until you turn it on, sends StaXX's own email, with app icons and colours, to the address set in Unraid's notification settings. The notification bell and any other services set up in Unraid still get every message. App logos drawn as SVG show in emails instead of a letter, and large logos shrink to fit. Email sections have clear headings, and phone notifications are short: a title and one line. Use icons turns the emoji in messages on or off, and Send a test message shows the result right away.
- Settings, Updates, Notifications lets you choose, for each kind of message, Straight away, In the summary, or Off. The summary is daily or weekly at a time you pick, and nothing is sent on a day with nothing to report. It also carries the weekly list of pinned apps, anything the self-test found wrong, and how much space old images take when that is 1 GB or more. Updates is a plain Manual or Automatic choice. Quiet hours, picked in half-hour steps, hold messages until the next one or the summary. Failures are always sent straight away.
- On a server that already runs StaXX, installed-update messages now wait for the daily summary, unless you had them switched on, in which case they still come straight away. The weekly reminder about pinned apps now arrives inside the summary instead of as a message of its own.
- Update messages say much more. Each app shows its old and new version, its size on disk after the update, a mark when the first number of the version changes, and the first lines of its release notes with a link to the rest. A failed update says why in plain words, such as a download limit reached or a tag that no longer exists. Every message links to StaXX's Updates view.
- StaXX tells you when an app keeps restarting, fails its health check, or stops by itself, and when Docker itself stops answering for five minutes and again when it is back. It stays quiet when a backup or a script stops apps: a stopped app is not reported as failing its health check, and an app something told to stop is not reported as stopping by itself.
- StaXX says when it cannot see the ports of apps on the server's own network. When one of them cannot start because its port is taken, it says which port and what is using it, and that start is shown as failed.
- Each container has its own Notifications box under Updates, in the editor, on the row menu and in the merge wizard, with New image found, Image installed, Installation failed and Still pinned, each on or off. The Default line under them says when each message is sent. They start out matching the server's own answers. Leave them alone and the container keeps following the server; flip any one of the first three and the container decides all three for itself from then on. An app ticked on while Settings has that message off is sent straight away, and the editor says so. Files already carrying the old single yes or no keep working as they did.
- A notice in the Notifications panel keeps its message on full-width lines, with its time and button underneath, however long the button's label.
- When StaXX sits under Unraid's Docker menu, Unraid's padlock unlocks and locks StaXX's list and Docker Containers' list together.
- The window listing a stack's services, opened from the cubes button on a card, is dark again, so the service names can be read.
- The first copy History keeps of a compose file you added yourself is named "As StaXX first found it", shows when the file was last changed rather than when you opened it, and is kept for good like any named version.
- A bug report can also carry StaXX's self-test, the same checks as Settings, Self-test, offered and ticked like the other files.
- When Docker will not remove a damaged app in Settings, Storage, StaXX offers to restart Docker and try again, right in the window. It warns you first that every container stops for about a minute, and names any running container that will not come back on its own.
- Adding a setting from the editor's form always keeps the file valid: a name holding a colon and a space is written in quotes, and a setting written on one line in curly brackets is left alone instead of being broken.
- Import finds compose stacks run by other tools, such as Dockge, Portainer, Arcane, Dockhand and Komodo, and lists them under Compose projects from other tools. StaXX reads where each one's files are from its containers, including files a tool keeps inside its own container, and copies them into a new stack the way it copies a Compose Manager project. For a stack with no containers, type the folder that holds your stacks into Look in a folder at the foot of that group and press Look, or press the folder button to pick it. StaXX reads that folder and the folders directly inside it.
- StaXX keeps a short record of what Import found and did the last five times you used it. When an import fails, Report this problem opens a bug report with the record attached. As with the other files, private details are replaced and you can preview it before it is sent.
- A file Docker Compose refuses is saved when it arrives, whether from an Unraid template, a Compose Manager project (which can now be ticked and imported), Apps, a paste, an upload or the image importer. Its row turns a soft red with a red wrench in the State column, and Open and fix (in the import window) or the wrench takes you straight to the problem. A freshly imported stack still waiting for your review has a soft orange row.
- When Docker Compose finds a problem in the editor, a floating window explains it: Docker's own message, what it means in plain English, how to fix it, and a link to Docker's page. Drag it anywhere, roll it up, or close it; the red "fix needed" button at the top of the editor brings it back. The faulty line is marked red, and Show me jumps to it. For a setting whose name is only a number, Fix it for me shows the change first, makes it when you agree, and Undo takes it back. The small "i" marks beside the editor's settings open their help in the same window.
- Dropping a picture, or its address from another tab, onto a service's icon in the editor changes the icon straight away, on the stack list too, without pressing Save. The icon glows while it can be dropped and turns red for a moment with a short reason if it cannot. A dropped file has to be under 512 KB, and it is kept under the container's own name and replaces the one dropped before.
- A small speech-bubble button sits in the bottom right corner of every StaXX screen, the editor and Settings included. Press it to report a bug, request a feature or suggest an improvement; each goes to its own section of StaXX's feedback board. Give it a title, say what you want to tell us, and paste screenshots straight into the text with Ctrl+V. The report window floats over the page, so you can drag it aside, or roll it up to the top of the screen while you take a screenshot. Reports go under your own feedback-board account, signed in with Google or GitHub; connect once and StaXX remembers it, and disconnect any time in Settings, Integrations. Each report carries your StaXX and Unraid versions and the screen you were on, and nothing else about your server. Once sent, the window shows what went out and a link to your report on the board.
- A report can also carry details that help fix the problem: the compose file of the stack you were editing, what happened the last time it started or updated, its recent container logs, errors the page ran into, and the versions in use. Passwords, keys, email addresses, network addresses and the names of computers on your network are replaced before anything leaves your server. Preview each file first, hide anything else you want kept private, and click a hidden part to put it back. A file holding a number that may be an address or a version number is marked Check this file, and the report waits until you have previewed and approved it. These files are private: only you and the StaXX team can see them, and they are deleted after 90 days.
- Check for updates counts through the images as it checks them, instead of only spinning. Button text across StaXX is a little larger, to match the text around it.
- Settings, Storage lists what Unraid Docker and Compose Manager left behind, just above the archives: templates for apps that no longer exist, apps still set up in Unraid's Docker tab that you no longer use, and Compose Manager's settings folder once the add-on is removed. Tick what should go and StaXX clears it, keeping a copy you can put back. An app whose container Docker can no longer read is marked Damaged in red and can still be cleared.
- Importing an Unraid template that sets the same variable or label twice works: StaXX keeps the last value, as Unraid does, and notes the one it left out at the top of the new file. A setting named only by a number, such as 8075, no longer produces a compose file that Docker Compose refuses, and the name is kept exactly as the template had it.
- A withdrawn tag or an image that moved to another registry shows an amber chip, since it needs you to change the image line. An image not downloaded yet stays blue.
- StaXX has its own tile on Unraid's Dashboard. Open Settings, General, Edit dashboard tile… to arrange it: drag stacks onto a grid of up to 8 columns, group them into folders, and give each folder an icon from five online icon sets, a plain built-in symbol, your own picture, or one that cycles through the icons of the stacks inside. On the Dashboard, click a folder to open it, right-click a stack or folder to start, stop or restart it, and click a stack for a small window with its CPU, memory and network graphs. The icon sets are hernandito's animated folder icons (used with his permission), ground7's animated icons (MIT), selfh.st icons (CC-BY-4.0), Dashboard Icons by homarr-labs (Apache-2.0) and Tabler Icons (MIT). A logo from selfh.st logos or Homarr apps switches to its light or dark version to suit your Unraid theme.
- Folders on the Stacks page can have an icon too: choose Folder icon… from a folder's menu to pick one with the same picker, or Remove icon to go back to the plain folder.
- Settings has a new About tab showing the installed StaXX version, which Docker Compose is running and whether StaXX installed it, and credits for the work StaXX uses, including resvg, the program that draws SVG logos for emails.
- A stack's row menu and a container's row menu have Recreate, which rebuilds the containers from the file. The orange restart-pending chip's window has a Recreate now button that rebuilds only the services that no longer match. While Unraid's padlock is locked, the stack menu no longer offers moving the stack into a folder.
- The Image box in the editor's form lists tags the same way the pin window does: the usual choices on top, with other rolling tags, version numbers and the images already on this server folded below. You can still type any value of your own.
- The copy of each stack kept on the flash drive is rewritten only when its files have actually changed, so the dates it shows mean a real change and the flash drive is written to less often.
- StaXX reminds you once a week which containers are still pinned to an exact build, so a pin is not forgotten. It is on by default: turn it off for everything in Settings, Updates, Notifications (Still pinned), or for one service with its "Remind me it is still pinned" tick in the editor, the row menu or Select, Notifications…. The first reminder comes a week after you install this version, and pins made before it count from the day you install it. Notification ticks save for a pinned service from the row menu and from Select, Notifications…, the same as in the editor, while a pinned service's update choice is left alone everywhere.
- In the editor, Escape on the Sections list closes just the list, like the other small panels, and leaves the editor open.
- In the marks legend, every sample chip shows the same explanation as the real one on hover, and pressing one opens an example of the window the real chip opens. A stack's menu has a legend you can open without leaving the page, explaining every mark and colour used on the stack list, and a button of its own at the top of the list, beside Select, opens it too.
- StaXX's windows fade in and out the same way for everyone. A fade moves nothing, so it is kept even when your system asks for less motion; real movement, such as sliding or spinning, still stops.
- On the Manage tab, Download all saves the container's whole log as a file. The handles between the log, shell and files panes no longer stay stuck to the mouse after a quick drag across the shell.
- The Save and Cancel buttons at the bottom of StaXX's windows always sit on the right, instead of jumping across when a message appears.
- When an app you install from Unraid's Apps page opens straight in StaXX's editor, it says so if StaXX already runs an app by that name. When you install from Community Applications or Unraid's Add Container page, StaXX warns you that it already runs that app even when your stack sits inside a folder or its name differs only in capital letters.
- A change the editor saves by itself, such as pinning a service or changing its update choice, shows on the stack list straight away, without reloading the page.
- A stack moved into a folder always lands at the bottom of that folder.
- Merge stacks, on the Add menu, joins two or more stacks into one new stack, the way an application and its database usually arrive when converted from separate templates. It needs a window at least 990px wide. A window walks you through picking the stacks (each a card with its icon, name, folder, state, image, ports and live figures, with long names wrapping in full and the count picked kept at the top beside the step names), naming the new stack and choosing its folder and icon, reviewing the changes, joining the settings files and sorting out companion files that clash, and four boxes for Dependencies, Health checks, Updates and Notifications. A service whose image already declares its own health check says so there and needs nothing added. Storage Docker manages is carried over by name, so a database keeps its data without anything being copied. Nothing is written until the last step, which shows the new stack's form and file beside a plain list of what will happen, and Docker validated, with the Docker logo, once Docker has checked the merged file, or Docker's own message if it found a problem.
- The merge window's review step shows one source file at a time beside the merged file, with numbered tabs to step between them. A changed line's number is painted in its source's colour and sits on the line that changed. Hover it for the reason, then answer Approved or Decline; a declined line keeps its mark with a red ring, so you can change your mind. Next stays off until every change has an answer, and a count at the foot walks you to the ones still waiting. Answering moves you to the next open change, and clicking a changed line in either pane lines the two files up on it and opens its card. Anything the finished file drops is shown struck through. Declining a port clash leaves both ports as written, and its card says the new stack will not start until one changes. A click beside the window does not close it; leave with Cancel or Escape, and Cancel asks before throwing a merge away.
- In the merge window, step 4 shows each stack's files as a folder tree, opens each decision on hover, and draws the new stack's folder as it will be, with a colour dot saying where each file came from. Step 5 explains what to do, lets you remove a wrongly drawn line with a click, and keeps its place when you toggle a check. The joined settings step says what to do, pointing anywhere on a highlighted line opens its question, and the code follows the health-check box you are editing.
- A merge ends with two switches, both off to start, for stopping the original stacks and starting the new one (starting forces stopping, since the two cannot run side by side). The switches no longer move under the mouse. The originals are retired, not deleted: they stay on disk, greyed out and unable to start, still showing their services' icons (as does any service held back by a profile), each with a one-press Remove once you have checked the new stack works. Retiring them takes their containers down, so a fixed container name is free for the new stack. A container set aside by a handover cannot be brought back by Docker on its own: its restart setting is switched off while it waits, and put back exactly as it was if you choose to keep the old one. If it is running again anyway, the "Does it work?" question says so and tells you to switch it off from the Docker page before answering.
- A merge reads each stack the way Compose runs it. An address kept in the settings file and referenced from the compose file is found and rewired, and a line written as `export NAME=value` is read the way Docker Compose reads it. A main file plus an override file is merged as the pair it is, with every line from the second file marked. Any block an author keeps at the top of a file, such as shared logging settings and anchors, travels with the stack, as do comments at the top of a file or at the end of an app's section and a note at the top of any stack's file. A path that reaches outside the stack's own folder is re-pointed from the new folder. Storage that already had its own name is not named twice, port ranges, ports tied to one address and IPv6 addresses are read correctly, and links to other files are updated when the stack moves. An app that shares another container's network, like a download app riding on a VPN container, joins it by service name inside the merged stack, with a card saying so. A stack with a line StaXX cannot read, or one running from a file the wizard cannot see (an extra compose file passed on the command line or a settings file that is not its own), is refused by name, with the file named and the fix stated, instead of merged with those settings dropped.
- A merge handles clashes and wiring carefully. A published port stays open when the merged apps reach each other directly, since something outside the merge may still use it; the merge asks, and tells you if another stack on your server connects to that port. A clash of published ports is shown and settled: a single port inside another app's port range, such as 19101 against 19100-19102, moves to a free one like two clashing single ports, and a service that only runs under a profile, in either spelling, gives way so a live web page keeps its address. When a port moves, the service's own web-address line moves with it. Two services that now need to talk are put on a shared network, and every address rewired to a sibling service is recorded as a confirmed link, so the editor stops asking whether the two are related. Two apps using the same proxy name are noticed and one is renamed so both keep working. A renamed setting is followed into a compose line that gives it a default, such as ${TAG:-1.25}, so each app keeps its own value.
- A merged stack's own details (description, category, link) are gathered from every source, marked with where each came from, and a value you decline is kept in the merge summary instead of under a spare key in the file. Merge cards name a stack's details in plain words. A comment above a changed line is struck only when it names the old value, and any sanitise marks on it are kept. A service whose health check is switched off is described that way on the suggestions step. Two merge windows pressing Merge at the same moment no longer both go through; the second is told to wait and try again.
- The user guide reads as a manual: every page teaches a feature step by step, with close-ups of the controls it points at. It covers the Add menu, the legend button, choosing a data store the first time, the merge cards and the two reasons Merge can be refused, Scan stored images, the Update all progress line, setting updates for several stacks from Select, and a file's own menu in the editor. It also has a worked example of a merge: joining the three Tube Archivist apps from Community Applications into one stack, with a picture of every step and the answer to give on each card.
- When a project's own published example carries a health check StaXX does not recognise, a small tally is kept in the data store, so the rule for what is accepted can be widened from evidence. Nothing about what is offered changes.
- The **name clash** pill's tooltip names the other stack. It used to stop after "Shares the name".
- A row no longer keeps saying **Updating…** after a pull or update has finished when the list was redrawn while it ran.
- The update queue's progress line disappears as soon as nothing is running or waiting, instead of sitting there with a finished tally and a Stop button that had nothing to stop.
- Roll back is offered again. A row's menu decides whether to show **Roll back…** from where StaXX now keeps its image history, so an update recorded since that move can be undone from the menu. A stack with a single service, which has no container row of its own, gets the item on the stack's own menu.
- Clicking a service's icon opens the editor in the same split view as clicking the stack's own icon, scrolled to that service, instead of the form on its own.
- A stack's untouched containers no longer read as "not created yet" after one of its services is updated, when the store had been moved or the stack filed into a folder. They were running all along, and the row now says so.
- Chips on stack and folder rows speak one language: the colour says how much it wants from you (green working, grey at rest, blue worth knowing, amber wants you, red broken) and a small mark says what it is about, such as a play mark for running or a cloud for an update ready, with only a count or a version as text. On a narrower window they shrink to the mark alone, and everything they used to spell out is in the tooltip. A stack that is up to date, built here or never checked shows no update chip. The chips summarising the whole list along the top carry the same marks, keep plain words and their own colours, and the one warning that Unraid templates are still on flash wears red and a warning triangle, because one left there can rebuild the old container and push a stack's own out days later. A chip with nothing to say no longer sits in the top bar as an empty coloured circle, such as the templates chip with none left to move.
- A container that checks its own health looks different from one that nothing checks: the green chip breathes slowly while its check passes. The arrows on a chip turn while a command you asked for is actually running.
- A row no longer shows a red mark when the page lost track of a job, usually because you closed the tab while something was running. It shows what the container is really doing. Reloading the page, or opening a second tab, while something is starting, stopping or updating no longer leaves the row stuck on "Starting…": it picks the job back up and shows how it turned out, and if StaXX loses track of a job the row says so and offers the log.
- The note saying when updates were last checked is a quiet grey, including when a check has never run or did not finish. The red "report unavailable" chip is gone: when that report cannot be built, the top of the list says nothing about it.
- The space to the left of the search box is always there, saying "Nothing needs your attention" when there is nothing to report and carrying the newest notice when there is. Pressing it opens the full list. The warning that live updates are not connected appears there too, instead of as a bar across the top of the list.
- The column headings on the stack list line up with what sits under them, and the arrow that opens and closes a folder no longer shows a tooltip that said "Expand" whether the folder was open or not.
- Every section of the stack editor can be folded away with the arrow beside its heading. StaXX remembers which kinds you folded, in this browser.
- The stack editor has a Proxy and DNS section you can add to any app from the Sections menu once Nginx Proxy Manager is set up: a domain name, a certificate, WebSockets and a Pi-hole switch. When you save, StaXX shows what it will change in Nginx Proxy Manager and Pi-hole and does it when you press Apply. An entry you already made for that name can be taken over as it is.
- A small DNS mark beside a service's name on the stack list shows green when its proxy and Pi-hole entries match, red when they have drifted (click it to fix), and grey when switched off. Hover it for the domain and each entry's state. Removing a stack asks what to do with its proxy entry and Pi-hole name: switch off, delete or keep.
- Adding a file to a stack is easier to find: the two controls are larger, orange, and at the left-hand end of the file row. Every file carries its own menu arrow beside its name, so renaming, downloading or deleting acts on the file you are pointing at.
- Five buttons at the top of the list became one. Add opens a short menu holding a blank stack, Apps, Import, New folder and Merge.
- The Select tool has Updates… and Notifications… buttons that open a small window under the button row with the same controls the editor has, and apply your answer to every chosen stack at once. Choose a stack or two and a row of buttons (Start, Stop, Restart, Check for updates, Update) slides open directly beneath the Select button, and slides away when nothing is chosen. A filled button's label stays visible when you hover it.
- With the .env tab open, clicking a setting that uses one of its variables lights up the line in .env that defines it, the same way the compose file's lines light up.
- The stack's menu no longer runs off the edge of the window: the explanation under "Take over and start" wraps instead of stretching the menu.
- The editor's footer no longer shows what looked like an empty notice with a close cross. That cross is the "Not now" beside the bar offering to look up a stack's details, and it sits on the bar's own line. That bar also stopped ending in "create it".
- Removing old images automatically is gone. If your server had "Remove old images automatically" set to weekly, that no longer happens and the setting is not read any more. In its place, a notice appears when Docker's stored images are getting full of clutter, with a link to Scan stored images so you can look and decide for yourself. Two new settings on the Storage tab control when it appears: how full storage has to be, and how many days a clutter image can sit before it is mentioned on its age alone.
- Scan stored images, on the Storage tab of StaXX's settings, leads with a capacity bar showing how much of Docker's storage is in use, kept for rolling back an update, genuine clutter or still free. The list underneath shows only clutter, each with its size, for you to tick and remove; anything a stopped stack still needs, or that was built on your server, is left unticked. Versions kept for rolling back sit in their own section below, folded away by default and named by the stack they belong to. Figures count what removing an image actually frees, since apps built from the same base share most of their files. A leftover from rebuilding an app locally is named "an earlier build of" that app, nameless leftovers are found, and old releases of linuxserver apps such as Plex are found, with their space freed even when they still have a version label. A container Docker cannot read shows what StaXX can still work out about it (when it was set up, whether it ever ran, its image, data folder and size, network address and whether a running container now holds it, and its database name and version where readable) and offers a red "Remove this broken container" button, with a confirmation first, that clears Docker's broken record without touching its data folder.
- Rolling back an update to a linuxserver app such as Plex works. It used to say the old version was no longer on the server even when it was.
- The Storage tab has a "Keep the images" switch beside Scan stored images. Switched off, StaXX still remembers which versions of an image you have run, but no longer keeps their files on disk, so a roll-back downloads that version again, and says so before anything is changed if the source no longer has it.
- Removing (archiving) a stack also removes any roll-back copies of its images that no other stack still needs, and says so before you confirm. A roll-back copy kept for a stack that no longer exists is no longer protected for ever.
- The settings panel is shorter and easier to scan: the image settings on the Storage tab share one Unused image management box in two columns, Copies on the flash drive shows its two settings side by side, every setting's control comes before its explanation, and the Self-test tab scrolls as one page.
- Checking your backup (from the Storage tab, or the self-test's backup line) asks about your whole StaXX folder at once, settings included. If your backup plugin's list names only the stacks and archives folders inside it, a notice on the stack list tells you to add the whole folder instead.
- Each service's icon is kept in its stack's `.staxx` folder, right beside the compose file: one picture per service, and a stack with several services shows all of their icons tiled together. Existing stacks have their icons put there automatically the first time StaXX notices, and the change is saved into each stack's own history like any other edit.
- A service can be pinned to the exact build it is running. Pinned is the first of the update choices on a container's menu and in the editor's Updates box. StaXX writes that build's fingerprint on the image line, in whichever file sets the image, with the old value kept in a comment beside it, and a pinned service is never checked for updates, nor touched by bulk updates. The thumbtack beside a stack with a pinned service is big and white. To release a pin, pick a tag from the list that opens (the usual choices on top, with other rolling tags and version numbers folded away below): from the menu the new tag is downloaded and the container recreated straight away; from the Versions tab it goes into the image field for you to save. Nothing already written reads differently: a pin is the same shape a roll-back has always written.
- Each container in the editor has its own Updates box, with a "When" choice (Default, Manual or Automatic, with Immediate or Delayed once Automatic is picked) and a "Notify me" choice (Default, No or Yes), each explaining in plain words what it does. Changing either takes effect straight away rather than waiting for Save. The same choices are on a container's right-click menu and on a stack's, where one press sets every container in it; a stack whose containers disagree shows no tick until you set one. A pinned container shows why it cannot be changed, with a one-click way to unpin it; a container built here from a recipe, or one with no image at all, says so. A container that updates itself shows a small green mark beside its name in the stack list.
- A stack still carrying the old spelling of the update setting is tidied up to the new one automatically the next time StaXX is installed or updated, with a note in the editor on a stack that was changed and nothing else about it altered. This runs once, keeps a copy of every file it touched, and reports which stacks it changed in a single notification.
- Clearing a network's fixed address or hardware address in the editor removes it from the compose file, instead of it coming back when the editor is reopened or the stack restarts.
- On a phone, a stack's menu no longer closes when you scroll the page to reach its lower items.
- The container file manager has its own switch in Settings, Container files, beside Container shells in a box now called Container access. Until you change it, it follows your shell setting, so if you had shells switched off the file manager stays off too. On the Manage tab a tool that is switched off is no longer shown: the other takes its space, and with both off the log fills the whole tab.
- When a start, update, rebuild or roll-back fails while the stack list is redrawing, its red failure marker appears on the row straight away instead of waiting for the next refresh.
- The Self-test button and the Environment panel at the bottom of the page are gone. Both live in Settings, on their own last tab, and run the moment you open it, fresh every time, with a Copy button that puts the whole report on the clipboard as plain text ready to paste into a forum post.
- Dismissing a note about what the author's published example does differently stays dismissed. It used to come back after the next update check, and changing the setting's value no longer brings it back either. Only the difference itself going away does.

## 00.04.03 — released 2026-09-18

- If something outside StaXX rebuilds a container while a takeover is still waiting on your answer, StaXX now compares that container with what the stack's own file asks for. If they match, it clears it away and carries on with your answer. If they do not, it shows you what differs and offers to use the stack's version, instead of sending you to Unraid's Docker page.

## 00.04.02 — released 2026-09-18

- Taking over an Unraid container now also moves its template out of Unraid's template folder and off the Auto Update Applications list for as long as StaXX owns it, so neither that plugin nor Appdata Backup can rebuild the old container behind the stack's back. Answer "It does not" and both go back exactly as they were. If something outside StaXX rebuilds the container while the question is open, both answers now refuse and say what to remove first. If you took stacks over before this version, the stack list asks once on first load whether to move the templates still on flash, and Settings lists them and moves them in one press at any time.

## 00.04.01 — released 2026-09-17

- In the stack editor, pressing Form no longer hides the Form, Split and Compose buttons on a wide window. The dialog narrows itself for the form view, and it used to treat that narrowing as if the whole window had shrunk, so on any window between about 1330 and 2000 pixels wide the only way back to Split was to close the editor. The buttons now hide only when the window itself is narrow.
- Unraid's padlock in the top bar now works on the StaXX page. Clicking it used to throw a script error, and the drag handles for changing start order stayed live regardless. The page now starts locked, the way Unraid's own Docker page does, the handles are hidden until the padlock is opened, and the padlock's icon and wording follow along.
- A blank line in an .env file, or any other settings file opened in the editor, keeps its height. It used to collapse to nothing in the coloured overlay, so every line after it sat one row out of step with the line numbers and with where a click landed.

## 00.04.00 — released 2026-09-14

- The stack list no longer jumps about when an update finishes: the columns stay where they are instead of sliding sideways and back, the folder headings keep their height, and the "N to look at" markers stay put instead of disappearing until the next reload.
- A link to an outside site clicked from inside the stack editor now asks Unraid's "external link" question where you can see it, over the editor instead of underneath it, and remembers "always allow" the same way Unraid does.
- A stack whose compose file spells Docker Hub out by name, as `docker.io/user/app`, no longer shows "not installed" while it is plainly running. StaXX now treats that spelling as the same registry Docker does, so the image it pulled is recognised as its own.
- A stack that uses compose profiles can now have them switched on and off from its row menu and its Manage tab, and StaXX passes the choice along when it starts, stops, restarts or updates the stack, so a service tagged with a profile is no longer silently left out. Nothing is switched on for you; the choice is kept beside the stack and never written into the compose file.
- The stack editor now points out a service with no restart policy, and one with no time zone set, and offers the sensible value for each with one press. Both are offers with a Dismiss.
- The editor's clash warning now also notices a port the server itself is already using, such as the web interface on 80 and 443, and says what is holding it when it can.
- You can now choose any set of stacks across folders and start, stop, restart, check or update them together, each reporting on its own row; and find a stack by typing part of its name, service, container or image into the toolbar's search box (press `/` to jump to it).
- Removing a stack now lists the folders and volumes it used and says plainly that they are left in place.
- If the data store is ever lost, StaXX now offers to bring every stack back from the copies it keeps on the flash drive; and those copies now stay current when a stack is changed outside StaXX, either on an hourly schedule or live, chosen on the settings page.
- Turning the live flash-copy setting back off now properly stops everything it started, instead of leaving a small Docker-watching process running in the background with no way to stop it short of a reboot.
- Closing the browser tab, or leaving the StaXX page, while a container shell is open in the Manage tab now closes that shell at once. It used to stay open until another StaXX page happened to ask the server for something, which with no page open anywhere could be hours.
- A stack can now join a network that another stack created. The editor's network dropdown lists those networks, marked with the stack that made them, and Start no longer refuses a stack whose external network exists but was made by Compose.
- On a phone or a narrow window the stack list is now one card per row, with the buttons at a size a finger can hit and the status chips on their own line; on a tablet held upright it is two cards per row; and the old phone layout that used to break the cards between roughly 600 and 720px is gone.
- On a phone or a narrow window the settings window now fills the screen, its tabs wrap onto two rows so every one of them can be reached, and the help text under each setting fits the window instead of being cut off at the right edge.
- On a phone, a folder heading now gives its name, its update marker and its "N stacks · N running" line the full width, with its apps' icons on their own line underneath instead of squeezed into a narrow column beside them; and the list itself now runs edge to edge instead of sitting as a card with its own margins.
- The stack editor now fits a phone: a two-line header, a switch at the top of the Configure tab to show the compose file instead of the form, and the advice notes folded into one line you tap to read. The sentence under the stack name explaining that it is a folder is gone at every width.
- The editor no longer repeats the "saved exactly as written" sentence under the buttons — that promise is already in the readme and did not need a line of footer on every open.
- In the editor's side-by-side view you can now drag the divider between the form and the compose file to change the split, it remembers where you put it, and a double-click puts it back in the middle; and on a window narrower than a desktop the editor no longer shrinks to half width when you switch to the form.
- The update-check activity table on the settings page now fits a narrow window instead of running wider than the panel; and a note that applies to more than one registry is now written once underneath the table, with a mark beside the registries it belongs to, instead of being repeated in a squeezed column.

## 00.03.00 — released 2026-09-11

- The copy of a container that "Take over and start" sets aside is no longer offered in the Import window or reported as a container found outside any stack. It is your way back if the new stack fails, not something to bring in again.
- A stack that points at a network your server no longer has (most often because Unraid renamed it when bridging was switched on) is now refused before Start, Restart, Update, Recreate or Rebuild download anything, with the network's name and the nearest one the server does have. The stack editor shows the same message under the network and offers a one-press **Use br0.2**-style button that renames it everywhere in the file, as one undoable edit. Pull images is not refused.
- The Import window no longer offers stacks you have already brought in, including ones since moved into a folder or renamed on the way in. Each such row says where the stack now is. The first time you open the window after this update, stacks imported earlier are matched to their template where exactly one fits, a note of which one is written into the stack's file with the previous version kept in its history, and a message lists every stack touched.
- The Manage tab's file browser now asks its questions (new folder, rename, delete, owner and permissions, replace) in the same styled dialog as the rest of the page instead of the browser's plain pop-ups, and the author-example findings report opens as a readable list rather than in the log window: one block per stack, its image, then the settings the author's example also sets and the ones it does not, each as a small chip.
- Pressing "Close without saving" on the stack editor now closes the question along with the editor. It used to leave the question sitting over the list, looking as if the button had done nothing.
- A folder's "update ready" chip now says, on hover, how many stacks in the folder have updates and lists each one with the version it is running and the one waiting. It used to show one stack's two versions beside a list of names, which did not read as one thing.
- Every tooltip on the page, from the state chips and badges to the small buttons on a row and the controls inside the stack editor and the Import window, now opens as the same styled hover card the update chips use, instead of the browser's own plain tooltip. The card also appears when a control is reached with the keyboard.
- Hovering an update chip no longer shows the browser's own tooltip on top of the chip's hover card. The chip's words now live only in the card.
- Pressing "update ready" on a stopped stack now fetches the new image and leaves the stack stopped, instead of starting it. A stack with some services running updates only those; the stopped ones keep their chip until they are next started.
- A stack whose image has been recorded under two digests no longer shows "update ready" for ever after every update run finishes with nothing to fetch. The check now accepts any of the image's own digests as a match for what the registry answers.
- Notices now sit in a compact line beside the buttons instead of stacking as banners down the page. Click it for the full list, where each one can be followed to wherever it points or dismissed, and a dismissal is remembered in that browser.
- The Compose Manager badge on a stack's name line now matches the review badge beside it in size and colour. Several small controls elsewhere, such as the close crosses on notices and the fix-it buttons in the editor form, no longer depend on Unraid's own stylesheet leaving them alone.
- A host folder that could not be read for a moment is no longer reported as missing. The stack editor also re-checks a folder it marked missing instead of remembering that first answer for the rest of the session.
- The state chips on the main grid are now all the same size. A chip you can click, such as the orange "update ready" chip or the one offering to find a health check, drew taller than the plain ones beside it.
- The web page button now works for a stack imported from a template onto its own network (a br0-style address) or onto the server's network, where there is no port list to read. Import writes the plain port number into the address, the way the editor's Web page port field does, and a stack imported before this fix gets its button back without a visit to the editor.
- The Storage tab's "Where stacks may live" box is gone. The same choice now sits inside the Data store box as a switch, **Protect me from myself**: on, the folder picker greys out and refuses places that can lose or hide your stacks; off, it warns and lets you choose. Nothing you had set changes.
- The Container icons setting now shows a row of six sample icons under its dropdown, so you can see what to expect before you decide.
- Setting up a health check no longer makes the "How the check runs" and "The check itself" fields disappear when you choose the mode before typing the command. A check whose command is still blank now reads back as those two editable fields instead of one locked line.
- A stack that has never been started can now be removed even when its compose file has a mistake compose refuses to read, such as a service naming a network the file does not declare. Before, removal was refused with a message about stopping containers that did not exist.
- The right-click menu on a stack now puts "Move to folder" in a second column beside the other items, so a long folder list no longer pushes the rest of the menu off the bottom of the window.
- The Autostart switch on that same menu now flips in place and leaves the menu open, so you can see which way it went and carry on, rather than the menu closing the moment you press it.
- StaXX now installs Docker Compose itself when the server has none, and puts it back after every reboot, so removing Compose Manager no longer takes your stacks' controls with it. A compose already present from anywhere else is never touched.
- The "updates waiting" count in the title bar now counts only stacks that still exist. Images left over from a removed stack no longer keep it lit.
- An update to a rebuilt image that keeps the same version number now says "a new build of 22.04 is available" instead of showing that same version as both running and available.
- The update chip on a row no longer flickers back into view for a moment while that row is busy pulling or has failed.
- A folder's update chip now names which stacks inside it have an update waiting, instead of just a count, and its hover text and wording now talk about stacks rather than services.
- Messages that used to appear as plain text in the black output box — the restart-pending panel, "nothing new found", the self-test, and several others — now show in the same style as every other question StaXX asks, and renaming a file or sharing a container's network now uses that same look instead of the browser's own plain pop-up box.
- While an update or a pull is running, the row itself now shows what is actually happening: how many layers are done, roughly how long the download has left, and a download bar and an unpacking bar with their amounts. It slides away on its own once the container starts.

## 00.02.00 — released 2026-09-03

- **The shell in the Manage tab is now Unraid's own terminal,** the same one the Console button opens, so nano, htop and anything else that draws a full screen work in it. When the shell ends the pane greys out with its last screen still readable, and Reconnect opens a fresh one.

- **Put several services back to earlier versions in one go.** The Versions tab has a "Put back several at once" mode: choose a version for each service, press once, and the stack is edited, saved to History and recreated in a single step rather than one service at a time.

- **A stack outside any folder can now be placed above a folder,** and starts in that order at boot. The top level used to draw every folder first, whatever you did.

- **Refreshing the page reopens the stack you were editing.** The open stack's name rides in the address bar, so a refresh, or a pasted link, lands back in the same editor.

- **A log left open in a background tab now checks in every half-minute instead of every second,** and catches up the moment you return to it.

- **Fixed:** the dimmed square shown over a stack's icon while it starts now fits the larger icon in the wide layout instead of sitting in its corner.

- **Fixed:** pressing "Write each one twice" on the dollar-sign dialog now closes the dialog as well as making the change.

- **Fixed:** in the wide table the state chips sit flush left under a left-aligned heading rather than floating in the middle of the column.

- **The flash-drive copy of a stack now includes its `.env` file,** and the switch that controls those copies is in the settings panel on the Storage tab. A copy restored from the flash drive is a complete definition again, not a compose file whose placeholders point at nothing.

- **The page no longer scrolls behind an open dialog.** Reaching the end of the editor or the settings panel used to scroll the stacks list underneath; the page now holds still, softly blurred, until the dialog closes.

- **Fixed:** pressing Discard on the settings panel’s "Discard changes?" question now closes the question as well as the panel.

- **Settings can show a picture of what each option looks like.** Under a setting's dropdown, a
  small screenshot of each option sits in a row, the chosen one outlined; clicking a picture picks
  that option. It starts with where StaXX appears in the menu.

- **The Settings panel was reworked.** Each setting now sits in its own
  titled box, with the explanation above the control rather than below it; the Docker menu setting
  gained its own pair of pictures; several settings were reworded for clarity and brevity; Where
  stacks may live moved onto the Storage tab; and the Docker menu setting locks itself off, greyed
  out, while StaXX is shown as a Docker tab, since there is no top-level button for it to replace.
  Related settings now share one box — the update check's schedule, when an update installs itself,
  and Docker Hub sign-in; the "when to install" box folds away unless updates are set to install
  themselves; registries you run yourself are now added one at a time to a list rather than typed as
  a comma-separated line; the update-check figures now show as a table at the end of that tab instead
  of a paragraph part-way through it; and the StaXXCrypt setting now explains, in plain words, what is
  actually inside the little container it builds.

- **The address column lists only ports that are actually reachable.** It shows the ports Docker is
  forwarding, plus the one port a service's web page answers on. Stacks with their own network
  address, or on host networking, no longer carry a row of internal ports nothing outside can reach.

- **The update status now lives at the top of the page, not above the table.** Last checked, how
  many updates are waiting, and how many author-example findings there are now show as small tags
  next to "StaXX" — at the right end of the title bar when the page has one of its own, in Unraid's
  shared tab strip when its tabbed view is on and StaXX has none, and otherwise on their own line
  above the buttons. The explanatory paragraph that used to sit above the table is gone — the
  store's location is already on the Settings page — and the table now starts a little higher, so
  one more row fits on screen.

- **On a tablet-sized window, the stack list is now a grid of cards instead of a squeezed table.**
  Each stack gets its own card — icon, name, state, address and its little graphs, three across —
  and a folder becomes a heading above its own row of cards. A stack running several services shows
  a cubes button in its corner; tap it to see those services as cards of their own, without the page
  underneath changing shape.

- **The stack table reads better on a wide screen.** Ports now stand in their own column beside the
  address instead of running on in one long line; a stopped stack's dash lines up under its column
  heading instead of sitting off to one side; the line under the column headings is now one
  unbroken rule instead of breaking into pieces; stack rows are a little taller, with a bigger icon
  and bigger WebUI/Logs/Repo/CA buttons that are easier to click; and an update pill now always
  reads "update ready", with a small tag icon showing when it also knows exactly which version —
  hover it to see both.
- **Hovering an update pill now shows a small card in the page's own style instead of the browser's
  plain tooltip.** The running and available versions, when it was last checked, when it is next
  due and why it is checked as often as it is now lay out as a short table instead of one long
  sentence. An image whose first check already found an update pending — Radarr was the one that
  gave this away — now shows its running version too, read straight off the container rather than
  left blank.
- **The page no longer grows a second scrollbar of its own.** Collapsing a stack or a folder was
  leaving a sliver of invisible extra room on the page, on top of your browser's own scrollbar —
  fixed at the source, so both scroll the same amount again.
- **Tidy no longer refuses a file over the commented example StaXX itself writes into it.** A
  trailing note indented under a setting now travels with that setting instead of being treated as
  a stray line — so a freshly scaffolded stack tidies cleanly instead of being refused outright. Its
  result is also shown as a proper notice above the file, not just on the small status line below it.
- **An image you haven't downloaded yet is no longer asked about at update checks.** There was
  nothing on your server to compare a registry's answer against, so the question was always wasted —
  it is now skipped, and asked promptly as soon as the image is actually here.
- **Checking for updates no longer spends any of your Docker Hub allowance.** It asks for a build's
  headers only, which Hub does not count — the allowance is only spent when you actually install an
  update.
- **Checking now runs every hour, asking only the images that are due, with a full look at every
  image at the time you chose.** Choosing "Once a week" used to mean each image was only asked about
  weekly; it now means the once-a-week full look happens then, while how often any one image is
  actually asked is still decided by how often it tends to change.
- **The settings panel now shows what each registry has actually been asked, and what it cost** —
  under Image updates, next to the check schedule. Being refused by Docker Hub now means something
  else on your address spent the download allowance, since a check itself costs nothing, and StaXX
  tries again within the hour rather than waiting for the next pass; the refusal notice on the stacks
  page says so and links straight to the new figures. Hovering an update pill also now says when that
  image was last asked, when it is next due, and why.
- **The wide bar of Intel and AMD graphics figures above the stack list is gone**, and a stack
  whose file asks for a graphics card now carries a coloured badge on its own row instead — Intel
  blue, AMD red, NVIDIA green. That badge stays even while the stack is stopped, so you can see
  which stacks have hardware in them without starting them, which the old bar could never show.
- **The user guide is now a manual rather than a description.** It opens with a walk round the
  screen you land on — every button, column, mark and menu item named, with a close-up picture of
  each — and a matching walk round the editor and the settings panel. The rest of the pages are
  step-by-step: adding an app from the catalogue and bringing in a container you already run are
  written as numbered walkthroughs you can follow with the screen in front of you. Everything is
  written shorter and plainer, and where one page shows something another page explains, the two are
  now linked.
- **The guide now covers removing a stack and the Manage tab** — the log, shell and file browser
  inside a running container — and every picture across the guide was re-taken against the current
  screen.
- **StaXX's own mark now sits in the corner of its page**, in place of the stock icon Unraid gives
  any plugin, so the page says whose it is at a glance.

- **A running container that nothing is checking can be offered a health check.** A green row only
  ever meant the container was going, never that the app inside was working. Click the pill on such a
  row — or use the button in the editor's health check section — and StaXX works out a question worth
  asking that image: a check written against a known database's own documentation, one the project
  published itself, or a plain fetch of the app's web page. It tries the candidate inside the running
  container first, so a check that cannot run is never offered. Where it knows no real question, it
  says so and offers nothing, because a check that can only ever say yes turns "nobody knows" into
  "looks fine". Nothing is applied without you accepting it, and the check it writes is ordinary
  compose that travels with the file to any machine.
- **A check says what it actually proves.** A web-page check tells you the page answered and nothing
  about whatever sits behind it; a database check has logged in and run a real query. The offer names
  which claim you are getting before you accept it.
- **A Community Applications template that carried a health check now keeps it.** It used to be
  explained away with a note saying compose had an equivalent, and then discarded.
- **A row can now say the app inside has failed, even while the container carries on running.**
  Where an image already checks its own health, a stack or service that reports unhealthy turns red
  instead of the plain running green, and a stack row names the part that is unhappy. Hovering any
  running pill now also says which of the two claims it is actually making — the container is
  going, or the app has been confirmed to be working — so a green row on an image that checks
  nothing can no longer be read as more than it is.
- **Dropping a `.staxx` file onto the stack list turns it into a stack.** Drag it onto a folder to
  land there, or anywhere else for the top level, and the folder under your cursor is outlined while
  you drag. A preview shows what is inside, where it will land, a name you can change, and the
  covering note the export carried; nothing is written until you confirm, the stack appears stopped
  with its values still to fill in, and a name already in use is refused rather than merged into or
  overwritten. That preview's count of values still to fill in now only counts real values, not the
  covering note's own mentions of them.
- **A password or hash containing a dollar sign now survives being written into the compose file.**
  Compose reads a bare dollar sign as the start of a variable name and quietly deletes it, which was
  eating part of every generated hash that began with one. A dollar sign is now doubled wherever one
  can reach a value — typed by hand, made with the Hash button, pasted in, or produced by a
  passphrase — and a file already carrying the broken, undoubled form is now noticed when it is
  opened, with a one-click, undoable fix offered beside it. Importing a Community Applications
  template does the same doubling on the way in, while still keeping the template's own original
  wording as the first entry in the new stack's history.
- **A stack's icon is a tile of its services' icons.** A file that states an icon for the stack
  itself, rather than for a service, is refused and says so.
- **Every compose file is laid out the same way, once, as it arrives.** However a file got here, its
  sections and each container's settings are put into one order, with a blank line between sections.
  The button in the editor brings an older stack into line. Order only: no line's text is ever
  rewritten, comments travel with the setting they sit above, blank lines are only ever added, and
  containers are never reordered against each other. Where StaXX cannot be sure a move would leave
  the file meaning the same thing, it leaves that part alone and says so.
- Fixed a device row's Notes box floating above the device's path box, and showing the word "Notes"
  twice — once as the column heading, once as a repeated hint under the box. Both boxes now line up,
  and "Notes" appears once.
- **The settings panel is now the size of the stack editor, with its controls split across five
  tabs** — General, Storage, Icons and images, Updates, and Registries and security — instead of one
  long scrolling list of twenty-five controls.
- **Starting a stack for the first time now shows the image downloading**, instead of a "Starting…"
  pill that never changed. While the image comes down the pill reads "Downloading image…" (with a
  rough count of how much has arrived, when compose reports it), and clicking it opens the same
  running log a failed start already offers. A brand-new stack started from the editor's "Save and
  start" now shows this from the moment its row appears, and it survives refreshing the page mid-download.
- **Two stacks that would end up sharing the same name are now caught before it happens.** If a
  stack folder's name matches one that already exists somewhere else in your store, a "shares the
  name" mark now appears in the state column explaining which folder it clashes with — because
  Docker can only ever run one of them, and the other reading as stopped is a symptom, not a fault.
  Removing the one that isn't running now only ever takes away its own folder, never the other
  one's containers by mistake. Renaming, moving, creating or importing a stack under a name already
  in use elsewhere is now refused up front, with a plain explanation of why.
- **A very long update badge no longer squeezes the rest of the row.** The status column had grown
  to fit the widest version pair on the page, which could crush the name and services next to it and
  add a sideways scrollbar. It now stops growing past a sensible width, and a badge too long for it
  is trimmed with an ellipsis on screen — hover it for the full "from → to" version pair.
- **The CPU, Memory, Network and GPU column headings now sit centred over their own graph**, not the
  whole column, so a heading still lines up with its figures whether the window is full width or a
  narrower one has packed those four into a compact block.
- **The column titles now sit inside each folder, not just once at the top of the list.** A folder's
  own row has nothing to do with most of those titles, so the single strip above everything read
  badly. Every expanded folder now shows its own row of titles directly above its stacks, and the
  loose stacks below the last folder get one of their own too.
- **A stack's status and update pills no longer overlap when a narrow column pushes them onto a
  second line.** They now space out with a small gap between them and sit centred in the column,
  instead of both hugging the left edge with the wrapped line printed a pixel over the first.
- **The Stack, Services, State and Address headings now sit centred against the full header row**
  once a narrower window packs the figures into a compact block. They used to sit at the top,
  beside CPU and Memory only, with a stray line cutting across the whole row underneath them; now
  the only mid-row line is CPU's and Memory's own, and it only spans those two columns. Services
  stays left-aligned, though, so its heading sits over the left-aligned service names below it
  instead of floating centred above them.

---

## 00.01.00 — released 2026-08-30

The release that makes a folder row show you what is actually in it, gives a stack folder with no
compose file a way to get one, and keeps a copy of every compose file somewhere a dead pool cannot
take it.

- **A copy of every compose file now lives on the boot volume.** If the pool holding your stacks
  ever dies, the definition of every container you run dies with it unless you had your own backup.
  StaXX now keeps a plain copy of each stack's compose file at the top of the flash drive — which
  Unraid already backs up wholesale, and which is readable before the array has even started. It is
  a shelf, never a second opinion: StaXX never reads it while your store is there, never compares the
  two to work out which is newer, and nothing ever comes back on its own. Turning it off is one
  setting; it ships on, because the people it protects are the ones who would never go looking for
  it.
- **A stack folder with no compose file can be given one.** Until now the row said the file was
  missing and left you to fix it over a network share. It now offers the same starting file "Add
  stack" writes. It is a repair route, not a second way to make a stack, and it says so.
- **Your first version is kept, not just your second.** A stack's history used to hold only the
  version each save replaced, so a brand-new stack — or a file you dropped in by hand — had nothing
  kept until its second save. That window is closed: the file is kept the first time you open it,
  the first time you run it, and after every save as well as before one. If the file then goes
  missing, StaXX offers your last saved copy back, with the date, and loads it into the editor for
  you to look at rather than writing it anywhere.
- **A folder row shows every service inside it.** All the icons, grouped rather than shrunk to
  nothing, opening into a grid when you hover and naming whichever one is under the cursor. Each is
  a way into the stack it stands for, and the two kinds of broken — a stack with no compose file,
  and one compose cannot read — are drawn differently instead of both being a shrug.
- **A stack shows the same picture everywhere.** The row and the editor show each service's icon
  the same way.
- **A container with its own address no longer pretends to publish ports.** On a macvlan or ipvlan
  network the outer port is ignored by Docker entirely, so the box asking for it is gone and the
  recipe is shown instead. A port already written is kept as a note rather than deleted, and a stack
  whose ports cannot do anything says so on its row.
- **The log and the shell share the width.** A drag handle between them instead of taking turns, and
  the log keeps up, reads more easily and stays inside the dialog.
- **Fixes:** the takeover no longer asks whether it worked on top of the page that answers that; the
  glossary explains the two kinds of network and its ports section describes what ports now do; and
  a declined switch that changed nothing now says so rather than implying it did something.
- **For the record:** numbered releases install the ordinary Unraid way again. 1.2.0 shipped with a
  manifest naming a package that was never uploaded, so installing by plugin address failed. That is
  fixed.

---

## 1.2.0 — released 2026-08-28

The release that gives StaXX one home. Everything it keeps — your stacks, the zips of ones you
have removed, and its own settings — now lives in a single folder you
choose, instead of being spread across the flash drive in places nobody could reasonably find. The
flash drive keeps three lines, and only because they have to be readable before your disks have
started.

- **One folder, chosen by you.** The stacks folder and the archive folder used to be two separate
  settings. They are now one data store, with `stacks`, `archives` and `config` inside it under
  fixed names. Opening the settings shows the store and the three folders beneath it, so there is
  nothing to guess at.
- **StaXX now asks where its data should go, and explains the choice.** Nothing is written anywhere
  until you have chosen — the flash drive is no longer a silent default. The screen suggests the
  folder beside wherever your application data already lives and shows its working: which pool,
  whether Unraid reports it as redundant, and how much room is free. Eight reasons sit collapsed to
  a line each, so you can accept the suggestion in one press or read why a pool beats the share
  layer, why an array disk or a network mount is a poor home, what Unraid's mover would do to the
  wrong choice, and that nothing is backing any of it up until you say so.
- **It will not let you choose badly while your disks are still starting.** A machine that has only
  just powered on can show the flash drive as the only visible option, which is exactly the trap
  this exists to remove. StaXX says the disks are still coming up, offers nothing selectable, and
  invites you to look again shortly.
- **Pointing it at a folder that already holds something tells you what is there first.** A folder
  StaXX already manages is adopted and its stacks listed. A pile of ordinary compose files is
  adopted too, with the plain statement that nothing has been filled in for them yet — nothing
  described — and that they will run exactly as they are.
- **Moving the store moves all of it**, verified file by file, with the copy checked byte for byte
  before anything is switched over and the original left untouched until it has been. A large move
  now reports where it has got to instead of appearing to hang. Nothing is sampled or skipped: the
  zip of a removed stack is the only copy of it, and there is no re-fetching that.
- **Almost nothing is left on the flash drive.** Three lines remain — where the store is, and the
  two settings deciding where StaXX appears in the menus — because those have to be readable before
  your array is up, or when StaXX itself is not working. That means Unraid's own settings page for
  StaXX keeps working as the way back to the ordinary Docker menu, whatever else has gone wrong. A
  new [Where StaXX keeps its things](docs/guide/where-things-live.md) page explains all of it.
- **While your array is starting, StaXX says so** rather than looking normal. Its settings are on a
  pool that has not mounted yet, so it shows the shipped defaults for a moment and tells you that is
  what you are looking at. Nothing is lost and it corrects itself.
- **Nothing was backing your compose files up, and now StaXX says so.** The Appdata Backup plugin
  most servers run works from each container's volume mappings, and StaXX's own folder is not one —
  so sitting inside appdata was never enough. StaXX reads that plugin's settings and tells you
  whether its folder is listed, hands over the path and a link to the right field, then watches for
  it to appear. It never writes to another plugin's settings, and it only ever says "listed", never
  "backed up". After a move it also points out the old entry now naming a folder that no longer
  exists, which would otherwise let a backup report success while copying nothing.
- **Where the stacks may live is stricter, and explained.** One rule now decides what counts as a
  risky location, because the bug behind this was two places disagreeing: the suggestions checked
  whether Unraid's mover would empty a share and a typed path did not, so a share about to be
  drained onto the array came back as usable. A new setting decides whether that rule refuses or
  merely warns. Two refusals ignore it, being risks nobody accepts on purpose — a location that
  lives in memory loses everything at the next reboot, and a whole share as the stacks folder makes
  every folder in it read as a stack.
- **The folder browser now knows what it is choosing for.** Picking where the stacks live shows
  array disks, unassigned drives and network mounts greyed out with the reason rather than hidden,
  and its Create button no longer quietly makes a new Unraid share. Choosing a volume path for a
  container is unchanged.
- **StaXX can now fill in a stack's icon, description, category, links and web address for you** —
  and shows where each answer came from before writing anything. A field that is empty is filled and
  named afterwards; one that disagrees with what was found is shown beside it with neither chosen
  for you. Nothing is remembered between runs, so the compose file stays the only source of truth.
- **A service held back by a compose profile now says so.** StaXX does not pass profiles when it
  starts a stack, so such a service is skipped — with no error and no mark on the row, because
  compose is doing exactly as it was asked. The field now says what will happen.
- **A name matching another stack now says why it did not connect.** Previously it was dropped in
  silence; it now names the stack, the service and the network that would have to join them. A
  container holding its own address on your network is recognised when that address is typed, worded
  as depending on the network allowing it, because StaXX cannot see your router.

---

## 1.1.0 — released 2026-08-27

The release that makes update checking trustworthy. StaXX now asks image registries directly
instead of going through Docker, which means it asks the right one, asks far less often, and
finally works for registries other than Docker Hub — including one you run yourself.

- Update checks now go to the registry the compose file actually names. A container hosted on
  ghcr or lscr was being asked about at Docker Hub, which wastes the one allowance that is
  genuinely tight and would have given a wrong answer the day the two drifted apart. Version
  numbers follow the same rule now, not just the fingerprint.
- Checks are cheaper and better paced. StaXX asks "has this changed since last time?" rather
  than "what is it?", so an unchanged container no longer re-reads everything about itself — three
  questions per container per check became one. A container pinned to an exact version is never
  asked at all, one on a numbered version waits a week, and only the moving tags keep the
  six-hourly rate.
- A container whose check keeps failing now says so, after five failures in a row, with how many
  and over what period — and eases off to once a day, so a repository that has gone away stops
  costing four questions daily. Every fortnight the shortcut is thrown away and the full question
  asked again, so a registry with a broken answer cannot hide an update behind it forever.
- Update checking now works against a registry on your own network, even without a proper
  certificate. Name the host in Settings and only that host is reached over plain http, or trusted
  on a certificate it made itself — no wildcards, nothing guessed, and a password is never sent to
  a host reached in the clear.
- Registries that behave unusually are handled rather than failing quietly. One serves nothing to
  identify an image by, so its fingerprint is worked out from exactly what it sent; one needs no
  sign-in at all; one asks you to sign in on a completely different address. All measured against
  twelve real registries, and every fingerprint proved identical to what Docker itself reports.
- The update badge is fixed twice over. It could only be pressed on the first draw of a row, so it
  went dead the moment you used it — a repaint replaced the button with something unpressable. And
  it came back after a successful update, because half of the comparison was still last night's
  answer about a tag that had since moved. Where the two halves disagree, the registry is now asked
  again, a few containers at a time; one that cannot be reached leaves the previous answer alone
  rather than inventing a new one.

---

## 2026.08.26 — released 2026-08-26

- Every new stack — from Community Applications, an imported template, Docker Hub, a local image,
  or the blank starting point — now gets these fields written in automatically before you ever see
  it. Pasting a whole compose file into a new stack does the same the moment it lands. An existing
  stack with none of these fields shows a note in its editor offering to add them, and a new
  "Add missing StaXX fields to every stack…" button in Settings does the same across every stack at
  once, showing what would change before anything is written.
- Setting the web interface port now removes the leftover "not set yet" comment for it, instead of
  leaving a dead placeholder sitting above the real line.
- A service that had none of these fields yet is left with an empty block until something is
  uncommented into it, which reads as "nothing set" rather than a real setting — the metadata check
  now accepts that shape at the container level. Measured directly against Docker Compose: an empty
  or filled-in block never changes whether a running container is considered up to date with its
  file.

- The editor now shows each service's own icon in its heading, at a size worth looking at, since that
  is the screen where an icon is chosen. A service with nothing recorded shows a letters tile rather
  than a guess, which is the useful signal.
- The note offering to add missing StaXX fields now names which ones are missing, in words rather
  than setting names, instead of claiming a file has none of them when it plainly holds several.
- A stack no longer reports its own container as the thing already using a port it wants. Which
  containers belong to the stack being edited is now read from the label Docker records, not guessed
  from container names — a guess that never matched a stack converted from an Unraid template, since
  those name their containers outright.
- A password can now be made up for you in the box that needs it, as a passphrase or a random string,
  and turned into the hashed form some containers ask for. The hashing runs in StaXX's own tiny
  container, built only when asked, with no volume, no port and no network, and the password is
  handed to it on its input stream rather than on a command line anyone listing processes could read.
  Four hash formats, each refused until a self-test has proved it works on this machine.
- StaXX now notices when two services in one stack share a password or a folder, or name each other,
  and asks whether that is deliberate. Say yes and the answer is kept in the stack's own file, so it
  travels with it; from then on, changing one side writes the other to match, both boxes and the file
  together inside a single Undo.
- The buttons on the offer to point a new stack at a database living in another stack now work. They
  did nothing at all before, and said nothing about why.
- A container's name is now recognised whatever case it is written in, the same way Docker itself
  resolves it, both for a container in another stack and one named inside the same file. This is not
  loose matching: a shared password is still compared exactly, because two passwords differing only
  in case are two passwords.
- An update that has been installed is now noticed at once. The "update ready" badge was drawn from a
  remembered comparison that nothing refreshed after a pull, so an update that plainly succeeded kept
  reading as pending until the next scheduled check came round. The automatic update queue had the
  same blind spot, and could re-apply a stack it had already finished every fifteen minutes.

## 2026.08.21 — released 2026-08-22

The first version worth writing down. Nothing before this was packaged or tagged, so this entry
covers the state of the whole plugin rather than a list of differences.

### Where it stands

In daily use on the author's own server, and far enough along to judge on its merits. What it is
not yet is packaged: there is no one-click install, and it is not listed in Community
Applications.

### The stack model

- A stack is a folder holding a compose file. The page is a direct view of one folder on the
  server; no database, no index, no metadata kept alongside.
- Folders one level deep, created and renamed as ordinary directories.
- Running containers are matched back to their folder even after the folder has been moved.

### The editor

- Form, file, and both side by side, with the highlight following between them.
- More than twenty groups of settings, switchable, with anything the form cannot take apart shown
  in an Advanced block rather than hidden.
- Comments become help text and help text becomes comments; two marks for "secret" and "required".
- Suggestions, hover help, and find-and-replace in the file view.
- Advisory checks that never block a save: missing folders, unfillable placeholders, missing
  companion files, ports already in use, and the file put past Docker itself.
- Pickers for a folder, a timezone, and a device from this server's hardware.
- Every file in the stack folder editable as a tab, including binary uploads such as certificates.
- Sanitise, which hides values marked secret for screenshots and locks the window while on.

### The stacks page

- Per-container processor, memory, network and graphics figures with sparklines. Graphics is read
  per container for Intel and AMD cards; Nvidia is recognised but reports no figures.
- Per-container state, uptime and health.
- Web page, logs, project page and support thread buttons on every row.
- Badges for updates, withdrawn tags, registry moves, drift from a source, and an image mismatch.
- Rows follow Docker's own event stream rather than polling; the statistics sampler stops itself
  when no page is watching.

### Getting apps in

- Search across Community Applications, Docker Hub, and images already on the server.
- Community Applications templates converted to compose files, with descriptions kept as comments
  and anything that cannot be translated named in a warning.
- Installs made through Unraid's own Apps page can be caught and made into stacks.
- Existing containers imported from Unraid templates or Compose Manager projects, arriving locked
  until reviewed.

### Running things

- Start, stop, restart, update and remove, per stack or per container, detached with streamed
  output.
- Restart rebuilds only what no longer matches the file.
- Per-container live log, root command line, and a file browser inside the running container.

### Updates

- Registry checks that tell an ordinary update from a moved base image, a withdrawn tag or a
  changed registry.
- Comparison against the example compose file an image's own author publishes.
- Show, notify, or install automatically, with a delay, a countdown, a quiet time, a queue, and
  per-stack overrides.
- Roll back to a kept previous version; automatic clean-up of images nothing needs.
- Optional Docker Hub sign-in to raise the hourly check limit.

### Everything else

- Autostart written into and read back from Unraid's own boot list, with drag-to-order and
  per-entry pauses.
- Removing a stack archives its whole folder as a zip rather than deleting anything.
- One settings panel covering placement, storage, what may leave the server, and updates.
- Optional takeover of the Docker menu, which modifies no Unraid file and is fully reversible.

---

## Before this

Everything before this was unreleased work, and is not listed.
