![Cairn — Bedrock anti-cheat for Altay](.github/assets/cairn.svg)

<p align="center">
  <a href="docs.md">Documentation</a> ·
  <a href="resources/config.yml">Configuration</a> ·
  <a href="docs.md#benchmarks">Benchmarks</a> ·
  <a href="https://github.com/NaySurGithub/Cairn/actions/workflows/ci.yml">CI</a>
</p>

Cairn checks combat and movement on [Altay](https://github.com/altayofficial/Altay)
without simulating the Bedrock client every tick. It works with mouse,
controller and touch controls.

## What it checks

| Area | Checks |
| --- | --- |
| [Combat](docs.md#combat) | Aim Assist, KillAura, Hitbox, Reach and AutoClicker |
| [Movement](docs.md#movement) | Speed, Fly, AirJump and Velocity (horizontal and vertical) |
| [Network](docs.md#network) | Input rate with allowances for bursts and jitter |

Combat checks work against **players and mobs**. If a zombie moves out of
reach while a hit is in transit, Cairn checks whether it could still have been
within reach on the attacker's screen.

## Quick start

1. Place `Cairn.phar` in your server's `plugins/` directory and restart Altay.
2. Run `/cairn alerts` as an operator to see alerts in game.
3. Use `/cairn info <player>` to inspect a player's violations and latency.

By default, Speed, Fly and AirJump can move players back to a safe position.
Kicks are disabled. See [Administration](docs.md#administration) for permissions and thresholds.
