# Fast Site Search: design

Status, 2026-12-28: `Language`, `Indexing` and `Searching` are built. `Insights`, a settings screen and the
[relevance benchmark](#proof) are not.

## Goal

The fastest and most relevant search a WordPress site can run on its own database, with no outside service.
"Fastest" and "most relevant" are claims to prove with the [benchmark](#proof), not adjectives.

Targets, on 10,000 posts with MariaDB 10.11 and a warm cache:

| | Target |
|---|---|
| A two-word search, in the database | under 10 ms for 95 % of searches |
| A search with a typo, in the database | under 20 ms for 95 % of searches |
| A page without a search | no queries, scripts or styles from this plugin |
| Relevance (nDCG@10) | better than WordPress and Relevanssi on the same judged searches |

Measured inside WordPress 7.2 with 10,000 posts of up to 250 words, on MariaDB 10.11 with a warm cache. The times are for
the whole `WP_Query`, planning included:

| Search | Median | 95 % are under | WordPress, median |
|---|---|---|---|
| One word | 1.1 ms | 2.8 ms | |
| Two words | 2.1 ms | 5.3 ms | 56 ms |
| Three words | 2.9 ms | 6.2 ms | |
| One misspelled word | 2.3 ms | 3.8 ms | usually finds nothing |
| Very common words ("the") | 9.0 ms | 18.6 ms | 54 ms |

The first build took 11 to 13 seconds. Relevance has not been measured, so "most relevant" is still only a goal.

Out of scope: search forms, results templates, PDF and Office files, telemetry.

## Bounded contexts

| Context | Its job | Main ideas |
|---|---|---|
| `Language` | Turns text into terms, the same way for posts and for searches | Tokenizer, Term, Stemmer, Trigram |
| `Indexing` | Keeps the index equal to the site's content | Document, Field, Index, change queue |
| `Searching` | Answers a search with ranked post IDs | Engine, Weight, Query, Synonyms, typo candidates, Ranking |
| `Insights` | Counts searches, so an owner can see what visitors look for and don't find | Search record, top and empty searches |

Domain and Application are pure PHP. The database sits behind interfaces they own, so a PostgreSQL index with
`pg_trgm` can be added later without changing a search rule.

### Between `Indexing` and `Searching`

They are separate contexts: one speaks of documents, entries and changes, the other of engines, clauses and plans, and
they change for different reasons. They do share one thing, the index, which `Indexing` owns.

`Indexing` offers it through one contract, `Indexing\Application\Contracts\IndexReader`. `Searching` has an adapter for
its own `Dictionary` port and knows no table. Ranking has to run inside `WP_Query`'s own statement, so the contract also
gives a relation with five documented columns to select from. It may be a table, a view or a subquery.

The index is a projection of the posts: it can be thrown away and built again. It has no aggregates, because it has no
rules of its own to protect. `tests/ArchitectureTest.php` checks both the layers and the borders between contexts.

## The index

An inverted index in the site's own database. Every key is an integer, and no name is repeated per row.

| Table | Primary key | Holds |
|---|---|---|
| `terms` | `id` | Each distinct word once (unique on the word), its stem, and about how many posts have it |
| `fields` | `id` | Each field once: `title`, `content`, `meta:_sku`, `taxonomy:product_cat`. Running totals of posts and words, for average lengths |
| `postings` | `term_id, post_id, field_id` | How often a word is in a field of a post, and how many words that field has |
| `trigrams` | `trigram, length, term_id` | Which words, by their length, contain three letters in a row |
| `entries` | `post_id` | Which posts are in the index |
| `changes` | `post_id` | Which posts wait to be indexed |

InnoDB stores a table in primary key order, so all rows of one word lie together and a search reads only those. Weights
belong to the engine, not to the index: changing one needs no rebuild.

### Keeping up

A saved post is indexed after its response is sent. Bulk changes wait in `changes`, which WP-Cron and WP-CLI work through.

- **An edit during indexing is not lost.** Each change has a revision, and only the revision that was read is ticked off.
- **A post is replaced completely or not at all**, in one transaction.
- **One process at a time** has the database's lock. It is freed even if the process dies.
- **A post that fails holds up nothing.** If a batch fails, its posts are done one by one. The one that fails is set aside
  with the reason, which `wp fast-site-search status` shows, and is tried again within the hour or when it is next saved.

## A search, step by step

1. Turn the search into terms, with `Language`.
2. Look each term up. Treat the last word as unfinished, so `reming` finds `remington`.
3. Add the owner's synonyms.
4. Only for a word the site never uses, look for the word that was meant.
5. Rank the posts that have every word. If there are none, rank those that have any. A word that at least half of the
   posts have, such as "the", is not required when there are better words.
6. Join the ranked posts to `WP_Query`'s own query, in place of its text conditions. Everything else in the query stays,
   so themes, filters and permissions keep working.

### What differs from WordPress

`tests/WordPress/SameAsWordPressTest.php` runs the same searches both ways, with 15 kinds of query. For whole words that
are spelled right the results are the same posts, except:

- When no post has all the words, WordPress shows nothing and this plugin shows posts with any of them.
- Logged-in users do not find private posts or posts with a password. The index leaves both out, so that no result, count
  or correction can give away what is in them.

WordPress still answers what the index can't: searches in the admin, for drafts or media, for a "quoted phrase" or with an
-excluded word.

### Ranking

BM25F [1]. Field weights apply to the word counts *before* they are combined, so a word in both title and content is not
counted twice at full value, as it is when each field is scored alone and the scores are added.

### Typos

About 80 % of misspellings are one wrong, missing, extra or swapped letter [2]. Two steps:

1. The `trigrams` table finds words that share enough trigrams with the typed one, inside the database [3]. One edit
   changes four trigrams at most, so a word within reach is never filtered out.
2. PHP orders those few by edit distance, counting a swap as one edit, then by how common the word is on the site.

One mistake is looked for first, then two in words of eight letters or more. Words with digits are never corrected.

The paper's erratum matters here: for short words the required number of shared trigrams falls to zero, so the method
misses some. Sharing one trigram is always required, and that costs little. With made-up typos in 1,518 words of the
benchmark, the word that was meant was among the corrections for:

| Word | Mistakes | Found |
|---|---|---|
| 4 or 5 letters | 1 | 73 % |
| 6 or 7 letters | 1 | 99 % |
| 8 to 14 letters | 1 | 100 % |
| 8 to 14 letters | 2 | 88 % |

## Proof

A benchmark in this repository, which anyone can run:

- **Speed:** median and 95th percentile time, index size and rebuild time.
- **Relevance:** nDCG@10 [4] over searches whose right answers people have judged, including typos.
- **Against:** WordPress, MariaDB and MySQL `FULLTEXT`, and Relevanssi's free version.

A change to ranking is kept only if it improves these numbers.

Later, clicks can tune the weights. Visitors click the top results more whatever they are, so raw clicks mislead;
propensity weighting corrects for that [5]. This needs enough traffic to be worth it, so it comes after the first
release.

## Free and paid

Decided 2026-12-28: this plugin is free and complete. wordpress.org does not allow locked features anyway.

A separate add-on, sold elsewhere as a low-priced yearly subscription, connects it to other plugins: WooCommerce,
FacetWP and more. The add-on uses only this plugin's public interface, which is its filters and actions. Whatever the
add-on needs from the core becomes a documented filter that anyone can use.

## References

1. Robertson, Zaragoza, Taylor. Simple BM25 extension to multiple weighted fields. CIKM 2004.
   <https://doi.org/10.1145/1031171.1031181>
2. Damerau. A technique for computer detection and correction of spelling errors. CACM 7(3), 1964.
   <https://doi.org/10.1145/363958.363994>. The 80 % figure is as later surveys cite it.
3. Gravano et al. Approximate string joins in a database (almost) for free. VLDB 2001, with an erratum.
   <https://ipeirotis.org/wp-content/uploads/2012/01/vldb2001.pdf>
4. Järvelin, Kekäläinen. Cumulated gain-based evaluation of IR techniques. ACM TOIS 20(4), 2002.
5. Joachims, Swaminathan, Schnabel. Unbiased learning-to-rank with biased feedback. WSDM 2017.
