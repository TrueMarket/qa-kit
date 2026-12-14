# QA Kit

Developer QA tools for WordPress projects. Ships with the boilerplate, runs on local and staging, and does nothing on production.

## Installing

Download `qa-kit.zip` from the [latest release](https://github.com/TrueMarket/qa-kit/releases/latest) and upload it at Plugins > Add New > Upload Plugin. Don't use GitHub's "Download ZIP" or "Source code" links, because they give the plugin folder the wrong name.

Or with WP-CLI:

```
wp plugin install https://github.com/TrueMarket/qa-kit/releases/latest/download/qa-kit.zip --activate
```

Staging sites need `define( 'WP_ENVIRONMENT_TYPE', 'staging' );` in `wp-config.php`, or QA Kit stays off. Local by Flywheel sets this for you.

Updates appear on the Plugins screen like any other plugin.

Delete QA Kit from the Plugins screen before launch. Deleting it also removes everything it saved: the Flexible layout test page and its placeholder media, the Site Structure Proposal and its reviewed marks.

## WP-CLI

`wp qa-kit acf-audit` runs the ACF wiring audit from the ACF audit tab of Tools > QA Kit: fields called in the theme that don't exist, and fields that are defined but never used. Add `--format=markdown` for the same report as *Copy audit as markdown*, or `--format=json` / `--format=csv`. Add `--all` to include the fields that are used.

## Checking other sites

The bookmarklet runs the front-end checks on any site, WordPress or not, without installing anything on it. Use it on live sites, on sites built with Webflow, Shopify or Squarespace, or on a prospect's site.

To install it, drag the button on the Bookmarklet tab of Tools > QA Kit to your bookmarks bar. If the bar is hidden, press Ctrl+Shift+B (Cmd+Shift+B on a Mac) to show it. Safari calls it the Favorites bar.

Or add the bookmark by hand, with this code as its URL. Copy the whole line, including `javascript:` at the start:

```
javascript:(function(){if(window.qaKit){qaKit.toggle();return}var s=document.createElement('script');s.src='https://cdn.jsdelivr.net/gh/TrueMarket/qa-kit/assets/js/toolbar.js?h='+Math.floor(Date.now()/36e5);s.onload=function(){window.qaKit||alert('QA Kit loaded but did not start. Try again in an hour, or check the browser console for errors.')};s.onerror=function(){alert('QA Kit could not load on this page. The site probably blocks scripts from other domains.')};document.body.appendChild(s)})()
```

**Chrome**

1. Right-click the bookmarks bar and choose *Add page…*.
2. Name it QA Kit, paste the code into the URL field, and click *Save*.

**Firefox**

1. Right-click the bookmarks toolbar and choose *Add Bookmark…* (*New Bookmark…* in older versions).
2. Name it QA Kit, paste the code into the URL field, and click *Save*.

**Safari**

Safari can't make a bookmark from a blank form, so bookmark any page and then change its address.

1. Open any page and choose Bookmarks > Add Bookmark (Cmd+D).
2. Under *Add this page to*, choose *Favorites*. Name it QA Kit and click *Add*.
3. Choose Bookmarks > Edit Bookmarks (Option+Cmd+B), Control-click the QA Kit bookmark, and choose *Edit Address*.
4. Replace the address with the code and press Return.

Click the bookmark to open the panel and click it again to hide it. The checks and *Copy full report for AI* work as they do in WordPress. The report tells the AI it has the page URL but not the code, and names the platform that built the site when QA Kit can tell.

What's different from the plugin:

- There's no ACF check, and no PHP notices or theme files.
- JS errors are only caught from the moment the panel opens. Failed requests (4xx and 5xx) are read from the browser's performance timeline, which Chrome and Edge fill in for requests to the same site.
- Some sites block scripts from other domains (a Content Security Policy). On those an alert says QA Kit could not load.
- The breakpoint check can't load sites that refuse to be shown in a frame.

The bookmarklet loads `assets/js/toolbar.js` from the latest release tag through [jsDelivr](https://www.jsdelivr.com), so it updates itself, within an hour of each release. In a script that drives a browser (Playwright, for example), load the same file, then call `await qaKit.runAll()` and `qaKit.report()` to get the markdown report.

## Releasing a new version

Paste this into Claude Code from the plugin folder:

```
Release a new version of this plugin.

1. Find what changed since the last tag (`git describe --tags --abbrev=0`), using
   `git log` and `git diff`, plus any uncommitted changes.
2. Bump the version (patch unless I say otherwise) in the Version header and
   QA_KIT_VERSION in qa-kit.php, and Stable tag in readme.txt, so all three match.
3. Add an entry at the top of == Changelog == in readme.txt: `= X.Y.Z =` followed by
   short `* ` bullets of the user-facing changes, grouped where it makes sense,
   in the past tense.
4. Show me the version and changelog entry, and wait for my OK before committing.
5. Commit as "Release vX.Y.Z", tag vX.Y.Z, and push main and the tag to origin.
6. Build the zip: `git archive --format=zip --prefix=qa-kit/ -o qa-kit.zip vX.Y.Z`
7. Run `gh release create` for vX.Y.Z, titled vX.Y.Z, with the changelog bullets
   as notes and qa-kit.zip attached. Keep the name qa-kit.zip so the install link works.
8. Purge jsDelivr's cache so the bookmarklet loads the new release:
   `for f in assets/js/toolbar.js assets/css/toolbar.css assets/vendor/axe.min.js; do curl -s "https://purge.jsdelivr.net/gh/TrueMarket/qa-kit/$f"; done`
9. Delete the local zip and give me the release URL.
```

For a minor or major release, add "minor bump" or "major bump" to the end of the prompt. This needs the GitHub CLI (`gh`), logged in to an account that can write to the repo.

## Ideas for later

- Pull prompts from a central repo so older projects get updates.
- Optional direct AI call from the panel (would need an API key setting).
- Playwright sweep across the sitemap for pre-launch.
