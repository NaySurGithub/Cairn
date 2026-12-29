# Cairn documentation

[Overview](README.md) · [Administration](#administration) · [Network](#network) · [Combat](#combat) · [Block breaking](#block-breaking) · [Movement](#movement) · [Setbacks](#setbacks) · [Contributing](#contributing) · [Benchmarks](#benchmarks)

## Installation

Build a PHAR with 64-bit PHP 8.3 or later and the Phar extension. Each build
contains its own plugin manifest and only the code needed for that target.
Builds do not bundle Composer dependencies. The host supplies its protocol
and math libraries.

```sh
php -d phar.readonly=0 scripts/build.php altay
php -d phar.readonly=0 scripts/build.php aquarelay
```

- **Altay 5.46.0**. Copy `build/Cairn-altay.phar` into the server's `plugins/`
  directory. Restart and check for `Enabling Cairn`. A development folder
  loader can also use the root `plugin.yml`, `src/` and `resources/`.
- **AquaRelay 1.1.1**. Copy `build/Cairn-aquarelay.phar` into the proxy's
  `plugins/` directory. Restart and check for `Enabled plugin: Cairn`.
  Clients need to join a backend to initialize a session. A backend plugin
  is optional.

## Platform coverage

| Check | Altay | AquaRelay |
| --- | --- | --- |
| Input rate | Inputs from the network session | Inputs forwarded by the proxy |
| Reach, Hitbox, KillAura, AutoClicker, Aim Assist | Player inputs, confirmed target state, server melee events | Attack transactions with a known player pose and a confirmed target. Coverage depends on actor metadata and standard camera behavior. |
| Nuker A | Packet targets matched to break events, block hardness and held tool | Confirmed blocks with explicit minimum break times in the backend palette |
| Speed, Fly, AirJump, Jesus, Phase | Applied movement and server collision | Ordered client positions, confirmed player attributes and independently checked terrain from a configured backend palette |
| NoSlow A | Active item, use duration and applied ground movement | Suspended because the proxy cannot verify which item the backend accepted |
| NoFall A and B | Applied positions, collision and correlated fall damage when available | Ordered client positions, confirmed ordinary terrain and confirmed player state. Fall damage is unavailable. Equipment coverage currently requires confirmed empty boots. |
| Velocity A and B | Observed hit and its acknowledged motion | Motion provides an exemption. Measuring a response requires the hit cause and applied movement samples, which the proxy cannot establish from its packet events. |

AquaRelay can cancel attack transactions, impossible breaks and sustained
input-rate violations when configured. It logs or escalates verified movement violations
using the configured alert and kick thresholds. Positional setbacks require
authority over the backend player, so they are available on Altay. Server
corrections observed at the proxy reset measurement windows. Old acknowledgements
are isolated from the new session during a backend change.

### AquaRelay terrain

For movement coverage, add `palettes.yml` alongside the proxy's Cairn
`config.yml` in its plugin data directory (`plugins/data/Cairn/` for the
default layout). Each entry maps one backend name to the exact client
protocol, the runtime ID mode advertised by that backend and a mapping of
known runtime IDs. Keep this file paired with the backend version and
restart the proxy after changing it.

```yaml
lobby:
  protocol: 2225
  hashed: true
  blocks: {}
```

Populate `blocks` with integer runtime IDs and one of `air`, `solid`,
`slippery`, `cushion`, `bounce`, `liquid` or `climbable`. Only classify
verified full cubes as solid. For an Altay backend with the same version
as Cairn's locked development dependency, generate a conservative starter
palette with `php scripts/altay-palette.php lobby > palettes.yml`.
This requires Cairn's development dependencies and `ext-encoding`.
Use a palette from the actual backend when its block registry differs.

For Nuker A, add an optional `minimum-break-ticks` map alongside `blocks`.
Map each solid runtime ID to the fewest ticks required with the fastest
permitted tool and enchantments on that backend. Omit blocks with instant
breaks, plugin overrides or uncertain timings. The proxy skips unmapped
breaks. Cancelling an input drops every action in that packet.

The proxy reads uncached version 8 and 9 network subchunks and later block
updates. It waits for the covering latency reply. Unmapped blocks, partial
shapes, unsupported cache data, missing sections, invalidated chunks and
changing player state can suspend dependent checks. Combat and input rate
can still run without a terrain palette when their own evidence is available.

## Administration

Cairn writes [the default configuration](resources/config.yml) to its plugin
data directory on first launch. Each check has separate thresholds for
alerts, cancellation, setbacks and kicks. A threshold of zero disables
that action. By default, only movement checks apply setbacks. Kicks are disabled.

| Command | Permission | Purpose |
| --- | --- | --- |
| `/cairn alerts` | `cairn.command.alerts` | Toggle in-game alerts until you disconnect |
| `/cairn info <player>` | `cairn.command.info` | Show violations, round-trip time, jitter and pending or expired transactions |
| `/cairn profile [on\|off\|reset]` | `cairn.command.profile` | Inspect or control handler timings |
| `/cairn reload` | `cairn.command.reload` | Apply configuration and clear violation levels and profiling samples |

Run `/cairn` for the command list. Staff alerts show the player, check,
violation level and available measurements. Each check has a distinct colour.
The level changes from yellow to orange at 3 and red at 8. These colours
are independent of enforcement thresholds.

Altay grants these permissions to operators by default. On AquaRelay, grant
them in the proxy permission settings. AquaRelay sends alert summaries to the
proxy log. If validation fails during reload, Cairn keeps the active check settings.

### Reading reports

Set `debug.level` to `2` in Altay's `altay.yml` to see Cairn's debug messages
in the console.

A report describes what the server observed. For example, a network delay
can cause several inputs to arrive together. When reviewing a report, check
whether the behaviour persists and whether other players experienced lag
at the same time.

## Network

### Latency and acknowledgements

Cairn measures round-trip time with per-session probes. Missing or late
replies alone never trigger a violation. If the measurement expires,
`/cairn info` shows `no recent ACK` and input checks stay active.

Cairn groups outgoing updates by recipient and keeps the last value for each
change in a group. It tracks motion, position corrections, effects, movement
attributes, game mode, nearby block updates and entity positions. A reply
covers the groups sent before that probe. It does not prove that the client
applied a particular change. If a group expires after eight seconds, Cairn
discards the previous state to avoid relying on stale data.

### Input rate

`input-rate` checks whether movement inputs keep arriving faster than the
configured rate (22 per second by default). Cairn allows short bursts and
accounts for jitter. The excess must continue growing over two seconds
before the check can raise an alert.

## Combat

Combat checks cover players and mobs. By default they only alert staff.
Use `/cairn info <player>` to inspect measurements and discarded samples.

### KillAura A

`kill-aura-a` compares melee attacks against players and mobs
with the directions the attacker could have faced. It projects the target's
hitbox, including recent and unconfirmed positions, onto the camera axes.
Both the preceding turn and the next input can explain an apparent miss.
Direct touch allows off-centre taps. A target must be entirely behind the
player before a direct tap can count against them.

Four inconsistent input frames can raise an alert. When several different
targets are attacked between two inputs, Cairn also measures the angular gap
between their possible positions. Three repeated, widely separated groups
with a target outside the view can raise an alert. Each frame contributes
at most once. A missing ACK, rapid turn or uncertain hitbox is insufficient
evidence. Since confirmation requires the following input, enabling
cancellation affects subsequent suspect hits, never that movement packet.

### Hitbox A

`hitbox-a` measures how far the target box would have to
expand for the attack ray to intersect it. It accounts for the entity's
dimensions and network offset, eye movement, coordinate precision and
recent target positions. Camera turns on either side of the attack can
explain a miss. Direct taps require a separate interaction direction.
Cairn skips ambiguous taps, custom cameras and uncertain target history.

The check requires repeated misses on separate input frames. Its margins
are conservative estimates for each control scheme. A larger client box
is invisible when the ray also hits the ordinary box. Optional cancellation
applies to later suspect hits after confirmation. The default is alerts only.

### AutoClicker A

`auto-clicker-a` counts melee transactions matched to
damage events, including attempts during damage immunity. Air swings,
block breaking and synthetic damage do not count. It measures the spacing
of attacks in input ticks and checks each series against elapsed server
time. Delivery stalls, mode changes and ambiguous multi-target frames
interrupt the series.

Each window contains 40 intervals. Cairn fits the cumulative click times
to a steady tempo plus a bounded slowdown. The load estimate builds with
each click and decays during rest. The check measures the remaining
timing error at two scales and searches for repeating interval sequences, accounting for the chance
of matching common intervals. A separate test checks whether the same
interval dominates four independent blocks of 20 attacks. Brief pauses
discard unfinished samples while retaining recent completed blocks.
Profiling with debug logging enabled records those blocks in input ticks.
CPS alone never triggers an alert. The server cannot reliably identify
automation that produces the same input sequence as manual play.

### Reach A

`reach-a` checks melee attacks against players and mobs. Its limits
are 3 blocks in survival and adventure and 7 in creative. It measures from
the eyes to the target's hitbox. The entity limits apply to mouse, gamepad
and touch. Selection distance for blocks is a separate setting. A steady
crosshair uses the view ray, including touch with crosshair controls.
Direct taps and turns use the shortest possible distance. Switching inputs
or interaction modes requires a fresh pair of samples. Conflicting game
modes and spectator sessions leave the attack unscored.

Cairn retains intermediate target positions in each group, including updates
awaiting a reply. After each ACK, Reach A considers 250 to 1,000 ms of
history based on that player's round-trip time, jitter and delivery gaps.
It also keeps the last eye position across a short input stall. An ACK can
arrive before the client displays a movement. Before reporting an excessive
distance, Reach A checks individual earlier positions for up to 750 ms after
their replacement was acknowledged. A hit that fits one of these positions
counts as `delayed` in `/cairn info` and adds no violation. This can also
allow a hit against a deliberately delayed target. The reach limit stays the
same.

The reported distance accounts for coordinate precision. A missing target,
a recent correction or an old reply can leave a hit uncertain. Such hits
do not increase the violation level. Set `checks.reach-a.cancel` to 1 to
cancel a violation on the first hit.

### Aim assist

The `aim-assist` check covers melee attacks against players and mobs with a
mouse, controller or touchscreen. It learns a rotation step when enough
samples agree and looks for repeated deviations near hits. It also checks
how closely the crosshair tracks a target as either player or mob moves, using
positions covered by the attacker's replies. Horizontal tracking counts a
correction when it brings the crosshair closer to the hitbox than both a
fixed view and continuing the previous turn at the same speed. A separate
counter requires seven corrections within 0.08 degrees of the horizontal
centre while the ray stays within the target's height. Pitch can change.
A matching client attack during damage immunity still counts, at most
once per input. The alert includes the reason for the detection. Centering
also requires a change in angular speed. During a mouse sensitivity change,
Cairn tries the spacing between distinct turns to recover very small steps
or turns with many mouse counts. Controller inputs are checked
for repeated abrupt stops on target. A single unusual turn never triggers
an alert. Use `/cairn info <player>` to see the input mode, estimated step
and hit counters. Keep automatic actions disabled while reviewing real play.

With `alert: 1`, staff can receive a **Preliminary** notice from the second
attack on the same target. Cairn needs at least four consecutive turns.
It estimates the fraction of the aiming error corrected on the first half
and tests that prediction on the rest. The first matching full window also
produces a notice. Neither notice adds VL, cancels a hit or kicks a player.
A quiet window leaves the first match pending for up to 60 input ticks.

The response check compares horizontal turns with the signed angle to the
acknowledged target between attacks. It fits a gain and offset at delays
of zero to three input ticks. After a rejected fit, Cairn retries the latest
20 valid samples once at least four more arrive. A match consumes its
samples. Two independent matches must agree on a short delay and a similar
gain, with repeated acceleration and braking. One-way turns require a
stronger fit and more speed variation. Batched inputs retain their client tick order.
Cairn compares the elapsed time across the window with the client clock.
Missing positions, target switches and uncertain ACKs interrupt sampling. The fitted delay describes the samples, not a
measurement of human reaction time. These thresholds are experimental.
Altay shows the last fit and tracking status in the Response row of
`/cairn info <player>`.

AimAssist A also measures how the attacker compensates for lateral movement.
It compares two eye positions against the same acknowledged target position,
counts turns that cross the target centre by more than 0.3 degrees, and
measures angular jerk relative to turn speed. A reversal is timed from
the change in lateral direction to the first camera turn in that direction.
This includes anticipation of the player's own movement.

The strafe alert requires three non-overlapping matches with similar gain,
jerk and reversal delay. Only completed matches carry across targets, for
up to ten seconds between matches. A missing actor or uncertain ACK clears
them. The Response row shows the latest measurements. With profiling enabled,
debug logs also include signed errors and turns in degrees for each attack.

The camera analysis keeps a separate 16-input history during combat. It
measures braking on both axes across short pauses, checking for a repeated
angular step and turns toward the target. A matching sequence produces a
preview. Another independent match at the same step within five seconds
can raise a violation. A second pattern looks for at least ten stops with
consistent final corrections, including horizontal turns in both directions
and repeated vertical reversals. Neither pattern uses click rate as proof.

At a steady target bearing, Cairn also compares the remaining horizontal
error with two trajectories over 10 to 16 inputs. One removes a constant
fraction of the remaining error per tick. The other turns at constant speed.
A preliminary match requires a substantially better fit for the first model.
Confirmation requires a separate approach from the opposite side at a
similar rate within five seconds. Pending target movement suspends this
comparison. A large flick clears the rotation samples while retaining up
to two recent attacks against the same target.

When horizontal movement is awaiting an ACK, a turn only counts as aligned
if it improves the angle to both the confirmed and latest sent positions.
Uncertain latency, lost target state and client tick gaps reset this history.
These are experimental heuristics. Compare assisted and unassisted play on
your own server before configuring punishments.

## Block breaking

### Nuker A

`nuker-a` compares a predicted break with the start on that block or the
previous prediction on a different block. It uses the longer of client ticks
and elapsed time, with two ticks of tolerance. Several breaks arriving in
one server tick are not enough to trigger it. A first prediction without
a matching start passes. Automation that follows legal timings can also pass.

Altay cancels the matching break event before the block changes. It assumes
the best tool speed including Efficiency and ignores mining penalties.
Creative mode, Haste, Conduit Power, instant breaks allowed by plugins
and unrelated server breaks are exempt. AquaRelay needs a verified
`minimum-break-ticks` entry for the block and cannot see backend events.

Cancellation starts at the first violation, including on upgrades without
a `nuker-a` section. Set `checks.nuker-a.cancel` to `0` for alerts only.

## Movement

### Velocity A and B

Velocity A (`velocity-a`) checks horizontal knockback and Velocity B
(`velocity-b`) checks upward knockback. Both report reductions and increases
after melee hits and projectile damage, including attacks by mobs. They use
the actual motion sent to the victim, so resistance and plugin adjustments
are already reflected in the expected impulse.

Cairn compares accepted positions around the ACK covering each hit. It
allows for steering, coordinate precision and the delay between the hit
and the probe. Velocity A also checks for an abrupt horizontal stop after
a normal launch. It requires two consecutive stationary horizontal samples
during an uninterrupted upward arc, without steering or an obstruction.
Cairn drops ambiguous measurements around obstacles, jumps,
other impulses and missing replies. A missing reply alone never counts as
zero knockback. Small deviations need four consistent hits in the same
direction. Large deviations can trigger on one clear hit. Each axis is
alert-only by default. Use `/cairn info <player>` to see measured and
expected launch motion, signed differences, pending hits and uncertain samples.

### Speed A

`speed-a` measures repeated excess horizontal travel on the ground.
It uses consecutive positions accepted by Altay and accounts for speed
effects, knockback and ice. Takeoff clears partial evidence. The landing
and the next two inputs are ignored while momentum settles.

### Phase A

`phase-a` checks horizontal movement through confirmed collision boxes.
It follows short movements for up to 250 ms, allows a player to leave
a block and ignores obstacles within a 0.65-block step. A crossing must
intersect the path and block both horizontal axis orders. The check allows
0.22 blocks of overlap and skips displacements over five blocks, recent
impulses, unloaded chunks and pending terrain changes.

AquaRelay needs a matching palette. If a body intersects a wall, the proxy
can still test the crossing while checks that require ground support pause.
Phase A only alerts by default.

### NoSlow A

`no-slow-a` observes sustained ground movement while Altay confirms use
of a vanilla bow, food or drinkable potion. It allows six inputs for momentum
and requires six consecutive steps above the allowance. The allowance is
60% of the estimated unrestricted ground speed plus a rounding margin.
This threshold is empirical. Air travel, changing items, an impulse or
uncertain terrain interrupts the sample.

NoSlow A only alerts by default. An AquaRelay latency reply confirms
delivery of player metadata but cannot establish which item is in use.

### Fly A

`fly-a` looks for sustained ascent above jump height, hovering and unusually slow falls. It accounts for Jump Boost,
Slow Falling and Levitation and checks for support under the player's feet.
A jump keeps its initial height allowance if Jump Boost expires midair.
Cairn accounts for the time it takes effect updates to reach the player
and movement inputs to travel back.

### AirJump A

`air-jump-a` checks for a fresh jump impulse while airborne.
The next input must follow the gravity curve of a jump. A confirmed jump
starts a new arc for Fly A so the same jump cannot count towards both
checks. AirJump A has its own action thresholds. Fly A still recognises
the new arc when AirJump alerts are disabled.

### Jesus A

`jesus-a` reports sustained movement across open water or lava. It requires
at least ten consecutive steps, 1.5 blocks of horizontal displacement and
no more than 0.045 blocks of vertical variation. Each step needs liquid
under the whole footprint and clear air above it. A bank, ice, a lily pad,
swimming, a recent impulse or an unresolved block change breaks the sample.
AquaRelay needs a verified palette with the liquid and air IDs mapped.

By default, Altay returns the player to the last safe ground position on
the first violation. If no safe position remains, Cairn only alerts staff.
AquaRelay also alerts staff without moving the player.

### NoFall A

`no-fall-a` looks for repeated claims of vertical collision during a descent
through independently verified clear air. It waits for an ordinary supported
landing to settle. A missing collision flag, missing damage report or
unconfirmed terrain supplies no violation evidence.

### NoFall B

`no-fall-b` measures downward travel between consecutive client ticks. After
a normal accelerating fall it looks for an abrupt loss of speed followed by
a new gravity curve, or a sustained speed cap in clear air. A stable landing
confirms the result. Uncertain ground, interrupted input and cancelled fall
damage discard the evidence. Missing damage alone never triggers an alert.

### Restoring fall damage

On Altay, set the top-level option `restore-fall-damage: true` to restore
missing damage after a confirmed NoFall A or B violation. New installations
enable it by default. Existing configurations without the option keep
reporting only. Cairn submits one normal fall damage event for the verified
drop. Altay applies its damage modifiers and plugins can cancel the event.
A landing already processed by the server, including a cancelled or zero
damage event, never gets a second attempt. AquaRelay cannot apply server
damage and only reports the violation.

Both variants observe the same movement segment and report at most one
violation when both reach a conclusion on that landing. A finding refers to
the landing, so it leaves the later confirming input alone. Both variants
default to alerts.

### Movement allowances


Speed, Fly and AirJump use the server's ground state and skip vehicles, gliding,
creative flight and unloaded terrain. Liquids, bubble columns, ladders,
scaffolding, cobwebs, honey, powder snow and bounce blocks receive extra
time for movement to settle. Cairn tracks server impulses from knockback,
wind charges and Wind Burst until the covering ACK or a bounded timeout,
then allows time for the resulting motion. Cairn counts inputs in receive
order, including bursts. A stalled or restarted client clock cannot erase
movement or combat history. An isolated forward gap or a long pause starts
a new measurement. Clock irregularities alone add no violations.

## Setbacks

By default, Speed A returns the player to the last verified ground position
at violation level 2. Fly A and Jesus A do so at level 1. AirJump A restores the
position and fall distance from before the extra jump at level 1. Cairn
rechecks collisions and support in loaded terrain before moving the player.
If the destination is blocked, it tries earlier ground positions in the
same world. If none are safe, it skips the teleport.

After a setback, Cairn rejects stale movement and melee attacks until the
client reports a position within one block of the correction. An ACK alone
cannot clear this condition. While waiting, Cairn resends the current server
position at intervals based on round-trip time and jitter. Resends preserve
fall distance and add no violations. Movement checks resume on return,
even if the ACK is lost. Before another setback, Cairn waits for the
covering ACK or an eight-second timeout, then a further 750 ms.

Use `/cairn info <player>` to inspect samples, irregular inputs, airborne
ticks, setbacks, position resends and pending synchronization.

## Contributing

Use 64-bit PHP 8.3 or later and Composer. The tests exercise Altay's event
dispatcher with simulated players. On a development machine without Altay's
native extensions, use the install command below.

```sh
composer install --ignore-platform-req='ext-*'
composer check
composer benchmark
```

For changes to a check, include a test that reproduces the behaviour and
one that covers legitimate play under similar conditions. See the [source layout](#source-layout).

### Integration

`composer test` exercises the Altay listeners with simulated players,
including accepted input, movement corrections and cancelled fall damage.
For the AquaRelay fixture, build the PHAR and point the script at the
Composer autoloader of an AquaRelay 1.1.1 checkout with dependencies installed.
Use PHP 8.4 with `ext-encoding` available.

```sh
php -d phar.readonly=0 scripts/build.php aquarelay
php tests/integration/aquarelay.php /path/to/AquaRelay/vendor/autoload.php
```

The fixture loads the PHAR with AquaRelay's loader and runs its event dispatcher
with real encoded packets. It checks state before and after a delayed reply,
NoFall A/B, Jesus A, removal by actor unique ID, terrain invalidation and backend
transfers. It does not open sockets or run a game backend.

For a live integration test, start each host with the matching Cairn archive
and join a test world. Walk, sprint, fall, take knockback, and fight another
player and a mob. Inspect `/cairn info <player>` on each host. Repeat through
a proxy with a configured palette, about two seconds of round-trip delay,
and an in-session backend switch. Check that the new backend sends a fresh
state, corrections clear ongoing samples, and valid movement and combat
produce no violations. Use alert thresholds before enabling kicks.

## Benchmarks

Use `composer benchmark -- --realtime` to run at 20 ticks per second with
eight viewers per movement and replies delayed by 40 ticks. Timings include
the simulated events and plugin handlers. They exclude transport, packet
encoding, terrain and physics.

The targets for 100 players are 1.5 ms on average and 2.5 ms at p99 (3% and 5% of a 50 ms tick). Run
`composer benchmark -- --realtime --100` to measure this load alone. The
accelerated loop uses wall time for probes, so it processes fewer ACKs per
tick. Compare results on the same hardware with the same PHP settings.

Add `--world` to exercise ground movement with changing positions and camera
angles in a loaded stub world. CI also runs `composer benchmark:jit -- --realtime --100 --world`
with PHP's tracing JIT requested. Check the reported JIT status because some
server builds lack JIT support. Neither scenario includes attack events.

Both fixtures accept `--cpu` to report process CPU time per tick, including the
fixture. This excludes time waiting for the OS to schedule the process. Use
wall time to assess the tick budget.

Add `--breakdown` to either fixture to rank handler groups by time spent per
tick. Each sample sums all calls in that tick, including zero for an idle
group. Percentages use only the measured handlers and scheduler. The timer
includes any pauses by the operating system. Percentiles do not add up.

Use `--handlers` to time Cairn's handlers and scheduler within each tick.
This adds timer overhead. The budget line always uses the entire event loop,
including event construction and dispatch. Compare unprofiled runs for regressions.

Run `php tests/benchmarks/reach.php` to time Reach A with 100 inputs and 50
attacks per tick at a simulated two-second round trip. The timer excludes
building the transaction history, event dispatch and violation handling.

Run `php tests/benchmarks/movement.php` to time Speed A, Fly A, AirJump A and Jesus A with
100 simulated players sprinting and jumping at a two-second round trip.
The benchmark uses a stub world and times the four checks on dry terrain.

Run `php tests/benchmarks/velocity.php` to time 100 simulated players taking
one hit per second with a two-second round trip. It includes the probes,
sample collection and both velocity checks in an unobstructed stub world.

Run `php tests/benchmarks/combat.php` to time KillAura A, Hitbox A and AutoClicker A
with 100 simulated players, 50 attacks per tick and a two-second round
trip. The measurement excludes transaction collection and event dispatch.

Run the AquaRelay integration fixture with `--benchmark` for 100 players,
20 ticks per second and replies after 40 ticks. It includes the AquaRelay
dispatcher, packet encoding and lazy decoding, movement inputs, eight
recipient updates per player and the probe scheduler. It excludes socket
transport and backend physics. Add `--handlers` to also report time spent
in Cairn including packet decoding requested by the plugin. The full loop
remains visible alongside the instrumented measurement.

```sh
php -d opcache.enable_cli=1 -d opcache.jit_buffer_size=128M -d opcache.jit=tracing \
  tests/integration/aquarelay.php /path/to/AquaRelay/vendor/autoload.php --benchmark
```

## Source layout

| Directory | Responsibility |
| --- | --- |
| [check](src/check) | Combat, movement, input rate and block breaking rules |
| [core](src/core) | Shared player sessions, input processing, configuration, state and measurements |
| [platform](src/platform) | Altay and AquaRelay adapters and shared Bedrock packet decoding |
