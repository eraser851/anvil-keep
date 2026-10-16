# Architecture

Status: planned

This page will describe how the code of Anvil Keep is organized, for people who want to read or change it. The project is a Laravel application (Laravel is a popular PHP framework) with pages built from Blade templates, assets built with Vite, and hand-written CSS. The scaffold has the five destinations and Settings as empty placeholder pages. Shared code starts as three internal packages inside this repository: `packages/core` (money and the other shared building blocks), `packages/ui` (the look and the themes) and `packages/platform` (the data folder, setup and updating). The folders exist now as a scaffold, but the descriptions of what they will hold are plans. Anvil Keep is a separate project from its sibling, Anvil Books; the plan is that code the two share will later move into a shared library that both use, and until then Keep does not copy code from Books. The page will also cover the database layer, how money is calculated, and where the rules in CONTRIBUTING.md are enforced. Nothing on this page is built yet.

See also: [databases](databases.md), [security model](security-model.md), [CONTRIBUTING](../CONTRIBUTING.md).
