=== QA Kit ===
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 0.2.6
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Developer QA tools for local and staging sites: front-end checks, ACF inspector and prompts for AI agents. Does nothing on production.

== Description ==

QA Kit adds developer QA tools to local and staging sites and stays inert on production. See https://github.com/TrueMarket/qa-kit for details.

== Changelog ==

= 0.2.6 =
* Removed the ACF audit tab from Tools > QA Kit and the wp qa-kit acf-audit command. The ACF check in the panel and the ACF prompt are still there.
* Changed the ACF prompt to work without the audit. It asks for an export of field groups that are only in the database, and checks whether a field is read through a parent group or repeater before calling it unused.

= 0.2.5 =
* Clarified on Tools > QA Kit what the ACF audit looks for, what missing and unused mean, and how it differs from the ACF check in the panel.
* Changed the View button for the Flexible layout test page to open the page in a new tab.

= 0.2.4 =
* Made the Breakpoints findings clickable. Clicking one opens a live preview at the width where the problem was found, with its elements outlined and a note when some cannot be seen, such as links in a closed menu. The preview sits beside the panel when there is room.
* Changed the AI reports to leave out info items that need no action, keeping the ones the AI needs, such as items marked "Needs manual review". The AI now adds those to the developer's checklist of things to test by hand.
* Changed the list of theme files that rendered the page to leave out functions.php and the files it loads, and changed the AI reports to say to check those, the CSS, the JavaScript and the active plugins too.
* Changed the warning for links to "#" or "javascript:" to say the link goes nowhere and how to fix it. Links with role="button" are no longer flagged.
* Clarified on Tools > QA Kit how the prompts for AI agents differ from Copy for AI in the panel.
* Fixed the Accessibility check reporting skip link problems caused by the WordPress admin bar.
* Fixed the Breakpoints check blaming elements that a slider or other container cuts off for horizontal scroll. When no element is wide enough to cause the scroll, it now suggests what else to check.

= 0.2.3 =
* Split Tools > QA Kit into tabs, turned the prompt library into a table with Copy command and View buttons, and made Copy full report for AI wait for checks that are already running instead of starting them again.
* Improved keyboard navigation, screen reader support and contrast in the panel and on Tools > QA Kit.
* Changed the Site structure check to save its comparison so the tab opens quickly. It checks again by itself when pages, menus, terms, the theme or the front page settings change, and has a Check again button for theme code or ACF option changes.
* Added a WP-CLI command, wp qa-kit acf-audit, that prints the ACF audit as a table, markdown, JSON or CSV. The ACF prompt now uses it.
* Added uninstall cleanup: deleting QA Kit from the Plugins screen removes the test page and its media, the SSP, the saved comparison, notices and update data, on every site of a multisite network.
* Changed the Errors check to also report failed AJAX and fetch requests on WordPress sites.
* Fixed PHP notices on the Site structure check's template rows.
* Fixed the Site structure check sending login cookies to the home page when it is on a different domain from the admin.
* Fixed the test page buttons acting on another page when the saved test page ID pointed to a page QA Kit did not create.

= 0.2.2 =
* Changed the Copy for AI and Copy full report for AI reports to ask the AI to split its fixes into two lists: the ones it can make itself, and a checklist of the rest for the developer, ending with what to test by hand. The AI then offers to make its fixes and waits for the developer to say yes before editing any files.
* Changed the prompts in the prompt library, including the Site structure check's Copy prompt for AI agent, to end the same way. The Not checked list is now the end of the developer's checklist.
* Added step-by-step bookmarklet install instructions for Chrome, Firefox and Safari to the README.

= 0.2.1 =
* Fixed the bookmarklet doing nothing when the browser had an older copy of QA Kit cached. Drag it to your bookmarks bar again from Tools > QA Kit.
* Changed the alt text checks to skip SVG images, which are usually decorative.
* Changed the SEO tab to warn only about a missing og:image. The other missing Open Graph tags now share one info line, since link previews fall back to the page title and description.

= 0.2.0 =
* Added a QA Kit bookmarklet that audits non-WordPress sites. Drag it to your bookmarks bar from Tools > QA Kit.

= 0.1.7 =
* Added a Site structure check to Tools > QA Kit. It reads the Site Structure Proposal (SSP), uploaded as a CSV or pasted from Google Sheets, and compares each row with the site's pages, posts, menus, post types, terms and page templates, plus the links in the home page's header and footer.
* Each row is marked missing, to check, to verify by hand, found or out of scope. The check flags draft pages, pages on the wrong template, empty pages, duplicate names, pages missing from the navigation or outside their drop-down, and links that go to "#". Rows the SSP marks as future or phase 2 count as out of scope.
* Added a table that matches each page editor in the SSP to a page template, the front page or the posts page, suggesting theme files when nothing matches, and a list of published pages that are not in the SSP.
* Added Reviewed checkboxes to set rows aside once they are dealt with. The marks carry over when a new version of the SSP is uploaded.
* Added a Copy prompt for AI agent button that copies a site structure review prompt with every finding, so an AI agent can confirm them in the theme code and check each page's sections. The prompt is also in the prompt library.

= 0.1.6 =
* Added a Flexible layout test page to Tools > QA Kit. It builds a private page on the theme's Flexible layout template with a section for every block, block option and section option, read from the template's ACF field group. Options change one at a time from a baseline, and extra sections cover all blocks combined, empty fields and long content.
* Added buttons to rebuild the test page and to delete it along with its placeholder images and PDF.
* Added a warning on production sites when the test page or its placeholder media are still in the database.
* Changed each check's results to list errors first, then warnings, info and passes, in both the panel and the AI report. Grouped rows stay together, and the heading outline keeps page order.

= 0.1.5 =
* Made the QA Kit panel resizable: drag its left edge, or focus the edge and use the arrow keys (hold Shift for bigger steps). The width is remembered between pages, and double-clicking the edge resets it.
* Added a Copy for AI button to each check's tab that copies a report for that check only, running the check first if it has no results yet.
* Renamed "Copy report for AI" to "Copy full report for AI" in the panel and the admin bar menu.
* Changed the fallback for when copying is blocked to show the report text in the current tab instead of switching to Summary.

= 0.1.4 =
* Removed development files (README.md, .gitignore and .gitattributes) from the release zip.
* Simplified the README to cover installing and releasing, and linked to the GitHub repo from readme.txt.

= 0.1.3 =
* Changed updates to download the qa-kit.zip attached to each GitHub release instead of GitHub's source archive. Releases without a zip still fall back to the source archive.
* Added installation instructions to the README, including a WP-CLI command that installs the latest release.

= 0.1.2 =
* Fixed the JavaScript error capture so harmless "ResizeObserver loop" browser warnings are no longer reported as errors.
* Changed the plugin author to True Market and added an Author URI.

= 0.1.1 =
* Improved the tap target check: links inside paragraphs and visually hidden (screen-reader-only) elements are no longer flagged, and the first 10 small targets are now listed with their size and selector.
* Improved the navigation label check: aria-labelledby is now resolved to its text, and purely numeric labels are flagged as not describing the nav.
* Changed the QA Kit panel to use plain containers instead of header and footer elements.

= 0.1.0 =
* Initial release.
