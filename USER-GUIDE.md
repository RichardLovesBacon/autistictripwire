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

**When your host turns on a new feature,** they will ask you to add your
characters again. Press **Add character** and log in with the same character:
that replaces its old login with one that carries the new permissions. You
don't need to remove it first. Until you do, the new panel tells you the
character is missing a permission.

## The screen

By default every panel fits in the window: System, Signatures and Price
check on the left, the chain map over Intel in the middle, and Route, Fleet
and Structures on the right.

- **Rearrange it:** click the layout icon (top right, "Customize layout").
  Drag panels by their header and resize from the corner. The menu that opens
  lets you tick panels on or off (Comments is off by default) and has
  **Reset to default layout**. Click the icon again to save.
- **Background:** a plain dark one so the panels stand out. To use a picture,
  set **Background Image** under Settings → General Preferences.
- The ↗ in the Intel and Price check headers opens that tool on its own page,
  handy for a second monitor.

## Chain map and signatures

Paste your probe scanner results into Signatures as usual. Holes you jump
through are added to the chain on their own. On the map:

- **☠ badge:** player kills in that system in the last hour (red under 10
  minutes old). A kill anywhere on the chain also pops a red alert. Turn these
  off under Settings → Chain Map Settings.
- **⚔ / ☣ / ⛏:** a sov fight coming up, an incursion, or a skyhook that can be
  raided (red while its window is open). Hover for details.
- **⚑ badge:** our fleet members in that system (from the Fleet panel).
- **Intel badge:** red, amber or green pilot counts pasted by a scout (see
  Intel).
- **Mass badge on a connection:** how much of the hole's mass our logged
  jumps have used (see Rolling holes).

Right-click a system for more, including **Mass** and clearing intel.

## Intel

Paste names from Local, the overview, a fleet window or chat into Intel. Each
pilot gets their zKillboard record, how old the character is, how long
they've been in their corp, and tags such as **War target**, **New char** or
**Cyno**. The **members** button beside a corp shows who joined and left it
recently, from EVE Who.

**Scouting:** click the magnifier on your character's card (the dropdown
under the portrait) to make it the scout. Everything you paste into Intel is
then pinned to the system you're in, as a badge on the chain map that the
whole mask sees for two hours. Red means someone dangerous is there, green
means likely targets.

## Price check

Paste items from your inventory, a container, a contract, a cargo scan or an
EFT fit to see what they're worth at Jita, Amarr, Dodixie, Rens or Hek.

## Route

Plan a route through gates, every hole on the mask and the public Thera and
Turnur connections, steering round camps, smartbombers and gank spots.

- **Mode:** Fastest, Balanced or Safest. **Ship** leaves out holes your hull
  can't fit through. **Space** can prefer or insist on highsec.
- **Plan** goes from where your character is to the **To** box. **Sell**
  takes your pasted cargo hold and routes it to the best buyer (blue loot to
  Sleeper buyers, Rampancy Data Dumps to their NPC buyers, the rest to the best hub).
  **RTB** (return to base) plans a way home to the chain tab's system for
  every tracked pilot, from wherever each one is. **Set waypoints** then sends
  each ticked pilot their own route.
- Under the route it says why it chose that way and what it avoided.
- **Set waypoints** sends it to the ticked characters' autopilot. Wormhole
  hops are listed as "Take ABC-123 in X to Y".

## Fleet

EVE only shows a fleet to its **boss**, so the Fleet panel works through
whoever is bossing. The boss needs Tripwire open with that character added;
everyone else on the mask then sees the fleet too.

- **Roster:** everyone's ship and system by wing and squad. A ⚑ on the chain
  map shows where members are.
- **Composition:** pilots counted by role (DPS, Logi, Tackle, EWAR, Links and
  so on). **hulls** shows the count per ship type.
- **Templates:** shared by the whole mask. **new** starts one, **save as
  template** copies a running fleet, **copy** makes a variant. In the editor,
  drag pilots between slots or type a name into a squad and press Enter. Add
  doctrine ships for the fleet or per squad.
- **Doctrine check:** pick a template in the fleet's **Doctrine** box, and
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
- **Mass badge:** each connection shows how much of its mass has been used.
  Hover for the remaining range.
- **Mass dialog:** right-click a system, then **Mass**. It shows the jump log,
  the mass left, and a **Rolling plan**. Pick the **Home side** and who is
  rolling. The plan lists each wave, who jumps hot or cold, and keeps every
  jump but the last of a wave under the smallest mass that could be left, so
  the hole can only close on a pilot's jump home. After a wave that might
  close it, check Show Info, set the hole's stage on the signature, and the
  plan updates.

Jumps are only logged for characters added to Tripwire, so get everyone
rolling to add theirs.
