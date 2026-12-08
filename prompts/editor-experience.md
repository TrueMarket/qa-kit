---
order: 10
description: How the site feels for the client editing it.
---
# Editor experience review

Review the project from the point of view of the client who will edit content.

Check:

- **Blocks:** custom and ACF blocks have previews, icons, sensible defaults and `supports` set. Editor styles (`add_editor_style` or `theme.json`) make the editor match the front end.
- **Restrictions:** unused core blocks, colours and font sizes are disabled so editors cannot break the design. Patterns exist for common layouts.
- **ACF fields:** clear labels, helpful instructions (image sizes, character limits), required flags where content is needed, conditional logic to hide irrelevant fields, and tabs for long groups.
- **Menus and options:** global content (header, footer, contact details, social links) is editable from one place.
- **Admin clutter:** unneeded admin menus, dashboard widgets and plugin notices are hidden for client roles.
- **Roles:** the client role can do what they need without full admin access.

## Report format

Return one markdown table, most severe first:

| Severity | Issue | Location | Fix |
| --- | --- | --- | --- |

- **Severity:** Critical (broken or blocks users), High, Medium, Low.
- **Location:** `path/to/file.php:line`, relative to the theme or plugin root.
- **Fix:** the specific change, with a short code snippet when it helps.

After the table, add two lists, most severe first. Leave out rows that need no change.

- **I can fix:** the issues you can fix yourself with the files and tools you have, one line each.
- **For you to do:** a checklist of everything else, one action per line, saying where to make it (often content or settings in the WordPress admin). End it with anything you could not verify from the code alone, and how to check it.

Finish by offering to make the fixes in your list, so I can reply "yes" to all of them or name the ones I want. Do not edit any files before I answer. If you cannot make any of the fixes, leave out that list and the offer.
