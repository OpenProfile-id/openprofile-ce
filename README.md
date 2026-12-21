# OpenProfile Community Edition

[Version 1.0.0](VERSION) · [AGPL-3.0-only](LICENSE)

Publish a contact profile on your own domain. People can read it in a browser or save it to an address book. Apps can fetch the same public details again by profile ID, even after a username changes.

OpenProfile runs on PHP, Symfony and MySQL. Each installation manages its own accounts, profiles, photos and public URLs. You can run it independently of any central account or API key.

[Run locally](#run-locally) · [Self-hosting guide](docs/SELF-HOSTING.md) · [Read a profile](#read-a-profile) · [Contributing](CONTRIBUTING.md)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/profile-midnight.png">
  <img src="docs/profile-original.png" alt="Nora Winter’s example profile with contact details, areas of expertise and tabs for projects and services" width="610">
</picture>

## Run locally

With [DDEV](https://ddev.com/) installed and a container engine running, start in a fresh checkout.

```sh
git clone https://github.com/OpenProfile-id/openprofile-ce.git
cd openprofile-ce
ddev start
ddev openprofile-init
ddev launch /register
```

Run `ddev mailpit` to open the local inbox and confirm your email. Sign in, enter a name, choose which fields to share, save your draft and select **Publish**. You can inspect the public page in a signed-out browser.

The setup command generates a local secret, installs the locked dependencies and applies the database migrations. It preserves an existing `.env.local` and creates no demo accounts. The default local site is [openprofile-ce.ddev.site](https://openprofile-ce.ddev.site/).

You can also [install with PHP and Composer](docs/SELF-HOSTING.md#local-development-without-ddev). The application serves its own JavaScript and CSS without a frontend build.

## Read a profile

If you publish a profile named `nora-winter`, the following paths are available on your instance.

| Path | What you get |
| --- | --- |
| `/nora-winter` | Public HTML profile with a [Microformats2 h-card](https://microformats.org/wiki/h-card) and Schema.org microdata |
| `/nora-winter.vcf` | Contact file for address books |
| `/nora-winter.json` | [Structured profile](public/examples/nora-winter.json) |
| `/nora-winter.jsonld` | [Schema.org data](public/examples/nora-winter.jsonld) |
| `/nora-winter.jscontact.json` | [JSContact data](public/examples/nora-winter.jscontact.json) |
| `/nora-winter.md` | [Markdown](public/examples/nora-winter.md) |
| `/nora-winter.qr` | QR code for the profile |

To read a profile from HTML, pass the page and its final URL to a Microformats2 parser. The h-card identifies the person or organization by the current profile URL (`u-uid` and `u-url`). It contains only published details and works without JavaScript.

For an integration, read the `id` in the first JSON response. Store the origin and ID together. On the next refresh, fetch `/id/{id}.json` on that origin. Check for an unavailable profile and let the user review changes before updating their address book. A downloaded vCard is a snapshot.

```sh
# Replace the handle with the one you published. The second request uses jq.
base=https://openprofile-ce.ddev.site
id=$(curl -fsS "$base/nora-winter.json" | jq -er .id)
curl -fsS "$base/id/$id.json"
```

The [JSON schema](public/assets/schema/0.8/profile.schema.json) describes the public format. WebFinger resolves a public username on the instance’s HTTPS domain. The read-only MCP endpoint at `/mcp` accepts a known profile reference.

## What you can publish

- Personal and organization profiles with per-field visibility, themes, photos and QR codes.
- Projects, services, career history, publications and teams. Team members can link their own published profiles.
- Website confirmations, profile cards, shareable badges and optional legal notices.
- A public profile independent of the private draft. Saving a draft does not publish it.

Account settings include passkeys and two-factor authentication. Operators control signups, supply their own policy links and receive profile reports. The root URL opens sign-in or the workspace. The distribution includes no marketing site, waitlist, analytics script or hosted deployment configuration.

## License

OpenProfile Community Edition is available under the [GNU Affero General Public License, version 3](LICENSE) (AGPL-3.0-only). The [third-party asset notices](docs/THIRD-PARTY-ASSETS.md) cover the included fonts and icons. Set `OPENPROFILE_SOURCE_URL` to the source for the version you run.
