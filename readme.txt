=== Ropeline – Stop Card Testing & Login Bots for WooCommerce ===
Contributors: spooshx
Tags: woocommerce, card testing, fraud, fake orders, carding
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stops card testing on WooCommerce: locks out bots that try stolen cards and leave fake orders, shows past attacks, and limits login attempts.

== Description ==

Card testing (also called carding) is bots trying stolen card numbers on your checkout to find the ones that still work. It leaves a pile of fake, failed orders behind, and it can bring card fees, chargebacks and a warning from your payment provider. Ropeline locks those bots out of your checkout, shows you whether it already happened to your store, and guards your login too.

**Stops card testing at your checkout.** When 5 payments from one address fail within an hour, Ropeline locks that address out of your checkout for an hour, so the next stolen card never reaches your payment provider. It works on the checkout block, the classic checkout and the page for paying an existing order. Starting a new session or using a new email address for every card doesn't help the bot. There's nothing to connect: it counts the orders your payment method marks as failed.

Shoppers at other addresses carry on as usual. A real customer who does get locked out is told why and to contact you, and you can let them back in with one click: type their email into the Unlock box.

What it doesn't stop: bots that change address for every card can get around a lock like this one. So can a bot that sends dozens of cards in the same second (the lock closes once 5 have been declined), or one that tries cards outside the checkout, such as on My Account's "Add payment method" page. Ropeline Pro is built for all three. The alerts below tell you when it's happening.

**Was your store card-tested? A 90-day look-back.** The first time you open Ropeline, it reads your store's own WooCommerce orders from the last 90 days and looks for bursts: 5 or more orders within 10 minutes that failed, were cancelled or were left unpaid, which is the trail card testing leaves. For each burst it shows when it started, how long it ran, how many orders, the range of their totals, how many different email addresses and visitor addresses, and the payment method. If there were none, it says so, and still counts your failed orders. It only reads your orders: nothing is changed, and nothing leaves your site. On a store with a great many orders it reads the newest first, stops after 20 seconds (5 on that first look, which runs by itself), and says how far back it got.

**Card-testing alerts for WooCommerce.** When 10 or more payments fail within 24 hours, Ropeline warns you on its Overview, in the WordPress Dashboard and in a red alert at the top of every admin screen, with what to do next. When 10 fail within an hour, it also emails you (at most once a day), because attacks often start at night. The Overview and the email also say what Ropeline is already doing about it.

**Fake-account check.** Bots make fake accounts: throwaway email addresses, web links in their names, one Gmail inbox with the dots moved around, dozens in a few minutes. Ropeline looks through your customer and subscriber accounts and tells you how many look fake, and why. Accounts with orders, posts or approved comments never count, staff accounts are never looked at, and the check deletes nothing. (Deleting them in one click is part of Ropeline Pro.)

**Limit login attempts.** Bots guess passwords thousands of times a day. Ropeline locks out an address after 5 wrong passwords in 15 minutes. Each lockout in the same day lasts longer: 15 minutes, then an hour, then a day. It covers wp-login.php, the WooCommerce My Account login, XML-RPC (a second login door that bots use all day) and application passwords.

Botnets spread their guesses over thousands of addresses to stay under limits like that, so Ropeline also watches each account. When one account fails 10 times in an hour from 3 or more addresses, it only opens on devices that have logged in before, for an hour. The real owner can always get in by resetting their password by email.

Password reset emails are limited too, so bots cannot flood anyone's inbox.

**Prove you're human (optional).** If a limit ever stops a real person, for example because a bot on the same Wi-Fi caused a lockout, they can pass a quick Cloudflare Turnstile check and carry on at once. Add your free Turnstile keys in Settings to switch it on.

**Learning mode.** For the first 7 days Ropeline only watches and records what it would have stopped, so you can check it will not get in anyone's way. Then it starts blocking. Card testing is the one exception: if 10 payments fail within an hour during that week, your store is under attack now, and Ropeline locks those addresses out of checkout straight away.

**Plain English.** The Overview shows every failed login, lockout and locked checkout with its address, an "Always let in" button and a one-click Unlock box. A Dashboard widget sums up the week.

**Free, with no limits.** Everything above is in this plugin, free, with no trial and no account. The plugin itself makes no calls to Ropeline.

**Ropeline Pro (optional, paid).** A separate add-on from [getropeline.com](https://getropeline.com/#pricing), free for a week with no card: leaked-password checks, hidden usernames, stronger card-testing protection (it also counts failed payments by email address, browser and customer account, limits how many tries one connection gets, covers PayPal's buttons and saved cards, and has an attack mode for the whole store), fake-signup and spam blocking for comments, reviews and contact forms, one-click fake-account cleanup, verified AI-shopper checks, card-skimmer alerts, a weekly report and the Ropeline Network, where sites warn each other about the bots they stop. This plugin works fully without it.

== Installation ==

1. In WordPress, go to Plugins > Add New Plugin and search for "Ropeline". Or download the zip, then go to Plugins > Add New Plugin > Upload Plugin, choose the zip (don't unzip it first) and click Install Now.
2. Click Activate.
3. That's it. Ropeline starts in learning mode for 7 days: it records what it would stop without blocking anyone. Open Ropeline > Overview to see what it's watching, or click "Start blocking now" to skip the wait.

Step-by-step pictures, and how to add Ropeline Pro, are at [getropeline.com/install](https://getropeline.com/install).

== Screenshots ==

1. "Was your store card-tested?": the 90-day look-back lists each burst of failed, cancelled or unpaid orders, with how many email and visitor addresses were behind it.
2. The Overview: card testers locked out of checkout and password guessers locked out of the login, in plain English, with an "Always let in" button.
3. Settings: the login limit, the checkout lock and learning mode, with safe defaults.
4. What a locked-out card tester (or a shopper whose card keeps failing) sees at the checkout.

== Frequently Asked Questions ==

= Was my store card-tested? =

Open Ropeline > Overview on a WooCommerce store and look at "Was your store card-tested?". Ropeline reads your orders from the last 90 days and lists every burst of 5 or more failed, cancelled or unpaid orders within 10 minutes, with the day the most of them came. A burst like that is the trail card testing leaves, though a busy sale or a payment outage can leave one too: many different email addresses, small totals and few visitor addresses point to bots. "Check again" reads the orders again whenever you like. The report needs WooCommerce, and nothing in it leaves your site.

= Will it block real people? =

It is built not to, and every block comes with a way out:

* For the first 7 days Ropeline only watches, so you can see exactly what it would have done before it does anything. (The one exception is a burst of 10 failed payments in an hour, which is an attack.)
* The limits sit well above what a person does: 5 wrong passwords in 15 minutes, or 5 failed payments in an hour. A card that's declined once or twice changes nothing.
* Someone's usual browser still logs in with the right password, even while their network is locked out because of a bot on the same Wi-Fi.
* Everyone else sees how long to wait and a "reset your password" link. Resetting lets them in at once.
* Messages say what happened and what to do: wait, reset the password, or try another connection.
* Add free Cloudflare Turnstile keys in Settings and anyone stopped by a login limit can prove they're human and carry on at once.
* The checkout lock ends by itself after an hour, and it never locks anyone out while your site is behind a proxy Ropeline doesn't know, because then all your shoppers would look like one address.
* If someone contacts you, type their email or address into the Unlock box on the Ropeline screen, or click Unlock or "Always let in" next to them in Activity.

= How do I stop card testing on WooCommerce? =

Install Ropeline and leave "Lock an address out of checkout after 5 failed payments in an hour" ticked in its Settings (it's on by default). The lock starts once an administrator has opened wp-admin, because that visit shows Ropeline whether it can tell your shoppers apart. So if Ropeline was installed from the command line or a tool that manages many sites, or updated by itself, open wp-admin once. If your store is under attack right now, also click "Start blocking now" on the Overview, turn on your payment provider's own fraud rules, and don't ship orders that look odd. The [step-by-step guide](https://getropeline.com/card-testing) has the rest. If the bots change address for every card, look at Ropeline Pro's attack mode.

= Which payment methods does the checkout lock work with? =

Any that marks an order as Failed in WooCommerce when a card is declined, because that's what Ropeline counts. It doesn't touch the payment itself, never reads card details, and needs no API keys.

= I locked myself out. =

Use "reset your password" on the login page: it lets you in right away. If you can't, add `define( 'ROPELINE_OFF', true );` to wp-config.php, or rename the wp-content/plugins/ropeline folder. Either one stops all blocking at once and keeps your settings and history. Remove it once you're back in. Have a server command line? `wp ropeline unlock YOUR.IP.ADDRESS` lets that address in again.

= Do I need WooCommerce? =

No. Ropeline works on any WordPress site. On WooCommerce stores it also protects the My Account login, and the checkout lock, the card-testing look-back and the alerts switch on.

= My site is behind Cloudflare, a load balancer or another proxy. =

Cloudflare is recognised automatically: Ropeline checks that the connection really comes from one of Cloudflare's published addresses before it believes Cloudflare's visitor-address header, so nobody can fake it.

If your host puts its own load balancer in front of WordPress, Ropeline notices and shows a "Trust this proxy" button on its Overview. You can also list proxies under Settings > Trusted proxies. Settings shows the address Ropeline sees for you, so you can check it is right.

Headers like X-Forwarded-For are never believed from anywhere else, because anyone can type them.

= Does Ropeline send passwords anywhere? =

No. Passwords are checked by WordPress on your own server, as always. Ropeline only counts the failed tries.

= I use the WordPress mobile app or Jetpack. =

They keep working. Ropeline leaves XML-RPC on and counts failed XML-RPC logins toward lockouts, like any other login.

= Can I change the limits? =

The login limit is in Settings, with a switch for the checkout lock. Developers can also use the `ropeline_checkout_limits`, `ropeline_login_lockout_steps`, `ropeline_trust_cloudflare` and `ropeline_client_ip` filters.

= Where do I get help? =

Post in the [support forum](https://wordpress.org/support/plugin/ropeline/) (the Support tab on this plugin's WordPress.org page), or write to hello@getropeline.com. Tell us your WordPress and WooCommerce versions and what you saw. The forum is public, so leave out passwords, keys and customers' details.

= Is there a paid version? =

Yes: Ropeline Pro, a separate add-on from getropeline.com, free for a week with no card. It adds leaked-password checks, hidden usernames, stronger checkout protection, signup, spam and AI-shopper protection, skimmer alerts, weekly reports and the Ropeline Network. When the free week or a plan ends, Pro switches its features off and this plugin keeps guarding your login and your checkout as before.

= Is Ropeline a limit login attempts plugin? =

That's part of it. Like other limit login attempts plugins, it locks out an address after too many wrong passwords. It also stops botnets that spread their guesses over thousands of addresses (an account under attack only opens on devices that logged in before), covers XML-RPC and WooCommerce's My Account login, starts in a 7-day learning mode, and gives every real person stopped by a limit a way back in. There's no account to make, and the plugin itself makes no calls to Ropeline.

= Does it work with Wordfence, Solid Security or other security plugins? =

Yes. Ropeline only counts failed logins and adds its own limits, so it can run next to a firewall or malware scanner. If another plugin already limits logins, the stricter limit applies first; you can switch off one of them.

= Will it slow my site down? =

No. Ropeline only does work when someone logs in, resets a password, fails a login or pays for an order. It makes no calls to outside services (unless you add Turnstile keys) and adds no scripts to your pages.

= Will my antivirus or security plugin flag it? =

It shouldn't. Ropeline is plain, readable PHP: no encoded or hidden code, nothing that runs programs, and no files besides PHP, CSS and text. Every release is checked for the patterns malware scanners look for before it goes out.

== External services ==

Ropeline works with two outside services, and uses neither unless you choose to. getropeline.com only opens in your browser when you click a link or button to it. Cloudflare Turnstile is off until you add your own keys. The plugin itself makes no calls to Ropeline, and none to anyone else until you add Turnstile keys.

**1. getropeline.com** (Ropeline's own website). Nothing is sent in the background: its links and buttons open it in your browser, so it gets what any website you open gets, such as your IP address and which site the link was on. Besides that:

* The "Try Pro" links open a page where you can start a free week of Ropeline Pro. They send the plan that fits your site (Site, or a store plan for your store's paid orders in the last 30 days; the number of orders isn't sent) and the address of this site's Ropeline settings, so the page can send your new key back here. They don't say which link you clicked. To start the free week, the page asks for your email address. A key sent back is kept only if you click "Save my key", for Ropeline Pro to use when you install it.
* "Download Ropeline Pro", which shows once you've saved a key, sends that key, so the site can check that it's live.
* The guides ("What to do now", "How to install it") get nothing more.

[Terms](https://getropeline.com/terms), [Privacy](https://getropeline.com/privacy).

**2. Cloudflare Turnstile** (challenges.cloudflare.com), for the optional "prove you're human" check. It's used only once you add Turnstile keys in Settings, and only when a visitor stopped by a limit opens the "prove you're human" page.

* That page loads Cloudflare's Turnstile script in the visitor's browser. Cloudflare gets your Turnstile site key, and what it uses to tell people from bots, such as the visitor's IP address and browser details.
* When the visitor sends the page, your site sends Cloudflare the one-time token from the check and your Turnstile secret key, to confirm it.

[Terms](https://www.cloudflare.com/website-terms/), [Turnstile privacy addendum](https://www.cloudflare.com/turnstile-privacy-policy/).

== Privacy ==

Ropeline keeps a log of what it stopped and watched, with the visitor's IP address and, for failed logins, the username tried. The log is deleted after 30 days. Lockout counters expire within a day. On WooCommerce stores it also notes on each order the IP address it was placed from, as WooCommerce itself does, so it can count failed payments; that note goes when WooCommerce removes the customer's personal data from the order. When someone logs in, Ropeline sets a cookie (ropeline_device_ followed by the user's ID) that marks the browser as one they use, so it still works if their account is ever under attack; it holds a timestamp and a signature, nothing else, and lasts a year. Someone who passes the optional "prove you're human" check gets a ropeline_human cookie with a timestamp and a signature that lasts an hour. The plugin itself makes no calls to Ropeline, and none of this is sent there.

== Changelog ==

= 0.4.0 =
* Locks card testers out of your WooCommerce checkout: after 5 failed payments from one address in an hour, that address can't pay again for an hour. A real customer who gets stopped can be let back in with one click.

= 0.3.12 =
* The Overview mentions Ropeline Pro in one place at a time, and a busy week may offer a free week there, with Not now and Don't show again. The readme names both outside services.

= 0.3.11 =
* When card testing hits your store, the alert email now offers a free 20-minute setup call with the person who builds Ropeline, while those calls last.

= 0.3.10 =
* Locked out with a server command line? wp ropeline unlock lets that IP address or email in again.

= 0.3.9 =
* Was your store card-tested? Ropeline now reads your last 90 days of WooCommerce orders and lists every burst of failed, cancelled or unpaid orders: when, how many, and from how many addresses.

= 0.3.8 =
* A new name and description that lead with WooCommerce card-testing alerts. How the plugin works hasn't changed.

= 0.3.7 =
* The Try Pro links now open a free week of Ropeline Pro with no card, and learning mode tells Pro what it would have stopped

= 0.3.6 =
* Counts the fake accounts bots made on your site, and emails you when WooCommerce payments start failing in a burst (card testing).

= 0.3.5 =
* Try Pro opens the right plan's checkout, and your key comes back to your site.

= 0.3.4 =
* Listed on WordPress.org as Ropeline – Limit Login Attempts & Brute Force Protection, with clearer answers about XML-RPC, Wordfence and speed; after two weeks of blocking, the Overview asks once for a review (Maybe later / Don't ask again).

= 0.3.3 =
* Smaller and simpler: login lockouts and botnet protection. Leaked-password checks and hidden usernames are now part of Ropeline Pro.

= 0.3.2 =
* Works on WordPress multisite networks, keeps an exact count when bots send many requests at the same moment, and shows its notices only on the Dashboard, Plugins, your profile and Ropeline's own pages.

= 0.3.1 =
* New: a "Start blocking now" button ends learning mode in one click.
* New: on WooCommerce stores, Ropeline warns you when a burst of failed payments looks like card testing, and links to what to do.
* Add-ons can tell Ropeline they guard checkout with the `ropeline_guards_checkout` filter.

= 0.3.0 =
* Ropeline is now a free plugin for the basics: login protection, leaked-password checks, hidden usernames and the "prove you're human" check. Checkout, signup, spam and AI-shopper protection, the skimmer watch, weekly reports and the Ropeline Network moved to the Ropeline Pro add-on.
* Nothing in the plugin looks like what malware scanners hunt for: no base64 functions, no encoded or hidden code.
* Add-ons can plug in through hooks: `ropeline_loaded`, `ropeline_known_bad`, `ropeline_doors`, `ropeline_setting_defaults`, `ropeline_setting_switches`, `ropeline_settings_sanitize`, `ropeline_settings_rows`, `ropeline_settings_after_form`, `ropeline_overview_top`, `ropeline_meter`, `ropeline_overview_notes`, `ropeline_notice`, `ropeline_under_attack` and `ropeline_privacy_paragraphs`.

= 0.2.0 =
* Login lockouts with escalating lengths, covering wp-login.php, WooCommerce, XML-RPC and application passwords.
* Botnet protection: an account under a distributed attack only opens on devices that logged in before.
* Password reset requests no longer reveal which accounts exist, and are limited per address and per account.
* IPv6 addresses are counted by /64 block, so bots cannot dodge limits by switching addresses inside their block.
* Works behind Cloudflare (detected automatically) and behind load balancers (one click to trust).
* Suggested wording for your privacy policy, under Settings > Privacy.
* A Dashboard widget with the week's numbers, an admin bar alert during a card-testing attack, and checks in Tools > Site Health.
* Leaked password check (Have I Been Pwned, k-anonymity).
* Signup protection: honeypot, timing check, throwaway email list, per-address limit.
* Checkout protection against card testing, with attack mode and an email alert.
* Comment, review and contact form protection (Contact Form 7 and WPForms).
* Verified AI shoppers (Web Bot Auth / RFC 9421).
* Username hiding and an option to turn off XML-RPC logins.
* Weekly email report and a card-fee savings estimate.
* Ropeline Network (opt-in): stores share the addresses of bots they stopped.
* Card skimmer watch: an inventory of checkout page scripts, with an email when a new one appears.
* Optional "prove you're human" check (Cloudflare Turnstile): people stopped by a limit get their own allowance for an hour. It never lifts the pause after declined cards.
* Ways in for real people: a customer's usual browser gets through a lockout with the right password, lockout messages link to password reset, and a WooCommerce password reset counts as well.
* An Unlock box for the store owner: type an email or address to clear its lockouts and counters.
* An emergency switch: `ROPELINE_OFF` in wp-config.php stops all blocking.
* Checkout pauses after 5 declined cards (was 3), with clearer messages for each kind of checkout block. Customers who create an account while ordering are not held to the sign-up limit.
* Attack mode can be switched off for headless stores.
* Forms that never show Ropeline's hidden field (some custom and AJAX forms) are no longer treated as bot submissions.
* Detects an untrusted proxy or CDN in front of the site and offers to trust it, so one lockout can't lock out every visitor.
* Compatible with WooCommerce's order tables (HPOS) and the checkout block. Tested from WordPress 6.5 and PHP 7.4 up to WordPress 7.1, PHP 8.4 and WooCommerce 11.1.

= 0.1.0 =
* First version: activity log, failed login watching, learning mode, settings.

== Upgrade Notice ==

= 0.4.0 =
New: the checkout lock stops an address after 5 failed payments in an hour. It's on by default. Open wp-admin once after updating so it can start.

= 0.3.3 =
Leaked-password checks and hidden usernames moved to Ropeline Pro.

