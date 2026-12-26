# Roadmap

Each phase ends with a working plugin, tests, updated documents and a short report. No unfinished buttons are shown at any stage.

| Phase | Builds | Done when |
|---|---|---|
| **0. Planning** | Research and design | Owner approves |
| **1. Foundation** | Bootstrap, tables, settings, permissions, menu, dashboard empty state, test setup | Clean activate, upgrade and uninstall on minimum and current versions; activation changes no content |
| **2. Scanner** | Posts, pages, custom types, featured images, Media Library, local checks, batches, pause, resume, cancel | Interrupted and simultaneous scans create no duplicates; first large-data benchmark recorded |
| **3. Reporting** | Results, filters, search, places used, history, CSV and JSON | Report stays usable with 500,000 occurrences |
| **4. Repairs** | Replace, remove, restore, regenerate, hide, placeholder, ignore, recheck, preview, undo, bulk | Only targeted content changes; every conflict and undo test passes |
| **5. Integrations** | Full Gutenberg coverage, Elementor, WooCommerce, ACF, widgets, templates, CSS, external checks, CDN | Every matrix row has a test or is marked manual |
| **6. Automation** | Frontend protection, schedules, email, incremental scans, WP-CLI | No duplicate events; disabled features load nothing on the site |
| **7. Quality** | Security, performance, accessibility, compatibility, Plugin Check | Applicable issues fixed; remaining limits documented |
| **8. Release** | Readme, screenshots, GitHub files, ZIP and checksum | The final ZIP itself passes install, scan, repair and uninstall |

## Order notes
- Basic image-block and Classic Editor support arrives in Phases 2 to 4. Phase 5 completes the wider block coverage.
- Hide and placeholder choices for single images arrive in Phase 4. Site-wide Frontend Protection follows in Phase 6.
- Large-data testing starts in Phase 2, while the design is still easy to change.

## Main risks
| Risk | Response |
|---|---|
| Damaging content | Small edits, backup first, verify after, refuse on conflict |
| Slow large scans | Benchmark early and tune before adding features |
| Third-party changes | Separate integrations; fall back to manual |
| Name rejected | Fallback name ready; keep the name in few places |

Publishing to GitHub or WordPress.org needs separate approval.
