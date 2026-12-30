# Fast Site Search

Fast, typo-tolerant search with its own index, tunable engines, partial matches and synonyms.

`readme.txt` is the wordpress.org listing. This file is for GitHub only.

## Develop

```bash
composer install   # coding standards and tests
composer lint      # WordPress standards, and compatibility with PHP 8.3 and up
composer fix       # fix what can be fixed automatically
composer test      # unit tests, without WordPress
node --test tests/scripts/*.test.js   # the ranking in the browser; needs only Node.js
bin/build          # dist/fast-site-search.zip, holding exactly what wordpress.org gets
```

`bin/build` copies an explicit allowlist (`fast-site-search.php`, `uninstall.php`, `readme.txt`, `LICENSE`, `src/`,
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

CI runs them on MySQL 5.7 and 8.0 and MariaDB 10.11, on WordPress 6.5 and the latest, and on a network.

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
| `fast_site_search_post_types` | Which post types are indexed (overrides the settings page) | the next index, started on the hourly check or a manual rebuild |
| `fast_site_search_taxonomies` | Which taxonomies are indexed | the same |
| `fast_site_search_meta_keys` | Which custom fields are indexed (overrides the settings page) | the same |
| `fast_site_search_stemmer` | How the forms of a word are recognized | the same |
| `fast_site_search_post_ids` | Which posts are indexed | when a post is read next |
| `fast_site_search_batch_fields` | The fields of many posts at once, for a plugin that loads its own data | when a post is read next |
| `fast_site_search_fields` | The fields of one post | when a post is read next |
| `fast_site_search_weights` | What each field is worth | at once |
| `fast_site_search_synonyms` | What else to look for when a word is typed (one-directional) | at once |
| `fast_site_search_answers` | Whether the index or WordPress answers a search | at once |

`do_action( 'fast_site_search_reindex', $post_ids )` has posts read again, for data that WordPress doesn't know of.

There is no search function of its own, because WordPress has one. This gives the IDs of all posts, the best first:

```php
$ids = ( new WP_Query( array( 's' => 'oak cabinet', 'fields' => 'ids', 'posts_per_page' => -1 ) ) )->posts;
```

## Release

1. Set the new version in `fast-site-search.php` (the header and `VERSION`) and in the `Stable tag` of `readme.txt`, and add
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
