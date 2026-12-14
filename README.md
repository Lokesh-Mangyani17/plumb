# Plumb (prototype)

A design-system linter for Divi 5. This prototype proves the risky part: reading a Divi 5 page, finding colors typed in by hand, mapping each one to the closest global color, and swapping one value without breaking the Visual Builder.

## What it does

- **Tools > Plumb** lists the pages, posts and other content that contain Divi 5 modules (newest 200).
- **Scan** reads the page's saved block markup and lists every hand-typed color, with the module and setting it lives in.
- For each one it shows the closest **global color** and how close it is: exact, near (hard to see), or not close (the color will visibly change).
- **Swap** replaces that one value with a link to the global color, the same `$variable(...)$` reference Divi 5 writes when you pick a global color in the builder.
- **Undo last swap** puts the page back. Every swap also creates a normal WordPress revision.
- Colors inside custom CSS and Code modules are listed but never changed.

## How the swap stays safe

1. It rewrites only the one module's settings. Every other character of the page is left exactly as it was.
2. Before saving, it checks the value is still what you saw when you scanned. If you edited the page in between, it refuses and asks you to scan again.
3. After rewriting, it re-reads the page and checks the block structure is identical and the module decodes to exactly what was intended. If not, nothing is saved.
4. After saving, it checks WordPress stored exactly what was written. If a filter changed it, the swap is rolled back.
5. It clears Divi's cached CSS for that page.

Only administrators (`manage_options`) can use it, and every action has a nonce and a capability check.

## Install and test on a Divi 5 site

Use a **staging or local copy**, not a live site.

1. On GitHub, open the branch, click **Code > Download ZIP**. In WordPress go to **Plugins > Add New > Upload Plugin**, upload the ZIP and activate **Plumb (prototype)**.
2. In the Divi 5 builder, make sure you have a few **global colors** (Global Variables > Colors).
3. Make a test page with a few modules and type colors in by hand instead of picking global ones. Good cases to try:
   - a background color one shade off a global color (for example global `#2ea3f2`, typed `#2ea3f3`)
   - a text color typed as `rgba(...)`
   - a gradient background with a hand-typed stop
   - a hover or tablet color
   - a button module and a heading module
   Save the page.
4. Go to **Tools > Plumb**, choose the page and click **Scan**.
5. Check the list against what you typed. Anything missing, or anything listed that isn't really a color, is useful to know.
6. Click **Swap** on one row, then **Open in Visual Builder**. Check that:
   - the builder opens with no error
   - the module shows the global color as linked (not as a plain hex)
   - the front end shows the right color
7. Change that global color in the builder and save. The swapped module should follow the new color. That proves the link works.
8. Back in **Tools > Plumb**, click **Undo last swap** and check the page is back to how it was.

### What to send back

- A screenshot of the scan results.
- Whether the Visual Builder opened cleanly after the swap (steps 6 and 7).
- If anything failed, the page's raw content helps most: `wp post get <ID> --field=post_content` with WP-CLI, or the content from **Tools > Export** for that page.

## Known limits of this prototype

- One page at a time, one swap at a time.
- Colors stored in presets, Theme Builder templates and global modules are not scanned yet.
- Colors inside custom CSS and Code modules are listed only.

## Verified on a real Divi 5.13.1 site

- Global colors are read from `et_divi > et_global_data > global_colors`, plus Divi's five built-in customizer colors (`gcid-primary-color`, `gcid-secondary-color`, `gcid-heading-color`, `gcid-body-color`, `gcid-link-color`).
- After a swap, Divi renders the module with `var(--gcid-...)`, the Visual Builder opens cleanly and shows the value as a linked chip, and saving in the builder keeps the exact reference Plumb wrote.

## Development

- `tests/integration-smoke.php` seeds a Divi 5 style page and global colors in a throwaway WordPress and checks scan, swap, stale-swap refusal, list (gradient) swaps and undo:
  `wp eval-file tests/integration-smoke.php`
- Coding standard: WordPress (`phpcs --standard=WordPress plumb.php includes/`).

License: GPL-2.0-or-later.
