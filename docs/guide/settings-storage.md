# Storage tab

<!-- index: 82 | the Storage tab: the data store, moving it, checking your backup, flash-drive copies, image clean-up, what Unraid Docker and Compose Manager left behind, and archived stacks. | parent: settings.md -->

[StaXX guide](README.md) › [Settings](settings.md) › Storage tab

The **Storage** tab, in [the settings panel](settings.md), holds where your stacks are kept, the
copies StaXX keeps for safety, and the tools for clearing out old images.

![The Storage tab in full: the Data store box with its folder path, the Protect me from myself switch and the three folders under it; Copies on the flash drive with its two dropdowns side by side; the Unused image management box in two columns, with the Scan stored images button beside Keep the images, and Warn when image storage is this full beside Or when clutter is this old; and the Archived stacks list of zips with dates and sizes](../images/guide/settings-storage-tab.png)

## Data store

| Setting | Choices | Default | What it does |
|---|---|---|---|
| Data store | A folder path | blank | The folder where StaXX keeps your stacks and the copies of ones you have removed. Type a path, pick one with the folder button, or use **Move the data store** to have StaXX move everything for you. See [file locations](where-things-live.md). |
| Protect me from myself | On / Off | On | With this setting on, the folder picker will not let you choose a store location that could result in the loss of your data. With it off, the picker presents every storage location on your system, whether or not it could lose your files. Even with it off, two places are never allowed: anywhere that is wiped when the server restarts, and the top level of a whole share such as appdata, where every folder inside it would be mistaken for a stack. |

### Data store links

Two links sit under the Data store box:

- **Move the data store** opens *Where should stacks live?*. It suggests a good place and explains
  any place it will not offer. The move copies everything to the new location, checks the copy is
  complete, and only then removes the original.

  ![The Where should stacks live dialog: the current location, a Move it to box with Browse, the Move the data store button, and a Not offered list explaining why two pools are not suggested](../images/guide/settings-move-dialog.png)

- **Check your backup** opens *Is StaXX in your backup?*, which checks whether the Appdata Backup
  plugin's list of extra files includes your data store folder. If it does not, copy the path shown,
  paste it into that list on a line of its own, and press **Save** on that page. Being listed is not
  the same as a backup having run; see the [Self-test tab](settings-self-test.md).

  ![The Is StaXX in your backup? dialog when the folder is not listed: the data store path in a box, a Copy the path button, an Open your backup settings button, and a line saying it is watching for the folder to appear](../images/guide/settings-backup-dialog.png)

  The same window lists **App folders your backup skips**. These are folders your apps use that are
  written with their drive's own path, such as `/mnt/cache/appdata/app`, where the backup plugin
  only saves `/mnt/user/appdata/app`. Press **Fix and apply** to change the path in the stack's file
  and restart the stack. The old version stays in the stack's history. When a folder is set outside
  the compose file, the window says which value to change and where. A notice on the stack list
  tells you when any are found.

  ![The Is StaXX in your backup? dialog: the line Found in your backup plugin's list, then App folders your backup skips with three boxes: Media/jellyfin with two folders on /mnt/cache/appdata and the /mnt/user/appdata path each needs, and a Fix and apply button; Tools/photos with a sentence saying its folder comes from the stack's .env file and which value to change, and a line saying its share is spread over more than one drive; and old-notes, an app outside StaXX, with Change this folder in the app's own settings](../images/guide/settings-backup-skips.png)

## Copies on the flash drive

| Setting | Choices | Default | What it does |
|---|---|---|---|
| Copies on the flash drive | Keep a copy of every compose file and its icons there / Do not write copies | Keep a copy | With this on, every time you save, start or update a stack here, its file and its app icons are copied to the flash drive if they have changed. Unraid already backs up the flash drive, and each copy is dated from when the file last changed. If the data store were ever lost, StaXX offers to bring every stack back from these copies — see [if the data store is lost](recovery-and-redundancy.md). With it off, no copies are written. |
| Keeping the copies current | On a schedule / Live | On a schedule | How a change made outside StaXX — the file edited by hand and the container recreated at a command line — still reaches the copy above. **On a schedule** compares every stack with its copy once an hour and rewrites the ones that differ; a change made this way can be up to an hour behind. **Live** keeps a small process running that refreshes a stack's copy the moment its container is recreated, however that was done, at the cost of one process that runs all the time; a daily sweep still runs as a backstop. Only means anything while the setting above is on. |

## Unused image management

| Setting | Choices | Default | What it does |
|---|---|---|---|
| Scan stored images | — | — | Pressing **Scan stored images** shows a bar of **Docker's image storage**, split into **In use**, **Kept for rolling back**, **Clutter** and **Free**. Under the bar, **Build cache** shows how much room build cache takes, with a **Clear build cache** button. Below that is the clutter, grouped by where it came from, with the space each image takes. Every image in the list starts ticked. Untick any you want to keep, then press the **Remove** button. The copies kept for rolling back sit under **Kept so you can roll back**; press it to open that list. If a container can no longer be read, its details appear at the top with a **Remove this broken container** button. It asks you to confirm, and leaves the container's data folder where it is. |
| Keep the images | Yes / No — remember the version numbers only | Yes | With this on, earlier versions stay on the server, so rolling back is instant. With it off, only their version numbers are kept, and rolling back downloads that version again, which only works while the source still has it. |
| Warn when image storage is this full | 50 to 99% | 85% | When there is clutter to clear and Docker's image storage is this full, a notice appears on the stack list. |
| Or when clutter is this old | 1 to 365 days | 30 days | When any clutter has gone unused for this many days, a notice appears on the stack list, however much space is free. |

### Scan stored images

Press **Scan stored images** to open the window.

![The Scan stored images window: a notice about a container Docker cannot read, with its details and a Remove this broken container button; the Docker's image storage bar and its key; the Build cache line with its Older than 7 days choice and Clear build cache button; the clutter grouped under Left behind by updates, Left behind by rebuilds, Older versions and Not used by any stack, every row ticked with its size; Kept so you can roll back folded shut at the bottom; and the Remove 8 images button](../images/guide/settings-scan-images.png)

The bar at the top shows how Docker's image storage is used. The line above the image list says how
many images are clutter.

#### Build cache

The **Build cache** line under the bar shows how much room build cache takes, and how much a clear
frees. Build cache counts as clutter in the bar and in the storage notice.

![The storage bar: In use in solid grey, Kept for rolling back in blue stripes, Clutter in dotted amber and Free as a dashed outline, with a key giving each size; under it the line Build cache: 3.4 GB in 41 entries. Clearing frees 900.0 MB, with the Older than 7 days choice and the Clear build cache button; and the line 8 images, 1.8 GB, are clutter and can be removed](../images/guide/settings-scan-images-bar.png)

1. Choose **Older than 7 days** or **All unused**.
2. Press **Clear build cache**.

When it finishes, the window says how much space was freed. StaXX also clears build cache older than
7 days by itself every Sunday morning.

#### Removing images

Untick any image you want to keep, then press the **Remove** button at the foot of the window. Press
**Kept so you can roll back** to see the copies kept for rolling back.

#### Broken containers

If a container can no longer be read, its details appear at the top of the window: when it was set
up, whether it ever ran, its image, its data folder, its network address and its limits. Press
**Remove this broken container** to remove it.

![The notice for a container Docker cannot read, with Set up, Ever run, Image, Database, Data folder, Network, Unraid template and Limits rows, and the red Remove this broken container button](../images/guide/settings-scan-images-broken.png)

Confirm to remove it. Its data folder and its Unraid template stay where they are.

![The confirmation: Remove the broken container "old-database"?, saying its data folder and its Unraid template are kept, with Cancel and a red Remove container button](../images/guide/settings-scan-images-confirm.png)

## Left behind by Unraid Docker and Compose Manager

![The Left behind by Unraid Docker and Compose Manager box: plex-old and sonarr-test under Templates for apps that no longer exist, nextcloud under Apps still set up in Unraid's Docker tab, old-database with a red Damaged chip under Damaged apps, Compose Manager's settings folder with its size and two projects, plex-old and old-database ticked, and the Clear out 2 items button](../images/guide/settings-storage-leftovers.png)

This box appears when apps you no longer run through Unraid have left settings files behind.

1. Tick what you want gone.
2. Press **Clear out**, which counts the items you ticked.
3. Read the list of what will be removed, then press **Clear out** again.

| Group | What is in it | Clearing it |
|---|---|---|
| Templates for apps that no longer exist | Unraid templates with no app behind them | Removes the template. |
| Apps still set up in Unraid's Docker tab | Apps made the Unraid way that you no longer use | Stops the app if it is running, then removes it and its template. Its data folders stay. |
| Damaged apps | Apps Docker can no longer read, marked **Damaged** in red | Tries to remove the app, and removes its template if it has one. |
| Compose Manager's settings folder | Shown once the Compose Manager add-on is removed | Removes the folder. Bring any project that still has a container into StaXX first. |

![The confirmation under the box: This removes:, then plex-old, the template, and old-database, the damaged app, a line saying a running app is stopped first and that templates and folders can be put back from Kept copies, and the Clear out and Cancel buttons](../images/guide/settings-storage-leftovers-confirm.png)

If Docker will not remove a damaged app, StaXX offers to restart Docker and try again. Every container
on the server stops for about a minute while it does. The ones set to start automatically come back on
their own; any that will not are named first. Press **Restart Docker and try again**, or **Not now** to
leave it.

![Under the clear-out log, which says Docker would not remove the damaged app old-database: the offer saying restarting Docker usually lets old-database go, that every container stops for about a minute and the ones set to start automatically come back, that test-nginx will stay stopped until you start it, and the Restart Docker and try again and Not now buttons](../images/guide/settings-storage-leftovers-restart.png)

Clearing an app can leave its image behind. **Scan stored images** clears it.

### Kept copies

StaXX keeps a copy of everything it clears, listed under **Kept copies**.

- Press **Put back** to return a template or the settings folder. To use a returned template again,
  make the app from Unraid's Docker tab with **Add Container**.
- Press **Delete for good** to remove a copy. It cannot be put back afterwards.

![Kept copies with one set dated 2026-10-02 10:15: the plex-old template and the compose.manager folder, each with a Put back button, and Delete for good under them](../images/guide/settings-storage-leftovers-kept.png)

## Archived stacks

| Setting | Choices | Default | What it does |
|---|---|---|---|
| Archived stacks | — | — | Shows the zip of every stack you have removed, with its date and size. Nothing here can be changed. See [removing a stack](removing-a-stack.md). |

## Save refusals

| What it says | What to do |
|---|---|
| The data store cannot be moved in the same save as another setting | Change the store's location on its own, or use **Move the data store**, which copies everything first. |
| The data store cannot be reached right now, so this cannot be saved | Wait for the pool holding the data store to finish starting. Until then, only the store's location and the two menu settings can be changed. |
| The data store must be somewhere under /mnt/ | Choose a location on one of your shares or drives. |
| It would be created on a filesystem that lives in memory | Choose a share or a real drive; that location is wiped every time the server restarts. |
| That is the whole of the share, and every folder in it would be read as a stack | Use a folder inside the share instead — the message names the exact path to use. |
| The new location already holds something | Choose an empty folder, or a path that does not exist yet. |

## Terms used here

Any word you are not sure of is in the [glossary](../glossary.md).

Back to [the StaXX guide](README.md).
