# Ike's Fast Site Search

Fast site search that handles typos and puts the best matches first. No bloat, no yearly bill, and nothing leaves your site. You're welcome.

`readme.txt` is the wordpress.org listing. This file is for GitHub only.

## Develop

```bash
composer install   # coding standards and tests
composer lint      # WordPress standards, and compatibility with PHP 8.3 and up
composer fix       # fix what can be fixed automatically
composer test      # unit tests, without WordPress
node --test tests/scripts/*.test.js   # the ranking in the browser; needs only Node.js
bin/build          # dist/ikes-fast-site-search.zip, holding exactly what wordpress.org gets
```

`bin/build` copies an explicit allowlist (`ikes-fast-site-search.php`, `uninstall.php`, `readme.txt`, `LICENSE`, `src/`,
`assets/`) into the release archive so stray local files never ship.

The settings page ranks results in the browser too, and both rankings have to agree. After a change to the formula in
`Relevance.php`, run `WRITE_RANKINGS=1 composer test` to write what it says to `tests/scripts/rankings.json`, then change
`assets/settings/ranking.js` until its tests pass.

### Tests in a real WordPress

They need WP-CLI and an empty database with "test" in its name, because they empty it:

```bash
export DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root DB_NAME=wp_test
bin/test-site ../test-site          # makes the site; add a version for an older WordPress, or NETWORK=1 for a network
WP_TESTS_PATH=../test-site composer test:wordpress
```

CI runs them on MySQL 5.7 and 8.0 and MariaDB 10.11, on WordPress 6.5 and the latest, and on a network. The tests for WPGraphQL
and TablePress are skipped without these plugins. `wp plugin install wp-graphql tablepress --activate --path=../test-site` adds
them.

`wp eval-file tests/plugins/members-only.php` protects posts with the membership plugins that a throwaway site has, and looks at
the page and the search as a visitor. The site has to be open at its own address.

### Benchmark

`bin/benchmark ../test-site nfcorpus` fills such a site with documents that people have judged searches for, and measures how
good and how fast the results are, next to WordPress's own. A change to the ranking has to make them better. See
[the measurements](docs/DESIGN.md#measurements).

## Architecture

The code is domain-driven. Each bounded context has its own directory in `src/`:

```text
src/
  Plugin.php             builds every context's module and boots it
  <Context>/
    <Context>Module.php  connects the context's classes
    Domain/              rules and the interfaces they need; pure PHP
    Application/         use cases, one invokable class each; pure PHP
    Infrastructure/      implementations of those interfaces: tables, WordPress data
    WordPress/           hooks, screens, routes and commands that call the use cases
```

A context uses another one only through `Application/Contracts/` there, and only from its `Infrastructure` or `WordPress`.
`Language/Domain` is open to all, and `Shared` to the outer layers.

`tests/ArchitectureTest.php` fails when Domain or Application uses WordPress or an outer layer, and when a context
reaches into another. [docs/DESIGN.md](docs/DESIGN.md) has the context map, and explains the index, the search and the
settings page.

`assets/` has that page's style and scripts. The browser gets them as they are written, so there is nothing to build.

## Hooks

Other plugins may rely on these and on nothing else. Each is documented where it is applied.

| Filter | What it changes | From when |
|---|---|---|
| `ikes_fast_site_search_post_types` | Which post types are indexed (overrides the settings page) | the next index, started on the hourly check or a manual rebuild |
| `ikes_fast_site_search_taxonomies` | Which taxonomies are indexed | the same |
| `ikes_fast_site_search_meta_keys` | Which custom fields are indexed (overrides the settings page) | the same |
| `ikes_fast_site_search_stemmer` | How the forms of a word are recognized | the same |
| `ikes_fast_site_search_added_fields` | The fields that a plugin adds with the next two: their names on the settings page, their usual weights and their versions | a new index, soon after a plugin is turned on or off, else on the hourly check |
| `ikes_fast_site_search_prints` | Whether the index has what a block or a shortcode shows, by its name | the same |
| `ikes_fast_site_search_post_ids` | Which posts are indexed | when a post is read next |
| `ikes_fast_site_search_batch_fields` | The fields of many posts at once, for a plugin that loads its own data | when a post is read next |
| `ikes_fast_site_search_fields` | The fields of one post | when a post is read next |
| `ikes_fast_site_search_members_only` | Which posts only members may read. Of these the index has only the title, the terms and the author | within an hour, or soon after the action below |
| `ikes_fast_site_search_weights` | What each field is worth | at once |
| `ikes_fast_site_search_synonyms` | What else to look for when a word is typed (one-directional) | at once |
| `ikes_fast_site_search_answers` | Whether the index or WordPress answers a search | at once |
| `ikes_fast_site_search_cache_query` | Whether the results of a search are kept in the object cache | at once |

`do_action( 'ikes_fast_site_search_reindex', $post_ids )` has posts read again, for data that WordPress doesn't know of, such as what
a shortcode takes from a table of its own.

Once an hour the action `ikes_fast_site_search_check` runs, and the index is compared with the site. A plugin that hides posts can use
it to look for what nobody told it of.

The index gives its answer in WordPress's filter `posts_clauses_request`, with the priority `PHP_INT_MAX`. It is added as soon as
this plugin is loaded. So a filter with the same priority that is added on `plugins_loaded` sees what became of the search.

The index has what blocks and shortcodes show to somebody who isn't logged in, unless a word in the name tells of something
other than the post's own content, such as "posts" or "login". This is how a site decides otherwise. A block has a slash in its
name:

```php
add_filter( 'ikes_fast_site_search_prints', fn ( $prints, $name ) => match ( $name ) {
	'our_events'  => true,
	'acme/ticker' => false,
	default       => $prints,
}, 10, 2 );
```

A plugin that adds a field announces it as well. Then the owner can set what it is worth, and it is in the index soon after the
plugin is turned on:

```php
add_filter( 'ikes_fast_site_search_added_fields', fn ( $fields ) => $fields + array(
	'barcodes' => array( 'label' => fn () => __( 'Barcodes', 'my-plugin' ), 'weight' => 5 ),
) );
add_filter( 'ikes_fast_site_search_batch_fields', function ( $fields, $post_ids ) {
	foreach ( my_barcodes_of( $post_ids ) as $post_id => $barcode ) {
		$fields[ $post_id ]['barcodes'] = $barcode;
	}
	return $fields;
}, 10, 2 );
```

A plugin that keeps posts for its members says which they are. It is asked about some posts at a time, while nobody is logged in
and no page is shown. [`Membership/`](src/Indexing/Infrastructure/Membership) has the plugins that need not do this. MemberPress,
WooCommerce Memberships, s2Member and Memberful are not among them.

```php
add_filter( 'ikes_fast_site_search_members_only', fn ( $members_only, $post_ids ) => array(
	...$members_only,
	...my_posts_for_members( $post_ids ),
), 10, 2 );
```

There is no search function of its own, because WordPress has one. This gives the IDs of all posts, the best first:

```php
$ids = ( new WP_Query( array( 's' => 'oak cabinet', 'fields' => 'ids', 'posts_per_page' => -1 ) ) )->posts;
```

`get_posts()` needs `'suppress_filters' => false` for that. Without it WordPress searches on its own, also in the texts that only
members may read.

## Release

1. Set the new version in `ikes-fast-site-search.php` (the header and `VERSION`) and in the `Stable tag` of `readme.txt`, and add
   the version to the changelog there.
2. Commit, then tag the commit with the bare version and push both:

   ```bash
   git tag 1.0.0 && git push origin main 1.0.0
   ```

The release workflow builds the zip, runs Plugin Check, and attaches the zip to a GitHub release. Once the
`WPORG_APPROVED` variable is `true`, it also commits the release to the wordpress.org SVN repository.

## Publish on wordpress.org

1. Submit the zip from a release at <https://wordpress.org/plugins/developers/add/>. The account needs two-factor
   authentication, and the plugin directory reviews one new plugin per author at a time.
2. After approval, create an SVN password in the wordpress.org account settings and store the credentials here:

   ```bash
   gh secret set SVN_USERNAME
   gh secret set SVN_PASSWORD
   gh variable set WPORG_APPROVED --body true
   ```

3. Run the release workflow again for the approved tag, or push the next one.

Put the listing's images in `.wordpress-org/`: `icon-256x256.png`, `banner-1544x500.png`, `screenshot-1.png`. They go
to the SVN `assets` directory with the next release, not into the plugin.
