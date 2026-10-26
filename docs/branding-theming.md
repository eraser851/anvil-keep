# Branding and themes

Status: built in 0.1, from the shared design system that Anvil Books also uses (`packages/ui`), with one gap in the fonts (below).

## Themes

Eight ready-made themes (Harbor, Fern, Clay, Glacier, Orchid, Volt, Saffron and Lagoon), each in a light and a dark version, plus Custom. Anvil Keep opens in **Glacier**: ice blue and teal with a light, frosted sidebar and sharp corners. The sidebar's Theme list and Mode button switch them at once; **Settings › Appearance** has the full choice: light, dark or follow the device, the eight themes with their light and dark colors side by side, Custom, and the fonts. The choice is kept in this browser (cookies the server reads, so the first paint is right).

**Custom** lets you pick an accent color, a sidebar color, a warm, neutral or cool tone, a heading font and the corners, and works out every other color. If a color would be hard to read, it is adjusted until the text passes the contrast checks (WCAG 2.2 level AA), and the page says so. **High contrast** is a separate accessibility choice in the Theme list. `php artisan anvil:contrast` checks every theme's text colors.

## Fonts

Fonts are bundled with the app, so nothing is loaded from the internet. Keep bundles the same five fonts as Books: **Inter**, **Montserrat**, **Source Serif 4**, **JetBrains Mono** and **Atkinson Hyperlegible Next**. The Appearance page offers them, and the Fern, Volt and Saffron themes use Source Serif 4 or JetBrains Mono for headings.

## Your household's name, logo and accent

**Settings › Household** sets the household's name (the heading of Home) and an optional address, a logo (shown beside the name in the sidebar and on the sign-in page) and an accent color. The product name can be changed for one install with `ANVIL_PRODUCT_NAME`; see [configuration](configuration.md).

Everything follows the strict Content Security Policy: custom colors are served as a normal stylesheet, never inline.

See also: [configuration](configuration.md), [security model](security-model.md).
