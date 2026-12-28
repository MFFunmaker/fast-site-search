# Fast Site Search: design

Status: proposed, 2026-12-28. Nothing here is built yet.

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

An early prototype, without field weights, took 0.26 ms for two words and 2.3 ms to find the word meant by a typo
(medians, 5,956 documents). WordPress-style `LIKE` search took 52.5 ms.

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

## The index

An inverted index in the site's own database. Every key is an integer, and no name is repeated per row.

| Table | Primary key | Holds |
|---|---|---|
| `terms` | `id` | Each distinct word once (unique on the word) |
| `fields` | `id` | Each field once: `title`, `content`, `meta:_sku`, `taxonomy:product_cat` |
| `postings` | `term_id, post_id, field_id` | How often a word is in a field of a post |
| `lengths` | `post_id, field_id` | How many words the field has, for ranking |
| `trigrams` | `trigram, term_id` | Which words contain three letters in a row |

InnoDB stores a table in primary key order, so all rows of one word lie together and a search reads only those. Weights
belong to the engine, not to the index: changing one needs no rebuild.

A saved post is indexed after its response is sent. Bulk changes go to a queue that WP-Cron and WP-CLI work through.

## A search, step by step

1. Turn the search into terms, with `Language`.
2. Look each term up. Treat the last word as unfinished, so `reming` finds `remington`.
3. Add the owner's synonyms.
4. Only for a word the site never uses, look for the word that was meant.
5. Rank the posts that have every word. If there are none, rank those that have any.
6. Return post IDs to `WP_Query`, which loads the posts as usual, so themes need no changes.

### Ranking

BM25F [1]. Field weights apply to the word counts *before* they are combined, so a word in both title and content is not
counted twice at full value, as it is when each field is scored alone and the scores are added.

### Typos

About 80 % of misspellings are one wrong, missing, extra or swapped letter [2]. Two steps:

1. The `trigrams` table finds words that share enough trigrams with the typed one, inside the database [3].
2. PHP orders those few by edit distance, counting a swap as one edit, then by how common the word is on the site.

The paper's erratum matters here: for short words the required number of shared trigrams falls to zero, so the method
misses them. Words of up to five letters are compared with the site's words of similar length instead.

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

wordpress.org does not allow locked features in a hosted plugin, so everything in this plugin works in full. A paid
add-on is a separate plugin, sold elsewhere, that uses this one's public interfaces.

## References

1. Robertson, Zaragoza, Taylor. Simple BM25 extension to multiple weighted fields. CIKM 2004.
   <https://doi.org/10.1145/1031171.1031181>
2. Damerau. A technique for computer detection and correction of spelling errors. CACM 7(3), 1964.
   <https://doi.org/10.1145/363958.363994>. The 80 % figure is as later surveys cite it.
3. Gravano et al. Approximate string joins in a database (almost) for free. VLDB 2001, with an erratum.
   <https://ipeirotis.org/wp-content/uploads/2012/01/vldb2001.pdf>
4. Järvelin, Kekäläinen. Cumulated gain-based evaluation of IR techniques. ACM TOIS 20(4), 2002.
5. Joachims, Swaminathan, Schnabel. Unbiased learning-to-rank with biased feedback. WSDM 2017.
