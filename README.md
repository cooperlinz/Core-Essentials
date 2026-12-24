# Core Essentials

SEO, forms, speed, email, security, Media Studio, cookie consent and a calmer WordPress admin, one switch per feature.

## Plugin Information

| Field | Value |
| --- | --- |
| Contributors | clessentials |
| Tags | security, forms, smtp, cache, seo |
| Requires at least | 5.8 |
| Tested up to | 7.2 |
| Requires PHP | 7.4 |
| Stable tag | 3.6.0 |
| License | GPL-2.0-or-later |
| License URI | [GPL-2.0 license](https://www.gnu.org/licenses/gpl-2.0.html) |

## Essentials UI+

Extends the Essentials interface across WordPress Core, adding modern navigation, enhanced usability, and extensive customization options to personalize your admin experience. Every part has its own switch, so you keep only what helps you.

- Dashboard: opens on what needs you (comments, updates, drafts), 30-day trends and a quick draft, instead of a board of widgets.
- ⌘K: search and jump to any screen, post or command from anywhere in the admin.
- Sidebar: sorted into labeled sections with what you use most at the top, one consistent icon set, and styles that give the page more room.
- WordPress Core: settings, lists, users, plugins and products laid out to scan at a glance, with the main action at the top and related screens as tabs. Only the layout changes; WordPress and other plugins work as before.
- Toolbar, account menu and dark mode, arranged the way each person likes.

## Installation

1. Upload the `cooper-essentials` folder (or the zip) via Plugins > Add New > Upload.
2. Activate. The setup assistant opens.
3. Open Settings › Core Essentials to switch modules on or off.

## Shortcodes

| Shortcode | Description |
| --- | --- |
| `[cooper_form id="1"]` | Embed a form |
| `[cooper_cookie_settings]` | Link that reopens the cookie preferences |
| `[cooper_cookie_table]` | Cookie declaration table |

## Notes

- Sitemap: `/cooper-sitemap.xml`
- Define `CE_SMTP_PASS` (SMTP) or `CE_MAIL_API_KEY` (email API key or secret) in `wp-config.php` to keep them out of the database.
- Optional `wp-config.php` constants: `CE_FORMS_UPLOAD_DIR` (absolute path for form attachments, ideally outside the web root), `CE_TRUSTED_PROXIES` and `CE_IP_HEADER` (reverse proxy / CDN), `CE_ENCRYPTION_KEY` (32+ characters: the key for everything Core encrypts; Core adds one itself when `wp-config.php` is writable), `CE_NO_CONFIG_EDIT` (stop Core from editing `wp-config.php`) and `CE_ENCRYPTION_KEY_OLD` (the previous key while changing it).
- Nginx ignores `.htaccess`. See Forms › Entry settings and Performance › Page cache for the rules to add.
- Deleting the plugin keeps your data unless "Delete all data" is switched on in the Dashboard.

## What it writes outside its own folder

- `wp-config.php`: one line with a new encryption key, added once, only when the file is writable and file changes are allowed. The file is checked before and after. Stop it with `define( 'CE_NO_CONFIG_EDIT', true )`.
- `wp-content/mu-plugins/ce-plugin-timer.php`: only while Plugin Manager is on, to measure how long plugins take. Removed when it is switched off or the plugin is deleted.
- `wp-content/cache/cooper-essentials` and folders in uploads for form files, fonts and sign-in artwork.

## External services

Core contacts other services only for the features below. Each can be left off.

- **Email Connector** (off until you set it up): emails you send go to your own mail server, or to the provider you choose: [SendGrid](https://www.twilio.com/legal/privacy), [Mailgun](https://www.mailgun.com/legal/privacy-policy/), [Postmark](https://postmarkapp.com/privacy-policy), [Brevo](https://www.brevo.com/legal/privacypolicy/), [Amazon SES](https://aws.amazon.com/privacy/) or [Resend](https://resend.com/legal/privacy-policy). They receive the sender, recipients, subject, message and attachments.
- **Captcha** (off until you add keys): [Cloudflare Turnstile](https://www.cloudflare.com/privacypolicy/), [Google reCAPTCHA](https://policies.google.com/privacy) or [hCaptcha](https://www.hcaptcha.com/privacy). The visitor's browser loads the widget, and your server sends the answer and the visitor's IP address to be checked.
- **Weather on the Dashboard**: [Open-Meteo](https://open-meteo.com/en/terms) receives a place name or coordinates, and [OpenStreetMap Nominatim](https://osmfoundation.org/wiki/Privacy_Policy) turns a device location into a town name. "Locate by internet address" is off by default; when on, the IP address of the person opening the Dashboard goes to [ipwho.is](https://ipwhois.io/privacy) or [ipapi.co](https://ipapi.co/privacy/).
- **Artwork for the setup and sign-in pages**: [The Art Institute of Chicago](https://www.artic.edu/terms), [The Met](https://www.metmuseum.org/information/privacy-policy) and [Cleveland Museum of Art](https://www.clevelandart.org/privacy-policy). Your server downloads public-domain paintings and nothing about visitors is sent. If you choose [Unsplash](https://unsplash.com/privacy) or [Pexels](https://www.pexels.com/privacy-policy/) your key and search words are sent, and Unsplash photos load from its own servers.
- **[Google Fonts](https://policies.google.com/privacy)**: only when you pick a Google font. Your server downloads the files once and keeps them; visitors never contact Google.
- **[WordPress.org](https://wordpress.org/about/privacy/)**: Plugin Manager downloads an earlier version of a plugin when you roll back.

## Credits

[Lucide icons](https://lucide.dev) (ISC license). EB Garamond (SIL Open Font License, included).

## Changelog

### 3.6.0

Five new admin colors, and a dark mode that covers the menu.

- New admin colors in your profile, next to WordPress's own: Muted, Frost, Evergreen, Blackberry and Bubblegum. Each person picks their own. They color the sidebar, the toolbar, buttons and links, and load a smaller file than WordPress's colors do.
- The Sidebar color switch in Essentials UI+ is gone. If yours was on Muted, everyone who works on the site now has the Muted color. Pick another one in your profile at any time.
- Dark mode: the sidebar, its flyouts and the toolbar turn dark with everything else, whichever color you use. Your color stays on the item you are on. Before, they kept their light-mode colors, or melted into the page.
- Dark mode: WooCommerce's coupon screen has no white line or box left, and the coupon code hint can be read.
- WordPress's Light color: section names, your account and the toolbar can be read again. They were white on pale grey.
- Toolbar: no more square behind the rounded highlight when you point at an item.
- American spelling in one more place on the orders screen.

### 3.5.2

Lighter styles and small display fixes. Nothing you set changes.

- Faster first view: while cookie consent is on, every page used to wait for one stylesheet that also held the form styles. The cookie popup now has its own small styles, printed in the page, so there is one file fewer to wait for. Form styles only load on pages with a form.
- All stylesheets were read line by line. Rules nothing uses are gone, rules written twice are merged, and one font file is no longer shipped.
- Media Studio: selected photos have a clear outline again, and photos lift when you point at them.
- On a phone, the cookie popup stays clear of the browser's own bars.
- Easier to read: hints in the command palette, notes in the account menu and font descriptions have more contrast. The font list shows which font the keyboard is on.
- Dark mode: the Forms screens use the same background as every other screen.
- List screens: the Add button lost a leftover blue glow. The beta product editor's heading matches the other screens.
- The members-only notice and the cookie table keep their styling when the cookie popup is switched off.

### 3.5.1

Security, reliability and code review release. Nothing you set changes.

- Passkeys: accounts that another plugin holds back (suspended, waiting for approval, not confirmed) can no longer sign in with a passkey.
- Page cache: cached pages keep the security headers your other plugins send (content policy, HTTPS only, framing, noindex), pages with a one-time content policy number are not cached, and a visitor can never receive a half-written page.
- Dashboard: titles of scheduled posts, email and entry counts, and server versions only show to people whose role covers them.
- Form entries: attachments are found again after a site moves to another server. Exporting a very large number of entries no longer runs out of memory.
- Database cleanup: a draft someone has just opened is never removed, and very large clean-ups work in slices instead of timing out.
- Accounts: customers with store credit are kept when you delete spam accounts in bulk.
- Lockouts: resetting one account's password no longer lifts a pause that was caused by guessing at someone else's.
- Forms: a request that sends a list where an email address belongs no longer stops PHP.
- The Orders tile opens the right list on stores that keep orders as posts.
- Ready for PHP 8.4 and 8.5. Deleting the plugin from a network cleans up every site.

### 3.5.0

- New: Lockouts, under Settings › Security. See every wrong password and who is locked out, unlock or always block an address, search the log and export it as a CSV file.
- Set your own limits: how many tries, how long the pause lasts, longer pauses for repeat offenders, and a limit per account when guesses come from many addresses.
- Lists: addresses never locked out, addresses always blocked, and trap usernames that lock a robot out on its first try. Ranges and IPv6 work.
- Allow or refuse sign-in by country (needs Cloudflare or WooCommerce's MaxMind database), limit new accounts per hour, and get an email when someone keeps trying.
- Works on the WordPress and WooCommerce sign-in forms and `XML-RPC`. People see how many tries they have left.
- Addresses and usernames in the log are encrypted, deleted after 30 days, and included in WordPress's personal data export and erase tools.
- Sites behind Cloudflare now see each visitor's own address without any setup.
- Fixed: with the captcha on, a robot that skipped it could tell a right password from a wrong one.
- Fixed: a right password that still needed a sign-in code could count as a wrong one on some forms.
- Fixed: a pause now lasts its full time from the moment it starts.
- Fixed: choosing to delete everything on uninstall left saved Google fonts behind.

### 3.4.3

- Sign-in protection: a connection is now locked out for 15 minutes after 5 wrong passwords, down from 8. Signing in now clears the wrong tries you made for your own account.

### 3.4.2

- Clearer, consistently American wording across the settings, dashboard and form screens.

### 3.4.1

- Security: sign-in codes count every guess before looking at it, so guesses sent at the same moment cannot slip past the limit. The SEO checklist reads your text in a way that never runs anything in it.
- Faster: the Form Builder list and entry counts stay quick with tens of thousands of entries.

### 3.4.0

- Design and accessibility release. Text, icons, fields and switches now meet WCAG AA contrast in light and dark, every control has a visible keyboard focus and a name for screen readers, and reduced motion and Windows high contrast are respected.
- Dark mode now covers WooCommerce's order, product and settings screens and the classic editor's title, category and publish boxes.
- Fixed: filters such as All, Sent and Failed did not show which one was selected.
- Cookie notice: Reject and Accept are the same size on one row, with Preferences below.
- Forms that follow the site use the block theme's own button. Hints and errors are read out with their field.
- The sign-in window appears faster. The Duplicator's media option is back inside its card, long section names no longer get cut off, and small capital labels are now plain text.

### 3.3.4

- Fixed: the selected row in Media Studio's side panel had a white icon on a light background; it now matches its label. Fixed: any Insert Media window menu item without its own icon (added by themes, builders or newer WordPress) showed a black square; it now gets a default icon.

### 3.3.3

- Plugin Check clean-up: translation domains and notes, escaped output, sanitized input, scripts and styles on the setup pages loaded the WordPress way, and the mail transport file renamed. Behavior is unchanged.

### 3.3.2

- The Insert Media window follows the Media Studio side panel: a quieter list with icons and a soft active row, and the Upload / Library switch no longer sits on top of it. The selected file shows in the details panel.
- Media Studio no longer repeats the item count and storage in the header; the side panel already shows them.

### 3.3.1

- Fonts on this site (Performance > CSS and JavaScript): see every Google font your site has saved, which plugin uses it and how big it is, and remove the ones nothing uses.

### 3.3.0

- Photo editing in the media picker. Pick any image anywhere in WordPress (featured image, Add Media, blocks, page builders), choose Edit photo, and crop, straighten, adjust light and color, apply a look, resize and save. A copy appears first in the library, already selected, or the image is replaced. The editor loads only when you open it.
- The picker's details panel matches the new design: labels above soft fields, a black Edit photo button, quieter links.
- The photo editor is monochrome to match the rest of the suite.
- **Google Fonts** for every Essentials plugin. Choose any font from the Google Fonts catalog; only the fonts your site actually uses are downloaded and served from your own site (no visitor requests go to Google). Fonts nothing uses any more are removed automatically.

### 3.2.3

- American spelling throughout (color, center, behavior and so on).
- Clearer names: Form Builder and Cookie Consent have a Design section; Sign-in design; Color mode; Your sidebar now.

### 3.2.2

- Media Studio: the filter sidebar stays in view while you scroll through a long library.
- Form Builder: dragging fields into a form works in Safari (the field tiles are no longer buttons, which Safari cannot drag). Tiles still open with Enter or Space.

### 3.2.1

- Sidebar menu icons sit level with their labels on WordPress 7 (most visible on the Dashboard logo).
- Pages with a live preview (Cookie Consent) no longer show a section index.
- **Captcha**: one Keys section for the chosen provider, sections renamed Settings and Design, with icons. Section indexes only list sections that are showing.
- **Email Connector**: the API section is no longer listed in the section index.
- Performance: "Remove what you do not use" is now Bonus Scripts; Loading and Compression have icons.

The full history is in [`changelog.txt`](changelog.txt).
