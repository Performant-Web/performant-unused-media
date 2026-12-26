# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Scan\Planner`, `Scan\Index`, `Results\Store` and the screen with a scan and its progress (F1, F7). Milestone 2: the sources (`Sources\Content`, `Sources\Meta`, `Sources\Options`, `Sources\WooCommerce`, `Sources\Declared`) and `Scan\Classifier` with the evidence and "Can't tell" (F2, F3). Milestone 3: `Hold\Holder` and restore (F4, F5). Milestone 4: `Hold\Deleter` with the re-scan, the typed count and the CSV (F6). Milestone 5: `Api`, diagnostics, the large-library, multisite and uninstall suites (F8, §14).

**Then: v0.2** (the **v0.2** rows of the parity table and the "v0.2" scope in SPEC §7). v0.2 issues do not wait for a v0.1 release; they wait only for the v0.1 component they build on (Mike, 2026-12-25).

**v0.2 build order:** Milestone 6: `Scan\Schedule` (F10), which needs only `Scan\Planner` and `Api`. Milestone 7: `Orphans\Finder`, its table and its "No media entry" view (F9), which needs `Scan\Index`, the sources and `Results\Store`. Milestone 8: `Admin\NetworkScreen` and the network scan (F11), which needs the multisite suite from milestone 5. Each milestone also extends the uninstall and lifecycle tests (§14) and the §10 budget tests.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
