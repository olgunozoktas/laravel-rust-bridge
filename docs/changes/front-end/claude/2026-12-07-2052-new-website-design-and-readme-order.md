# New website design and README order

Date: 2026-12-07 20:52 +0200. Agent: claude.

- **What changed:** docs/index.html has the approved v2 design; its styles are in docs/assets/site.css. README.md and docs/README.md follow the website order. The README shows a Latest Release badge in place of the CI and Release Binaries badges.
- **The command:** Open https://olgunozoktas.github.io/laravel-rust-bridge/ after the release. Locally, serve the `docs/` folder with any static web server and open `index.html`.
- **When to run it:** After a change to the website, look at it at 1440 px and 390 px, in the light and dark themes.
- **What it must never do:** Never add a web font, an external request or a framework to the site. Never change a fact, a number or a code sample of the site without the same change in README.md. Never commit docs/design/open-design/: it holds local design records.
