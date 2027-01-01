# Hooks

Other plugins may rely on these and on nothing else. Each is documented where it is applied.

| Filter | What it changes | From when |
|---|---|---|
| `ikes_fast_site_search_post_types` | Which post types are indexed (overrides the settings page) | the next index, started on the hourly check or a manual rebuild |
| `ikes_fast_site_search_taxonomies` | Which taxonomies are indexed | the same |
| `ikes_fast_site_search_meta_keys` | Which custom fields are indexed (overrides the settings page) | the same |
| `ikes_fast_site_search_stemmer` | How the forms of a word are recognized | the same |
| `ikes_fast_site_search_added_fields` | The fields that a plugin adds with the next two: their names on the settings page, their usual weights and their versions | a new index, soon after a plugin is turned on or off, else on the hourly check |
| `ikes_fast_site_search_prints` | Whether the index has what a block or a shortcode shows, by its name | the same |
| `ikes_fast_site_search_post_ids` | Which posts are indexed. Visitors don't find the others, not even by a phrase, which WordPress answers | when a post is read next |
| `ikes_fast_site_search_batch_fields` | The fields of many posts at once, for a plugin that loads its own data | when a post is read next |
| `ikes_fast_site_search_fields` | The fields of one post | when a post is read next |
| `ikes_fast_site_search_members_only` | Which posts only members may read. Of these the index has only the title, the terms and the author | within an hour, or soon after the action below |
| `ikes_fast_site_search_weights` | What each field is worth | at once |
| `ikes_fast_site_search_synonyms` | What else to look for when a word is typed (one-directional) | at once |
| `ikes_fast_site_search_answers` | Whether the index or WordPress answers a search. Say no, and WordPress also finds the posts that are not indexed | at once |
| `ikes_fast_site_search_cache_query` | Whether the results of a search are kept in the object cache | at once |

`do_action( 'ikes_fast_site_search_reindex', $post_ids )` has posts read again, for data that WordPress doesn't know of, such as what
a shortcode takes from a table of its own.

An owner can leave out posts as well, on the settings page or with a checkbox where a post is edited. Whoever may edit a post sees
and changes this in the REST API too, in the field `ikes_fast_site_search_left_out` with `context=edit`. It works at once.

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

If the field has product numbers such as BAG-104, add `'is_code' => true`. Then "BAG-104" and "104" count with the whole weight, but
"bag" finds the product only after those that have the word in their name or text.

A plugin that keeps posts for its members says which they are. It is asked about some posts at a time, while nobody is logged in
and no page is shown. [`Membership/`](../src/Indexing/Infrastructure/Membership) has the plugins that need not do this. MemberPress,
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
