---
title: "Module contract v1"
description: "What contract v1 adds: a module.json read without executing code, declared versions, declared table prefixes, and a stable surface for packages."
lang: en
nav_label: "Module contract"
order: 6
slug: "modules/contract"
---

# Module contract v1

Version 1 of the module contract adds one file to a module — `module.json` — and a set of rules that can be
checked mechanically rather than agreed in a conversation. The manifest is JSON, so reading it never
executes third-party code. It declares the module's name, its version, the contract version it expects, the
release line of the framework it needs, its license, the table prefixes it owns, and optionally the ports it
exposes.

Two versions are declared because they answer different questions: `contract` asks whether the framework
understands the module's manifest and conventions; `manager` asks which framework release the module
needs.

The contract is opt-in and its registry ships off, so installing a package changes nothing until you enable
it. The document below is the contract itself, rendered from the repository.

<!-- render(framework/docs/modules/contract-v1.md) -->
