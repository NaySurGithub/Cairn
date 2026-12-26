![Cairn — Bedrock anti-cheat](.github/assets/cairn.svg)

<p align="center">
  <a href="docs.md">Documentation</a> ·
  <a href="resources/config.yml">Configuration</a> ·
  <a href="docs.md#benchmarks">Benchmarks</a>
</p>

Cairn is a Bedrock anti-cheat for Altay servers and AquaRelay proxies. Both
plugins share the same combat, movement, input-rate and latency logic.
Check availability depends on the state each host can observe.

1. Build with `php -d phar.readonly=0 scripts/build.php altay` or
   `php -d phar.readonly=0 scripts/build.php aquarelay`.
2. Copy the matching PHAR from `build/` into the host's `plugins/` directory and restart it.
3. Run `/cairn alerts` and `/cairn info <player>` to inspect reports.

See [platform coverage and configuration](docs.md#platform-coverage) for
AquaRelay terrain setup and enforcement limits.
