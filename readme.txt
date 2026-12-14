=== Plumb (prototype) ===
Contributors: lokeshmangyani
Tags: divi, design system, colors, accessibility
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds colors typed in by hand on a Divi 5 page and swaps them for your global colors.

== Description ==

Prototype of Plumb, a design-system linter for Divi 5.

* Scans one Divi 5 page and lists every color that was typed in by hand instead of picked from your global colors.
* Suggests the closest global color and says how close it is (exact, near, or a visible change).
* Swaps one value at a time. Only that one setting is rewritten; every other byte of the page stays as it was.
* Saves a WordPress revision and keeps a one-step undo.
* Colors inside custom CSS or other free text are listed but not changed.

No AI, no external requests, no tracking.

== Changelog ==

= 0.1.1 =
* Reads Divi's built-in Primary, Secondary, Heading, Body and Link colors.
* Lists colors inside Code modules.
* Unnamed global colors get a readable label.

= 0.1.0 =
* First prototype.
