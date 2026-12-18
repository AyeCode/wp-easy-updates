=== WP Easy Updates ===
Contributors: stiofansisland, paoltaia, ayecode
Donate link: https://ayecode.io/
Tags: EDD, github, updates, external updates, development
Requires at least: 6.0
Tested up to: 7.2
Stable tag: 2.0.3
Requires PHP: 7.2
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Update plugins provided by EDD software licencing or via github with ease.

== Description ==

This plugin will let people update any plugins or themes that are provided through Easy Digital Downloads (EDD) or via github so long as the developer has added 1-2 lines to their plugin/theme.

If you are running a multisite network then this plugin should be network activated.

= For Developers =

To make your plugin compatible all you have to do is add 1-2 lines to your plugins main PHP file DocBlock or your theme style.css.

EDD Software Licencing:
To make your plugin/theme compatible with EDD Software Licencing just add the URL of your website and the product id such as
`Update URL: https://wpgeodirectory/`
and
`Update ID: 54321`
The Update ID is the post ID of the product on your site.

GitHub:
To make your plugin/theme compatible with GitHub you just have to add URL of the repo to your plugins main PHP file DocBlock.
`Update URL: https://github.com/AyeCode/test-product/`
The system will check for Releases and check the release tag as the version number to compare to.

At the moment this plugin will run a check for each plugin/theme update, when EDD SL v3.6 is release we will be able to send the request as and array so if you have 20 plugins from the same vendor, your site will only send one request instead of 20.

== Installation ==

= Minimum Requirements =

* WordPress 6.0 or greater
* PHP version 7.2 or greater

= Automatic installation =

Automatic installation is the easiest option. To do an automatic install log in to your WordPress dashboard, navigate to the Plugins menu and click Add New.

In the search field type Easy External Updates and click Search Plugins. Once you've found the plugin you install it by simply clicking Install Now.

= Manual installation =

The manual installation method involves downloading the plugin and uploading it to your webserver via your favourite FTP application. The WordPress codex will tell you more [here](http://codex.wordpress.org/Managing_Plugins#Manual_Plugin_Installation).

= Updating =

Automatic updates should seamlessly work. We always suggest you backup up your website before performing any automated update to avoid unforeseen problems.

== Frequently Asked Questions ==

= Will EDD users be able to enter and activate their licence key? =

Yes, checkout the Screenshots section.

= Will users be able to see update details? =

Yes, this will work as normal, for github the info will be limited to the release description.

== Screenshots ==


== Changelog ==

= 2.0.3 - 2026-12-18 =
* The AyeCode extensions screens (settings framework 3.0.7-beta and later) hand add-on installs to WP Easy Updates, which installs from api.ayecode.io (the v3 build on a v3 site, the licence checked) and activates; with no licence for the site the screen shows its purchase guidance - ADDED
* On the v3 channel the API's list of the AyeCode plugins WordPress.org hosts (the cores and the free add-ons such as Events, Stripe, Wallet and Quotes) decides what is installed from api.ayecode.io instead of WordPress.org, so a new free add-on needs no plugin release - ADDED
* On the v3 channel the BlockStrap theme updates from api.ayecode.io instead of WordPress.org, recognised by its folder like the free cores - ADDED
* On the v3 channel a free core or the BlockStrap theme that is not installed yet is installed from api.ayecode.io (the kit setup, the extensions screens, Plugins > Add New), never the version 2 copy from WordPress.org; with no v3 version yet, or no answer from the API, the install is refused with a message - ADDED

= 2.0.2 - 2026-12-17 =
* The account address in an update error is a link that opens in a new tab - CHANGED
* AyeCode v3 beta channel: a site that has been allowed the beta can check itself for v3 from the AyeCode Connect settings screen (Connect 2 and Connect 3) and move to v3 from the upgrade screen. It is one way - ADDED
* On the v3 channel the free cores (GeoDirectory, UsersWP, GetPaid, BlockStrap) update from api.ayecode.io instead of WordPress.org, and a plugin with no v3 version yet is held: no update is offered for it until its v3 version is released - ADDED
* The first update of a plugin to v3 is never installed by background auto-updates; later v3 updates follow the site's own setting - ADDED
* Upgrade to version 3 screen (admin page ayecode-v3-upgrade, in the network admin on multisite): shows what will update to v3, what must be deactivated first and the PHP and WordPress requirements, asks for a backup tick, then switches the site and updates the cores first and the add-ons after, one plugin per request, with a progress list, a report and a retry for any that failed. Plugins that were active stay active - ADDED
* On a site that is not on the v3 channel, with or without AyeCode Connect, an update of GeoDirectory, UsersWP, GetPaid or BlockStrap from version 2 to version 3 is never installed by background auto-updates. The update is still offered, with a warning on the Plugins screen that it changes data and needs a backup, and a link to the upgrade screen on a connected site. Updates inside version 2 are not touched - ADDED
* On a site that is not on the v3 channel, the four cores are also asked about at api.ayecode.io, so version 2 fixes can still arrive after WordPress.org has moved to version 3. The API's version is only used when it is a 2.x version newer than the installed one and than WordPress.org's 2.x offer; it is also used in place of a 3.x offer, which comes back once the fix is installed. An empty answer changes nothing. Off by default until the API holds those builds (filter wp_easy_updates_api_core_fixes) - ADDED
* Updates on sites that stay on the stable channel are unchanged until version 3 of a core reaches WordPress.org - INFO

= 2.0.1 - 2026-11-05 =
* A failed AyeCode update now says why (licence not activated on this site, expired, disabled) instead of always asking for a licence key - FIXED
* An update offered without a download link asks the licence server again when the update starts, so a key activated since the last check works straight away - FIXED
* The licence message also shows on single and automatic updates, not only bulk updates - FIXED

= 2.0.0 - 2026-10-13 =
* AyeCode products (GeoDirectory, UsersWP, GetPaid) now check for updates, activate and deactivate licences through api.ayecode.io in one batched request - CHANGED
* Sites connected with AyeCode Connect use its site token instead of sending licence keys on every update check - SECURITY
* Data from update servers is never unserialized into PHP objects - SECURITY
* A link can no longer make the site contact an arbitrary update server or activate a key; only AyeCode's stores are accepted from a request - SECURITY
* wordpress.org update offers are ignored for plugins and themes this plugin manages, so a matching wordpress.org slug cannot push an update - SECURITY
* Licence actions need the update_plugins capability (network admins on multisite) - SECURITY
* Requests to api.ayecode.io always verify SSL; membership keys only activate on AyeCode domains - SECURITY
* Install buttons on extension screens escape their values for JavaScript; malformed update data no longer causes PHP errors - FIXED
* Installing an add-on from an extensions screen (GeoDirectory, UsersWP, GetPaid) now fetches the package from api.ayecode.io, same as updates - FIXED
* Downloads from api.ayecode.io get a fresh short-lived link at the moment of download (updates, bulk and automatic updates, installs), so an update offer cached by WordPress for hours still downloads - ADDED
* Falls back to the legacy per-domain requests if api.ayecode.io is unavailable - ADDED
* wpgetpaid.com recognised as an AyeCode update domain alongside wpinvoicing.com - FIXED
* Third-party EDD and GitHub updates are unchanged - INFO

= 1.2.0 - 2026-10-08 =
* Enhanced data sanitization and output escaping - CHANGED/SECURITY
* GitHub API rate limit errors when checking for updates, release info is now cached - FIXED

= 1.1.23 - 2026-07-27 =
* Fix PHP 8.5 compatibility notices - COMPATIBILITY

= 1.1.22 - 2026-07-15 =
* Fix PHP 8 compatibility warnings and deprecation notices - COMPATIBILITY

= 1.1.21 - 2024-06-20 =
* WordPress v6.5 compatibility check - CHANGED

= 1.1.21 =
* GetPaid sometimes not sending updates as array - FIXED

= 1.1.20 =
* Fix PHP error during plugin installation from Extensions section - FIXED

= 1.1.19 =
* Change in WP core can cause plugin and theme updates to fail - FIXED

= 1.1.18 =
* Plugins transient missing plugin argument on network install plugins screen - FIXED

= 1.1.17 =
* WordPress v5.5 compatibility changes - CHANGED

= 1.1.16 =
* Sections unset from api return as some content can cause the update check to run again - FIXED

= 1.1.15 =
* Licence keys on network may not update correctly if expired licence is currently installed - FIXED

= 1.1.14 =
* Expired Membership keys cant be deactivated - FIXED

= 1.1.13 =
* Lifetime membership keys not activating - FIXED

= 1.1.12 =
* Licence lightbox changed to standard WordPress TickBox - CHANGED
* In some cases the custom url param is ignored which breaks the `more info` functionality - FIXED

= 1.1.11 =
* Windows servers can throw errors because of EDD filename lengths - FIXED

= 1.1.10 =
* GeoDirectory v2+ addons not showing updates on WP Network (multisite) - FIXED

= 1.1.9 =
Added function for installing plugins and themes from a licence key - ADDED
Added functions for using membership key to not require sub keys - ADDED

= 1.1.7 =
If download fails we now provide a link to the package url which may contain the reason why it failed - ADDED

= 1.1.6 =
Added support for EDD software licencing beta releases via filter - ADDED

= 1.1.5 =
UsersWP addons sending individual checks instead of one array - FIXED
Themes that don't require a licence still show a licence input - FIXED

= 1.1.4 =
GitHub updates can sometimes change the plugin folder name - FIXED

= 1.1.3 =
Banner warning not defined if updating from github - FIXED
Echo error when activation fails to provide more reason - CHANGED
Check added to $_transient_data to make sure it is an object - CHANGED
Changelog from github has no line breaks - FIXED

= 1.1.2 =
If deactivating licence fails the licence is not removed - FIXED
Added ability to show Upgrade Notice messages - ADDED

= 1.1.1 =
Sometimes on update/install theme info is not defined and causes it to freeze - FIXED

= 1.1.0
Theme update support added for both github and EDD - ADDED
Updates from github can change the folder name of plugins - FIXED
Theme licences can be added via Themes > Theme Details page - ADDED

= 1.0.4 =

Initial release
== Upgrade Notice ==

= 2.0.0 =
Major update. Updates and licences for GeoDirectory, UsersWP and GetPaid now go through api.ayecode.io. Your licence keys and other update sources keep working as before.
