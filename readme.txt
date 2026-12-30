=== Fast Site Search ===
Contributors: isaacborup
Tags: search, relevance, fuzzy search, synonyms, woocommerce search
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fast search with its own index. Puts the best posts first, forgives typos, and finds categories, tags, authors and SKUs.

== Description ==

WordPress looks through every post for the exact letters that a visitor typed. Posts with them in the title come first, then the newest. This plugin makes an index of your site, like the one at the back of a book, and answers searches from it.

* **The best posts come first.** Each word counts for more in a title than in a text, and for more when few posts have it.
* **Typos are forgiven.** "remingtno" finds "remington", if your site has that word.
* **Other forms of a word are found**, in English: "hunting" also finds "hunt".
* **The last word may be unfinished**, so "remi" finds "remington".
* **More is searched:** categories, tags and other public taxonomies, excerpts, authors' names and product codes (SKUs), besides titles and texts.
* **It stays fast on large sites.** With 171,332 posts on a desktop computer, a search for a usual word took about 3 milliseconds and one for a whole question about 44. WordPress itself took more than a second.

It works as soon as it is active. Your theme's search form, results page and filters go on working, because the plugin answers WordPress's own searches. If something is ever wrong with the index, WordPress answers instead.

Everything stays in your own database. The plugin sends nothing anywhere, and adds no scripts or styles to your pages.

= Set it your way =

Under Settings > Fast Site Search you choose:

* how much a word counts in the title, the text, each category or tag, the author and so on, or that a place isn't searched at all;
* synonyms, so that whoever types "sofa" finds "couch" too;
* which kinds of content visitors can find;
* which custom fields are searched as well. Each one is listed with what is in it, so you don't have to know its name in the database.

Next to that you try a search on your own site. It shows the results that visitors would get, why each one is found, and how far it moves up or down. They move along while you drag a slider. Nothing changes for visitors until you save, and until then you can undo each change.

= What stays with WordPress =

Searches in the admin, for media, for a "quoted phrase" and with an -excluded word are still answered by WordPress.

Private posts, drafts and posts with a password are not in the index, so nobody finds them with a search on the site.

= For developers =

These filters change what is indexed. A new index is made after a change, while the old one goes on answering:

* `fast_site_search_post_types`, `fast_site_search_taxonomies` and `fast_site_search_meta_keys`: which are indexed. They have the last word over the settings page.
* `fast_site_search_stemmer`: how the forms of a word are recognized, for languages other than English.

These change what is indexed of a post, from the next time that it is read:

* `fast_site_search_post_ids`: which posts are indexed.
* `fast_site_search_fields` and `fast_site_search_batch_fields`: the text of one post or of many, with fields of your own.

These work at once:

* `fast_site_search_weights`: what each field is worth.
* `fast_site_search_synonyms`: what else to look for when a word is typed.
* `fast_site_search_answers`: whether the index answers a search or WordPress does.

`do_action( 'fast_site_search_reindex', $post_ids )` has posts read again.

This makes titles count for more than the settings page says, and finds "trousers" when "pants" is typed (filters are one-directional, so add both directions if you want both):

`add_filter( 'fast_site_search_weights', fn ( $weights ) => array( 'title' => 8 ) + $weights );
add_filter( 'fast_site_search_synonyms', function ( $synonyms ) {
	$synonyms['pants'][] = 'trousers';
	return $synonyms;
} );`

With WP-CLI:

* `wp fast-site-search rebuild` makes a new index.
* `wp fast-site-search status` shows how the index is doing, and which posts could not be indexed.

== Installation ==

1. Install the plugin from the Plugins screen and activate it.
2. The index is made in the background. That takes seconds on a small site and a few minutes on a very large one. Until it is ready, WordPress answers searches as before.
3. Settings > Fast Site Search shows how far it is. There you can also try searches, and change what counts.

The background work runs with WP-Cron, which needs visitors. On a site without any, or with WP-Cron turned off, keep the settings page open until the index is ready, run `wp fast-site-search rebuild`, or let your server run WP-Cron.

It needs PHP 8.3 or newer with the mbstring extension. It is tested with MySQL 5.7 and 8.0 and with MariaDB 10.11.

== Frequently Asked Questions ==

= How large is the index? =

It depends on your texts. 171,332 scientific abstracts take about 420 MB. It is kept in tables of its own, whose names begin with your site's prefix and `fast_site_search_`. While a new index is made there are two for a moment.

= What happens when I turn it off or delete it? =

When you turn it off, WordPress answers searches again. When you turn it on again, a new index is made, because posts may have changed meanwhile. When you delete the plugin, its tables and options are deleted too.

= Which languages does it work with? =

All. Accents may be left out. Words are only reduced to their stems in English, unless you add a stemmer. In languages without spaces between words, such as Japanese and Chinese, characters are looked for.

= Does it work with a network of sites? =

Yes. Each site has its own index.

= Does it search custom fields? =

Only `_sku` unless you add others under Settings > Fast Site Search, because custom fields often hold things that visitors must not see. A theme or plugin can add them too:

`add_filter( 'fast_site_search_meta_keys', fn ( $keys ) => array( ...$keys, 'isbn' ) );`

= A post is not found. Why? =

Settings > Fast Site Search shows whether the index is ready and which posts it could not read, and so does `wp fast-site-search status`. If you try a search there, you also see where its words are found. A post of a type that is left out of searches, a private post and one with a password are never in it.

== Screenshots ==

1. The settings page. The results on the right show at once what a change does to your own site.
2. Adding a custom field. The list shows what is in each one, and which are worth searching.
3. The same page on a phone.

== Changelog ==

= 0.1.0 =
* First version.
