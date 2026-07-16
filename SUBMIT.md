# WordPress.org submission — Honest Cart Recovery (free core)

The free core is submission-ready: **Plugin Check reports 0 errors** on the exact shipping
artifact, version is aligned (`0.1.0` in header + readme Stable tag), and the ZIP contains
only runtime files (no tests, no dev docs, no listing images).

## The artifact

Build (or rebuild) it any time:

```sh
./build-dist.sh          # → dist/cartright.zip  (verifies version match + no dev files)
```

Re-verify it against the official Plugin Check before uploading:

```sh
cd tests/plugin-check && ./run.sh     # checks the built dist; must print "No ERRORS"
```

## Step 1 — submit for review (you, needs your wordpress.org account)

1. Sign in at https://login.wordpress.org/ with the account that should own the plugin.
2. Go to https://wordpress.org/plugins/developers/add/
3. Upload **`dist/cartright.zip`**.
   - The site runs an automated check on upload and shows any blockers immediately
     (these are the same checks as `tests/plugin-check`, which we already pass).
4. Submit. A human reviewer then queues it — turnaround is typically a few days to a few weeks.
   They may email questions; reply from the same account.

> The **Pro add-on** and the `server/` license backend are **never** uploaded to .org — they
> are sold off-site. Only this free core goes to the repo.

## Step 2 — after approval (SVN: code + listing assets)

On approval you get an SVN repo at `https://plugins.svn.wordpress.org/cartright/`.

```sh
svn co https://plugins.svn.wordpress.org/cartright/ svn-cartright
cd svn-cartright

# a) code → trunk (the unzipped plugin, i.e. dist/cartright/*)
rsync -a --delete ../dist/cartright/ trunk/    # excludes nothing extra; trunk mirrors the ZIP
svn add --force trunk

# b) tag the release
svn cp trunk tags/0.1.0

# c) listing images → assets/ (these are NOT in the plugin ZIP)
mkdir -p assets
cp ../.wordpress-org/icon-256x256.png    assets/
cp ../.wordpress-org/icon-128x128.png    assets/
cp ../.wordpress-org/banner-772x250.png  assets/
cp ../.wordpress-org/banner-1544x500.png assets/
cp ../.wordpress-org/screenshot-1.png    assets/
cp ../.wordpress-org/screenshot-2.png    assets/
cp ../.wordpress-org/screenshot-3.png    assets/
svn add --force assets

svn ci -m "Honest Cart Recovery 0.1.0 — initial release"
```

Distribution from here is **repo + SEO** (search "woocommerce abandoned cart recovery"),
no outreach. Future releases: bump the header Version + readme Stable tag together (keep them
equal), `./build-dist.sh`, copy into `trunk/`, `svn cp trunk tags/<v>`, `svn ci`.

## Optional (later) — automate deploys from GitHub

If the repo is pushed to GitHub, the `10up/action-wordpress-plugin-deploy` action can publish
tags to SVN automatically and read listing images from `.wordpress-org/` (already in the right
names). Not needed for the first manual submission.
