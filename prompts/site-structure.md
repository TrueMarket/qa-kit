---
order: 12
description: Deep dive into what the Site structure check found, in the theme code. Copy it from the Site structure check in Tools > QA Kit, which adds the report.
---
# Site structure review

Check that this site builds everything in its Site Structure Proposal (SSP), the planning sheet that lists every page, menu, post type and feature.

QA Kit's site structure check has already compared the SSP with the database: pages and other posts, menus, post types, terms and page templates, plus the links in the home page's header and footer. Its report is at the end of this prompt. If it is missing, ask me to copy it with *Copy prompt for AI agent* in Tools > QA Kit > Site structure check.

The report cannot read code or judge what a page shows. Your job is to go through its findings in the codebase. The report's **Site** section says where the theme is. If WP-CLI works in this project, use it to look at pages, menus and options (`wp post list --post_type=page`, `wp menu item list <menu>`, `wp option get <name>`). Otherwise rely on the code and the report.

Check:

- **Missing:** for each row, search the theme (templates, template parts, `functions`, `inc`, `acf-json`) for the same thing under another name or in another form, such as an options page instead of a post type, a taxonomy term or a filtered listing instead of a page, or links built in code or ACF instead of a menu. Say whether it is really missing.
- **To check:** confirm each problem (draft status, wrong page template, a link that goes nowhere, not in the navigation or not under its drop-down, an empty page, a second page with the same name) and say what to change.
- **Page editors:** each page editor in the SSP has a template in the theme. Confirm the files the report suggests, or find the single, archive, taxonomy or page template that plays the part.
- **Sections:** for each page under *Sections to verify on built pages*, find the template, template parts and ACF field groups that render it, and confirm every numbered section has something that can produce it. List sections with nothing behind them. For pages built with flexible content, say which blocks would build each section.
- **Verify by hand:** for each site-wide note and feature (sticky navigation, newsletter signup, search, filters, CRM integration...), find the code that does it and say whether it meets the note.

Skip rows under *Reviewed and out of scope*: the team has already decided on them.

## Report format

Return one markdown table, most severe first:

| Severity | SSP row | Finding | Location | Fix |
| --- | --- | --- | --- | --- |

- **Severity:** Critical (a page or feature a visitor needs is missing), High, Medium, Low.
- **SSP row:** the row's path from the report, like `[Products Drop Down] > Clays`.
- **Finding:** what is missing or wrong. For report findings that turn out fine, say so in one line and give them Low.
- **Location:** `path/to/file.php:line`, relative to the theme or plugin root, or the admin screen to change.
- **Fix:** the specific change, with a short code snippet when it helps.

After the table, add two lists, most severe first. Leave out rows that need no change.

- **I can fix:** the issues you can fix yourself with the files and tools you have, one line each.
- **For you to do:** a checklist of everything else, one action per line, saying where to make it (often content or settings in the WordPress admin). End it with anything you could not verify from the code alone, and how to check it.

Finish by offering to make the fixes in your list, so I can reply "yes" to all of them or name the ones I want. Do not edit any files before I answer. If you cannot make any of the fixes, leave out that list and the offer.
