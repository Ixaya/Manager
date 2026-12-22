---
title: "Playground: try it before installing"
description: "Replay the answers a real Manager instance returns, validate your module.json against contract 1, and generate a module skeleton — in the browser."
lang: en
nav_label: "Playground"
order: 9
---

# Playground

Three things you can try without installing anything. The API answers are replayed from a real instance
— the run published in [Demo](/demo), 2026-12-10 — the manifest checker applies the rules of
[the module contract](/modules/contract) to whatever you paste, and the generator writes the files a
module starts with.

**What is real here.** The captured responses are copied byte for byte from that run, and the checker
implements the contract's field rules. The generator writes a skeleton, not a validated package: the
authoritative check is `bash bin/cli_run.sh manager/tools modules verify` on your machine.
