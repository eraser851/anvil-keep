# Branding and themes

Status: built, from the shared design system that Anvil Books also uses (`packages/ui`, synced at Books `58341da`). Keep 0.2, 0.3, 0.4, 0.5 and 0.6 are built in the repository and not released.

## Themes

**Settings › Appearance** has two parts: **Just for you**, kept in cookies in your own browser (so the first paint is right), and **For everyone**, which only the owner can change. A person's own choices win in the browser where they made them; anyone who has not made any sees the look for everyone, and so do the sign-in and setup pages. The sidebar's Theme list and Mode button switch your own at once.

- **Light, dark or follow the device.**
- **Eight ready-made themes,** each in a light and a dark version: Harbor, Fern, Clay, Glacier, Orchid, Volt, Saffron and Lagoon. Anvil Keep opens in **Glacier**: ice blue and teal with a light, frosted sidebar and sharp corners. **High contrast** is a separate accessibility choice in the Theme list.
- **Two dark-only presets: Terminal** (deep blue-black, periwinkle accent, numbers, labels and tags in a monospaced font; the tags without the labels' extra letter-spacing) **and Hearth** (warm charcoal, amber accent). Choosing one switches the mode off, and says why.
- **Custom:** pick an accent color, a sidebar color, a warm, neutral or cool tone, a heading font and the corners, and every other color is worked out, light and dark. If a color would be hard to read, it is adjusted until the text passes the contrast checks (WCAG 2.2 level AA), and the page says so.
- **Follow Omarchy,** on a Linux desktop install where an Omarchy theme is found: a theme worked out from Omarchy's current colors by Custom's rules, so it always passes the checks.
- **The accent ramp:** nine shades of each theme's accent (selected rows, the row under the pointer, the focus outline), worked out from the one accent and checked like everything else.
- **One tag style in every theme** (for 0.3). A tag (such as "Rolls over", "Typed by you", "Sample data", "By rule" or "Needs a category") is one shared style: the words as written, in sentence case, at 0.8rem and weight 600, with 2 px by 8 px of padding, and no capitals or letter-spacing added by the stylesheet. Only its colors come from the theme. Small capitals are kept for labels and table headings.
- **For everyone** (owner only): the install's theme, mode and fonts, or a copy of the owner's Custom colors, kept in `appearance.json` in the data folder.

`php artisan anvil:contrast` checks every theme's text, focus, ramp and sidebar colors.

## Fonts

Fonts are bundled with the app, so nothing is loaded from the internet. Keep bundles the same five fonts as Books: **Inter**, **Montserrat**, **Source Serif 4**, **JetBrains Mono** and **Atkinson Hyperlegible Next**. The Appearance page offers them, and the Fern, Volt and Saffron themes use Source Serif 4 or JetBrains Mono for headings.

## Your household's name, logo and accent

**Settings › Household** sets the household's name (the heading of Home) and an optional address, a logo (shown beside the name in the sidebar and on the sign-in page) and an accent color. The product name can be changed for one install with `ANVIL_PRODUCT_NAME`; see [configuration](configuration.md).

Everything follows the strict Content Security Policy: custom colors are served as a normal stylesheet, never inline.

## The app's icon and the illustrations

Keep's icon is a keyhole in an anvil, white on a deep teal tile. The finished files are in `resources/icons` (see its [README](../resources/icons/README.md)), named in `product.json`'s `icons` and checked when the app starts. The app serves them at `/favicon.ico`, `/icons/<file>` and `/manifest.webmanifest`, also before setup, so a browser tab and an app window show the icon. The mark sits beside the name on the sign-in, setup and error pages, and the small icon beside the name in the sidebar; a household's uploaded logo takes the sidebar's place. The desktop installers and menu entries get the icon in a later step.

The empty states carry Keep's engraved drawings (`resources/illustrations`), put inline in the theme's quiet ink, so they follow every theme and the strict Content Security Policy. They are decorative: the words beside them say what they show.

See also: [configuration](configuration.md), [security model](security-model.md).
