# Using Tripwire: a guide for corp members

Tripwire is our shared wormhole map. Everyone on the same mask sees the same
signatures, chain, intel, fleet and structure timers, and it updates for
everyone within a few seconds. This page covers getting in and what each part
does. Your host has the setup side in [HOSTING.md](HOSTING.md).

## Getting in

1. Open the address your host sent you.
2. First time: press **Register now as User** and log in with EVE. A CEO or
   director who will manage the corp mask then also uses
   **Register now as Admin**, which checks their roles in game.
3. After that, choose **Login**, then **EVE SSO**.
4. Pick the mask from the menu at the top (the name in brackets). The corp
   mask is the one shared with everyone; your personal mask is just for you.

## Adding your characters

Logging in only tells Tripwire who you are. To have the map follow you,
add each character you fly:

1. Open **Settings** (the gear, top right), then **Account Settings**.
2. Press **Add character**, log in with the character on EVE's page and
   approve the list of permissions.
3. Repeat for alts. **Set active** picks the character the map follows. The
   same list is in the dropdown under the portrait at the top.

In that dropdown, each character's arrow icon is **Tracked**: tracked
characters get group Set Destination / Add Waypoint, and their jumps are
mapped. **Unselect all** untracks everyone. Tick **Track all online
characters** and Tracked follows each character's online status instead:
logging in tracks it, logging off untracks it (a click on the icon still
works until that character's next log-in or log-off).

![The Tracking dropdown: Track all online characters and Unselect all above the character cards](docs/screenshots/guide/tracking.png)

**When your host turns on a new feature,** they will ask you to add your
characters again. Press **Add character** and log in with the same character:
that replaces its old login with one that carries the new permissions. You
don't need to remove it first. Until you do, the new panel tells you the
character is missing a permission.

## The screen

By default every panel fits in the window: System, Signatures and Price
check on the left, the chain map over Intel in the middle, and Route, Fleet
and Structures on the right.

![The default layout: System, Signatures and Price check on the left, the chain map over Intel in the middle, Route, Fleet and Structures on the right](docs/screenshots/main-view.png)

- **Rearrange it:** click the layout icon (top right, "Customize layout").
  Drag panels by their header and resize from the corner. The menu that opens
  lets you tick panels on or off (Comments is off by default) and has
  **Reset to default layout**. Click the icon again to save.
- **Background:** a plain dark one so the panels stand out. To use a picture,
  set **Background Image** under Settings → General Preferences.
- The ↗ in the Intel and Price check headers opens that tool on its own page,
  handy for a second monitor.

## Chain map and signatures

Paste your probe scanner results into Signatures as usual. The list sorts
itself by type (Data, Gas, Relic..., holes last) and then by sig ID after
each paste, and keeps that order until you click another column. Holes you jump through are added to the
chain on their own.

![The Signatures panel sorted by type: Data, Gas and Relic sites first, unscanned holes last](docs/screenshots/guide/signatures.png)

Each system on the map can have a small **status tag** on its top-left
corner, so it never covers the system's class or name. The tag holds a
segment for each thing going on there, most urgent first. It shows up to
three segments, and "+2" means two more. Hover over a segment for its
details.

- **☠ kills:** player kills in that system in the last hour (red under 10
  minutes old). Click for the system on zKillboard. When a new kill (ship,
  pod or structure) lands, that system's tag flashes a border for 15
  seconds: green when your mask's own pilots made the kill, red otherwise. A kill anywhere on the chain also pops a red alert with the time it came in. It stays up for an hour, or until you click it, and only the five newest stay on screen. Turn these off under Settings → Chain Map
  Settings.
- **◉ intel:** pilot counts pasted by a scout, red, amber or green (see
  Intel). Click to open them in Intel again.
- **⇅ mass:** how much of the hole's mass our logged jumps have used. It shows
  only once the hole is half used, or is (or should be) destab or crit. Lower
  figures are in the Mass dialog (see Rolling holes).
- **⚑ fleet:** our fleet members in that system (from the Fleet panel).
- **⚔ / ☣ / ⛏:** a sov fight coming up, an incursion, or a skyhook that can be
  raided (red while its window is open). Hover for details.

Right-click a system for more, including **Mass** and clearing intel.

- **Holes expire by themselves:** a hole leaves the map when its life runs
  out: 4 hours after it's marked EOL, 1 hour after it's marked <1h, or at the
  end of its full life. Changing its mass or name doesn't restart the clock.
  Marking it stable again does give it back its full life.
- **Undo / redo on the map:** the map's toolbar has the same undo and redo
  buttons as the Signatures panel (Ctrl-Z / Ctrl-Y work too), so you can take
  back a change you made from the map without going to the list.
- **Class hotkeys:** click a hole on the map whose system isn't known yet (a
  new signature, or one that only says where it leads). It gets a dashed
  outline. Then press **1** to **6** for Class 1 to 6, **Q** for high-sec,
  **W** for low-sec or **E** for null-sec, and the hole is marked as leading
  there. Hold **Shift** with the key (Shift+1, Shift+Q...) to mark it EOL at
  the same time. Esc or a click elsewhere lets go. Undo takes it back.

  ![A new hole picked on the map, waiting for a class key; undo and redo in the map toolbar](docs/screenshots/guide/chain-hotkeys.png)

## Intel

Paste anything EVE lets you copy into Intel:

- Local, the overview, D-Scan, a fleet window, chat lines and links.
- A kill report.
- A single pilot, corp or alliance name, from Show Info or Character
  Information.
- zKillboard and EVE Who links.

![An Intel lookup of one pilot: tags, corp and alliance with intel buttons, danger and kill stats, and the × that clears the results](docs/screenshots/guide/intel.png)

What you get:

- **Pilots** each get their zKillboard record, how old the character is, how
  long they've been in their corp, and tags such as **War target**, **New
  char** or **Cyno**.
- **Escalates** (red), **Outnumbers you** (amber) and **Fair fight** (green) say how hard a pilot's
  group is likely to hit back, from their recent kills (NPSI fleets left
  out). Escalates: capitals often land on their kills, or their usual gang
  is 15+ pilots and at least twice the pilots online on your mask. Fair
  fight: no capitals, and their usual gang is no bigger than your mask's
  online pilots (give or take a couple). Outnumbers you: anything in
  between. Hover for the numbers. It's a guess
  from killmails, not a promise.
- **Flies with** lists the corps and alliances each pilot most often kills
  alongside. Kills by NPSI fleets (public roams with pilots from lots of
  unrelated corps, big or small) are left out, and it says how many. On a
  corp or alliance card, a group has to be on at least 2 of their kills to
  count.
- **Structures** (citadels, refineries, POSes, customs offices, from the
  overview or D-Scan) are listed with their owner. The owner comes from the
  overview's Corporation and Alliance columns when the paste has them, and
  otherwise from recent killmails in the system. Set the **System** box when
  the paste is from somewhere other than where your scout or you are viewing.
  The groups active in that system on killmails are listed too.
- **Likely run by:** groups often own their structures through a holding
  corp, a few alts that exist only to own them. When the owner looks like one
  (10 members or fewer, and none of them on kills or losses there), or another
  group is tied to the structure, the owner gets a **Likely run by** line with
  the best guesses and how sure it is (high, medium, low). Hover for why. What
  counts, strongest first:
  - the owner corp sits in the group's alliance;
  - the holding corp's CEO used to be in the group;
  - the group's pilots got kills the structure shot on too;
  - they kill there often, on many days, and most of their kills are there.

  Known nomad and hunting groups (WiNGSPAN by default) and groups whose kills
  are spread over many systems count for much less, because killing in a
  hole isn't living there.

  ![A structure owned by a holding corp: "Likely a holding corp", likely run by Deep Reef (medium)](docs/screenshots/guide/structure-operator.png)
- **Corps and alliances** in the paste are listed. Click one, or paste its
  name on its own, for its card:
  - members, CEO or executor, founding date, and danger;
  - kills this week, top pilots, where it hunts and what it flies;
  - who it **flies with** and who it **shoots**;
  - earlier alliances and member corps.
- The **members** button beside a corp shows who joined and left it recently,
  from EVE Who.

**Scouting:** click the magnifier on your character's card (the dropdown
under the portrait) to make it the scout. Pastes of who's around (Local, the
overview, D-Scan, a fleet window) are then pinned to the system you're in, as
intel on the chain map that the whole mask sees for two hours. Red means
someone dangerous is there, green means likely targets.

A **kill report** or **chat** paste is looked up the same way but is never
pinned. A kill report is a past fight, maybe somewhere else, and its corps and
alliances are the pilots' current ones. Chat names the people reporting as
well as the hostiles.

## Price check

Paste items from your inventory, a container, a contract, a cargo scan or an
EFT fit to see what they're worth at Jita, Amarr, Dodixie, Rens or Hek.

## Route

Plan a route through gates, every hole on the mask and the public Thera and
Turnur connections, steering round camps, smartbombers and gank spots.
Holes whose life has run out are left out.

![RTB in the Route panel: two pilots away from home, one ticked, each with their own route back](docs/screenshots/guide/route-rtb.png)

- **Mode:** Fastest, Balanced or Safest. **Ship** leaves out holes your hull
  can't fit through. **Space** can prefer or insist on highsec.
- **Plan** goes from where your character is to the **To** box.
- **Sell** takes your pasted cargo hold and routes it to the best buyers:
  blue loot to Sleeper buyers, Rampancy Data Dumps (red loot) to their NPC
  buyers, and the rest to the hub that pays most.
- **RTB** (return to base) plans a way home to the open chain tab's system
  for each of your linked pilots, from wherever each one is. Tick the pilots
  you want to send home (nobody is ticked to start with; **online**, **all**
  and **none** are quick picks) and click **Set destination**: each gets their own route.
  A tab with no system set needs one first (edit the tab).
- Under the route it says why it chose that way and what it avoided.
- A route through a ganking choke with a live gate camera (Uedama, Sivala,
  Ahbazon, Ohide, Odin, Esescama) gets a link to the UedamaScout Twitch
  stream, so you can look before you jump.
- **Set waypoints** sends a Plan or Sell route to the ticked characters'
  autopilot. It sets only the waypoints the autopilot needs to fly the
  planned route: each stop (Sell goes to the buyer's station), where you
  take a wormhole, every lowsec/nullsec system, and wherever the autopilot
  could pick another way. A long highsec trip is a handful of waypoints, not
  one per jump. Wormhole hops are listed as "Take ABC-123 in X to Y".
  Next to the button, **online** ticks just the characters that are logged
  in, **all** ticks everyone and **none** clears the list. RTB's pilot list
  has the same three.

## Fleet

EVE only shows a fleet to its **boss**, so the Fleet panel works through
whoever is bossing. The boss needs Tripwire open with that character added;
everyone else on the mask then sees the fleet too.

![The Fleet panel: your own fleet with doctrine tools and each pilot's ship and fit, and another fleet on the mask shown view only](docs/screenshots/guide/fleet.png)

- **Roster:** every fleet on the mask, everyone's ship and system by wing and
  squad. A ⚑ on the chain map shows where members are. Your own fleet (the
  one you're boss of) is listed first and marked **(yours)**; the tools below
  work only on it, and other fleets are view only.
- **Composition:** your fleet's pilots counted by role (DPS, Logi, Tackle, EWAR, Links and
  so on). **hulls** shows the count per ship type.
- **Templates:** shared by the whole mask. **new** starts one, **save as
  template** copies a running fleet, **copy** makes a variant. In the editor,
  drag pilots between slots or type a name into a squad and press Enter. Add
  doctrine ships for the fleet or per squad.
- **Doctrine check:** pick a template in your fleet's **Doctrine** box, and
  the roster flags anyone **off doctrine**, **out of place** or **not in
  template**, and lists template pilots who haven't joined yet.
- **Build fleet:** form a fleet in game, then press **Build fleet**. Tripwire
  creates and names the wings and squads and invites every pilot in the
  template straight into their slot. Pilots still accept the invite in game,
  and only online pilots can be invited. Pressing it again only does what is
  still missing.

## Structures

Our corps' structures with their timers counting down, fuel left, services,
and alerts such as "under attack" (which pop up for everyone with Tripwire
open). Clear an alert for everyone with the × on its row.

It is read through a character with the **Station Manager** or **Director**
role in game, so at least one of those needs to be added in each corp. The
panel's footer says which characters are being read, and why any aren't.

## Rolling holes

Tripwire logs every jump a tracked character makes through a mapped hole,
with the ship they were in.

- **Hot and Higgs:** on your character's card (the dropdown under the
  portrait) there are two toggles next to the ship: the prop mod icon for
  **jumping hot** and the anchor for **Higgs Anchor fitted**. Set them before
  you jump. The two buttons on the chain map toolbar set them for every
  linked character at once. Both reset when you change ship.
- **Fit detection:** if your host has it on, the card shows your ship's fit
  and ticks Higgs for you, and the plan uses your prop mod's real mass. A
  fresh refit can take up to an hour to show; clicking Higgs overrides it.
  Hot or cold is always yours to set, because EVE doesn't say whether a module
  is running.
- **Shared fits:** your fit and your Higgs / jumping-hot settings are shared
  with everyone on the mask. When a fleet boss on another account plans a
  roll, your ship is planned with them, as long as you have Tripwire open on
  the same mask.
- **⇅ on the map:** the hole's system tag shows how much of its mass has been
  used, once it's past half or is (or should be) destab or crit. Hover for the
  remaining range.
- **Mass dialog:** right-click a system, then **Mass**. It shows the jump log,
  the mass left, and a **Rolling plan**. The pilots are the members of the
  fleet you're boss of, so form a fleet first. Pick the **Home side** and
  untick anyone who isn't rolling. The plan lists each wave, who jumps hot or
  cold, and keeps every jump out under the smallest mass that could be left,
  so the hole can only close on a pilot's jump home. Each pass through the
  hole is its own wave: everyone going out is one wave, everyone coming home
  the next. After a wave that might close it, check Show Info, set the hole's
  stage on the signature, and the plan updates.
- **Fleet comp and roles:** each pilot's ship gets a tag: **Battleship**,
  **Hauler** or **Threader**, and the plan names the fleet a **Battleship
  roll**, a **Hauler fleet** or a mixed roll. Hauler pilots without Tripwire
  open on the mask are planned with a Higgs Anchor and a 100MN prop mod,
  the usual Sigil rolling fit, because guessing too heavy keeps the jumps
  out on the safe side.
- **Threader:** a HIC with Zero-Point Mass Entanglers (a HIC whose fit is
  read and has none rolls like any other ship). It stays out of the waves
  until the hole is critical. Then the plan has it jump out with the
  entanglers on (a fifth of its mass or less, shown as **ZPME** in the HUD)
  and home with them off, so the hole closes on its return. Set the stage to
  **Critical** from Show Info and the threader takes over; it also takes over
  once the logged mass says the hole must be critical.

  ![The Rolling HUD on a critical hole: the threader jumps out with its entanglers on, then home hot to close it](docs/screenshots/guide/rolling-hud-threading.png)

  ![The Mass dialog: jump log, mass left, the fleet's pilots with their ships and fits, and the rolling plan in waves](docs/screenshots/guide/mass-dialog.png)

- **Rolling HUD:** **Open HUD** in the rolling plan opens a small window you
  can keep open while you roll. It shows who jumps next, which way and
  **HOT**, **COLD** or **ZPME**, and every pilot's jump in each wave. When Show Info
  says the hole's stability is reduced or critical, click **Reduced** or
  **Critical** and the plan updates for everyone. It also updates by itself as
  jumps are logged and pilots move.

  ![The Rolling HUD: who jumps next and which way, hot or cold, every pilot's jumps per wave, and the Stable / Reduced / Critical buttons](docs/screenshots/guide/rolling-hud.png)

Jumps are only logged for characters added to Tripwire, so get everyone
rolling to add theirs.
